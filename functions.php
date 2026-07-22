<?php
/**
 * Astra Child Theme functions and definitions
 *
 * @link https://developer.wordpress.org/themes/basics/theme-functions/
 *
 * @package Astra Child
 * @since 1.0.0
 */

/**
 * Define Constants
 */
define( 'CHILD_THEME_ASTRA_CHILD_VERSION', '1.0.0' );

/**
 * Enqueue styles
 */
function child_enqueue_styles() {

	wp_enqueue_style( 'astra-child-theme-css', get_stylesheet_directory_uri() . '/style.css', array('astra-theme-css'), CHILD_THEME_ASTRA_CHILD_VERSION, 'all' );

}

add_action( 'wp_enqueue_scripts', 'child_enqueue_styles', 15 );

require_once get_theme_file_path( 'inc/brevo-freemius-settings.php' );

/**
 * Read a config value: wp-config constant first, then an optional wp_options fallback, then default.
 *
 * @param string      $const           Constant name to check first.
 * @param string|null $option_fallback Option key to fall back to (e.g. the theme's Brevo settings).
 * @param mixed       $default         Value if neither is set.
 * @return mixed
 */
function pd_fsw_cfg( $const, $option_fallback = null, $default = '' ) {
	if ( defined( $const ) && '' !== constant( $const ) && null !== constant( $const ) ) {
		return constant( $const );
	}
	if ( $option_fallback ) {
		$val = get_option( $option_fallback );
		if ( '' !== $val && false !== $val && null !== $val ) {
			return $val;
		}
	}
	return $default;
}

/**
 * Brevo list ID by role. Customizer → PureDevs Settings → Integrations, overridable by constant.
 *
 * @param string $role leads|free|trial|pro|suppressed
 * @return int 0 when unconfigured (callers skip rather than error).
 */
function pd_fsw_list( $role ) {
	$map = array(
		'leads'      => array( 'PD_BREVO_LIST_LEADS', 'pd_brevo_list_id' ),
		'free'       => array( 'PD_BREVO_LIST_FREE', 'pd_brevo_list_free' ),
		'trial'      => array( 'PD_BREVO_LIST_TRIAL', 'pd_brevo_list_trial' ),
		'pro'        => array( 'PD_BREVO_LIST_PRO', 'pd_brevo_list_pro' ),
		'suppressed' => array( 'PD_BREVO_LIST_SUPPRESSED', 'pd_brevo_list_suppressed' ),
	);
	if ( ! isset( $map[ $role ] ) ) {
		return 0;
	}
	return (int) pd_fsw_cfg( $map[ $role ][0], $map[ $role ][1], 0 );
}

/** Fully-qualified name of the idempotency / event-log table. */
function pd_fsw_table() {
	global $wpdb;
	return $wpdb->prefix . 'pd_fs_events';
}

/**
 * Create/upgrade the event table. Cheap option-gated check on load — the theme has no activation
 * hook we can rely on here, so we self-heal the schema when the stored version differs.
 */
function pd_fsw_maybe_install() {
	$current = '1';
	if ( get_option( 'pd_fsw_db_version' ) === $current ) {
		return;
	}
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = pd_fsw_table();
	$charset = $wpdb->get_charset_collate();
	// dbDelta is whitespace-sensitive: two spaces before PRIMARY KEY, one field per line.
	dbDelta(
		"CREATE TABLE $table (
			event_id VARCHAR(191) NOT NULL,
			event_type VARCHAR(100) DEFAULT '' NOT NULL,
			email VARCHAR(191) DEFAULT '' NOT NULL,
			status VARCHAR(20) DEFAULT '' NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (event_id)
		) $charset;"
	);
	update_option( 'pd_fsw_db_version', $current, false );
}
add_action( 'init', 'pd_fsw_maybe_install' );

/** True if we have already handled this Freemius event id (idempotency). */
function pd_fsw_already_processed( $event_id ) {
	global $wpdb;
	$table = pd_fsw_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
	return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $table WHERE event_id = %s", $event_id ) );
}

