<?php
defined( 'ABSPATH' ) || exit;

/**
 * Xmas Drop prize schedule — generated from config, not a static CSV.
 *
 * The pool (tier → count + display name) is defined once in pf_prize_pool()
 * and every tier must have an amount in pf_prize_amount_map(), so tier, amount
 * and count can't drift apart. pf_prize_schedule_build() writes the BPM prize
 * post + wp_bpm_prize_entries row pair the game reserves from
 * (pf_reserve_bpm_win_slot) and the BPM admin displays.
 *
 * Spreading: each tier is stratified independently across the campaign's
 * playable minutes (daily hours window ∩ competition dates). The playable
 * timeline is cut into N equal blocks and each slot lands on a random minute
 * inside its block — even per day, no £250 clumping, still unpredictable.
 *
 * Re-runnable: without --wipe the build rebalances. Claimed rows and rows that
 * are live/reserved right now are never touched; every other unclaimed row
 * (expired-unwon or future) is re-spread across the remaining campaign, and the
 * tier is topped up (or trimmed) to `count − claimed`.
 *
 * Build/rebalance re-spreads future slots too, so don't run it after a CSV
 * import. pf_prize_reseed_expired() is the narrow one: it only moves slots
 * whose claim window passed unwon, and can run daily (toggle on PF Debug,
 * OFF by default; the pf_prize_rollover_enabled filter overrides it).
 */

const PF_PRIZE_ROLLOVER_HOOK = 'pf_prize_schedule_rollover';

/** @return array<string, array{count: int, name: string}> keyed by prize_type */
function pf_prize_pool(): array {
	return (array) apply_filters( 'pf_prize_pool', [
		'cash_250' => [ 'count' => 20,  'name' => '£250 Cash' ],
		'cash_10'  => [ 'count' => 750, 'name' => 'Pint (£10 Cash)' ],
	] );
}

/** Daily window prizes may go live in, site-local H:i. End is exclusive. */
function pf_prize_daily_hours(): array {
	return (array) apply_filters( 'pf_prize_daily_hours', [ 'start' => '07:00', 'end' => '23:00' ] );
}

/** @return array{start: string, end: string}|null competition dates, site-local MySQL datetimes */
function pf_prize_competition_dates( int $competition_id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT start_date, end_date FROM {$wpdb->prefix}bpm_competitions WHERE id = %d",
		$competition_id
	), ARRAY_A );
	if ( ! $row || empty( $row['start_date'] ) || empty( $row['end_date'] ) ) {
		return null;
	}
	return [ 'start' => (string) $row['start_date'], 'end' => (string) $row['end_date'] ];
}

/**
 * Playable timeline between two instants, clipped to the daily hours window.
 *
 * @return array{segments: array<int, array{0: int, 1: int}>, minutes: int}
 *   segments = [ [ start_ts, length_in_minutes ], ... ]
 */
function pf_prize_timeline( DateTimeImmutable $from, DateTimeImmutable $to ): array {
	$tz    = wp_timezone();
	$hours = pf_prize_daily_hours();
	$segs  = [];
	$total = 0;

	// Round $from up to a whole minute so every slot lands on :00 seconds.
	$from_ts = (int) ( ceil( $from->getTimestamp() / 60 ) * 60 );
	$to_ts   = $to->getTimestamp();

	$day = $from->setTimezone( $tz )->setTime( 0, 0 );
	while ( $day->getTimestamp() < $to_ts ) {
		$ymd   = $day->format( 'Y-m-d' );
		$open  = new DateTimeImmutable( $ymd . ' ' . $hours['start'], $tz );
		$close = new DateTimeImmutable( $ymd . ' ' . $hours['end'], $tz );
		$s     = max( $open->getTimestamp(), $from_ts );
		$e     = min( $close->getTimestamp(), $to_ts );
		$len   = intdiv( $e - $s, 60 );
		if ( $len > 0 ) {
			$segs[] = [ $s, $len ];
			$total += $len;
		}
		$day = $day->modify( '+1 day' );
	}
	return [ 'segments' => $segs, 'minutes' => $total ];
}

/** Minute index on the timeline → unix timestamp. */
function pf_prize_timeline_ts( array $timeline, int $index ): int {
	foreach ( $timeline['segments'] as [ $start, $len ] ) {
		if ( $index < $len ) {
			return $start + $index * 60;
		}
		$index -= $len;
	}
	return 0;
}

/**
 * $count stratified-random minute indexes across the timeline, avoiding
 * indexes in $used (shared across tiers so no two prizes share a minute).
 *
 * @return int[]
 */
function pf_prize_stratified_minutes( int $total, int $count, array &$used ): array {
	$out = [];
	if ( $count <= 0 || $total <= 0 ) {
		return $out;
	}
	$block = $total / $count;
	for ( $i = 0; $i < $count; $i++ ) {
		$lo  = (int) floor( $i * $block );
		$hi  = max( $lo, (int) floor( ( $i + 1 ) * $block ) - 1 );
		$pick = random_int( $lo, $hi );
		// Collision (only possible when tiers overlap): walk the block, then
		// accept a shared minute rather than fail — reservation copes fine.
		if ( isset( $used[ $pick ] ) ) {
			for ( $j = $lo; $j <= $hi; $j++ ) {
				if ( ! isset( $used[ $j ] ) ) {
					$pick = $j;
					break;
				}
			}
		}
		$used[ $pick ] = true;
		$out[]         = $pick;
	}
	return $out;
}

function pf_prize_generate_code(): string {
	global $wpdb;
	$table = $wpdb->prefix . 'bpm_prize_entries';
	do {
		$code = 'XD' . strtoupper( wp_generate_password( 8, false ) );
	} while ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE code = %s", $code ) ) > 0 );
	return $code;
}

