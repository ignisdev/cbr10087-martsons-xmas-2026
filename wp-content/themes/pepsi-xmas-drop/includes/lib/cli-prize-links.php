<?php
/**
 * WP-CLI twin of Promotions → Prize Link Emails (prize-link-emails.php).
 * Same selection, Stripe re-check, email template and sent log.
 *
 *   wp pf send-prize-links --dry-run            # list who would be emailed
 *   wp pf send-prize-links --test-to=me@x.com   # one sample email, inactive link
 *   wp pf send-prize-links --ids=3620           # specific entries
 *   wp pf send-prize-links --limit=10           # first N not yet emailed
 *   wp pf send-prize-links                      # everyone not yet emailed
 *   [--resend] [--since=2026-12-11] [--format=table|csv|json]
 */
defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

WP_CLI::add_command( 'pf send-prize-links', function ( $args, $assoc ) {
	if ( ! function_exists( 'pf_ple_candidates' ) ) {
		WP_CLI::error( 'prize-link-emails.php is not loaded.' );
	}
	$dry_run = ! empty( $assoc['dry-run'] );
	$resend  = ! empty( $assoc['resend'] );
	$limit   = max( 0, (int) ( $assoc['limit'] ?? 0 ) );
	$since   = (string) ( $assoc['since'] ?? '' );
	$format  = (string) ( $assoc['format'] ?? 'table' );
	$ids     = array_filter( array_map( 'intval', explode( ',', (string) ( $assoc['ids'] ?? '' ) ) ) );

	if ( isset( $assoc['test-to'] ) ) {
		$to = sanitize_email( (string) $assoc['test-to'] );
		if ( ! is_email( $to ) ) {
			WP_CLI::error( '--test-to is not a valid email address.' );
		}
		$error = pf_ple_send_test( $to );
		$error === '' ? WP_CLI::success( "Test sent to {$to} (sample details, button goes to the homepage)." ) : WP_CLI::error( 'Test failed: ' . $error );
		return;
	}
	if ( $since !== '' && strtotime( $since ) === false ) {
		WP_CLI::error( '--since must be a date, e.g. 2026-12-11.' );
	}
	if ( ! $dry_run && ! pf_ple_body_has_link_tag( pf_ple_get_body() ) ) {
		WP_CLI::error( 'The email body has no {Prize Button} or {Prize Link} — fix it in Promotions → Prize Link Emails.' );
	}

	$rows = pf_ple_candidates( $ids, $since );
	if ( ! $rows ) {
		WP_CLI::success( 'No stuck cash winners match.' );
		return;
	}
	$log    = pf_ple_get_sent_log();
	$report = [];
	$count  = [ 'sent' => 0, 'skipped' => 0, 'failed' => 0 ];
	$tried  = 0;
	WP_CLI::log( sprintf( '%d stuck winner(s)%s.', count( $rows ), $dry_run ? ' — DRY RUN, nothing sent' : '' ) );

	foreach ( $rows as $row ) {
		$id      = (int) $row['id'];
		$already = isset( $log[ $id ] );
		if ( $limit > 0 && $tried >= $limit ) {
			break;
		}
		$line = [
			'entry'   => $id,
			'prize'   => (string) $row['prize_type'],
			'claimed' => (string) $row['claimed_at'],
			'email'   => (string) $row['claimed_by_email'],
			'result'  => '',
		];
		if ( $dry_run ) {
			$line['result'] = ( $already && ! $resend ) ? 'skip: already emailed' : 'would send (Stripe checked at send time)';
			if ( ! $already || $resend ) {
				$tried++;
			}
			$report[] = $line;
			continue;
		}
		if ( $already && ! $resend ) {
			$line['result'] = 'skip: already emailed';
			$count['skipped']++;
			$report[] = $line;
			continue;
		}
		$tried++;
		$res            = pf_ple_send_one( $row, $resend );
		$line['email']  = $res['email'] !== '' ? $res['email'] : $line['email'];
		$line['result'] = $res['status'] . ': ' . $res['detail'];
		$count[ $res['status'] ] = ( $count[ $res['status'] ] ?? 0 ) + 1;
		$report[] = $line;
		if ( $res['status'] === 'sent' ) {
			sleep( 1 ); // pace the mail server
		}
	}

	WP_CLI\Utils\format_items( $format, $report, [ 'entry', 'prize', 'claimed', 'email', 'result' ] );
	if ( ! $dry_run ) {
		WP_CLI::success( sprintf( '%d sent, %d skipped, %d failed.', $count['sent'], $count['skipped'], $count['failed'] ) );
	}
} );