/** Record that an event id was handled, so duplicates are no-ops. */
function pd_fsw_mark_processed( $event_id, $type, $email, $status ) {
	global $wpdb;
	$wpdb->query(
		$wpdb->prepare(
			// INSERT IGNORE keeps a concurrent duplicate from erroring.
			'INSERT IGNORE INTO ' . pd_fsw_table() . ' (event_id, event_type, email, status, created_at) VALUES (%s, %s, %s, %s, %s)',
			$event_id,
			(string) $type,
			(string) $email,
			$status,
			current_time( 'mysql' )
		)
	);
}

/** Append a line to the debug log (only when WP_DEBUG is on). */
function pd_fsw_log( $msg ) {
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		error_log( '[pd-fs-webhook] ' . $msg );
	}
}

/**
 * Keep the last N raw payloads so the real Freemius field names can be confirmed against live
 * traffic (Setup v1 §4: "map from what Freemius actually sends you, not from memory").
 * Read them with: get_option( 'pd_fsw_recent_payloads' ). Non-autoloaded; trimmed to 20 × 8KB.
 */
function pd_fsw_capture_payload( $type, $raw ) {
	$recent   = get_option( 'pd_fsw_recent_payloads' );
	$recent   = is_array( $recent ) ? $recent : array();
	$recent[] = array(
		'at'   => current_time( 'mysql' ),
		'type' => (string) $type,
		'raw'  => substr( (string) $raw, 0, 8000 ),
	);
	update_option( 'pd_fsw_recent_payloads', array_slice( $recent, -20 ), false );
}

/* -------------------------------------------------------------------------
 * Brevo client — same wp_remote_* pattern as pd_brevo_add_contact() in
 * inc/forms.php. Hard failures throw so the caller returns HTTP 500 and
 * Freemius retries; a "contact not on list" removal is treated as non-fatal.
 * ---------------------------------------------------------------------- */

/**
 * Low-level Brevo v3 call.
 *
 * @return array{code:int,body:string}
 * @throws RuntimeException On transport failure.
 */
function pd_fsw_brevo( $method, $path, $body = null ) {
	$api_key = pd_fsw_cfg( 'PD_BREVO_API_KEY', 'pd_brevo_api_key' );
	if ( ! $api_key ) {
		throw new RuntimeException( 'Brevo API key not configured' );
	}
	$args = array(
		'method'  => $method,
		'timeout' => 15,
		'headers' => array(
			'api-key'      => $api_key,
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		),
	);
	if ( null !== $body ) {
		$args['body'] = wp_json_encode( $body );
	}
	$response = wp_remote_request( 'https://api.brevo.com/v3' . $path, $args );
	if ( is_wp_error( $response ) ) {
		throw new RuntimeException( 'Brevo transport error: ' . $response->get_error_message() );
	}
	return array(
		'code' => (int) wp_remote_retrieve_response_code( $response ),
		'body' => wp_remote_retrieve_body( $response ),
	);
}

/**
 * Fetch an existing Brevo contact.
 *
 * @return array|null Decoded contact, or null when Brevo has never seen this address (404).
 * @throws RuntimeException On a server-side failure (→ 500 → Freemius retries).
 */
function pd_fsw_get_contact( $email ) {
	$res = pd_fsw_brevo( 'GET', '/contacts/' . rawurlencode( $email ) );
	if ( 404 === $res['code'] ) {
		return null;
	}
	if ( 200 !== $res['code'] ) {
		throw new RuntimeException( "Brevo contact lookup failed ({$res['code']}): {$res['body']}" );
	}
	$data = json_decode( $res['body'], true );
	return is_array( $data ) ? $data : null;
}

/** Value of one attribute on a fetched contact, or '' when absent. */
function pd_fsw_contact_attr( $contact, $key ) {
	if ( ! is_array( $contact ) || empty( $contact['attributes'][ $key ] ) ) {
		return '';
	}
	return (string) $contact['attributes'][ $key ];
}

/**
 * The one state-sync primitive: write attributes, join lists, leave lists.
 *
 * Creation is the caller's decision (Setup v1 §4: only sync a contact once MARKETING_OPTIN=yes,
 * or the plan becomes trial or pro) — pass $may_create=false to make this update-only.
 *
 * @param string $email
 * @param array  $attributes   Brevo attribute => value. Empty values are dropped, so a missing
 *                             payload field never overwrites good data with a blank.
 * @param array  $add_lists    List IDs to join (0/empty entries skipped).
 * @param array  $remove_lists List IDs to leave (0/empty entries skipped).
 * @param bool   $may_create   False → skip entirely when the contact does not exist yet.
 * @param array|null|false $contact Already-fetched contact, to save a lookup. false = not fetched.
 * @return bool True when something was written.
 * @throws RuntimeException On a Brevo failure.
 */