/** Create one prize post + table row (mirrors BPM's add_single_prize). */
function pf_prize_create_slot( int $competition_id, string $prize_type, string $prize_name, string $date ): int {
	global $wpdb;
	$unique_id = wp_generate_uuid4();
	$code      = pf_prize_generate_code();
	$now       = current_time( 'mysql' );
	$mapped    = [
		'unique_id'  => $unique_id,
		'code'       => $code,
		'prize_type' => $prize_type,
		'prize'      => $prize_name,
		'date'       => $date,
		'claimed'    => 'false',
	];

	$post_id = wp_insert_post( [
		'post_title'  => sprintf( 'Prize %s - %s', $unique_id, mysql2date( 'd/m/Y H:i', $date ) ),
		'post_type'   => 'prize',
		'post_status' => 'publish',
		'meta_input'  => [
			'date'               => $date,
			'prize'              => $prize_name,
			'prize_name'         => $prize_name,
			'prize_type'         => $prize_type,
			'code'               => $code,
			'claimed'            => 'false',
			'competition_id'     => $competition_id,
			'unique_id'          => $unique_id,
			'original_timestamp' => strtotime( get_gmt_from_date( $date ) . ' UTC' ),
			'mapped_data'        => wp_json_encode( $mapped ),
		],
	], true );
	if ( is_wp_error( $post_id ) ) {
		return 0;
	}

	$ok = $wpdb->insert(
		$wpdb->prefix . 'bpm_prize_entries',
		[
			'competition_id' => $competition_id,
			'prize_post_id'  => $post_id,
			'unique_id'      => $unique_id,
			'code'           => $code,
			'prize_type'     => $prize_type,
			'prize_name'     => $prize_name,
			'date_available' => $date,
			'claimed'        => 0,
			'source_route'   => 'both',
			'original_data'  => wp_json_encode( $mapped + [ 'generator' => 'pf_prize_schedule_build' ] ),
			'created_at'     => $now,
			'updated_at'     => $now,
		],
		[ '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ]
	);
	if ( $ok === false ) {
		wp_delete_post( $post_id, true );
		return 0;
	}
	return (int) $wpdb->insert_id;
}

/** Move an existing unclaimed slot to a new minute (row + post meta). */
function pf_prize_move_slot( int $entry_id, int $post_id, string $date ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare(
		"UPDATE {$wpdb->prefix}bpm_prize_entries
		 SET date_available = %s, reserved_at = NULL, reservation_key = NULL, reservation_expires_at = NULL,
		     reseeded = 1, reseeded_count = COALESCE(reseeded_count, 0) + 1, last_reseeded = %s, updated_at = %s
		 WHERE id = %d AND claimed = 0",
		$date, current_time( 'mysql' ), current_time( 'mysql' ), $entry_id
	) );
	if ( $post_id <= 0 ) {
		return;
	}
	if ( class_exists( 'BPM_Prize_Sync' ) && method_exists( 'BPM_Prize_Sync', 'write_date' ) ) {
		BPM_Prize_Sync::write_date( $post_id, $date );
	} else {
		update_post_meta( $post_id, 'date', $date );
	}
}

/** Delete one slot's row + post. */
function pf_prize_delete_slot( int $entry_id, int $post_id ): void {
	global $wpdb;
	$wpdb->delete( $wpdb->prefix . 'bpm_prize_entries', [ 'id' => $entry_id, 'claimed' => 0 ], [ '%d', '%d' ] );
	if ( $post_id > 0 ) {
		wp_delete_post( $post_id, true );
	}
}

/**
 * Remove every prize post + entry row on the install (all competitions,
 * orphans and non-publish posts included). Audit log is left intact.
 */
function pf_prize_wipe_all(): array {
	global $wpdb;
	$rows  = (int) $wpdb->query( "DELETE FROM {$wpdb->prefix}bpm_prize_entries" );
	$wpdb->query(
		"DELETE pm FROM {$wpdb->postmeta} pm
		 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 WHERE p.post_type = 'prize'"
	);
	$posts = (int) $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'prize'" );
	wp_cache_flush();
	return [ 'rows' => $rows, 'posts' => $posts ];
}

/**
 * Build / rebalance the schedule for a competition.
 *
 * @param array $opts competition_id (default: pf_resolve_competition_id()),
 *                    dry_run (bool), wipe (bool — delete ALL prizes first),
 *                    trigger (string, for the audit log)
 * @return array report: ok, error?, per-tier counts, per-day preview
 */
