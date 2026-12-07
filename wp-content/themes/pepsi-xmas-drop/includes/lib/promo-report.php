<?php
/**
 * Promo Report — Tools → Promo Report (admins only, read-only).
 *
 * Answers "why aren't prizes being given away?" by joining three sources:
 *   1. wp_bpm_prize_entries — every scheduled slot: when it unlocked, whether
 *      it was claimed. A slot is winnable from date_available for the BPM
 *      prize window (default 10 min); unclaimed after that, it's lost.
 *   2. The Age Gate Gravity Form — every game needs a fresh age-gate
 *      submission, so one entry ≈ one play (name + email + timestamp).
 *   3. The PHP error log — `PF FLOW drop/attempt` is written once per finished
 *      run (pieces 1–8 on a fall, piece 9 always), with slot / outcome / reason.
 *      This is the only record of how far runs get and how star drops go.
 *
 * Each lost slot is classified by what happened inside its window:
 *   won_not_claimed        star won this slot (log) but the claim form was never sent
 *   star_missed_with_slot  someone reached the star holding a slot and missed the assist band
 *   star_reached_no_slot   star drops happened but none got a slot (dedupe / access / route)
 *   played_no_star         people played but nobody reached the star  → levels 1–8 too hard
 *   no_players             nobody played in the window               → traffic / timing
 *
 * Nothing here writes to the prize, GF or audit tables. The only write is the
 * remembered log path option.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PF_PR_LOG_OPTION  = 'pf_promo_report_log_paths';
const PF_PR_CACHE_TTL   = 15 * MINUTE_IN_SECONDS;
const PF_PR_LOG_PATTERN = '/PF FLOW drop\/attempt: now=(\d{4}-\d{2}-\d{2}) (\d{2}):(\d{2}):\d{2} piece=(\d+) .*?slot=(yes|no) outcome=(\S+) reason=(\S+) prize_entry_id=(\d+)/';

add_action( 'admin_menu', static function () {
	add_management_page( 'Promo Report', 'Promo Report', 'manage_options', 'pf-promo-report', 'pf_pr_render_page' );
} );

add_action( 'admin_post_pf_promo_report_csv', 'pf_pr_download_csv' );

// ─── Inputs ─────────────────────────────────────────────────────────────────

/** @return array{from:string,to:string,logs:string[],competition_id:int} */
function pf_pr_args_from_request(): array {
	$cid   = function_exists( 'pf_resolve_competition_id' ) ? (int) pf_resolve_competition_id() : 0;
	$dates = ( $cid > 0 && function_exists( 'pf_prize_competition_dates' ) ) ? pf_prize_competition_dates( $cid ) : null;
	$today = wp_date( 'Y-m-d' );

	$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : ( $dates ? substr( $dates['start'], 0, 10 ) : $today );
	$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : $today;
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
		$from = $today;
	}
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
		$to = $today;
	}
	if ( $to < $from ) {
		[ $from, $to ] = [ $to, $from ];
	}

	$raw_logs = isset( $_GET['logs'] )
		? sanitize_textarea_field( wp_unslash( $_GET['logs'] ) )
		: (string) get_option( PF_PR_LOG_OPTION, implode( "\n", pf_pr_default_log_paths() ) );
	$logs = array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $raw_logs ) ) ) );

	return [ 'from' => $from, 'to' => $to, 'logs' => $logs, 'competition_id' => $cid ];
}

/**
 * Best guesses for where PHP writes error_log(). A file with rotated siblings
 * (debug.log-20261204.gz …, as logrotate leaves them) is returned as a
 * `debug.log*` pattern so every day is read.
 */
function pf_pr_default_log_paths(): array {
	$out = [];
	$ini = (string) ini_get( 'error_log' );
	if ( $ini !== '' && $ini !== 'syslog' && @is_file( $ini ) ) {
		$out[] = $ini;
	}
	if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && @is_file( WP_DEBUG_LOG ) ) {
		$out[] = WP_DEBUG_LOG;
	}
	if ( @is_file( WP_CONTENT_DIR . '/debug.log' ) ) {
		$out[] = WP_CONTENT_DIR . '/debug.log';
	}
	// SpinupWP layout: WordPress in /sites/<domain>/files, logs in /sites/<domain>/logs.
	$spinup = dirname( rtrim( ABSPATH, '/' ) ) . '/logs/debug.log';
	if ( @is_file( $spinup ) ) {
		$out[] = $spinup;
	}
	$out = array_values( array_unique( array_map( static function ( $p ) {
		return count( (array) glob( $p . '?*' ) ) > 0 ? $p . '*' : $p;
	}, $out ) ) );
	return $out;
}

