<?php
/**
 * Prize link emails — WP Admin → Promotions → Prize Link Emails.
 *
 * From 11 Dec 2026 BPM's "Winner Claim Form" assignment redirected the claim
 * form to /thanks/, so cash winners got a Stripe v2 recipient but never saw
 * Stripe's hosted onboarding and never added a bank account. Their 24h claim
 * tokens expired, leaving them no way back in.
 *
 * This page lists those stuck winners and emails each one a fresh 14-day link
 * to /stripe-verify/, which always regenerates an AccountLink for the
 * winner's EXISTING recipient. The normal flow then pays them (/stripe-return/
 * or the account_link.returned webhook — the payout lock accepts pending and
 * failed). Nothing here touches the payout code.
 *
 * Same conventions as the UCL "Draw Winner Emails" page: editable subject +
 * body (wp_editor) in wp-options with {Merge Tag} placeholders, wrapped in the
 * branded shell at wp-html-mail/template.html ({#mailcontent#} slot), sent via
 * wp_mail() so the site's mailer (WP Mail SMTP → SendGrid) is used.
 *
 * Also driven from WP-CLI: `wp pf send-prize-links` (cli-prize-links.php).
 */
defined( 'ABSPATH' ) || exit;

const PF_PLE_PAGE_SLUG      = 'pf-prize-link-emails';
const PF_PLE_SUBJECT_OPTION = 'pf_ple_subject';
const PF_PLE_BODY_OPTION    = 'pf_ple_body';
const PF_PLE_SENT_OPTION    = 'pf_ple_sent_log';
const PF_PLE_TTL_DAYS       = 14;
const PF_PLE_BATCH          = 5;
/** Claims before this were unaffected by the redirect bug (all accounted for) — never listed. */
const PF_PLE_FROM           = '2026-12-11 00:00:00';

/** Promo name used in the default copy. The only per-site difference in this file. */
function pf_ple_promo_name(): string {
	return 'Marstons Xmas Drop';
}

// ── Template (subject + body) ────────────────────────────────────────────────

function pf_ple_default_subject(): string {
	return 'Your ' . pf_ple_promo_name() . ' prize – one final step';
}

function pf_ple_default_body(): string {
	$promo = pf_ple_promo_name();
	return <<<HTML
<p>Hi {Name},</p>
<p>Thanks for playing the {$promo} – and congratulations again on winning <strong>{Prize}</strong>!</p>
<p>Due to a technical issue on our site, you weren’t shown the final step after submitting your claim: adding the bank account we pay your prize into. We’re sorry about that.</p>
<p>To receive your <strong>{Prize Amount}</strong>, please tap the button below and follow the steps. It only takes a couple of minutes.</p>
<p>{Prize Button}</p>
<p>You’ll be taken to our secure payment partner, <strong>Stripe</strong>, to enter your bank details. We will never ask you to send your bank details by email.</p>
<p>This link is unique to you and expires on <strong>{Expiry Date}</strong>.</p>
<p>If you have any queries, please email <a href="mailto:help@britvic.promo">help@britvic.promo</a> for support.</p>
<p>The Marstons Xmas Drop team</p>
HTML;
}

function pf_ple_get_subject(): string {
	$subject = (string) get_option( PF_PLE_SUBJECT_OPTION, '' );
	return $subject !== '' ? $subject : pf_ple_default_subject();
}

function pf_ple_get_body(): string {
	$body = (string) get_option( PF_PLE_BODY_OPTION, '' );
	return trim( $body ) !== '' ? $body : pf_ple_default_body();
}

/** The body must carry the link — without it the email is useless to the winner. */
function pf_ple_body_has_link_tag( string $body ): bool {
	return (bool) preg_match( '/\{\s*prize[ _]?(button|link)\s*\}/i', $body );
}

/**
 * "Claim my prize" button matching the theme's .pepsi-pill-button: the gold
 * button_graphic.png (--pf-button-bg) with black uppercase text. A solid gold
 * fills in where a client drops background images (Outlook desktop). Followed
 * by a plain fallback link.
 */
function pf_ple_button_html( string $url ): string {
	$href = esc_url( $url );
	$img  = esc_url( get_template_directory_uri() . '/src/images/marstons/3x/button_graphic.png' );
	return '<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin:8px 0;"><tr>'
		. '<td width="240" height="50" align="center" bgcolor="#e0a948" background="' . $img . '" style="width:240px;height:50px;background:#e0a948 url(' . $img . ') center / 100% 100% no-repeat;background-size:100% 100%;border-radius:12px;mso-line-height-rule:exactly;">'
		. '<a href="' . $href . '" target="_blank" style="display:block;width:240px;line-height:50px;text-align:center;font-family:\'PepsiOwners-Compressed\',Arial,sans-serif;font-size:18px;font-weight:bold;letter-spacing:0.05em;color:#000000;text-decoration:none;">CLAIM MY PRIZE</a>'
		. '</td></tr></table>'
		. '<p style="font-size:12px;">Button not working? Copy this link into your browser:<br>'
		. '<a href="' . $href . '" style="color:#ffffff;text-decoration:underline;word-break:break-all;">' . esc_html( $url ) . '</a></p>';
}