function pf_prize_schedule_build( array $opts = [] ): array {
	global $wpdb;
	$table          = $wpdb->prefix . 'bpm_prize_entries';
	$competition_id = (int) ( $opts['competition_id'] ?? ( function_exists( 'pf_resolve_competition_id' ) ? pf_resolve_competition_id() : 0 ) );
	$dry_run        = ! empty( $opts['dry_run'] );
	$wipe           = ! empty( $opts['wipe'] );
	$trigger        = (string) ( $opts['trigger'] ?? 'manual' );

	if ( $competition_id <= 0 ) {
		return [ 'ok' => false, 'error' => 'No competition resolved (set the active competition in BPM).' ];
	}
	$dates = pf_prize_competition_dates( $competition_id );
	if ( ! $dates ) {
		return [ 'ok' => false, 'error' => "Competition {$competition_id} has no start/end dates." ];
	}

	// Every tier must pay something — never schedule a slot Stripe can't pay.
	$pool = pf_prize_pool();
	foreach ( $pool as $type => $cfg ) {
		if ( ! pf_is_cash_prize_type( (string) $type ) || pf_prize_amount_pence_for_type( (string) $type ) <= 0 ) {
			return [ 'ok' => false, 'error' => "Prize tier '{$type}' has no amount in pf_prize_amount_map()." ];
		}
	}

	if ( $wipe && wp_get_environment_type() === 'production' ) {
		$claimed = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE competition_id = %d AND claimed = 1",
			$competition_id
		) );
		if ( $claimed > 0 ) {
			return [ 'ok' => false, 'error' => "Refusing to wipe on production: competition {$competition_id} has {$claimed} claimed prize(s)." ];
		}
	}

	$tz     = wp_timezone();
	$now    = new DateTimeImmutable( 'now', $tz );
	$start  = new DateTimeImmutable( $dates['start'], $tz );
	$end    = new DateTimeImmutable( $dates['end'], $tz );
	$window = function_exists( 'pf_prize_window_minutes' ) ? pf_prize_window_minutes( $competition_id ) : 10;
	$now_sql      = $now->format( 'Y-m-d H:i:s' );
	$live_cut_sql = $now->modify( "-{$window} minutes" )->format( 'Y-m-d H:i:s' );

	// Slots go out no earlier than the next minute, and never after the
	// campaign closes minus one window (so the last slot is still winnable).
	$from     = $start > $now ? $start : $now->modify( '+1 minute' );
	$to       = $end->modify( "-{$window} minutes" );
	$timeline = pf_prize_timeline( $from, $to );
	if ( $timeline['minutes'] <= 0 ) {
		return [ 'ok' => false, 'error' => 'No playable minutes left between ' . $from->format( 'Y-m-d H:i' ) . ' and ' . $to->format( 'Y-m-d H:i' ) . ' inside the daily hours window.' ];
	}

	$used   = [];
	$plan   = []; // [ type => [ 'claimed', 'locked', 'move' => rows, 'create' => n, 'trim' => rows, 'minutes' => [] ] ]
	foreach ( $pool as $type => $cfg ) {
		$target = max( 0, (int) $cfg['count'] );
		if ( $wipe ) {
			$claimed = 0;
			$locked  = 0;
			$movable = [];
		} else {
			$claimed = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE competition_id = %d AND prize_type = %s AND claimed = 1",
				$competition_id, $type
			) );
			// Live right now, or held by an in-progress reservation: leave alone.
			$locked = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$table}
				 WHERE competition_id = %d AND prize_type = %s AND claimed = 0
				   AND ( ( date_available >= %s AND date_available <= %s ) OR reservation_expires_at >= %s )",
				$competition_id, $type, $live_cut_sql, $now_sql, $now_sql
			) );
			$movable = (array) $wpdb->get_results( $wpdb->prepare(
				"SELECT id, prize_post_id FROM {$table}
				 WHERE competition_id = %d AND prize_type = %s AND claimed = 0
				   AND NOT ( date_available >= %s AND date_available <= %s )
				   AND ( reservation_expires_at IS NULL OR reservation_expires_at < %s )
				 ORDER BY id",
				$competition_id, $type, $live_cut_sql, $now_sql, $now_sql
			) );
		}
		$need   = max( 0, $target - $claimed - $locked );
		$keep   = array_slice( $movable, 0, $need );
		$trim   = array_slice( $movable, $need );
		$create = $need - count( $keep );

		$plan[ $type ] = [
			'name'    => (string) $cfg['name'],
			'target'  => $target,
			'claimed' => $claimed,
			'locked'  => $locked,
			'move'    => $keep,
			'create'  => $create,
			'trim'    => $trim,
			'minutes' => pf_prize_stratified_minutes( $timeline['minutes'], $need, $used ),
		];
	}

	// Per-day / per-tier preview.
	$by_day = [];
	foreach ( $plan as $type => $p ) {
		foreach ( $p['minutes'] as $m ) {
			$day = wp_date( 'Y-m-d', pf_prize_timeline_ts( $timeline, $m ), $tz );
			$by_day[ $day ][ $type ] = ( $by_day[ $day ][ $type ] ?? 0 ) + 1;
		}
	}
	ksort( $by_day );

	$report = [
		'ok'             => true,
		'dry_run'        => $dry_run,
		'wipe'           => $wipe,
		'competition_id' => $competition_id,
		'from'           => $from->format( 'Y-m-d H:i' ),
		'to'             => $to->format( 'Y-m-d H:i' ),
		'daily_hours'    => pf_prize_daily_hours(),
		'window_minutes' => $window,
		'tiers'          => array_map( static fn( $p ) => [
			'name'    => $p['name'],
			'target'  => $p['target'],
			'claimed' => $p['claimed'],
			'live'    => $p['locked'],
			'moved'   => count( $p['move'] ),
			'created' => $p['create'],
			'trimmed' => count( $p['trim'] ),
		], $plan ),
		'by_day'         => $by_day,
	];
	if ( $dry_run ) {
		return $report;
	}

	if ( $wipe ) {
		$report['wiped'] = pf_prize_wipe_all();
	}

	$failed = 0;
	foreach ( $plan as $type => $p ) {
		$dates_sql = array_map(
			static fn( $m ) => wp_date( 'Y-m-d H:i:00', pf_prize_timeline_ts( $timeline, $m ), $tz ),
			$p['minutes']
		);
		// Shuffle which existing row gets which minute so a row's id says
		// nothing about when it goes live.
		shuffle( $dates_sql );
		foreach ( $p['move'] as $row ) {
			pf_prize_move_slot( (int) $row->id, (int) $row->prize_post_id, (string) array_pop( $dates_sql ) );
		}
		foreach ( $dates_sql as $date ) {
			if ( pf_prize_create_slot( $competition_id, (string) $type, $p['name'], $date ) <= 0 ) {
				$failed++;
			}
		}
		foreach ( $p['trim'] as $row ) {
			pf_prize_delete_slot( (int) $row->id, (int) $row->prize_post_id );
		}
	}
	$report['failed'] = $failed;
	if ( $failed > 0 ) {
		$report['ok']    = false;
		$report['error'] = "{$failed} slot(s) failed to insert — see DB error log.";
	}

	if ( class_exists( 'BPM_Audit_Logger' ) ) {
		BPM_Audit_Logger::log(
			$competition_id,
			$wipe ? 'pf_prize_schedule_rebuilt' : 'pf_prize_schedule_rebalanced',
			sprintf( 'Prize schedule %s (%s).', $wipe ? 'wiped + rebuilt' : 'rebalanced', $trigger ),
			$failed > 0 ? 'error' : 'info',
			[ 'tiers' => $report['tiers'], 'from' => $report['from'], 'to' => $report['to'], 'user_id' => get_current_user_id() ]
		);
	}
	return $report;
}

// ─── Reseed expired prizes ─────────────────────────────────────────────────
// Only slots whose claim window has passed unwon are moved. Claimed, live,
// reserved and future slots keep their times (future ones stay as imported).
// Each expired slot goes to a free minute — never a minute any other slot of
// this competition already sits on — inside the daily hours, between now and
// the competition end minus one claim window. Prize counts never change.