/** Expand wildcard entries (`/logs/debug.log*`) into the files they match. */
function pf_pr_expand_log_paths( array $entries ): array {
	$files = [];
	foreach ( $entries as $entry ) {
		if ( strpbrk( $entry, '*?[' ) === false ) {
			$files[] = $entry; // plain path: kept even if missing, so the page can say so
			continue;
		}
		$matches = array_filter( (array) glob( $entry ), static fn( $f ) => @is_file( $f ) );
		if ( ! $matches ) {
			$files[] = $entry; // reported as "not found"
		}
		array_push( $files, ...$matches );
	}
	$files = array_values( array_unique( $files ) );
	sort( $files );
	return $files;
}

// ─── Time helpers ───────────────────────────────────────────────────────────

/**
 * SQL expression turning a UTC DATETIME column into site-local time, exact
 * across any DST change inside the range (no MySQL tz tables needed).
 */
function pf_pr_utc_to_local_sql( string $col, int $from_ts, int $to_ts ): string {
	$tz    = wp_timezone();
	$trans = $tz->getTransitions( $from_ts - DAY_IN_SECONDS, $to_ts + DAY_IN_SECONDS );
	if ( ! is_array( $trans ) || count( $trans ) === 0 ) {
		$off = $tz->getOffset( new DateTimeImmutable( '@' . $from_ts ) );
		return "DATE_ADD({$col}, INTERVAL {$off} SECOND)";
	}
	$base = (int) $trans[0]['offset'];
	$sql  = "DATE_ADD({$col}, INTERVAL {$base} SECOND)";
	foreach ( array_slice( $trans, 1 ) as $t ) {
		$at  = gmdate( 'Y-m-d H:i:s', (int) $t['ts'] );
		$off = (int) $t['offset'];
		$sql = "IF({$col} >= '{$at}', DATE_ADD({$col}, INTERVAL {$off} SECOND), {$sql})";
	}
	return $sql;
}

// ─── Data gathering ─────────────────────────────────────────────────────────

/** Age Gate entries: per day (plays + unique emails), per local minute, totals. */
function pf_pr_collect_plays( string $from, string $to ): array {
	global $wpdb;
	$out = [ 'ok' => false, 'error' => '', 'form_id' => 0, 'by_day' => [], 'by_minute' => [], 'total' => 0, 'unique' => 0 ];

	$form_id = function_exists( 'pepsi_get_age_gate_form_id' ) ? (int) pepsi_get_age_gate_form_id() : 0;
	if ( $form_id <= 0 && function_exists( 'pf_resolve_gf_id' ) ) {
		$form_id = (int) pf_resolve_gf_id( 'age_gate' );
	}
	$out['form_id'] = $form_id;
	if ( $form_id <= 0 || ! class_exists( 'GFAPI' ) ) {
		$out['error'] = 'Age Gate form not found (BPM form mapping) or Gravity Forms inactive.';
		return $out;
	}

	$email_field = '';
	$form        = GFAPI::get_form( $form_id );
	foreach ( (array) ( $form['fields'] ?? [] ) as $field ) {
		if ( ( $field->type ?? '' ) === 'email' ) {
			$email_field = (string) $field->id;
			break;
		}
	}

	$tz       = wp_timezone();
	$from_ts  = ( new DateTimeImmutable( $from . ' 00:00:00', $tz ) )->getTimestamp();
	$to_ts    = ( new DateTimeImmutable( $to . ' 23:59:59', $tz ) )->getTimestamp();
	$from_utc = gmdate( 'Y-m-d H:i:s', $from_ts );
	$to_utc   = gmdate( 'Y-m-d H:i:s', $to_ts );
	$local    = pf_pr_utc_to_local_sql( 'e.date_created', $from_ts, $to_ts );
	$entry    = $wpdb->prefix . 'gf_entry';
	$meta     = $wpdb->prefix . 'gf_entry_meta';

	$email_join = '';
	$email_expr = 'NULL';
	if ( $email_field !== '' ) {
		$email_join = $wpdb->prepare(
			"LEFT JOIN {$meta} m ON m.entry_id = e.id AND m.form_id = %d AND m.meta_key = %s",
			$form_id,
			$email_field
		);
		$email_expr = 'LOWER(TRIM(m.meta_value))';
	}
	$where = $wpdb->prepare(
		"WHERE e.form_id = %d AND e.status = 'active' AND e.date_created BETWEEN %s AND %s",
		$form_id,
		$from_utc,
		$to_utc
	);

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- parts prepared above.
	$days = $wpdb->get_results(
		"SELECT DATE({$local}) d, COUNT(*) plays, COUNT(DISTINCT {$email_expr}) uniq
		 FROM {$entry} e {$email_join} {$where} GROUP BY d ORDER BY d",
		ARRAY_A
	);
	if ( $wpdb->last_error ) {
		$out['error'] = 'Gravity Forms query failed: ' . $wpdb->last_error;
		return $out;
	}
	$totals  = $wpdb->get_row( "SELECT COUNT(*) plays, COUNT(DISTINCT {$email_expr}) uniq FROM {$entry} e {$email_join} {$where}", ARRAY_A );
	$minutes = $wpdb->get_results(
		"SELECT DATE_FORMAT({$local}, '%Y-%m-%d %H:%i') mi, COUNT(*) n FROM {$entry} e {$where} GROUP BY mi",
		ARRAY_A
	);
	// phpcs:enable

	foreach ( (array) $days as $r ) {
		$out['by_day'][ $r['d'] ] = [ 'plays' => (int) $r['plays'], 'unique' => (int) $r['uniq'] ];
	}
	foreach ( (array) $minutes as $r ) {
		$out['by_minute'][ $r['mi'] ] = (int) $r['n'];
	}
	$out['total']  = (int) ( $totals['plays'] ?? 0 );
	$out['unique'] = (int) ( $totals['uniq'] ?? 0 );
	$out['ok']     = true;
	if ( $email_field === '' ) {
		$out['error'] = 'No email field on the Age Gate form — unique players not counted.';
	}
	return $out;
}