/**
 * Replace {Name} {Email} {Prize} {Prize Amount} {Expiry Date} {Prize Link}
 * {Prize Button} (case-insensitive). $html escapes values for an HTML body;
 * the subject takes them raw and drops the button.
 */
function pf_ple_fill_tags( string $text, array $w, bool $html ): string {
	return (string) preg_replace_callback(
		'/\{\s*(name|email|prize[ _]?amount|prize[ _]?button|prize[ _]?link|prize|expiry[ _]?date)\s*\}/i',
		function ( array $m ) use ( $w, $html ): string {
			$key = strtolower( (string) preg_replace( '/[ _]/', '', $m[1] ) );
			if ( $key === 'prizebutton' ) {
				return $html ? pf_ple_button_html( (string) $w['link'] ) : '';
			}
			$values = [
				'name'        => (string) ( $w['name'] ?? '' ),
				'email'       => (string) ( $w['email'] ?? '' ),
				'prize'       => (string) ( $w['prize'] ?? '' ),
				'prizeamount' => (string) ( $w['amount'] ?? '' ),
				'expirydate'  => (string) ( $w['expiry'] ?? '' ),
				'prizelink'   => (string) ( $w['link'] ?? '' ),
			];
			$value = $values[ $key ] ?? '';
			if ( ! $html ) {
				return $value;
			}
			return $key === 'prizelink' ? esc_url( $value ) : esc_html( $value );
		},
		$text
	);
}

/**
 * Full HTML for one winner: personalised body inside the branded shell.
 * Text/link colours are also set inline — some clients drop the shell's
 * <style> block, and default blue links are unreadable on black.
 */
function pf_ple_build_email( array $w ): string {
	$body = wpautop( pf_ple_get_body() );
	// wpautop wraps a lone {Prize Button} in <p>; a table inside <p> is invalid.
	$body = (string) preg_replace( '#<p>\s*(\{\s*prize[ _]?button\s*\})\s*</p>#i', '$1', $body );
	$body = pf_ple_fill_tags( $body, $w, true );
	$body = (string) preg_replace_callback(
		'/<a\b([^>]*)>/i',
		function ( array $m ): string {
			if ( stripos( $m[1], 'style=' ) !== false ) {
				return $m[0];
			}
			return '<a' . $m[1] . ' style="color:#ffffff;text-decoration:underline;">';
		},
		$body
	);
	$content = '<div style="color:#ffffff;font-family:sans-serif;font-size:14px;line-height:1.5;">' . $body . '</div>';

	// WP HTML Mail (if installed) wraps every wp_mail() in the same shell —
	// hand it the bare content so the email isn't wrapped twice.
	if ( class_exists( 'Haet_Mail' ) ) {
		return $content;
	}
	$shell_file = get_template_directory() . '/wp-html-mail/template.html';
	$shell      = is_readable( $shell_file ) ? (string) file_get_contents( $shell_file ) : '';
	if ( $shell === '' || strpos( $shell, '{#mailcontent#}' ) === false ) {
		$shell = '<!DOCTYPE html><html lang="en"><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head>'
			. '<body style="background-color:#000000;margin:0 auto;"><div style="width:600px;max-width:100%;margin:0 auto;padding:20px;">{#mailcontent#}</div></body></html>';
	}
	return str_replace( '{#mailcontent#}', $content, $shell );
}

function pf_ple_sample_winner(): array {
	$types = function_exists( 'pf_prize_amount_map' ) ? array_keys( pf_prize_amount_map() ) : [];
	$type  = (string) ( end( $types ) ?: 'cash' );
	return [
		'name'   => 'Alex',
		'email'  => 'alex@example.com',
		'prize'  => pf_ple_prize_phrase( $type ),
		'amount' => pf_ple_amount_label( $type ) ?: '£10',
		'expiry' => wp_date( 'j F Y', time() + PF_PLE_TTL_DAYS * DAY_IN_SECONDS ),
		'link'   => home_url( '/' ),
	];
}

// ── Winners ──────────────────────────────────────────────────────────────────