/** Unix timestamp → minute index on the timeline, or -1 if it's off it. */
function pf_prize_timeline_index( array $timeline, int $ts ): int {
	$offset = 0;
	foreach ( $timeline['segments'] as [ $start, $len ] ) {
		if ( $ts >= $start && $ts < $start + $len * 60 ) {
			return $offset + intdiv( $ts - $start, 60 );
		}
		$offset += $len;
	}
	return -1;
}

/**
 * @param array $opts competition_id?, dry_run?, trigger?
 * @return array{ok: bool, dry_run: bool, competition_id: int, expired: int, moved: int, moves: array, by_day: array, error?: string, from?: string, to?: string}
 */
function pf_prize_reseed_expired( array $opts = [] ): array {
	global $wpdb;
	$table          = $wpdb->prefix . 'bpm_prize_entries';
	$competition_id = (int) ( $opts['competition_id'] ?? ( function_exists( 'pf_resolve_competition_id' ) ? pf_resolve_competition_id() : 0 ) );
	$dry_run        = ! empty( $opts['dry_run'] );
	$trigger        = (string) ( $opts['trigger'] ?? 'manual' );
	$report         = [ 'ok' => false, 'dry_run' => $dry_run, 'competition_id' => $competition_id, 'expired' => 0, 'moved' => 0, 'moves' => [], 'by_day' => [] ];

	if ( $competition_id <= 0 ) {
		return [ 'error' => 'No competition resolved (set the active competition in BPM).' ] + $report;
	}
	$dates = pf_prize_competition_dates( $competition_id );
	if ( ! $dates ) {
		return [ 'error' => "Competition {$competition_id} has no start/end dates." ] + $report;
	}

	$tz      = wp_timezone();
	$now     = new DateTimeImmutable( 'now', $tz );
	$start   = new DateTimeImmutable( $dates['start'], $tz );
	$end     = new DateTimeImmutable( $dates['end'], $tz );
	$window  = function_exists( 'pf_prize_window_minutes' ) ? pf_prize_window_minutes( $competition_id ) : 10;
	$now_sql = $now->format( 'Y-m-d H:i:s' );
	// A slot is dead once its claim window has closed: reservation only looks
	// back $window minutes from now.
	$dead_before = $now->modify( "-{$window} minutes" )->format( 'Y-m-d H:i:s' );

	$expired = (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id, prize_post_id, prize_type, date_available FROM {$table}
		 WHERE competition_id = %d AND claimed = 0 AND date_available < %s
		   AND ( reservation_expires_at IS NULL OR reservation_expires_at < %s )
		 ORDER BY date_available, id",
		$competition_id, $dead_before, $now_sql
	) );
	$report['expired'] = count( $expired );
	if ( ! $expired ) {
		$report['ok'] = true;
		return $report;
	}

	$from     = $start > $now ? $start : $now->modify( '+1 minute' );
	$to       = $end->modify( "-{$window} minutes" );
	$timeline = pf_prize_timeline( $from, $to );
	$report['from'] = $from->format( 'Y-m-d H:i' );
	$report['to']   = $to->format( 'Y-m-d H:i' );
	if ( $timeline['minutes'] <= 0 ) {
		return [ 'error' => 'No playable minutes left between ' . $report['from'] . ' and ' . $report['to'] . ' inside the daily hours — nothing moved.' ] + $report;
	}

	// Every minute already holding a slot (any status) is off-limits.
	$taken = (array) $wpdb->get_col( $wpdb->prepare(
		"SELECT date_available FROM {$table} WHERE competition_id = %d AND date_available >= %s AND date_available <= %s",
		$competition_id, $from->format( 'Y-m-d H:i:00' ), $to->format( 'Y-m-d H:i:s' )
	) );
	$used = [];
	foreach ( $taken as $d ) {
		$i = pf_prize_timeline_index( $timeline, ( new DateTimeImmutable( (string) $d, $tz ) )->getTimestamp() );
		if ( $i >= 0 ) {
			$used[ $i ] = true;
		}
	}
	$free = [];
	for ( $i = 0; $i < $timeline['minutes']; $i++ ) {
		if ( ! isset( $used[ $i ] ) ) {
			$free[] = $i;
		}
	}
	$n = count( $expired );
	if ( count( $free ) < $n ) {
		return [ 'error' => sprintf( '%d expired slot(s) but only %d free minute(s) left — nothing moved.', $n, count( $free ) ) ] + $report;
	}

	// Stratified over the free minutes: one pick per equal block, so moved
	// prizes spread across the rest of the campaign rather than bunching up.
	$block = count( $free ) / $n;
	$dates_sql = [];
	for ( $k = 0; $k < $n; $k++ ) {
		$lo          = (int) floor( $k * $block );
		$hi          = max( $lo, (int) floor( ( $k + 1 ) * $block ) - 1 );
		$dates_sql[] = wp_date( 'Y-m-d H:i:00', pf_prize_timeline_ts( $timeline, $free[ random_int( $lo, $hi ) ] ), $tz );
	}
	shuffle( $dates_sql );

	foreach ( $expired as $k => $row ) {
		$new = $dates_sql[ $k ];
		$report['moves'][] = [ 'id' => (int) $row->id, 'type' => (string) $row->prize_type, 'from' => (string) $row->date_available, 'to' => $new ];
		$day = substr( $new, 0, 10 );
		$report['by_day'][ $day ][ (string) $row->prize_type ] = ( $report['by_day'][ $day ][ (string) $row->prize_type ] ?? 0 ) + 1;
		if ( ! $dry_run ) {
			pf_prize_move_slot( (int) $row->id, (int) $row->prize_post_id, $new );
		}
	}
	ksort( $report['by_day'] );
	$report['ok']    = true;
	$report['moved'] = $dry_run ? 0 : $n;

	if ( ! $dry_run && class_exists( 'BPM_Audit_Logger' ) ) {
		BPM_Audit_Logger::log(
			$competition_id,
			'pf_prize_reseeded_expired',
			sprintf( 'Reseeded %d expired prize slot(s) (%s).', $n, $trigger ),
			'info',
			[ 'trigger' => $trigger, 'moves' => $report['moves'], 'from' => $report['from'], 'to' => $report['to'], 'user_id' => get_current_user_id() ]
		);
	}
	return $report;
}