function pd_fsw_sync( $email, array $attributes, array $add_lists = array(), array $remove_lists = array(), $may_create = false, $contact = false ) {
	if ( ! $may_create ) {
		if ( false === $contact ) {
			$contact = pd_fsw_get_contact( $email );
		}
		if ( null === $contact ) {
			pd_fsw_log( "SKIP not-a-synced-contact email=$email" );
			return false;
		}
	}

	$attributes = array_filter(
		$attributes,
		function ( $v ) {
			return '' !== $v && null !== $v;
		}
	);
	$add_lists    = array_values( array_filter( array_map( 'intval', $add_lists ) ) );
	$remove_lists = array_values( array_filter( array_map( 'intval', $remove_lists ) ) );
	// Never remove and add the same list in one call — the add wins.
	$remove_lists = array_values( array_diff( $remove_lists, $add_lists ) );

	if ( $attributes || $add_lists ) {
		$body = array(
			'email'         => $email,
			'updateEnabled' => true, // Idempotent: create or update, never a duplicate error.
		);
		if ( $attributes ) {
			$body['attributes'] = $attributes;
		}
		if ( $add_lists ) {
			$body['listIds'] = $add_lists;
		}
		$res = pd_fsw_brevo( 'POST', '/contacts', $body );
		if ( ! in_array( $res['code'], array( 200, 201, 204 ), true ) ) {
			throw new RuntimeException( "Brevo upsert failed ({$res['code']}): {$res['body']}" );
		}
	}

	foreach ( $remove_lists as $list_id ) {
		$res = pd_fsw_brevo( 'POST', "/contacts/lists/$list_id/contacts/remove", array( 'emails' => array( $email ) ) );
		// 4xx here just means "already off that list" — only a server error is worth a retry.
		if ( $res['code'] >= 500 ) {
			throw new RuntimeException( "Brevo remove from list $list_id failed ({$res['code']}): {$res['body']}" );
		}
	}

	return true;
}

/* -------------------------------------------------------------------------
 * Payload extractors.
 *
 * Every one returns '' when the field is absent, so pd_fsw_sync() drops it rather than
 * writing a guess. Field names are best-effort across Freemius payload shapes — confirm
 * them against real events (get_option 'pd_fsw_recent_payloads') before trusting the map.
 * ---------------------------------------------------------------------- */

/** Sub-object from the event envelope: user | install | license | subscription | plan. */
function pd_fsw_obj( array $event, $key ) {
	return isset( $event['objects'][ $key ] ) && is_array( $event['objects'][ $key ] ) ? $event['objects'][ $key ] : array();
}

/** Freemius user ID → FS_USER_ID (number). */
function pd_fsw_user_id( array $event ) {
	$user = pd_fsw_obj( $event, 'user' );
	if ( ! empty( $user['id'] ) ) {
		return (int) $user['id'];
	}
	$install = pd_fsw_obj( $event, 'install' );
	return ! empty( $install['user_id'] ) ? (int) $install['user_id'] : '';
}

/** Store domain → SITE_URL (text). */
function pd_fsw_site_url( array $event ) {
	$install = pd_fsw_obj( $event, 'install' );
	foreach ( array( 'url', 'site_url', 'domain' ) as $field ) {
		if ( ! empty( $install[ $field ] ) ) {
			return esc_url_raw( (string) $install[ $field ] );
		}
	}
	return '';
}

/**
 * Marketing opt-in → MARKETING_OPTIN: 'yes' | 'no' | ''.
 *
 * Returns '' (not 'no') when the payload carries no opt-in field at all, so an unrelated event
 * can never silently downgrade a real 'yes'. Consent is never assumed.
 */
function pd_fsw_optin( array $event ) {
	$user = pd_fsw_obj( $event, 'user' );
	foreach ( array( 'is_marketing_allowed', 'marketing_opt_in', 'is_opted_in' ) as $field ) {
		if ( isset( $user[ $field ] ) && null !== $user[ $field ] ) {
			return filter_var( $user[ $field ], FILTER_VALIDATE_BOOLEAN ) ? 'yes' : 'no';
		}
	}
	return '';
}