/** £ string for a prize type, from the same map the payout uses. '' = unpaid. */
function pf_ple_amount_label( string $prize_type ): string {
	$pence = function_exists( 'pf_prize_amount_pence_for_type' ) ? pf_prize_amount_pence_for_type( $prize_type ) : 0;
	if ( $pence <= 0 ) {
		return '';
	}
	return '£' . ( $pence % 100 === 0 ? (string) intdiv( $pence, 100 ) : number_format( $pence / 100, 2 ) );
}

/** What the site told the winner they won ("£250", "a free pint"). */
function pf_ple_prize_phrase( string $prize_type ): string {
	$phrase = function_exists( 'pf_prize_display_phrase' ) ? (string) pf_prize_display_phrase( $prize_type ) : '';
	return $phrase !== '' ? $phrase : pf_ple_amount_label( $prize_type );
}

/**
 * Stuck cash winners: v2 recipient, no payout, pending/failed, claimed on or
 * after PF_PLE_FROM and > 2h ago (newer claims may still be onboarding now the redirect is fixed).
 * Never returns payout_blocked / cop_blocked / account_rejected / paid rows,
 * or repeat names (pf_ple_repeat_names()).
 *
 * @param int[] $ids Restrict to these prize entry ids.
 */
function pf_ple_candidates( array $ids = [], string $since = '' ): array {
	global $wpdb;
	foreach ( [ 'stripe_account_id_v2', 'stripe_outbound_payment_id' ] as $col ) {
		if ( ! function_exists( 'pf_bpm_prize_has_column' ) || ! pf_bpm_prize_has_column( $col ) ) {
			return [];
		}
	}
	$table  = $wpdb->prefix . 'bpm_prize_entries';
	$where  = [
		"prize_type LIKE 'cash%'",
		"stripe_account_id_v2 IS NOT NULL AND stripe_account_id_v2 <> ''",
		"( stripe_outbound_payment_id IS NULL OR stripe_outbound_payment_id = '' )",
		"( stripe_payout_id IS NULL OR stripe_payout_id = '' )",
		"stripe_payout_status IN ( 'pending', 'failed' )",
		'claimed = 1',
		'claimed_at < DATE_SUB( NOW(), INTERVAL 2 HOUR )',
		'claimed_at >= %s',
	];
	$params = [ PF_PLE_FROM ];
	if ( $since !== '' && strtotime( $since ) !== false ) {
		$where[]  = 'claimed_at >= %s';
		$params[] = gmdate( 'Y-m-d H:i:s', strtotime( $since ) );
	}
	$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
	if ( $ids ) {
		$where[] = 'id IN ( ' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ' )';
		$params  = array_merge( $params, $ids );
	}
	$sql = "SELECT id, competition_id, prize_type, claimed_by_email, claimed_by_name, gravity_form_entry_id,
	               stripe_account_id_v2, stripe_payout_status, claimed_at
	        FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY claimed_at ASC, id ASC';
	$rows    = (array) $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
	$repeats = pf_ple_repeat_names();
	return array_values( array_filter( $rows, static fn( $r ) => ! isset( $repeats[ (int) $r['id'] ] ) ) );
}

/** Lower-case, single-spaced "first last" — '' when there's nothing to compare. */
function pf_ple_name_key( string $name ): string {
	return strtolower( trim( (string) preg_replace( '/\s+/', ' ', $name ) ) );
}

/**
 * Repeat winners: a later cash claim (on/after PF_PLE_FROM) under the same
 * first + last name as an earlier one. Only the earliest claim per name is
 * listed / emailed. Compared across every claim since PF_PLE_FROM, paid or
 * not, so a repeat stays hidden after the first win is paid.
 *
 * @return array<int,array{keep:int,name:string,email:string,claimed_at:string}>  repeat entry id => info
 */
function pf_ple_repeat_names(): array {
	static $cache = null;
	if ( $cache !== null ) {
		return $cache;
	}
	global $wpdb;
	$table = $wpdb->prefix . 'bpm_prize_entries';
	$rows  = (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id, claimed_by_name, claimed_by_email, claimed_at FROM {$table}
		 WHERE prize_type LIKE 'cash%%' AND claimed = 1 AND claimed_at >= %s
		 ORDER BY claimed_at ASC, id ASC",
		PF_PLE_FROM
	), ARRAY_A );
	$first = [];
	$cache = [];
	foreach ( $rows as $r ) {
		$key = pf_ple_name_key( (string) $r['claimed_by_name'] );
		if ( $key === '' || strpos( $key, ' ' ) === false ) {
			continue; // need both a first and a last name to call it a match
		}
		if ( ! isset( $first[ $key ] ) ) {
			$first[ $key ] = (int) $r['id'];
			continue;
		}
		$cache[ (int) $r['id'] ] = [
			'keep'       => $first[ $key ],
			'name'       => (string) $r['claimed_by_name'],
			'email'      => (string) $r['claimed_by_email'],
			'claimed_at' => (string) $r['claimed_at'],
		];
	}
	return $cache;
}