/** Prize slots with date_available in range. */
function pf_pr_collect_slots( int $cid, string $from, string $to ): array {
	global $wpdb;
	$table = $wpdb->prefix . 'bpm_prize_entries';
	return (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id, prize_type, date_available, claimed, claimed_at
		 FROM {$table}
		 WHERE competition_id = %d AND date_available BETWEEN %s AND %s
		 ORDER BY date_available, id",
		$cid,
		$from . ' 00:00:00',
		$to . ' 23:59:59'
	), ARRAY_A );
}

/** Streams the log(s) and aggregates `PF FLOW drop/attempt` lines. */
function pf_pr_collect_log( array $paths, string $from, string $to ): array {
	$out = [
		'files'     => [],
		'lines'     => 0,
		'first'     => '',
		'last'      => '',
		'by_day'    => [],
		'by_hour'   => [],
		'by_minute' => [],
		'end_piece' => [],
		'won_ids'   => [],
		'totals'    => pf_pr_empty_run_stats(),
	];
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 );
	}

	foreach ( $paths as $path ) {
		$info = [ 'path' => $path, 'ok' => false, 'size' => 0, 'matched' => 0, 'error' => '' ];
		if ( ! @is_file( $path ) || ! @is_readable( $path ) ) {
			$info['error'] = 'not found or not readable';
			$out['files'][] = $info;
			continue;
		}
		$info['size'] = (int) @filesize( $path );
		$fh           = @gzopen( $path, 'rb' ); // reads plain and .gz alike
		if ( ! $fh ) {
			$info['error'] = 'could not open';
			$out['files'][] = $info;
			continue;
		}
		while ( ( $line = gzgets( $fh, 16384 ) ) !== false ) {
			if ( strpos( $line, 'drop/attempt: now=' ) === false ) {
				continue;
			}
			if ( ! preg_match( PF_PR_LOG_PATTERN, $line, $m ) ) {
				continue;
			}
			[ , $day, $hh, $mm, $piece, $slot, $outcome, $reason, $peid ] = $m;
			if ( $day < $from || $day > $to ) {
				continue;
			}
			$info['matched']++;
			$out['lines']++;
			$stamp = "{$day} {$hh}:{$mm}";
			if ( $out['first'] === '' || $stamp < $out['first'] ) {
				$out['first'] = $stamp;
			}
			if ( $stamp > $out['last'] ) {
				$out['last'] = $stamp;
			}

			$piece = (int) $piece;
			$kind  = pf_pr_run_kind( $piece, $reason );
			foreach ( [ &$out['totals'], &$out['by_day'][ $day ], &$out['by_hour'][ (int) $hh ], &$out['by_minute'][ $stamp ] ] as &$bucket ) {
				if ( ! is_array( $bucket ) ) {
					$bucket = pf_pr_empty_run_stats();
				}
				$bucket['runs']++;
				if ( $piece >= 9 ) {
					$bucket['star']++;
				}
				$bucket[ $kind ]++;
			}
			unset( $bucket );

			$end_key                      = $kind === 'star_win' ? 'won' : (string) $piece;
			$out['end_piece'][ $end_key ] = ( $out['end_piece'][ $end_key ] ?? 0 ) + 1;
			if ( $kind === 'star_win' && (int) $peid > 0 ) {
				$out['won_ids'][ (int) $peid ] = $stamp;
			}
		}
		gzclose( $fh );
		$info['ok']     = true;
		$out['files'][] = $info;
	}
	ksort( $out['by_day'] );
	ksort( $out['by_hour'] );
	return $out;
}

function pf_pr_empty_run_stats(): array {
	return [
		'runs'             => 0,
		'star'             => 0,
		'fell_early'       => 0, // run ended on pieces 1–8
		'star_win'         => 0, // star seated with a slot
		'star_slot_miss'   => 0, // had a slot, outside the assist band
		'star_noslot_good' => 0, // within tolerance but no slot (blocked)
		'star_noslot_miss' => 0, // no slot and an honest miss anyway
	];
}

