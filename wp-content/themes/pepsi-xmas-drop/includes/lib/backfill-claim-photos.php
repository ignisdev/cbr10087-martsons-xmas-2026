<?php
/**
 * WP-CLI: backfill the claim form's hidden `photo` field on claims submitted
 * before the photo URL was carried through the session (see scores.php).
 *
 *   wp pf backfill-claim-photos            # dry run — prints the proposed matches
 *   wp pf backfill-claim-photos --apply    # writes the matched URLs
 *   wp pf backfill-claim-photos --entry=123 --apply
 *
 * Photo entries carry no name/email, so each claim is matched through the
 * player's journey:
 *
 *   claim (email, IP, UA)
 *     → latest age-gate entry before the claim with the same email + IP
 *     → photo entries from the same IP between that age gate and the claim,
 *       narrowed to the same user agent.
 *
 * Exactly one candidate = match. Zero or several = skipped and reported, so
 * nothing is guessed on shared IPs (pub wifi, mobile CGNAT). Every write adds
 * a GF entry note for audit.
 */
defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

WP_CLI::add_command( 'pf backfill-claim-photos', function ( $args, $assoc ) {
	global $wpdb;

	if ( ! class_exists( 'GFAPI' ) ) {
		WP_CLI::error( 'Gravity Forms is not active.' );
	}

	$apply       = ! empty( $assoc['apply'] );
	$only_entry  = (int) ( $assoc['entry'] ?? 0 );
	$claim_id    = function_exists( 'pf_claim_form_id' ) ? (int) pf_claim_form_id() : 0;
	$photo_id    = function_exists( 'pf_resolve_gf_id' ) ? (int) pf_resolve_gf_id( 'photo' ) : 0;
	$age_gate_id = function_exists( 'pepsi_get_age_gate_form_id' ) ? (int) pepsi_get_age_gate_form_id() : 0;

	if ( $claim_id <= 0 || $photo_id <= 0 || $age_gate_id <= 0 ) {
		WP_CLI::error( "Could not resolve form IDs (claim={$claim_id}, photo={$photo_id}, age_gate={$age_gate_id})." );
	}

	$claim_form = GFAPI::get_form( $claim_id );
	$photo_form = GFAPI::get_form( $photo_id );

	$claim_photo_field = 0;
	foreach ( (array) $claim_form['fields'] as $f ) {
		if ( strtolower( trim( (string) $f->inputName ) ) === 'photo' ) {
			$claim_photo_field = (int) $f->id;
			break;
		}
	}
	$photo_file_field = 0;
	foreach ( (array) $photo_form['fields'] as $f ) {
		if ( strtolower( (string) $f->type ) === 'fileupload' ) {
			$photo_file_field = (int) $f->id;
			break;
		}
	}
	if ( $claim_photo_field <= 0 || $photo_file_field <= 0 ) {
		WP_CLI::error( "Field not found (claim photo field inputName=photo: {$claim_photo_field}, photo fileupload: {$photo_file_field})." );
	}

	$claim_email_field = function_exists( 'pf_id_claim_map' ) ? (string) pf_id_claim_map()['email'] : '2';

	WP_CLI::log( sprintf(
		'Forms: claim=%d (photo field %d, email field %s), age_gate=%d, photo=%d (file field %d). Mode: %s',
		$claim_id, $claim_photo_field, $claim_email_field, $age_gate_id, $photo_id, $photo_file_field,
		$apply ? 'APPLY' : 'dry run'
	) );

	$entries_table = GFFormsModel::get_entry_table_name();

	$claim_rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT id FROM {$entries_table} WHERE form_id = %d AND status = 'active'" . ( $only_entry ? ' AND id = %d' : '' ) . ' ORDER BY id ASC',
		...( $only_entry ? [ $claim_id, $only_entry ] : [ $claim_id ] )
	) );

	$rows  = [];
	$stats = [ 'matched' => 0, 'written' => 0, 'already' => 0, 'skipped' => 0 ];

	foreach ( $claim_rows as $row ) {
		$claim = GFAPI::get_entry( (int) $row->id );
		if ( is_wp_error( $claim ) ) {
			continue;
		}
		$report = [
			'claim'    => $claim['id'],
			'date'     => $claim['date_created'],
			'email'    => (string) rgar( $claim, $claim_email_field ),
			'ip'       => $claim['ip'],
			'age_gate' => '',
			'photo'    => '',
			'status'   => '',
			'url'      => '',
		];

		if ( (string) rgar( $claim, (string) $claim_photo_field ) !== '' ) {
			$report['status'] = 'already set';
			$stats['already']++;
			$rows[] = $report;
			continue;
		}

		$email = strtolower( trim( $report['email'] ) );

		// Latest age-gate entry before the claim from the same IP with the same email.
		$gates = $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$entries_table}
			 WHERE form_id = %d AND status = 'active' AND ip = %s AND date_created <= %s
			 ORDER BY date_created DESC LIMIT 50",
			$age_gate_id, $claim['ip'], $claim['date_created']
		) );
		$gate = null;
		foreach ( $gates as $gid ) {
			$g = GFAPI::get_entry( (int) $gid );
			if ( is_wp_error( $g ) ) {
				continue;
			}
			$g_email = function_exists( 'pf_extract_age_gate_email' ) ? pf_extract_age_gate_email( $g, $age_gate_id ) : '';
			if ( $email !== '' && strtolower( trim( $g_email ) ) === $email ) {
				$gate = $g;
				break;
			}
		}
		if ( ! $gate ) {
			$report['status'] = 'skip: no age-gate entry with same email + IP';
			$stats['skipped']++;
			$rows[] = $report;
			continue;
		}
		$report['age_gate'] = $gate['id'];

		// Photo uploads from the same IP between that age gate and the claim.
		$photos = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, user_agent FROM {$entries_table}
			 WHERE form_id = %d AND status = 'active' AND ip = %s AND date_created >= %s AND date_created <= %s
			 ORDER BY date_created ASC",
			$photo_id, $claim['ip'], $gate['date_created'], $claim['date_created']
		) );
		$same_ua = array_values( array_filter( $photos, static fn( $p ) => (string) $p->user_agent === (string) $claim['user_agent'] ) );
		$candidates = $same_ua ?: $photos;

		if ( count( $candidates ) !== 1 ) {
			$report['status'] = count( $candidates ) === 0
				? 'skip: no photo entry in window'
				: 'skip: ambiguous (' . count( $candidates ) . ' photos: ' . implode( ',', wp_list_pluck( $candidates, 'id' ) ) . ')';
			$stats['skipped']++;
			$rows[] = $report;
			continue;
		}

		$photo = GFAPI::get_entry( (int) $candidates[0]->id );
		$raw   = is_wp_error( $photo ) ? '' : (string) rgar( $photo, (string) $photo_file_field );
		$dec   = json_decode( $raw, true );
		$url   = esc_url_raw( is_array( $dec ) ? (string) reset( $dec ) : $raw );
		$report['photo'] = $candidates[0]->id;

		if ( $url === '' ) {
			$report['status'] = 'skip: photo entry has no file';
			$stats['skipped']++;
			$rows[] = $report;
			continue;
		}

		$report['url'] = $url;
		$stats['matched']++;

		if ( $apply ) {
			$ok = GFAPI::update_entry_field( (int) $claim['id'], $claim_photo_field, $url );
			if ( $ok && ! is_wp_error( $ok ) ) {
				GFAPI::add_note( (int) $claim['id'], 0, 'WP-CLI', sprintf(
					'Photo backfilled from photo entry #%d (matched via age-gate entry #%d, IP %s).',
					$photo['id'], $gate['id'], $claim['ip']
				) );
				$report['status'] = 'written';
				$stats['written']++;
			} else {
				$report['status'] = 'error: update failed';
			}
		} else {
			$report['status'] = 'match';
		}
		$rows[] = $report;
	}

	$format = $assoc['format'] ?? 'table';
	if ( $rows ) {
		WP_CLI\Utils\format_items( $format, $rows, array_keys( $rows[0] ) );
	}
	WP_CLI::success( sprintf(
		'%d claims checked: %d matched, %d written, %d already set, %d skipped.%s',
		count( $rows ), $stats['matched'], $stats['written'], $stats['already'], $stats['skipped'],
		$apply ? '' : ' Re-run with --apply to write.'
	) );
} );