/**
 * Normalise a Freemius timestamp to the Y-m-d Brevo date attributes expect.
 *
 * Freemius sends UTC. A bare "Y-m-d H:i:s" carries no zone, so strtotime() would read it in the
 * server's timezone and gmdate() would then shift it — a whole day off for anything near midnight,
 * which would land the "your trial ends tomorrow" mail on the wrong date. Pin those to UTC; strings
 * that already carry a zone (…Z, +02:00) are left for strtotime() to parse as-is.
 */
function pd_fsw_date( $value ) {
	if ( empty( $value ) ) {
		return '';
	}
	if ( is_numeric( $value ) ) {
		$ts = (int) $value;
	} else {
		$value = trim( (string) $value );
		$bare  = (bool) preg_match( '/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/', $value );
		$ts    = strtotime( $bare ? $value . ' UTC' : $value );
	}
	return $ts ? gmdate( 'Y-m-d', $ts ) : '';
}

/** First non-empty $fields hit across $objects, normalised to Y-m-d. '' when none match. */
function pd_fsw_first_date( array $objects, array $fields ) {
	foreach ( $fields as $field ) {
		foreach ( $objects as $obj ) {
			if ( ! empty( $obj[ $field ] ) ) {
				return pd_fsw_date( $obj[ $field ] );
			}
		}
	}
	return '';
}

/**
 * TRIAL_START / TRIAL_END off the license object, falling back to the install object — an
 * install.trial.* event carries the dates there, with no license object at all.
 *
 * Read from the payload only — never derived from an assumed 14/30-day trial length.
 * Real install.trial.started payloads (see pd_fsw_recent_payloads) carry trial_ends but no
 * trial_starts; the event envelope's own `created` IS the trial start there. Never fall back
 * to install.created — that is the install date, days earlier on a free→trial upgrade.
 *
 * @return array{0:string,1:string} [start, end], either may be ''.
 */
function pd_fsw_trial_dates( array $event ) {
	$objects = array( pd_fsw_obj( $event, 'license' ), pd_fsw_obj( $event, 'install' ) );
	$start   = pd_fsw_first_date( $objects, array( 'trial_starts' ) );
	if ( '' === $start && ! empty( $event['created'] ) ) {
		$start = pd_fsw_date( $event['created'] );
	}
	return array(
		$start,
		pd_fsw_first_date( $objects, array( 'trial_ends', 'expiration' ) ),
	);
}

/**
 * Detect whether an event is about a trial.
 *
 * @param array  $event Decoded envelope.
 * @param string $type  Event type. For install.trial.* the name IS the authority — no payload
 *                      sniffing needed, and none is reliable (those carry no license object).
 */
function pd_fsw_is_trial( array $event, $type = '' ) {
	if ( 0 === strpos( (string) $type, 'install.trial.' ) ) {
		return true;
	}
	foreach ( array( 'license', 'install' ) as $key ) {
		$obj = pd_fsw_obj( $event, $key );
		if ( isset( $obj['is_trial'] ) ) {
			return (bool) $obj['is_trial'];
		}
		if ( array_key_exists( 'trial_ends', $obj ) ) {
			return ! empty( $obj['trial_ends'] );
		}
	}
	if ( isset( $event['data'] ) && 'trial' === $event['data'] ) {
		return true;
	}
	return false;
}

/**
 * SOURCE is first-touch only (§3) — 'freemius' is written solely when we are creating the contact,
 * so a lead-magnet subscriber who later installs keeps SOURCE=lead_magnet.
 *
 * @param array|null $contact Result of pd_fsw_get_contact().
 * @return array Attribute fragment to merge (empty when the contact already exists).
 */
function pd_fsw_source_attr( $contact ) {
	return ( null === $contact ) ? array( 'SOURCE' => 'freemius' ) : array();
}

/** Comma-separated config value → array of trimmed event names. */
function pd_fsw_types( $const, $default ) {
	return array_filter( array_map( 'trim', explode( ',', (string) pd_fsw_cfg( $const, null, $default ) ) ) );
}

/* -------------------------------------------------------------------------
 * Routing — one branch per row of Setup v1 §4.
 *
 * NOTE: the webhook never writes ONBOARDED (owned by the Brevo automations' last step) or
 * PERSONAL_HOLD (set by hand before personal outreach). Don't add them here.
 * ---------------------------------------------------------------------- */