function pf_pr_run_kind( int $piece, string $reason ): string {
	if ( $piece < 9 ) {
		return 'fell_early';
	}
	switch ( $reason ) {
		case 'star_clean_slot':
		case 'star_assist_slot':
			return 'star_win';
		case 'star_outside_assist':
			return 'star_slot_miss';
		case 'star_blocked_no_slot':
			return 'star_noslot_good';
		default:
			return 'star_noslot_miss';
	}
}

// ─── Report assembly ────────────────────────────────────────────────────────

function pf_pr_build( array $args, bool $force = false ): array {
	$log_files = pf_pr_expand_log_paths( $args['logs'] );
	$sig       = [ $args, get_current_blog_id() ];
	foreach ( $log_files as $p ) {
		$sig[] = [ $p, @filemtime( $p ), @filesize( $p ) ];
	}
	$key = 'pf_pr_' . md5( wp_json_encode( $sig ) );
	if ( ! $force ) {
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
	}

	$cid    = (int) $args['competition_id'];
	$window = function_exists( 'pf_prize_window_minutes' ) ? pf_prize_window_minutes( $cid ) : 10;
	$now    = current_time( 'mysql' );
	$plays  = pf_pr_collect_plays( $args['from'], $args['to'] );
	$slots  = pf_pr_collect_slots( $cid, $args['from'], $args['to'] );
	$log    = pf_pr_collect_log( $log_files, $args['from'], $args['to'] );
	$haslog = $log['lines'] > 0;

	$by_day  = [];
	$by_hour = [];
	$tiers   = [];
	$lost    = [];
	$cats    = [];
	$win_delays = [];

	foreach ( $slots as $s ) {
		$type  = (string) $s['prize_type'];
		$day   = substr( $s['date_available'], 0, 10 );
		$hour  = (int) substr( $s['date_available'], 11, 2 );
		$start = strtotime( $s['date_available'] );
		$end   = $start + $window * 60;
		$state = (int) $s['claimed'] === 1 ? 'won' : ( date( 'Y-m-d H:i:s', $end ) <= $now ? 'lost' : 'open' );

		$tiers[ $type ] = true;
		foreach ( [ &$by_day[ $day ][ $type ], &$by_hour[ $hour ][ $type ] ] as &$b ) {
			if ( ! is_array( $b ) ) {
				$b = [ 'slots' => 0, 'won' => 0, 'lost' => 0, 'open' => 0 ];
			}
			$b['slots']++;
			$b[ $state ]++;
		}
		unset( $b );

		if ( $state === 'won' && ! empty( $s['claimed_at'] ) ) {
			$win_delays[] = max( 0, ( strtotime( $s['claimed_at'] ) - $start ) / 60 );
		}
		if ( $state !== 'lost' ) {
			continue;
		}

		// What happened inside this slot's window?
		$w = [ 'plays' => 0 ] + pf_pr_empty_run_stats();
		for ( $t = $start; $t < $end; $t += 60 ) {
			$mi          = date( 'Y-m-d H:i', $t );
			$w['plays'] += (int) ( $plays['by_minute'][ $mi ] ?? 0 );
			foreach ( (array) ( $log['by_minute'][ $mi ] ?? [] ) as $k => $v ) {
				$w[ $k ] += $v;
			}
		}
		if ( isset( $log['won_ids'][ (int) $s['id'] ] ) ) {
			$cat = 'won_not_claimed';
		} elseif ( $w['star_slot_miss'] > 0 ) {
			$cat = 'star_missed_with_slot';
		} elseif ( $w['star_noslot_good'] + $w['star_noslot_miss'] > 0 ) {
			$cat = 'star_reached_no_slot';
		} elseif ( $w['plays'] > 0 || $w['runs'] > 0 ) {
			$cat = 'played_no_star';
		} else {
			$cat = 'no_players';
		}
		$cats[ $cat ][ $type ] = ( $cats[ $cat ][ $type ] ?? 0 ) + 1;
		$lost[] = [
			'id'             => (int) $s['id'],
			'prize_type'     => $type,
			'unlocked'       => substr( $s['date_available'], 0, 16 ),
			'cause'          => $cat,
			'plays_in_window' => $w['plays'],
			'runs_logged'    => $w['runs'],
			'star_attempts'  => $w['star'],
			'star_slot_miss' => $w['star_slot_miss'],
		];
	}
	ksort( $by_day );
	ksort( $by_hour );
	$tiers = array_keys( $tiers );
	sort( $tiers );

	// Rebalances move unwon slots to new times, so their history is gone.
	global $wpdb;
	$rebalances = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->prefix}bpm_audit_log
		 WHERE competition_id = %d AND action IN ('pf_prize_schedule_rebalanced','pf_prize_schedule_rebuilt')
		   AND created_at BETWEEN %s AND %s",
		$cid,
		$args['from'] . ' 00:00:00',
		$args['to'] . ' 23:59:59'
	) );

	$report = [
		'args'        => $args,
		'generated'   => $now,
		'window'      => $window,
		'hours'       => function_exists( 'pf_prize_daily_hours' ) ? pf_prize_daily_hours() : [],
		'tiers'       => $tiers,
		'plays'       => array_diff_key( $plays, [ 'by_minute' => 1 ] ),
		'log'         => array_diff_key( $log, [ 'by_minute' => 1, 'won_ids' => 1 ] ),
		'has_log'     => $haslog,
		'by_day'      => $by_day,
		'by_hour'     => $by_hour,
		'lost'        => $lost,
		'causes'      => $cats,
		'win_delay'   => $win_delays ? round( array_sum( $win_delays ) / count( $win_delays ), 1 ) : null,
		'rebalances'  => $rebalances,
		'play_hours'  => pf_pr_plays_by_hour( $plays ),
	];
	set_transient( $key, $report, PF_PR_CACHE_TTL );
	return $report;
}