/**
 * WP-CLI: backfill First Name / Last Name / Email on photo entries submitted
 * before the photo form was stamped with the age-gate identity.
 *
 *   wp pf backfill-photo-identity                 # dry run
 *   wp pf backfill-photo-identity --apply         # write
 *   wp pf backfill-photo-identity --window=60     # max minutes age gate → photo (default 60)
 *   wp pf backfill-photo-identity --entry=123 --apply
 *
 * Each photo entry is matched to the latest age-gate entry before it from the
 * same IP AND the same user agent, within the window — the age gate always
 * immediately precedes the photo step on the same device. No same-device age
 * gate in the window = skipped. Only empty fields are written; each write
 * adds a GF entry note.
 */
WP_CLI::add_command( 'pf backfill-photo-identity', function ( $args, $assoc ) {
	global $wpdb;

	if ( ! class_exists( 'GFAPI' ) ) {
		WP_CLI::error( 'Gravity Forms is not active.' );
	}

	$apply       = ! empty( $assoc['apply'] );
	$only_entry  = (int) ( $assoc['entry'] ?? 0 );
	$window      = max( 1, (int) ( $assoc['window'] ?? 60 ) );
	$photo_id    = function_exists( 'pf_resolve_gf_id' ) ? (int) pf_resolve_gf_id( 'photo' ) : 0;
	$age_gate_id = function_exists( 'pepsi_get_age_gate_form_id' ) ? (int) pepsi_get_age_gate_form_id() : 0;

	if ( $photo_id <= 0 || $age_gate_id <= 0 ) {
		WP_CLI::error( "Could not resolve form IDs (photo={$photo_id}, age_gate={$age_gate_id})." );
	}

	$fields = pf_photo_identity_fields( GFAPI::get_form( $photo_id ) );
	if ( ! $fields ) {
		WP_CLI::error( 'No First Name / Last Name / Email hidden fields found on the photo form.' );
	}

	WP_CLI::log( sprintf(
		'Forms: photo=%d (fields %s), age_gate=%d. Window: %d min. Mode: %s',
		$photo_id, wp_json_encode( $fields ), $age_gate_id, $window, $apply ? 'APPLY' : 'dry run'
	) );

	$table = GFFormsModel::get_entry_table_name();
	$ids   = $wpdb->get_col( $wpdb->prepare(
		"SELECT id FROM {$table} WHERE form_id = %d AND status = 'active'" . ( $only_entry ? ' AND id = %d' : '' ) . ' ORDER BY id ASC',
		...( $only_entry ? [ $photo_id, $only_entry ] : [ $photo_id ] )
	) );

	$rows  = [];
	$stats = [ 'matched' => 0, 'written' => 0, 'already' => 0, 'skipped' => 0 ];

	foreach ( $ids as $pid ) {
		$photo = GFAPI::get_entry( (int) $pid );
		if ( is_wp_error( $photo ) ) {
			continue;
		}
		$report = [
			'photo'    => $photo['id'],
			'date'     => $photo['date_created'],
			'ip'       => $photo['ip'],
			'age_gate' => '',
			'first'    => '',
			'last'     => '',
			'email'    => '',
			'status'   => '',
		];

		$empty = array_filter( $fields, static fn( $fid ) => (string) rgar( $photo, (string) $fid ) === '' );
		if ( ! $empty ) {
			$report['status'] = 'already set';
			$stats['already']++;
			$rows[] = $report;
			continue;
		}

		$gate_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table}
			 WHERE form_id = %d AND status = 'active' AND ip = %s AND user_agent = %s
			   AND date_created <= %s AND date_created >= DATE_SUB( %s, INTERVAL %d MINUTE )
			 ORDER BY date_created DESC, id DESC LIMIT 1",
			$age_gate_id, $photo['ip'], $photo['user_agent'], $photo['date_created'], $photo['date_created'], $window
		) );
		$gate = $gate_id ? GFAPI::get_entry( $gate_id ) : null;
		if ( ! $gate || is_wp_error( $gate ) ) {
			$report['status'] = "skip: no same-device age gate within {$window} min";
			$stats['skipped']++;
			$rows[] = $report;
			continue;
		}

		$name   = pf_id_extract_age_gate_name( $gate, $age_gate_id );
		$email  = function_exists( 'pf_extract_age_gate_email' ) ? sanitize_email( pf_extract_age_gate_email( $gate, $age_gate_id ) ) : '';
		$values = [
			'first_name' => $name['first'],
			'last_name'  => $name['last'],
			'email'      => is_email( $email ) ? $email : '',
		];
		$report['age_gate'] = $gate['id'];
		$report['first']    = $values['first_name'];
		$report['last']     = $values['last_name'];
		$report['email']    = $values['email'];

		$to_write = [];
		foreach ( $empty as $key => $fid ) {
			if ( $values[ $key ] !== '' ) {
				$to_write[ $fid ] = $values[ $key ];
			}
		}
		if ( ! $to_write ) {
			$report['status'] = 'skip: age gate has no name/email';
			$stats['skipped']++;
			$rows[] = $report;
			continue;
		}

		$stats['matched']++;
		if ( ! $apply ) {
			$report['status'] = 'match';
			$rows[] = $report;
			continue;
		}

		$ok = true;
		foreach ( $to_write as $fid => $val ) {
			$res = GFAPI::update_entry_field( (int) $photo['id'], $fid, $val );
			$ok  = $ok && $res && ! is_wp_error( $res );
		}
		if ( $ok ) {
			GFAPI::add_note( (int) $photo['id'], 0, 'WP-CLI', sprintf(
				'Identity backfilled from age-gate entry #%d (same IP %s + user agent).',
				$gate['id'], $photo['ip']
			) );
			$report['status'] = 'written';
			$stats['written']++;
		} else {
			$report['status'] = 'error: update failed';
		}
		$rows[] = $report;
	}

	if ( $rows ) {
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array_keys( $rows[0] ) );
	}
	WP_CLI::success( sprintf(
		'%d photo entries checked: %d matched, %d written, %d already set, %d skipped.%s',
		count( $rows ), $stats['matched'], $stats['written'], $stats['already'], $stats['skipped'],
		$apply ? '' : ' Re-run with --apply to write.'
	) );
} );