/**
 * Route one event to Brevo actions.
 *
 * @return string processed | ignored | skipped. Throws RuntimeException on a Brevo failure (→ HTTP 500).
 */
function pd_fsw_route_event( $type, $email, array $event ) {
	if ( ! $email ) {
		return 'ignored'; // Nothing to sync without an email.
	}

	$install_type = pd_fsw_types( 'PD_FS_INSTALL_EVENTS', 'install.installed' );
	$uninstall    = pd_fsw_types( 'PD_FS_UNINSTALL_EVENTS', 'install.uninstalled,install.deactivated' );
	$trial_types  = pd_fsw_types( 'PD_FS_TRIAL_EVENT_TYPE', 'install.trial.started,license.created,subscription.created' );
	// license.created without a trial flag covers dashboard-issued/gifted licenses, which fire no
	// payment event; for a normal purchase the extra sync is idempotent (same end state).
	$paid_types   = pd_fsw_types( 'PD_FS_PAID_EVENT_TYPES', 'subscription.created,payment.created,license.created' );
	// install.trial.cancelled belongs here, not with $cancelled: both end at PLAN=free, but the
	// cancel branch also strips Pro — wrong for someone who was only ever on a trial.
	$expired      = pd_fsw_types( 'PD_FS_TRIAL_EXPIRED_EVENTS', 'install.trial.expired,install.trial.cancelled,license.expired' );
	$extended     = pd_fsw_types( 'PD_FS_TRIAL_EXTENDED_EVENTS', 'install.trial.extended' );
	$cancelled    = pd_fsw_types( 'PD_FS_CANCEL_EVENT_TYPES', 'license.cancelled,subscription.cancelled,payment.refund' );
	$opted_in     = (string) pd_fsw_cfg( 'PD_FS_OPTED_IN_EVENT', null, 'user.marketing.opted_in' );
	$opted_out    = (string) pd_fsw_cfg( 'PD_FS_OPTED_OUT_EVENT', null, 'user.marketing.opted_out' );

	$is_trial = pd_fsw_is_trial( $event, $type );
	$optin    = pd_fsw_optin( $event );

	// --- Marketing opt-in / opt-out → flip the attribute only (gates the newsletter segment).
	if ( $type === $opted_in ) {
		// Opting in is itself grounds to create the contact (§4 creation rule).
		$contact = pd_fsw_get_contact( $email );
		pd_fsw_sync( $email, array_merge( array( 'MARKETING_OPTIN' => 'yes' ), pd_fsw_source_attr( $contact ) ), array(), array(), true, $contact );
		return 'processed';
	}
	if ( $type === $opted_out ) {
		pd_fsw_sync( $email, array( 'MARKETING_OPTIN' => 'no' ), array(), array(), false );
		return 'processed';
	}

	// --- Converted to paid (subscription OR one-time/lifetime — never rely on subscription.created alone).
	if ( in_array( $type, $paid_types, true ) && ! $is_trial ) {
		$contact = pd_fsw_get_contact( $email );
		pd_fsw_sync(
			$email,
			array_merge(
				array( 'PLAN' => 'pro', 'INSTALL_STATUS' => 'active', 'MARKETING_OPTIN' => $optin, 'FS_USER_ID' => pd_fsw_user_id( $event ), 'SITE_URL' => pd_fsw_site_url( $event ) ),
				pd_fsw_source_attr( $contact )
			),
			array( pd_fsw_list( 'pro' ) ),
			array( pd_fsw_list( 'trial' ), pd_fsw_list( 'free' ), pd_fsw_list( 'suppressed' ) ),
			true,
			$contact
		);
		return 'processed';
	}

	// --- Trial started → Trial list, off Free, regardless of opt-in (§4: "regardless of opt-in").
	if ( in_array( $type, $trial_types, true ) && $is_trial ) {
		list( $trial_start, $trial_end ) = pd_fsw_trial_dates( $event );
		$contact = pd_fsw_get_contact( $email );
		pd_fsw_sync(
			$email,
			array_merge(
				array(
					'PLAN'            => 'trial',
					'INSTALL_STATUS'  => 'active',
					'TRIAL_START'     => $trial_start,
					'TRIAL_END'       => $trial_end,
					'MARKETING_OPTIN' => $optin,
					'FS_USER_ID'      => pd_fsw_user_id( $event ),
					'SITE_URL'        => pd_fsw_site_url( $event ),
				),
				pd_fsw_source_attr( $contact )
			),
			array( pd_fsw_list( 'trial' ) ),
			array( pd_fsw_list( 'free' ), pd_fsw_list( 'suppressed' ) ),
			true,
			$contact
		);
		return 'processed';
	}

	// --- Trial extended → refresh TRIAL_END only. The A2 automation's waits are date-driven, so a
	//     stale TRIAL_END would fire the "your trial ends tomorrow" mail on the wrong day.
	//     TRIAL_START is deliberately untouched: an extension event's timestamp is not the trial
	//     start, and pd_fsw_sync() drops what we don't send. Update-only and list-neutral: they
	//     are already on Trial, and this alone never justifies storing someone we don't have.
	if ( in_array( $type, $extended, true ) ) {
		list( , $trial_end ) = pd_fsw_trial_dates( $event );
		$done = pd_fsw_sync( $email, array( 'TRIAL_END' => $trial_end ), array(), array(), false );
		return $done ? 'processed' : 'skipped';
	}

	// --- Trial expired unconverted, or a licence cancelled/refunded → back to free.
	//     Update-only: someone who was never synced stays unsynced.
	if ( in_array( $type, $expired, true ) || in_array( $type, $cancelled, true ) ) {
		$contact = pd_fsw_get_contact( $email );
		if ( null === $contact ) {
			return 'skipped';
		}
		$known_optin = $optin ? $optin : pd_fsw_contact_attr( $contact, 'MARKETING_OPTIN' );
		$add         = ( 'yes' === $known_optin ) ? array( pd_fsw_list( 'free' ) ) : array();
		// Strip Pro on cancel/refund, and also when a NON-trial license lapses (license.expired
		// without a trial flag = a paid annual running out — churn, so off the Customers list).
		// A trial-flagged expiry leaves Pro alone: an existing Pro customer whose separate trial
		// ends must keep their membership.
		$remove      = ( in_array( $type, $cancelled, true ) || ! $is_trial )
			? array( pd_fsw_list( 'pro' ), pd_fsw_list( 'trial' ) )
			: array( pd_fsw_list( 'trial' ) );
		pd_fsw_sync( $email, array( 'PLAN' => 'free', 'MARKETING_OPTIN' => $optin ), $add, $remove, false, $contact );
		return 'processed';
	}

	// --- Uninstall → flag it; optionally park them on Suppressed. Never creates a contact.
	if ( in_array( $type, $uninstall, true ) ) {
		$suppressed = pd_fsw_list( 'suppressed' );
		$done       = pd_fsw_sync( $email, array( 'INSTALL_STATUS' => 'uninstalled' ), $suppressed ? array( $suppressed ) : array(), array(), false );
		return $done ? 'processed' : 'skipped';
	}

	// --- Install / reinstall. Only syncs a free user who actually consented (§4 creation rule).
	if ( in_array( $type, $install_type, true ) ) {
		$contact  = pd_fsw_get_contact( $email );
		$is_known = ( null !== $contact );
		if ( ! $is_known && 'yes' !== $optin ) {
			return 'skipped'; // Data minimisation: free + no consent is never stored.
		}
		$plan = pd_fsw_contact_attr( $contact, 'PLAN' );
		$attr = array(
			'INSTALL_STATUS'  => 'active',
			'MARKETING_OPTIN' => $optin,
			'FS_USER_ID'      => pd_fsw_user_id( $event ),
			'SITE_URL'        => pd_fsw_site_url( $event ),
		);
		// Don't demote a trial/pro contact to free on a reinstall.
		if ( ! in_array( $plan, array( 'trial', 'pro' ), true ) ) {
			$attr['PLAN'] = 'free';
		}
		// SOURCE is first-touch only (§3) — write it solely when we are creating the contact.
		if ( ! $is_known ) {
			$attr['SOURCE'] = 'freemius';
		}
		$add    = ( 'yes' === $optin && ! in_array( $plan, array( 'trial', 'pro' ), true ) ) ? array( pd_fsw_list( 'free' ) ) : array();
		$remove = array( pd_fsw_list( 'suppressed' ) ); // Reinstall un-suppresses.
		pd_fsw_sync( $email, $attr, $add, $remove, true, $contact );
		return 'processed';
	}

	return 'ignored'; // Subscribed-to-but-unhandled type: mark handled so Freemius stops retrying.
}