/** Re-bucket per-minute plays into hour of day. */
function pf_pr_plays_by_hour( array $plays ): array {
	$out = [];
	foreach ( (array) ( $plays['by_minute'] ?? [] ) as $mi => $n ) {
		$h         = (int) substr( $mi, 11, 2 );
		$out[ $h ] = ( $out[ $h ] ?? 0 ) + $n;
	}
	ksort( $out );
	return $out;
}

/** Plain-English labels for the lost-slot causes. */
function pf_pr_cause_labels(): array {
	return [
		'no_players'            => [ 'Nobody played in the window', 'Traffic / timing — slot sits in a quiet period.' ],
		'played_no_star'        => [ 'People played, nobody reached the star', 'Levels 1–8 too hard (see where runs end).' ],
		'star_missed_with_slot' => [ 'Reached the star with the slot, missed', 'Star assist band too tight.' ],
		'star_reached_no_slot'  => [ 'Reached the star but got no slot', 'Eligibility: winner dedupe, access control or route mismatch.' ],
		'won_not_claimed'       => [ 'Won the star, never sent the claim form', 'Claim form drop-off, not difficulty.' ],
	];
}

// ─── Tables (shared by the page and CSV) ────────────────────────────────────

/** @return array<string, array{title:string, head:string[], rows:array<int, array>}> */
function pf_pr_tables( array $r ): array {
	$tiers = $r['tiers'];
	$t     = [];

	// Per day.
	$head = [ 'Date', 'Plays', 'Unique players' ];
	foreach ( $tiers as $ty ) {
		array_push( $head, "{$ty} slots", "{$ty} won", "{$ty} lost" );
	}
	array_push( $head, 'Plays per slot', 'Runs logged', 'Reached star %', 'Star wins', 'Star misses holding slot' );
	$rows = [];
	$days = array_unique( array_merge( array_keys( $r['by_day'] ), array_keys( (array) $r['plays']['by_day'] ), array_keys( (array) $r['log']['by_day'] ) ) );
	sort( $days );
	foreach ( $days as $d ) {
		$p      = $r['plays']['by_day'][ $d ] ?? [ 'plays' => 0, 'unique' => 0 ];
		$row    = [ $d, $p['plays'], $p['unique'] ];
		$nslots = 0;
		foreach ( $tiers as $ty ) {
			$b       = $r['by_day'][ $d ][ $ty ] ?? [ 'slots' => 0, 'won' => 0, 'lost' => 0 ];
			$nslots += $b['slots'];
			array_push( $row, $b['slots'], $b['won'], $b['lost'] );
		}
		$l = $r['log']['by_day'][ $d ] ?? pf_pr_empty_run_stats();
		array_push(
			$row,
			$nslots ? round( $p['plays'] / $nslots, 1 ) : '',
			$l['runs'],
			$l['runs'] ? round( 100 * $l['star'] / $l['runs'], 1 ) : '',
			$l['star_win'],
			$l['star_slot_miss']
		);
		$rows[] = $row;
	}
	$t['days'] = [ 'title' => 'By day', 'head' => $head, 'rows' => $rows ];

	// Average slots per day, per tier.
	$rows  = [];
	$ndays = max( 1, count( $r['by_day'] ) );
	foreach ( $tiers as $ty ) {
		$sum = [ 'slots' => 0, 'won' => 0, 'lost' => 0, 'open' => 0 ];
		foreach ( $r['by_day'] as $d ) {
			foreach ( $sum as $k => $_ ) {
				$sum[ $k ] += (int) ( $d[ $ty ][ $k ] ?? 0 );
			}
		}
		$closed = $sum['won'] + $sum['lost'];
		$rows[] = [
			$ty,
			$sum['slots'],
			round( $sum['slots'] / $ndays, 1 ),
			$sum['won'],
			round( $sum['won'] / $ndays, 1 ),
			$sum['lost'],
			$sum['open'],
			$closed ? round( 100 * $sum['won'] / $closed, 1 ) . '%' : '',
		];
	}
	$t['tiers'] = [
		'title' => 'Prize tiers — averages per day (days with slots: ' . count( $r['by_day'] ) . ')',
		'head'  => [ 'Tier', 'Slots', 'Avg slots / day', 'Won', 'Avg won / day', 'Lost', 'Still open', 'Win rate (won ÷ closed)' ],
		'rows'  => $rows,
	];

	// Hour of day.
	$head = [ 'Hour', 'Plays' ];
	foreach ( $tiers as $ty ) {
		array_push( $head, "{$ty} slots", "{$ty} won", "{$ty} lost" );
	}
	array_push( $head, 'Runs logged', 'Reached star %', 'Star wins' );
	$rows  = [];
	$hours = array_unique( array_merge( array_keys( $r['by_hour'] ), array_keys( $r['play_hours'] ), array_keys( (array) $r['log']['by_hour'] ) ) );
	sort( $hours );
	foreach ( $hours as $h ) {
		$row = [ sprintf( '%02d:00', $h ), (int) ( $r['play_hours'][ $h ] ?? 0 ) ];
		foreach ( $tiers as $ty ) {
			$b = $r['by_hour'][ $h ][ $ty ] ?? [ 'slots' => 0, 'won' => 0, 'lost' => 0 ];
			array_push( $row, $b['slots'], $b['won'], $b['lost'] );
		}
		$l = $r['log']['by_hour'][ $h ] ?? pf_pr_empty_run_stats();
		array_push( $row, $l['runs'], $l['runs'] ? round( 100 * $l['star'] / $l['runs'], 1 ) : '', $l['star_win'] );
		$rows[] = $row;
	}
	$t['hours'] = [ 'title' => 'By hour of day (all days in range)', 'head' => $head, 'rows' => $rows ];

	// Where runs end.
	$rows  = [];
	$total = max( 1, (int) $r['log']['lines'] );
	$left  = (int) $r['log']['lines'];
	for ( $p = 1; $p <= 9; $p++ ) {
		$ended  = (int) ( $r['log']['end_piece'][ (string) $p ] ?? 0 );
		$rows[] = [
			$p === 9 ? 'Piece 9 (star) — fell' : "Piece {$p}",
			$left,
			round( 100 * $left / $total, 1 ) . '%',
			$ended,
			$left ? round( 100 * $ended / $left, 1 ) . '%' : '',
		];
		$left -= $ended;
	}
	$won    = (int) ( $r['log']['end_piece']['won'] ?? 0 );
	$rows[] = [ 'Star won', $won, round( 100 * $won / $total, 1 ) . '%', '', '' ];
	$t['funnel'] = [
		'title' => 'Where runs end (from the log)',
		'head'  => [ 'Piece', 'Runs reaching it', '% of all runs', 'Runs ending here', '% that fail here' ],
		'rows'  => $rows,
	];

	// Lost-slot causes.
	$rows   = [];
	$labels = pf_pr_cause_labels();
	$nlost  = max( 1, count( $r['lost'] ) );
	foreach ( $labels as $key => [ $label, $meaning ] ) {
		$row = [ $label ];
		$sum = 0;
		foreach ( $tiers as $ty ) {
			$n     = (int) ( $r['causes'][ $key ][ $ty ] ?? 0 );
			$sum  += $n;
			$row[] = $n;
		}
		array_push( $row, $sum, round( 100 * $sum / $nlost, 1 ) . '%', $meaning );
		$rows[] = $row;
	}
	$t['causes'] = [
		'title' => 'Why lost prizes were lost',
		'head'  => array_merge( [ 'What happened in the window' ], $tiers, [ 'Total', 'Share', 'Points to' ] ),
		'rows'  => $rows,
	];

	// Every lost slot.
	$rows = [];
	foreach ( $r['lost'] as $l ) {
		$rows[] = [ $l['id'], $l['prize_type'], $l['unlocked'], $labels[ $l['cause'] ][0] ?? $l['cause'], $l['plays_in_window'], $l['runs_logged'], $l['star_attempts'], $l['star_slot_miss'] ];
	}
	$t['lost'] = [
		'title' => 'Every lost slot',
		'head'  => [ 'Slot ID', 'Tier', 'Unlocked', 'Cause', 'Plays in window', 'Runs logged', 'Star attempts', 'Star misses holding slot' ],
		'rows'  => $rows,
	];

	return $t;
}