// ── Sending + sent log ───────────────────────────────────────────────────────

/** entry_id => [ time, name, email, prize, by ] */
function pf_ple_get_sent_log(): array {
	$log = get_option( PF_PLE_SENT_OPTION, [] );
	return is_array( $log ) ? $log : [];
}

function pf_ple_record_sent( int $entry_id, array $w ): void {
	$log  = pf_ple_get_sent_log(); // re-read: batches may overlap
	$user = wp_get_current_user();
	$log[ $entry_id ] = [
		'time'  => time(),
		'name'  => (string) $w['name'],
		'email' => (string) $w['email'],
		'prize' => (string) $w['prize'],
		'by'    => ( $user && $user->exists() ) ? (string) $user->user_login : 'wp-cli',
	];
	update_option( PF_PLE_SENT_OPTION, $log, false );
}

/** wp_mail() with the failure reason captured. Returns '' on success. */
function pf_ple_mail( string $to, string $subject, string $html ): string {
	$error = '';
	$catch = function ( $wp_error ) use ( &$error ): void {
		if ( is_wp_error( $wp_error ) ) {
			$error = $wp_error->get_error_message();
		}
	};
	add_action( 'wp_mail_failed', $catch );
	$sent = wp_mail( $to, $subject, $html, [ 'Content-Type: text/html; charset=UTF-8' ] );
	remove_action( 'wp_mail_failed', $catch );
	if ( $sent ) {
		return '';
	}
	return $error !== '' ? $error : 'The mail server did not accept the message.';
}

/**
 * Check one candidate against Stripe and email it a fresh link.
 *
 * @return array{status:string,detail:string,email:string}  status: sent | skipped | failed
 */
function pf_ple_send_one( array $row, bool $resend = false ): array {
	$entry_id   = (int) $row['id'];
	$comp_id    = (int) $row['competition_id'];
	$account_id = (string) $row['stripe_account_id_v2'];
	$type       = (string) $row['prize_type'];
	$out        = [ 'status' => 'skipped', 'detail' => '', 'email' => (string) $row['claimed_by_email'] ];

	$log = pf_ple_get_sent_log();
	if ( ! $resend && isset( $log[ $entry_id ] ) ) {
		$out['detail'] = 'Already emailed ' . wp_date( 'j M H:i', (int) $log[ $entry_id ]['time'] ) . ' — tick Resend to send again.';
		return $out;
	}
	if ( ! pf_ple_body_has_link_tag( pf_ple_get_body() ) ) {
		$out['status'] = 'failed';
		$out['detail'] = 'The email body has no {Prize Button} or {Prize Link}.';
		return $out;
	}
	$amount = pf_ple_amount_label( $type );
	if ( $amount === '' ) {
		$out['detail'] = 'Prize type has no payout amount.';
		return $out;
	}

	// Stripe is the source of truth: skip anyone who now has a bank account
	// (the retry job / webhook pays them) or whose recipient was rejected.
	$gbba = pf_v2_discover_gb_bank_account( $account_id );
	$acct = (array) ( $gbba['raw'] ?? [] );
	if ( empty( $acct['id'] ) ) {
		$out['status'] = 'failed';
		$out['detail'] = 'Could not reach Stripe for this recipient — try again.';
		return $out;
	}
	$bank_status = strtolower( (string) ( $acct['configuration']['recipient']['capabilities']['bank_accounts']['local']['status'] ?? '' ) );
	if ( $bank_status === 'rejected' ) {
		$out['detail'] = 'Stripe rejected this recipient — not emailed.';
		return $out;
	}
	if ( (string) $gbba['gbba_id'] !== '' ) {
		$out['detail'] = 'Bank account already on file — will be paid automatically.';
		return $out;
	}

	$email = sanitize_email( (string) $row['claimed_by_email'] );
	if ( $email === '' ) {
		$email = sanitize_email( (string) ( $acct['contact_email'] ?? '' ) );
	}
	$out['email'] = $email;
	if ( ! is_email( $email ) ) {
		$out['detail'] = 'No valid email address.';
		return $out;
	}
	$first = trim( (string) ( $acct['identity']['individual']['given_name'] ?? '' ) );
	if ( $first === '' ) {
		$first = trim( (string) strtok( (string) $row['claimed_by_name'], ' ' ) );
	}

	$token = bin2hex( random_bytes( 16 ) );
	set_transient( 'pf_stripe_claim_' . $token, [
		'competition_id'       => $comp_id,
		'prize_entry_id'       => $entry_id,
		'gf_entry_id'          => (int) $row['gravity_form_entry_id'],
		'stripe_account_id_v2' => $account_id,
		'email'                => $email,
		'flow_version'         => 'v2',
	], PF_PLE_TTL_DAYS * DAY_IN_SECONDS );

	$w = [
		'name'   => $first !== '' ? ucfirst( $first ) : 'there',
		'email'  => $email,
		'prize'  => pf_ple_prize_phrase( $type ),
		'amount' => $amount,
		'expiry' => wp_date( 'j F Y', time() + PF_PLE_TTL_DAYS * DAY_IN_SECONDS ),
		'link'   => pf_prize_page_url( 'stripe-verify', [ 'pf_claim' => $token ] ),
	];
	$error = pf_ple_mail( $email, pf_ple_fill_tags( pf_ple_get_subject(), $w, false ), pf_ple_build_email( $w ) );

	if ( $error !== '' ) {
		delete_transient( 'pf_stripe_claim_' . $token ); // not sent, so retire the link
		pf_log_stripe_event( $comp_id, 'prize_link_email_failed', 'Prize link email failed: ' . $error, 'error', [
			'prize_entry_id' => $entry_id,
		] );
		$out['status'] = 'failed';
		$out['detail'] = 'FAILED — ' . $error;
		return $out;
	}

	pf_ple_record_sent( $entry_id, $w );
	pf_log_stripe_event( $comp_id, 'prize_link_email_sent', 'Emailed a fresh Stripe onboarding link to a stuck cash winner.', 'info', [
		'prize_entry_id'       => $entry_id,
		'stripe_account_id_v2' => $account_id,
		'expires'              => $w['expiry'],
		'resend'               => $resend,
		'user_id'              => get_current_user_id(),
	] );
	$out['status'] = 'sent';
	$out['detail'] = 'Sent ' . wp_date( 'j M H:i' );
	return $out;
}