/* -------------------------------------------------------------------------
 * REST endpoint
 * ---------------------------------------------------------------------- */

add_action( 'rest_api_init', function () {
	register_rest_route( 'puredevs/v1', '/freemius', array(
		'methods'             => 'POST',
		'callback'            => 'pd_fsw_handle',
		'permission_callback' => 'pd_fsw_authorize',
	) );
} );

/**
 * permission_callback — the security gate. URL token (cheap first check) + HMAC-SHA256 on the RAW
 * body against the Freemius product secret key (constant-time). Runs before the callback.
 */
function pd_fsw_authorize( WP_REST_Request $request ) {
	// 1) URL token.
	$token = pd_fsw_cfg( 'PD_FS_URL_TOKEN', 'pd_fs_url_token' );
	if ( ! $token || ! hash_equals( (string) $token, (string) $request->get_param( 'token' ) ) ) {
		pd_fsw_log( 'REJECTED bad token' );
		return new WP_Error( 'pd_fsw_bad_token', 'bad token', array( 'status' => 401 ) );
	}

	// 2) HMAC signature over the exact raw body.
	$secret = pd_fsw_cfg( 'PD_FS_SECRET_KEY', 'pd_fs_secret_key' );
	if ( ! $secret ) {
		pd_fsw_log( 'REJECTED secret key not configured' );
		return new WP_Error( 'pd_fsw_no_secret', 'not configured', array( 'status' => 500 ) );
	}
	$expected  = hash_hmac( 'sha256', $request->get_body(), $secret );
	$signature = (string) $request->get_header( 'x_signature' ); // WP normalises "X-Signature".
	if ( ! hash_equals( $expected, $signature ) ) {
		pd_fsw_log( 'REJECTED bad signature' );
		return new WP_Error( 'pd_fsw_bad_signature', 'invalid signature', array( 'status' => 401 ) );
	}
	return true;
}