/** One-paragraph reading of the numbers. */
function pf_pr_verdict( array $r ): array {
	$lines = [];
	$nlost = count( $r['lost'] );
	if ( $nlost === 0 ) {
		return [ 'No slots have been lost in this range.' ];
	}
	$share = [];
	foreach ( array_keys( pf_pr_cause_labels() ) as $k ) {
		$share[ $k ] = array_sum( (array) ( $r['causes'][ $k ] ?? [] ) ) / $nlost;
	}
	arsort( $share );
	$top    = array_key_first( $share );
	$labels = pf_pr_cause_labels();
	$lines[] = sprintf(
		'%d slots lost. Biggest cause: "%s" (%d%%) — %s',
		$nlost,
		$labels[ $top ][0],
		round( 100 * $share[ $top ] ),
		$labels[ $top ][1]
	);

	if ( $r['has_log'] ) {
		$tot     = $r['log']['totals'];
		$lines[] = sprintf(
			'%s%% of logged runs reach the star; %s%% of runs end on pieces 1–8.',
			$tot['runs'] ? round( 100 * $tot['star'] / $tot['runs'], 1 ) : 0,
			$tot['runs'] ? round( 100 * $tot['fell_early'] / $tot['runs'], 1 ) : 0
		);
		$worst = null;
		$left  = (int) $r['log']['lines'];
		for ( $p = 1; $p <= 8; $p++ ) {
			$ended = (int) ( $r['log']['end_piece'][ (string) $p ] ?? 0 );
			$rate  = $left ? $ended / $left : 0;
			if ( $worst === null || $rate > $worst[1] ) {
				$worst = [ $p, $rate ];
			}
			$left -= $ended;
		}
		if ( $worst ) {
			$lines[] = sprintf( 'Hardest piece before the star: piece %d (%d%% of runs that reach it fall there).', $worst[0], round( 100 * $worst[1] ) );
		}
		$held = $tot['star_win'] + $tot['star_slot_miss'];
		if ( $held > 0 ) {
			$lines[] = sprintf( 'Star drops holding a slot: %d, won %d (%d%%).', $held, $tot['star_win'], round( 100 * $tot['star_win'] / $held ) );
		}
	} else {
		$lines[] = 'No drop/attempt lines found in the log, so lost slots can only be split into "nobody played" vs "people played". Check the log path.';
	}
	return $lines;
}