/** Sample email to $to with an inactive link — never a live token into someone else's recipient. */
function pf_ple_send_test( string $to ): string {
	$w = pf_ple_sample_winner();
	return pf_ple_mail( $to, '[TEST] ' . pf_ple_fill_tags( pf_ple_get_subject(), $w, false ), pf_ple_build_email( $w ) );
}

// ── AJAX: send a batch ───────────────────────────────────────────────────────

add_action( 'wp_ajax_pf_ple_send', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => 'Not allowed.' ], 403 );
	}
	check_ajax_referer( 'pf_ple_send', 'nonce' );
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	$ids    = array_slice( array_values( array_filter( array_map( 'intval', (array) ( $_POST['ids'] ?? [] ) ) ) ), 0, PF_PLE_BATCH );
	$resend = array_map( 'intval', (array) ( $_POST['resend'] ?? [] ) );
	$rows   = [];
	foreach ( pf_ple_candidates( $ids ) as $row ) {
		$rows[ (int) $row['id'] ] = $row;
	}
	$results = [];
	foreach ( $ids as $id ) {
		$results[ $id ] = isset( $rows[ $id ] )
			? pf_ple_send_one( $rows[ $id ], in_array( $id, $resend, true ) )
			: [ 'status' => 'skipped', 'detail' => 'No longer eligible (paid, blocked or still onboarding).', 'email' => '' ];
	}
	wp_send_json_success( [ 'results' => $results ] );
} );

// ── Preview (iframe on the admin page) ───────────────────────────────────────

add_action( 'admin_post_pf_ple_preview', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'You do not have permission to view this.', 403 );
	}
	check_admin_referer( 'pf_ple_preview' );
	$content = pf_ple_build_email( pf_ple_sample_winner() );
	if ( class_exists( 'Haet_Mail' ) ) {
		$content = '<body style="background-color:#000000;padding:20px;">' . $content . '</body>';
	}
	nocache_headers();
	header( 'Content-Type: text/html; charset=UTF-8' );
	echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- admin-authored, kses'd on save.
	exit;
} );

// ── Admin page ───────────────────────────────────────────────────────────────

// Priority 20 — after the BPM plugin has registered its "Promotions" menu.
add_action( 'admin_menu', function () {
	global $admin_page_hooks;
	$parent = isset( $admin_page_hooks['britvic-promotion-manager'] ) ? 'britvic-promotion-manager' : 'tools.php';
	add_submenu_page( $parent, 'Prize Link Emails', 'Prize Link Emails', 'manage_options', PF_PLE_PAGE_SLUG, 'pf_ple_render_page' );
}, 20 );