// ─── Auto reseed (daily cron, off by default) ───────────────────────────────
// Toggled on Settings → PF Debug → Prize schedule. When on: 06:30 site time,
// before the 07:00 window opens, runs pf_prize_reseed_expired(). While off the
// cron event is unscheduled so nothing fires at all.

const PF_PRIZE_AUTO_RESEED_OPTION = 'pf_prize_auto_reseed';

function pf_prize_rollover_enabled(): bool {
	return (bool) apply_filters( 'pf_prize_rollover_enabled', (bool) get_option( PF_PRIZE_AUTO_RESEED_OPTION, false ) );
}

/** Schedule or clear the daily cron to match the toggle. */
function pf_prize_rollover_sync_cron(): void {
	$next = wp_next_scheduled( PF_PRIZE_ROLLOVER_HOOK );
	if ( ! pf_prize_rollover_enabled() ) {
		if ( $next ) {
			wp_clear_scheduled_hook( PF_PRIZE_ROLLOVER_HOOK );
		}
		return;
	}
	if ( ! $next ) {
		$first = new DateTimeImmutable( 'tomorrow 06:30', wp_timezone() );
		wp_schedule_event( $first->getTimestamp(), 'daily', PF_PRIZE_ROLLOVER_HOOK );
	}
}
add_action( 'init', 'pf_prize_rollover_sync_cron' );

add_action( PF_PRIZE_ROLLOVER_HOOK, function () {
	if ( ! pf_prize_rollover_enabled() ) {
		return;
	}
	$cid   = function_exists( 'pf_resolve_competition_id' ) ? pf_resolve_competition_id() : 0;
	$dates = $cid > 0 ? pf_prize_competition_dates( $cid ) : null;
	if ( ! $dates ) {
		return;
	}
	$now = current_time( 'mysql' );
	if ( $now < $dates['start'] || $now > $dates['end'] ) {
		return; // only reseed while the campaign is running
	}
	$report = pf_prize_reseed_expired( [ 'competition_id' => $cid, 'trigger' => 'cron' ] );
	if ( empty( $report['ok'] ) ) {
		error_log( 'PF prize auto reseed failed: ' . (string) ( $report['error'] ?? 'unknown' ) );
		if ( class_exists( 'BPM_Audit_Logger' ) ) {
			BPM_Audit_Logger::log( $cid, 'pf_prize_reseed_failed', 'Auto reseed: ' . (string) ( $report['error'] ?? 'unknown' ), 'error', [ 'expired' => $report['expired'] ] );
		}
	}
} );

add_action( 'admin_post_pf_prize_auto_reseed', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Insufficient permissions.' ) );
	}
	check_admin_referer( 'pf_prize_auto_reseed' );
	$on = ! empty( $_POST['pf_enable'] );
	update_option( PF_PRIZE_AUTO_RESEED_OPTION, $on ? 1 : 0 );
	pf_prize_rollover_sync_cron();
	if ( class_exists( 'BPM_Audit_Logger' ) ) {
		$cid = function_exists( 'pf_resolve_competition_id' ) ? pf_resolve_competition_id() : 0;
		BPM_Audit_Logger::log( $cid, 'pf_prize_auto_reseed_toggled', 'Auto reseed of expired prizes turned ' . ( $on ? 'ON' : 'OFF' ) . '.', 'info', [ 'enabled' => $on, 'effective' => pf_prize_rollover_enabled(), 'user_id' => get_current_user_id() ] );
	}
	wp_safe_redirect( admin_url( 'options-general.php?page=pf-debug#pf-prize-reseed' ) );
	exit;
} );

add_action( 'admin_post_pf_prize_reseed_expired', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Insufficient permissions.' ) );
	}
	check_admin_referer( 'pf_prize_reseed_expired' );
	$report = pf_prize_reseed_expired( [
		'dry_run' => sanitize_key( (string) ( $_POST['pf_mode'] ?? 'preview' ) ) !== 'apply',
		'trigger' => 'admin',
	] );
	set_transient( 'pf_prize_reseed_report_' . get_current_user_id(), $report, 10 * MINUTE_IN_SECONDS );
	wp_safe_redirect( admin_url( 'options-general.php?page=pf-debug#pf-prize-reseed' ) );
	exit;
} );

// ─── Admin: Settings → PF Debug "Prize schedule" section ───────────────────

add_action( 'admin_post_pf_prize_schedule', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Insufficient permissions.' ) );
	}
	check_admin_referer( 'pf_prize_schedule' );

	$mode   = sanitize_key( (string) ( $_POST['pf_mode'] ?? 'preview' ) );
	$wipe   = ! empty( $_POST['pf_wipe'] );
	$report = pf_prize_schedule_build( [
		'dry_run' => $mode !== 'build',
		'wipe'    => $wipe,
		'trigger' => 'admin',
	] );
	set_transient( 'pf_prize_schedule_report_' . get_current_user_id(), $report, 10 * MINUTE_IN_SECONDS );
	wp_safe_redirect( admin_url( 'options-general.php?page=pf-debug#pf-prize-schedule' ) );
	exit;
} );

// ─── Restore cash tiers after a BPM CSV import ──────────────────────────────
// BPM's CSV importer only keeps prize_type `cash` or `merch` — any other value
// (cash_5, cash_10, cash_250 …) is saved as `merch`, which would route the
// winner away from Stripe. It does keep the full CSV row in `original_data`,
// so the tier from the CSV's prize_type column (`prize_type_from_file`) is
// still there. This copies it back onto prize_type.
//
// Only unclaimed rows with no live reservation are touched, and only to a
// tier pf_prize_amount_map() can pay — an unknown tier is reported, never
// written, so a typo in the CSV can't create a slot that pays £0.

/**
 * @return array{ok:bool,dry_run:bool,competition_id:int,changes:array,unpayable:array,skipped_locked:int,updated:int,error?:string}
 */