// ─── Page ───────────────────────────────────────────────────────────────────

function pf_pr_render_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Insufficient permissions.' ) );
	}
	$args = pf_pr_args_from_request();
	$run  = isset( $_GET['run'] ) && check_admin_referer( 'pf_promo_report', '_pfnonce' );
	?>
	<div class="wrap">
		<h1>Promo Report</h1>
		<p>Read-only. Joins prize slots, Age Gate entries (1 entry ≈ 1 play) and the <code>PF FLOW drop/attempt</code> lines in the PHP log.
			Competition <strong><?php echo (int) $args['competition_id']; ?></strong>. Results are cached for 15 minutes unless you tick refresh.</p>
		<form method="get">
			<input type="hidden" name="page" value="pf-promo-report">
			<input type="hidden" name="run" value="1">
			<?php wp_nonce_field( 'pf_promo_report', '_pfnonce', false ); ?>
			<table class="form-table" role="presentation">
				<tr><th><label for="pf-pr-from">From</label></th><td><input type="date" id="pf-pr-from" name="from" value="<?php echo esc_attr( $args['from'] ); ?>"></td></tr>
				<tr><th><label for="pf-pr-to">To</label></th><td><input type="date" id="pf-pr-to" name="to" value="<?php echo esc_attr( $args['to'] ); ?>"></td></tr>
				<tr><th><label for="pf-pr-logs">PHP log file(s)</label></th><td>
					<textarea id="pf-pr-logs" name="logs" rows="3" class="large-text code"><?php echo esc_textarea( implode( "\n", $args['logs'] ) ); ?></textarea>
					<p class="description">One path per line. Wildcards and rotated <code>.gz</code> files work, e.g. <code>/sites/example.com/logs/debug.log*</code> reads <code>debug.log</code> and every <code>debug.log-YYYYMMDD.gz</code>. Detected: <code><?php echo esc_html( implode( ', ', pf_pr_default_log_paths() ) ?: 'none' ); ?></code></p>
				</td></tr>
				<tr><th>Refresh</th><td><label><input type="checkbox" name="refresh" value="1"> Ignore the cached result</label></td></tr>
			</table>
			<?php submit_button( 'Run report', 'primary', '', false ); ?>
		</form>
	<?php
	if ( ! $run ) {
		echo '</div>';
		return;
	}
	update_option( PF_PR_LOG_OPTION, implode( "\n", $args['logs'] ), false );
	$r = pf_pr_build( $args, ! empty( $_GET['refresh'] ) );
	pf_pr_render_report( $r, $args );
	echo '</div>';
}