/**
 * callback — decode, dedupe, route. 200 on handled/ignored/duplicate; 500 on a genuine Brevo
 * failure (unmarked, so Freemius retries — or you re-send the event from the dashboard).
 */
function pd_fsw_handle( WP_REST_Request $request ) {
	$raw   = $request->get_body();
	$event = json_decode( $raw, true );
	if ( ! is_array( $event ) ) {
		return new WP_REST_Response( 'bad json', 400 );
	}
	$type  = isset( $event['type'] ) ? (string) $event['type'] : '';
	$id    = isset( $event['id'] ) ? (string) $event['id'] : '';
	$email = isset( $event['objects']['user']['email'] ) ? sanitize_email( $event['objects']['user']['email'] ) : '';

	if ( '' === $id ) {
		return new WP_REST_Response( 'no event id', 400 );
	}

	// Idempotency.
	if ( pd_fsw_already_processed( $id ) ) {
		pd_fsw_log( "DUPLICATE ignored id=$id type=$type" );
		return new WP_REST_Response( 'duplicate', 200 );
	}

	pd_fsw_capture_payload( $type, $raw );

	try {
		$status = pd_fsw_route_event( $type, $email, $event );
		pd_fsw_mark_processed( $id, $type, $email, $status );
		pd_fsw_log( "OK id=$id type=$type email=$email status=$status" );
		return new WP_REST_Response( 'ok', 200 );
	} catch ( Throwable $e ) {
		// Do NOT mark processed — let Freemius retry (or re-send from the dashboard) later.
		pd_fsw_log( "ERROR id=$id type=$type email=$email :: " . $e->getMessage() );
		return new WP_REST_Response( 'error', 500 );
	}
}
/*
function my_custom_empty_table_function() {
    global $wpdb;

    // Replace with your actual table name
    $table_name = $wpdb->prefix . 'pd_fs_events'; 

    // Execute the truncate query securely
    $wpdb->query("TRUNCATE TABLE $table_name");
}
// Hook this to an action so it runs (e.g., on admin initialization)
// WARNING: Remove or comment out this hook after it runs once!
add_action('admin_init', 'my_custom_empty_table_function');
*/