function pf_prize_restore_csv_types( int $competition_id, bool $dry_run = true ): array {
	global $wpdb;
	$table = $wpdb->prefix . 'bpm_prize_entries';
	$out   = [
		'ok'             => true,
		'dry_run'        => $dry_run,
		'competition_id' => $competition_id,
		'changes'        => [],   // "merch → cash_5" => count
		'unpayable'      => [],   // csv tier with no amount => count
		'skipped_locked' => 0,
		'updated'        => 0,
	];
	if ( $competition_id <= 0 ) {
		return array_merge( $out, [ 'ok' => false, 'error' => 'No competition resolved (set the active competition in BPM).' ] );
	}

	$now  = current_time( 'mysql' );
	$rows = (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id, prize_type, claimed, reservation_expires_at, original_data
		 FROM {$table} WHERE competition_id = %d AND original_data IS NOT NULL AND original_data != ''",
		$competition_id
	) );

	$updates = []; // csv tier => [ ids ]
	foreach ( $rows as $row ) {
		$orig     = json_decode( (string) $row->original_data, true );
		$csv_type = strtolower( trim( (string) ( is_array( $orig ) ? ( $orig['prize_type_from_file'] ?? $orig['prize_type'] ?? '' ) : '' ) ) );
		$current  = strtolower( trim( (string) $row->prize_type ) );
		if ( $csv_type === '' || ! str_starts_with( $csv_type, 'cash_' ) || $csv_type === $current ) {
			continue;
		}
		if ( pf_prize_amount_pence_for_type( $csv_type ) <= 0 ) {
			$out['unpayable'][ $csv_type ] = ( $out['unpayable'][ $csv_type ] ?? 0 ) + 1;
			continue;
		}
		if ( (int) $row->claimed === 1 || ( (string) $row->reservation_expires_at !== '' && (string) $row->reservation_expires_at >= $now ) ) {
			$out['skipped_locked']++;
			continue;
		}
		$label                    = $current . ' → ' . $csv_type;
		$out['changes'][ $label ] = ( $out['changes'][ $label ] ?? 0 ) + 1;
		$updates[ $csv_type ][]   = (int) $row->id;
	}

	if ( $dry_run || ! $updates ) {
		return $out;
	}

	foreach ( $updates as $csv_type => $ids ) {
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			// Re-check claimed / reservation in the UPDATE itself so a slot won
			// between the read and the write is never retyped.
			$n = $wpdb->query( $wpdb->prepare(
				"UPDATE {$table} SET prize_type = %s
				 WHERE id IN ({$in}) AND claimed = 0
				   AND ( reservation_expires_at IS NULL OR reservation_expires_at < %s )",
				$csv_type, $now
			) );
			$out['updated'] += max( 0, (int) $n );
		}
	}

	if ( class_exists( 'BPM_Audit_Logger' ) ) {
		BPM_Audit_Logger::log(
			$competition_id,
			'pf_prize_csv_types_restored',
			sprintf( 'Restored %d prize slot type(s) from the CSV import.', $out['updated'] ),
			'info',
			[ 'changes' => $out['changes'], 'unpayable' => $out['unpayable'], 'skipped_locked' => $out['skipped_locked'], 'user_id' => get_current_user_id() ]
		);
	}
	return $out;
}

add_action( 'admin_post_pf_prize_restore_types', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Insufficient permissions.' ) );
	}
	check_admin_referer( 'pf_prize_restore_types' );

	$cid    = function_exists( 'pf_resolve_competition_id' ) ? pf_resolve_competition_id() : 0;
	$apply  = sanitize_key( (string) ( $_POST['pf_mode'] ?? 'preview' ) ) === 'apply';
	$report = pf_prize_restore_csv_types( $cid, ! $apply );
	set_transient( 'pf_prize_restore_report_' . get_current_user_id(), $report, 10 * MINUTE_IN_SECONDS );
	wp_safe_redirect( admin_url( 'options-general.php?page=pf-debug#pf-prize-restore' ) );
	exit;
} );