function pf_pr_render_report( array $r, array $args ): void {
	$tables = pf_pr_tables( $r );
	$csv    = static fn( string $section ) => wp_nonce_url(
		add_query_arg( array_merge( [ 'action' => 'pf_promo_report_csv', 'section' => $section ], [ 'from' => $args['from'], 'to' => $args['to'], 'logs' => implode( "\n", $args['logs'] ) ] ), admin_url( 'admin-post.php' ) ),
		'pf_promo_report_csv'
	);
	?>
	<hr>
	<h2>Summary</h2>
	<ul style="list-style:disc;padding-left:20px">
		<li>Generated <?php echo esc_html( $r['generated'] ); ?> · prize window <?php echo (int) $r['window']; ?> min · daily hours <?php echo esc_html( ( $r['hours']['start'] ?? '?' ) . '–' . ( $r['hours']['end'] ?? '?' ) ); ?></li>
		<li>Plays (Age Gate form <?php echo (int) $r['plays']['form_id']; ?>): <strong><?php echo number_format_i18n( $r['plays']['total'] ); ?></strong> · unique players: <strong><?php echo number_format_i18n( $r['plays']['unique'] ); ?></strong><?php echo $r['plays']['error'] ? ' · <em>' . esc_html( $r['plays']['error'] ) . '</em>' : ''; ?></li>
		<li>Log: <?php echo number_format_i18n( $r['log']['lines'] ); ?> runs logged<?php echo $r['log']['first'] ? esc_html( " ({$r['log']['first']} → {$r['log']['last']})" ) : ''; ?>.
			<?php foreach ( $r['log']['files'] as $f ) : ?>
				<br><code><?php echo esc_html( $f['path'] ); ?></code> — <?php echo $f['ok'] ? esc_html( size_format( $f['size'] ) . ', ' . number_format_i18n( $f['matched'] ) . ' lines' ) : '<strong style="color:#b32d2e">' . esc_html( $f['error'] ) . '</strong>'; ?>
			<?php endforeach; ?>
		</li>
		<?php if ( $r['win_delay'] !== null ) : ?>
			<li>Average time from a slot unlocking to it being claimed: <?php echo esc_html( (string) $r['win_delay'] ); ?> min</li>
		<?php endif; ?>
		<?php if ( $r['rebalances'] > 0 ) : ?>
			<li><strong style="color:#b32d2e">The prize schedule was rebalanced <?php echo (int) $r['rebalances']; ?> time(s) in this range.</strong> Rebalancing moves unwon slots to new times, so slots lost before that are not in this report.</li>
		<?php endif; ?>
		<?php if ( $r['has_log'] && $r['log']['first'] > $args['from'] . ' 00:00' ) : ?>
			<li><strong>The log only starts at <?php echo esc_html( $r['log']['first'] ); ?></strong> — earlier days have no run data, so their lost slots show as "people played, nobody reached the star". Narrow the range or add the rotated logs.</li>
		<?php endif; ?>
	</ul>
	<div class="notice notice-info inline"><p><strong>Reading:</strong><br><?php echo implode( '<br>', array_map( 'esc_html', pf_pr_verdict( $r ) ) ); ?></p></div>
	<?php
	foreach ( [ 'causes', 'tiers', 'funnel', 'days', 'hours', 'lost' ] as $key ) {
		$tb = $tables[ $key ];
		printf( '<h2>%s <a class="button button-small" href="%s">CSV</a></h2>', esc_html( $tb['title'] ), esc_url( $csv( $key ) ) );
		$rows = $tb['rows'];
		if ( $key === 'lost' && count( $rows ) > 300 ) {
			printf( '<p>Showing the first 300 of %d — download the CSV for all.</p>', count( $rows ) );
			$rows = array_slice( $rows, 0, 300 );
		}
		echo '<div style="overflow-x:auto"><table class="widefat striped" style="width:auto"><thead><tr>';
		foreach ( $tb['head'] as $h ) {
			echo '<th>' . esc_html( (string) $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="' . count( $tb['head'] ) . '">No data.</td></tr>';
		}
		foreach ( $rows as $row ) {
			echo '<tr>';
			foreach ( $row as $c ) {
				echo '<td>' . esc_html( (string) $c ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}
}

function pf_pr_download_csv(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Insufficient permissions.' ) );
	}
	check_admin_referer( 'pf_promo_report_csv' );
	$args    = pf_pr_args_from_request();
	$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : 'days';
	$tables  = pf_pr_tables( pf_pr_build( $args ) );
	if ( ! isset( $tables[ $section ] ) ) {
		wp_die( 'Unknown section.' );
	}
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="promo-report-' . $section . '-' . $args['from'] . '-to-' . $args['to'] . '.csv"' );
	$out = fopen( 'php://output', 'w' );
	fputcsv( $out, $tables[ $section ]['head'] );
	foreach ( $tables[ $section ]['rows'] as $row ) {
		fputcsv( $out, $row );
	}
	fclose( $out );
	exit;
}