function pf_ple_handle_post(): array {
	if ( isset( $_POST['pf_ple_template_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['pf_ple_template_nonce'] ), 'pf_ple_save_template' ) ) {
		if ( ! empty( $_POST['pf_ple_reset'] ) ) {
			delete_option( PF_PLE_SUBJECT_OPTION );
			delete_option( PF_PLE_BODY_OPTION );
			return [ [ 'success', 'Email content reset to the default copy.' ] ];
		}
		update_option( PF_PLE_SUBJECT_OPTION, sanitize_text_field( wp_unslash( (string) ( $_POST['pf_ple_subject'] ?? '' ) ) ), false );
		update_option( PF_PLE_BODY_OPTION, wp_kses_post( wp_unslash( (string) ( $_POST['pf_ple_body'] ?? '' ) ) ), false );
		$notices = [ [ 'success', 'Email content saved.' ] ];
		if ( ! pf_ple_body_has_link_tag( pf_ple_get_body() ) ) {
			$notices[] = [ 'warning', 'The body no longer contains {Prize Button} or {Prize Link} — sending is blocked until one is back.' ];
		}
		return $notices;
	}
	if ( isset( $_POST['pf_ple_test_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['pf_ple_test_nonce'] ), 'pf_ple_test' ) ) {
		$user  = wp_get_current_user();
		$to    = $user ? (string) $user->user_email : '';
		$error = is_email( $to ) ? pf_ple_send_test( $to ) : 'Your admin account has no valid email address.';
		return [ $error === ''
			? [ 'success', sprintf( 'Test sent to %s with sample details. Its button goes to the homepage — no winner was emailed.', $to ) ]
			: [ 'error', 'Test failed: ' . $error ] ];
	}
	return [];
}

function pf_ple_render_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'You do not have sufficient permissions to access this page.' );
	}
	$notices     = pf_ple_handle_post();
	$candidates  = pf_ple_candidates();
	$sent_log    = pf_ple_get_sent_log();
	$preview_url = wp_nonce_url( admin_url( 'admin-post.php?action=pf_ple_preview' ), 'pf_ple_preview' );
	$user        = wp_get_current_user();
	$not_sent    = 0;
	foreach ( $candidates as $c ) {
		if ( ! isset( $sent_log[ (int) $c['id'] ] ) ) {
			$not_sent++;
		}
	}
	?>
	<div class="wrap">
		<h1>Prize Link Emails</h1>
		<p>Cash winners since <?php echo esc_html( mysql2date( 'j F Y', PF_PLE_FROM ) ); ?> who were never shown the Stripe bank-details step. Each one is emailed a personal link (valid <?php echo (int) PF_PLE_TTL_DAYS; ?> days) to add their bank account — they are then paid automatically.</p>

		<?php foreach ( $notices as $notice ) : ?>
			<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?>"><p><?php echo esc_html( $notice[1] ); ?></p></div>
		<?php endforeach; ?>

		<h2>1. Send to winners</h2>
		<?php if ( ! $candidates ) : ?>
			<p>No stuck cash winners — everyone has either been paid or is still within 2 hours of claiming.</p>
		<?php else : ?>
			<p><strong><?php echo count( $candidates ); ?></strong> stuck winner(s), <strong id="pf-ple-not-sent"><?php echo (int) $not_sent; ?></strong> not yet emailed.
				Stripe is re-checked just before each send — anyone who has since added a bank account is skipped.</p>
			<p>
				<button type="button" class="button" id="pf-ple-select-unsent">Select all not yet emailed</button>
				<button type="button" class="button" id="pf-ple-select-none">Clear selection</button>
			</p>
			<table class="widefat striped" style="max-width:1200px" id="pf-ple-table">
				<thead>
					<tr>
						<th style="width:30px"><input type="checkbox" id="pf-ple-all"></th>
						<th>Entry</th>
						<th>Name</th>
						<th>Email address</th>
						<th>Prize</th>
						<th>Claimed</th>
						<th>Status</th>
						<th style="width:70px;text-align:center">Resend</th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $candidates as $c ) :
					$id   = (int) $c['id'];
					$sent = $sent_log[ $id ] ?? null;
					?>
					<tr data-id="<?php echo $id; ?>" data-sent="<?php echo $sent ? '1' : '0'; ?>">
						<td><input type="checkbox" class="pf-ple-pick" value="<?php echo $id; ?>"></td>
						<td><?php echo $id; ?></td>
						<td><?php echo esc_html( (string) $c['claimed_by_name'] ); ?></td>
						<td><?php echo esc_html( (string) $c['claimed_by_email'] ); ?></td>
						<td><?php echo esc_html( pf_ple_prize_phrase( (string) $c['prize_type'] ) ); ?></td>
						<td><?php echo esc_html( mysql2date( 'j M H:i', (string) $c['claimed_at'] ) ); ?></td>
						<td class="pf-ple-status"><?php echo $sent ? esc_html( 'Emailed ' . wp_date( 'j M H:i', (int) $sent['time'] ) ) : 'Not emailed'; ?></td>
						<td style="text-align:center"><input type="checkbox" class="pf-ple-resend" value="<?php echo $id; ?>"></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p>
				<button type="button" class="button button-primary" id="pf-ple-send">Send to selected</button>
				<span id="pf-ple-progress" class="description" style="margin-left:8px"></span>
			</p>
			<p class="description">Sends <?php echo (int) PF_PLE_BATCH; ?> at a time. If you leave the page mid-way, anything not sent stays "Not emailed" — just send again.</p>
		<?php endif; ?>

		<?php $repeats = pf_ple_repeat_names(); if ( $repeats ) : ?>
			<details style="margin:12px 0;max-width:1200px">
				<summary><strong><?php echo count( $repeats ); ?></strong> repeat name(s) hidden — same first and last name as an earlier claim, which is the one listed.</summary>
				<table class="widefat striped" style="margin-top:8px">
					<thead><tr><th>Hidden entry</th><th>Name</th><th>Email address</th><th>Claimed</th><th>Earlier entry kept</th></tr></thead>
					<tbody>
					<?php foreach ( $repeats as $rid => $rep ) : ?>
						<tr>
							<td><?php echo (int) $rid; ?></td>
							<td><?php echo esc_html( $rep['name'] ); ?></td>
							<td><?php echo esc_html( $rep['email'] ); ?></td>
							<td><?php echo esc_html( mysql2date( 'j M H:i', $rep['claimed_at'] ) ); ?></td>
							<td><?php echo (int) $rep['keep']; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</details>
		<?php endif; ?>

		<form method="post" style="margin-top:8px">
			<?php wp_nonce_field( 'pf_ple_test', 'pf_ple_test_nonce' ); ?>
			<button type="submit" class="button">Send test to me</button>
			<span class="description">Sends the saved email with sample details to <?php echo esc_html( $user ? (string) $user->user_email : '' ); ?> only.</span>
		</form>

		<hr>
		<h2>2. Email content</h2>
		<form method="post">
			<?php wp_nonce_field( 'pf_ple_save_template', 'pf_ple_template_nonce' ); ?>
			<p>
				<label for="pf_ple_subject"><strong>Subject</strong></label><br>
				<input type="text" id="pf_ple_subject" name="pf_ple_subject" class="large-text" style="max-width:800px" value="<?php echo esc_attr( pf_ple_get_subject() ); ?>">
			</p>
			<p class="description">Merge tags: <code>{Name}</code> <code>{Email}</code> <code>{Prize}</code> <code>{Prize Amount}</code> <code>{Expiry Date}</code> <code>{Prize Button}</code> <code>{Prize Link}</code>.
				<code>{Prize}</code> is what the site told them they won (e.g. "a free pint"); <code>{Prize Amount}</code> is the cash paid. The body must keep <code>{Prize Button}</code> or <code>{Prize Link}</code>.</p>
			<div style="max-width:800px">
				<?php
				wp_editor( pf_ple_get_body(), 'pf_ple_body', [
					'textarea_name' => 'pf_ple_body',
					'textarea_rows' => 18,
					'media_buttons' => false,
				] );
				?>
			</div>
			<p>
				<button type="submit" class="button button-primary">Save email content</button>
				<button type="submit" class="button" name="pf_ple_reset" value="1"
					onclick="return confirm( 'Replace the subject and body with the default copy?' );">Reset to default</button>
			</p>
			<p class="description">The header images, background, footer and colours come from <code>wp-html-mail/template.html</code> in the theme.</p>
		</form>

		<hr>
		<h2>3. Preview</h2>
		<p class="description">Shows the saved email content with sample details. Save first to see edits.</p>
		<iframe src="<?php echo esc_url( $preview_url ); ?>" title="Email preview" style="width:100%;max-width:660px;height:800px;border:1px solid #c3c4c7;background:#000"></iframe>

		<hr>
		<h2>Previously sent</h2>
		<?php if ( ! $sent_log ) : ?>
			<p>No prize link emails have been sent yet.</p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:1200px">
				<thead><tr><th>Sent</th><th>Entry</th><th>Name</th><th>Email address</th><th>Prize</th><th>Sent by</th></tr></thead>
				<tbody>
				<?php
				uasort( $sent_log, static fn( $a, $b ) => (int) $b['time'] <=> (int) $a['time'] );
				foreach ( $sent_log as $entry_id => $entry ) :
					?>
					<tr>
						<td><?php echo esc_html( wp_date( 'j M Y, H:i', (int) ( $entry['time'] ?? 0 ) ) ); ?></td>
						<td><?php echo (int) $entry_id; ?></td>
						<td><?php echo esc_html( (string) ( $entry['name'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $entry['email'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $entry['prize'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $entry['by'] ?? '' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<script>
	( function () {
		var table = document.getElementById( 'pf-ple-table' );
		if ( ! table ) return;
		var ajax  = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
		var nonce = <?php echo wp_json_encode( wp_create_nonce( 'pf_ple_send' ) ); ?>;
		var batch = <?php echo (int) PF_PLE_BATCH; ?>;
		var picks = function () { return Array.prototype.slice.call( table.querySelectorAll( '.pf-ple-pick' ) ); };
		var row   = function ( id ) { return table.querySelector( 'tr[data-id="' + id + '"]' ); };
		var prog  = document.getElementById( 'pf-ple-progress' );
		var btn   = document.getElementById( 'pf-ple-send' );

		document.getElementById( 'pf-ple-all' ).addEventListener( 'change', function ( e ) {
			picks().forEach( function ( c ) { c.checked = e.target.checked; } );
		} );
		document.getElementById( 'pf-ple-select-unsent' ).addEventListener( 'click', function () {
			picks().forEach( function ( c ) { c.checked = c.closest( 'tr' ).dataset.sent !== '1'; } );
		} );
		document.getElementById( 'pf-ple-select-none' ).addEventListener( 'click', function () {
			picks().forEach( function ( c ) { c.checked = false; } );
		} );

		btn.addEventListener( 'click', function () {
			var ids = picks().filter( function ( c ) { return c.checked; } ).map( function ( c ) { return c.value; } );
			if ( ! ids.length ) { alert( 'Select at least one winner.' ); return; }
			if ( ! confirm( 'Email a prize link to ' + ids.length + ' winner(s)? This cannot be undone.' ) ) return;
			var resend = Array.prototype.slice.call( table.querySelectorAll( '.pf-ple-resend:checked' ) ).map( function ( c ) { return c.value; } );
			var done = 0, sent = 0, failed = 0, skipped = 0;
			btn.disabled = true;
			var leaving = function ( e ) { e.preventDefault(); e.returnValue = ''; };
			window.addEventListener( 'beforeunload', leaving );

			var next = function () {
				var chunk = ids.splice( 0, batch );
				if ( ! chunk.length ) {
					prog.textContent = 'Done — ' + sent + ' sent, ' + skipped + ' skipped, ' + failed + ' failed.';
					btn.disabled = false;
					window.removeEventListener( 'beforeunload', leaving );
					return;
				}
				chunk.forEach( function ( id ) { var r = row( id ); if ( r ) r.querySelector( '.pf-ple-status' ).textContent = 'Sending…'; } );
				var body = new FormData();
				body.append( 'action', 'pf_ple_send' );
				body.append( 'nonce', nonce );
				chunk.forEach( function ( id ) { body.append( 'ids[]', id ); } );
				resend.forEach( function ( id ) { body.append( 'resend[]', id ); } );
				fetch( ajax, { method: 'POST', credentials: 'same-origin', body: body } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( json ) {
						var results = ( json && json.success && json.data.results ) || {};
						chunk.forEach( function ( id ) {
							var res = results[ id ] || { status: 'failed', detail: 'No response — try again.' };
							var r = row( id );
							if ( r ) {
								var cell = r.querySelector( '.pf-ple-status' );
								cell.textContent = res.detail;
								cell.style.color = res.status === 'sent' ? '#008a20' : ( res.status === 'failed' ? '#d63638' : '#996800' );
								if ( res.status === 'sent' ) { r.dataset.sent = '1'; r.querySelector( '.pf-ple-pick' ).checked = false; }
							}
							if ( res.status === 'sent' ) sent++; else if ( res.status === 'failed' ) failed++; else skipped++;
						} );
					} )
					.catch( function () {
						chunk.forEach( function ( id ) { var r = row( id ); if ( r ) r.querySelector( '.pf-ple-status' ).textContent = 'Network error — try again.'; } );
						failed += chunk.length;
					} )
					.then( function () {
						done += chunk.length;
						prog.textContent = done + ' processed — ' + sent + ' sent, ' + skipped + ' skipped, ' + failed + ' failed…';
						var left = table.querySelectorAll( 'tr[data-sent="0"]' ).length;
						document.getElementById( 'pf-ple-not-sent' ).textContent = left;
						next();
					} );
			};
			next();
		} );
	} )();
	</script>
	<?php
}