function pf_prize_schedule_admin_render(): void {
	$cid     = function_exists( 'pf_resolve_competition_id' ) ? pf_resolve_competition_id() : 0;
	$dates   = $cid > 0 ? pf_prize_competition_dates( $cid ) : null;
	$hours   = pf_prize_daily_hours();
	$key     = 'pf_prize_schedule_report_' . get_current_user_id();
	$report  = get_transient( $key );
	delete_transient( $key );

	global $wpdb;
	$current = $cid > 0 ? (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT prize_type, COUNT(*) n, SUM(claimed) claimed, MIN(date_available) first, MAX(date_available) last
		 FROM {$wpdb->prefix}bpm_prize_entries WHERE competition_id = %d GROUP BY prize_type",
		$cid
	) ) : [];
	?>
	<h2 id="pf-prize-schedule">Prize schedule</h2>
	<p>
		Competition <strong>#<?php echo (int) $cid; ?></strong>
		<?php if ( $dates ) : ?>
			— <?php echo esc_html( $dates['start'] ); ?> → <?php echo esc_html( $dates['end'] ); ?>
		<?php else : ?>
			— <em>no dates set (edit the competition in BPM)</em>
		<?php endif; ?>
		· slots go live <?php echo esc_html( $hours['start'] . '–' . $hours['end'] ); ?> daily
		· claimable for <?php echo (int) ( function_exists( 'pf_prize_window_minutes' ) ? pf_prize_window_minutes( $cid ) : 10 ); ?> min.
		Pool:
		<?php foreach ( pf_prize_pool() as $type => $cfg ) : ?>
			<code><?php echo esc_html( $type ); ?></code> × <?php echo (int) $cfg['count']; ?>
		<?php endforeach; ?>
	</p>
	<?php if ( $current ) : ?>
		<table class="widefat striped" style="max-width: 700px; margin-bottom: 1em;">
			<thead><tr><th>prize_type</th><th>Slots</th><th>Claimed</th><th>First</th><th>Last</th></tr></thead>
			<tbody>
			<?php foreach ( $current as $r ) : ?>
				<tr>
					<td><code><?php echo esc_html( (string) $r->prize_type ); ?></code></td>
					<td><?php echo (int) $r->n; ?></td>
					<td><?php echo (int) $r->claimed; ?></td>
					<td><?php echo esc_html( (string) $r->first ); ?></td>
					<td><?php echo esc_html( (string) $r->last ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php else : ?>
		<p><strong>No prize slots exist for this competition — nobody can win.</strong></p>
	<?php endif; ?>

	<?php
	$restore_key    = 'pf_prize_restore_report_' . get_current_user_id();
	$restore_report = get_transient( $restore_key );
	delete_transient( $restore_key );
	?>
	<h3 id="pf-prize-restore">Fix prize types after a CSV import</h3>
	<p class="description" style="max-width: 700px;">
		BPM's importer saves every prize as <code>cash</code> or <code>merch</code>, so <code>cash_5</code> / <code>cash_10</code> /
		<code>cash_250</code> rows arrive as <code>merch</code> and would never pay through Stripe. Run this after every import:
		it copies the <code>prize_type</code> column from the CSV back onto each unclaimed slot. Tiers with no payout amount are
		reported, not written.
	</p>
	<?php if ( is_array( $restore_report ) ) : ?>
		<div class="notice <?php echo ! empty( $restore_report['ok'] ) && empty( $restore_report['unpayable'] ) ? 'notice-info' : 'notice-error'; ?>" style="padding: 8px 12px;">
			<?php if ( empty( $restore_report['ok'] ) ) : ?>
				<p><strong>Failed:</strong> <?php echo esc_html( (string) ( $restore_report['error'] ?? 'unknown' ) ); ?></p>
			<?php else : ?>
				<p><strong><?php echo ! empty( $restore_report['dry_run'] ) ? 'Preview (nothing written)' : esc_html( sprintf( 'Updated %d slot(s)', (int) $restore_report['updated'] ) ); ?></strong></p>
				<?php if ( ! $restore_report['changes'] ) : ?>
					<p>Nothing to fix — every imported slot already has its CSV prize type.</p>
				<?php else : ?>
					<p>
					<?php foreach ( (array) $restore_report['changes'] as $label => $n ) : ?>
						<code><?php echo esc_html( (string) $label ); ?></code> × <?php echo (int) $n; ?><br>
					<?php endforeach; ?>
					</p>
				<?php endif; ?>
				<?php if ( (int) $restore_report['skipped_locked'] > 0 ) : ?>
					<p><?php echo (int) $restore_report['skipped_locked']; ?> claimed / reserved slot(s) left alone.</p>
				<?php endif; ?>
				<?php if ( $restore_report['unpayable'] ) : ?>
					<p><strong>Not written — no payout amount in <code>pf_prize_amount_map()</code>:</strong>
					<?php foreach ( (array) $restore_report['unpayable'] as $type => $n ) : ?>
						<code><?php echo esc_html( (string) $type ); ?></code> × <?php echo (int) $n; ?>
					<?php endforeach; ?>
					— check the CSV's prize_type column.</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom: 2em;">
		<input type="hidden" name="action" value="pf_prize_restore_types">
		<?php wp_nonce_field( 'pf_prize_restore_types' ); ?>
		<p>
			<button type="submit" class="button" name="pf_mode" value="preview">Preview</button>
			<button type="submit" class="button button-primary" name="pf_mode" value="apply"
				onclick="return confirm('Restore the CSV prize types on unclaimed slots now?');">Restore prize types</button>
		</p>
	</form>

	<?php
	$reseed_key    = 'pf_prize_reseed_report_' . get_current_user_id();
	$reseed_report = get_transient( $reseed_key );
	delete_transient( $reseed_key );
	$auto_on       = pf_prize_rollover_enabled();
	$auto_opt      = (bool) get_option( PF_PRIZE_AUTO_RESEED_OPTION, false );
	$next_run      = wp_next_scheduled( PF_PRIZE_ROLLOVER_HOOK );
	?>
	<h3 id="pf-prize-reseed">Reseed expired prizes</h3>
	<p class="description" style="max-width: 700px;">
		Moves only prizes whose claim window has passed without a winner. Claimed, live and future prizes keep their times.
		Each one goes to a random free minute (no two prizes share a minute) between now and the competition end, inside
		<?php echo esc_html( $hours['start'] . '–' . $hours['end'] ); ?>, spread evenly. Prize counts don't change.
	</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="pf_prize_auto_reseed">
		<?php wp_nonce_field( 'pf_prize_auto_reseed' ); ?>
		<p>
			Auto reseed (daily at 06:30, while the competition is running):
			<strong><?php echo $auto_on ? 'ON' : 'OFF'; ?></strong>
			<?php if ( $auto_on && $next_run ) : ?>
				— next run <?php echo esc_html( wp_date( 'Y-m-d H:i', $next_run ) ); ?>
			<?php endif; ?>
			<?php if ( $auto_on !== $auto_opt ) : ?>
				<em>(forced <?php echo $auto_on ? 'on' : 'off'; ?> by the <code>pf_prize_rollover_enabled</code> filter)</em>
			<?php endif; ?>
			<?php if ( $auto_opt ) : ?>
				<button type="submit" class="button" name="pf_enable" value="0">Turn off</button>
			<?php else : ?>
				<button type="submit" class="button" name="pf_enable" value="1"
					onclick="return confirm('Turn on the daily auto reseed of expired prizes?');">Turn on</button>
			<?php endif; ?>
		</p>
	</form>
	<?php if ( is_array( $reseed_report ) ) : ?>
		<div class="notice <?php echo ! empty( $reseed_report['ok'] ) ? 'notice-info' : 'notice-error'; ?>" style="padding: 8px 12px;">
			<?php if ( empty( $reseed_report['ok'] ) ) : ?>
				<p><strong>Failed:</strong> <?php echo esc_html( (string) ( $reseed_report['error'] ?? 'unknown' ) ); ?></p>
			<?php elseif ( ! $reseed_report['expired'] ) : ?>
				<p>No expired prizes — nothing to reseed.</p>
			<?php else : ?>
				<p><strong><?php echo ! empty( $reseed_report['dry_run'] )
					? esc_html( sprintf( 'Preview (nothing written): %d expired prize(s) would move', (int) $reseed_report['expired'] ) )
					: esc_html( sprintf( 'Reseeded %d expired prize(s)', (int) $reseed_report['moved'] ) ); ?></strong>
					— into <?php echo esc_html( $reseed_report['from'] . ' → ' . $reseed_report['to'] ); ?></p>
				<details><summary>Moves (<?php echo count( (array) $reseed_report['moves'] ); ?>)</summary>
					<table class="widefat striped" style="max-width: 600px;">
						<thead><tr><th>Slot</th><th>prize_type</th><th>Was</th><th>Now</th></tr></thead>
						<tbody>
						<?php foreach ( (array) $reseed_report['moves'] as $m ) : ?>
							<tr><td><?php echo (int) $m['id']; ?></td><td><code><?php echo esc_html( $m['type'] ); ?></code></td>
								<td><?php echo esc_html( $m['from'] ); ?></td><td><?php echo esc_html( $m['to'] ); ?></td></tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</details>
				<details><summary>Per-day (<?php echo count( (array) $reseed_report['by_day'] ); ?> days)</summary>
					<table class="widefat striped" style="max-width: 500px;">
						<thead><tr><th>Day</th><?php foreach ( array_keys( pf_prize_pool() ) as $type ) : ?><th><?php echo esc_html( $type ); ?></th><?php endforeach; ?></tr></thead>
						<tbody>
						<?php foreach ( (array) $reseed_report['by_day'] as $day => $counts ) : ?>
							<tr><td><?php echo esc_html( $day ); ?></td>
							<?php foreach ( array_keys( pf_prize_pool() ) as $type ) : ?><td><?php echo (int) ( $counts[ $type ] ?? 0 ); ?></td><?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</details>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom: 2em;">
		<input type="hidden" name="action" value="pf_prize_reseed_expired">
		<?php wp_nonce_field( 'pf_prize_reseed_expired' ); ?>
		<p>
			<button type="submit" class="button" name="pf_mode" value="preview">Preview expired reseed</button>
			<button type="submit" class="button button-primary" name="pf_mode" value="apply"
				onclick="return confirm('Move every expired, unwon prize to a new future time now?');">Reseed expired now</button>
		</p>
	</form>

	<?php if ( is_array( $report ) ) : ?>
		<div class="notice <?php echo ! empty( $report['ok'] ) ? 'notice-info' : 'notice-error'; ?>" style="padding: 8px 12px;">
			<?php if ( empty( $report['ok'] ) ) : ?>
				<p><strong>Failed:</strong> <?php echo esc_html( (string) ( $report['error'] ?? 'unknown' ) ); ?></p>
			<?php else : ?>
				<p><strong><?php echo ! empty( $report['dry_run'] ) ? 'Preview (nothing written)' : 'Schedule written'; ?></strong>
					— <?php echo esc_html( $report['from'] . ' → ' . $report['to'] ); ?>
					<?php echo ! empty( $report['wipe'] ) ? ' · <strong>wipe</strong>' : ''; ?></p>
				<p>
				<?php foreach ( (array) $report['tiers'] as $type => $t ) : ?>
					<code><?php echo esc_html( $type ); ?></code>:
					<?php echo (int) $t['created']; ?> new, <?php echo (int) $t['moved']; ?> moved,
					<?php echo (int) $t['trimmed']; ?> removed, <?php echo (int) $t['claimed']; ?> claimed, <?php echo (int) $t['live']; ?> live now.<br>
				<?php endforeach; ?>
				</p>
				<details><summary>Per-day spread (<?php echo count( (array) $report['by_day'] ); ?> days)</summary>
					<table class="widefat striped" style="max-width: 500px;">
						<thead><tr><th>Day</th><?php foreach ( array_keys( pf_prize_pool() ) as $type ) : ?><th><?php echo esc_html( $type ); ?></th><?php endforeach; ?></tr></thead>
						<tbody>
						<?php foreach ( (array) $report['by_day'] as $day => $counts ) : ?>
							<tr><td><?php echo esc_html( $day ); ?></td>
							<?php foreach ( array_keys( pf_prize_pool() ) as $type ) : ?><td><?php echo (int) ( $counts[ $type ] ?? 0 ); ?></td><?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</details>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="pf_prize_schedule">
		<?php wp_nonce_field( 'pf_prize_schedule' ); ?>
		<p>
			<label><input type="checkbox" name="pf_wipe" value="1">
				<strong>Wipe first</strong> — delete <em>every</em> prize post + slot on this site (all competitions) before building.
				Refused on production if this competition has claimed prizes.</label>
		</p>
		<p>
			<button type="submit" class="button" name="pf_mode" value="preview">Preview</button>
			<button type="submit" class="button button-primary" name="pf_mode" value="build"
				onclick="return confirm('Write the prize schedule now?');">Build / rebalance schedule</button>
		</p>
		<p class="description">
			Without wipe this rebalances: claimed and currently-live slots are untouched; every other unclaimed slot is
			re-spread across the remaining campaign and each tier is topped up to its target. This overwrites slot
			times — future ones included — so don't run it after a CSV import. To move only expired prizes, use
			<a href="#pf-prize-reseed">Reseed expired prizes</a> above.
		</p>
	</form>
	<?php
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	/**
	 * wp pf prizes [--dry-run] [--wipe] [--competition=<id>]
	 */
	WP_CLI::add_command( 'pf prizes', function ( $args, $assoc ) {
		$report = pf_prize_schedule_build( [
			'competition_id' => isset( $assoc['competition'] ) ? (int) $assoc['competition'] : ( function_exists( 'pf_resolve_competition_id' ) ? pf_resolve_competition_id() : 0 ),
			'dry_run'        => ! empty( $assoc['dry-run'] ),
			'wipe'           => ! empty( $assoc['wipe'] ),
			'trigger'        => 'wp-cli',
		] );
		WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
		empty( $report['ok'] ) ? WP_CLI::error( (string) ( $report['error'] ?? 'failed' ) ) : WP_CLI::success( 'Done.' );
	} );
}
