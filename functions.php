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
 * Brevo list ID by role. Settings → Brevo & Freemius, overridable by constant.
 *
 * free, trial and pro are Customer History's lists; trial_wb and pro_wb are Win-Back's;
 * uninstalled is shared (every Brevo track exits on it).
 *
 * @param string $role leads|free|trial|pro|trial_wb|pro_wb|uninstalled
 * @return int 0 when unconfigured (callers skip rather than error).
 */
function pd_fsw_list( $role ) {
	$map = array(
		'leads'       => array( 'PD_BREVO_LIST_LEADS', 'pd_brevo_list_id' ),
		'free'        => array( 'PD_BREVO_LIST_FREE', 'pd_brevo_list_free' ),
		'trial'       => array( 'PD_BREVO_LIST_TRIAL', 'pd_brevo_list_trial' ),
		'pro'         => array( 'PD_BREVO_LIST_PRO', 'pd_brevo_list_pro' ),
		'trial_wb'    => array( 'PD_BREVO_LIST_TRIAL_WB', 'pd_brevo_list_trial_wb' ),
		'pro_wb'      => array( 'PD_BREVO_LIST_PRO_WB', 'pd_brevo_list_pro_wb' ),
		'uninstalled' => array( 'PD_BREVO_LIST_UNINSTALLED', 'pd_brevo_list_uninstalled' ),
	);
	if ( ! isset( $map[ $role ] ) ) {
		return 0;
	}
	return (int) pd_fsw_cfg( $map[ $role ][0], $map[ $role ][1], 0 );
}

/**
 * The Freemius products this endpoint accepts. Each one signs its events with its own secret key.
 *
 * 'ch' = Customer History (Pro), 'wb' = Win-Back. The key is what the webhook writes to Brevo's
 * PRODUCT attribute.
 *
 * @return array<string,array{id:string,secret:string}>
 */
function pd_fsw_products() {
	return array(
		'ch' => array(
			'id'     => (string) pd_fsw_cfg( 'PD_FS_PRODUCT_ID_CH', null, '7511' ),
			'secret' => (string) pd_fsw_cfg( 'PD_FS_SECRET_KEY', 'pd_fs_secret_key' ),
		),
		'wb' => array(
			'id'     => (string) pd_fsw_cfg( 'PD_FS_PRODUCT_ID_WB', null, '45267' ),
			'secret' => (string) pd_fsw_cfg( 'PD_FS_SECRET_KEY_WB', 'pd_fs_secret_key_wb' ),
		),
	);
}

/**
 * Which product sent this body: the one named by the envelope's plugin_id, checked against THAT
 * product's secret only, so a body signed with one product's key can never pass as the other's.
 * A body without plugin_id (never seen from Freemius) is tried against every configured secret.
 *
 * @param string $raw       Exact raw request body.
 * @param string $signature X-Signature header.
 * @return string|WP_Error Product key ('ch' | 'wb'), or the error to answer with.
 */
function pd_fsw_verify_product( $raw, $signature ) {
	$products  = pd_fsw_products();
	$event     = json_decode( (string) $raw, true );
	$plugin_id = ( is_array( $event ) && isset( $event['plugin_id'] ) ) ? (string) $event['plugin_id'] : '';

	if ( '' !== $plugin_id ) {
		$named = array();
		foreach ( $products as $key => $product ) {
			if ( $product['id'] === $plugin_id ) {
				$named[ $key ] = $product;
			}
		}
		if ( ! $named ) {
			return new WP_Error( 'pd_fsw_unknown_product', 'unknown product', array( 'status' => 401 ) );
		}
		$products = $named;
	}

	$candidates = array_filter(
		$products,
		function ( $product ) {
			return '' !== $product['secret'];
		}
	);
	if ( ! $candidates ) {
		// A known product whose secret is not set yet: 500, so Freemius retries once it is.
		return new WP_Error( 'pd_fsw_no_secret', 'not configured', array( 'status' => 500 ) );
	}

	foreach ( $candidates as $key => $product ) {
		if ( hash_equals( hash_hmac( 'sha256', (string) $raw, $product['secret'] ), (string) $signature ) ) {
			return $key;
		}
	}
	return new WP_Error( 'pd_fsw_bad_signature', 'invalid signature', array( 'status' => 401 ) );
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

/**
 * Value of one attribute on a fetched contact, or '' when absent.
 *
 * Brevo returns a category attribute (PLAN, INSTALL_STATUS, MARKETING_OPTIN, SOURCE) as its
 * numeric option value, not the label written — so it is mapped back to the label here, or a
 * check such as "PLAN is trial" never matches.
 */
function pd_fsw_contact_attr( $contact, $key ) {
	if ( ! is_array( $contact ) || empty( $contact['attributes'][ $key ] ) ) {
		return '';
	}
	$value = (string) $contact['attributes'][ $key ];
	if ( is_numeric( $value ) ) {
		$labels = pd_fsw_category_labels( $key );
		if ( isset( $labels[ (int) $value ] ) ) {
			return $labels[ (int) $value ];
		}
	}
	return $value;
}

/**
 * Brevo's category options for one attribute: option value => label. Read once from
 * GET /contacts/attributes and kept for 12 hours.
 *
 * @return array<int,string>
 * @throws RuntimeException When Brevo cannot be read (→ 500 → Freemius retries).
 */
function pd_fsw_category_labels( $key ) {
	$map = get_transient( 'pd_fsw_category_labels' );
	if ( ! is_array( $map ) ) {
		$res = pd_fsw_brevo( 'GET', '/contacts/attributes' );
		if ( 200 !== $res['code'] ) {
			throw new RuntimeException( "Brevo attribute definitions failed ({$res['code']}): {$res['body']}" );
		}
		$data = json_decode( $res['body'], true );
		$map  = array();
		foreach ( ( is_array( $data ) && isset( $data['attributes'] ) ) ? $data['attributes'] : array() as $attr ) {
			if ( empty( $attr['name'] ) || empty( $attr['enumeration'] ) || ! is_array( $attr['enumeration'] ) ) {
				continue;
			}
			foreach ( $attr['enumeration'] as $option ) {
				if ( isset( $option['value'], $option['label'] ) ) {
					$map[ strtoupper( $attr['name'] ) ][ (int) $option['value'] ] = (string) $option['label'];
				}
			}
		}
		set_transient( 'pd_fsw_category_labels', $map, 12 * HOUR_IN_SECONDS );
	}
	$key = strtoupper( (string) $key );
	return isset( $map[ $key ] ) ? $map[ $key ] : array();
}

/**
 * The one state-sync primitive: write attributes, join lists.
 *
 * ADD-ONLY (guide C4, Lifecycle Emails v2 "How Brevo picks the track"): the webhook never takes a
 * contact off a list. Brevo's automations do all removing, branching and exiting, and their exit
 * guards rely on a contact staying on every list it has joined. There is deliberately no "leave
 * lists" parameter.
 *
 * Creation is the caller's decision (Setup v1 §4: only sync a contact once MARKETING_OPTIN=yes,
 * or the plan becomes trial or pro) — pass $may_create=false to make this update-only.
 *
 * @param string $email
 * @param array  $attributes   Brevo attribute => value. Empty values are dropped, so a missing
 *                             payload field never overwrites good data with a blank.
 * @param array  $add_lists    List IDs to join (0/empty entries skipped).
 * @param bool   $may_create   False → skip entirely when the contact does not exist yet.
 * @param array|null|false $contact Already-fetched contact, to save a lookup. false = not fetched.
 * @return bool True when something was written.
 * @throws RuntimeException On a Brevo failure.
 */
function pd_fsw_sync( $email, array $attributes, array $add_lists = array(), $may_create = false, $contact = false ) {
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
	$add_lists = array_values( array_unique( array_filter( array_map( 'intval', $add_lists ) ) ) );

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
 * The envelope's `data` is read last: a website trial (user.trial.started) has no install yet,
 * and its exact shape is to be confirmed against the first real one.
 *
 * @return array{0:string,1:string} [start, end], either may be ''.
 */
function pd_fsw_trial_dates( array $event ) {
	$data    = ( isset( $event['data'] ) && is_array( $event['data'] ) ) ? $event['data'] : array();
	$objects = array( pd_fsw_obj( $event, 'license' ), pd_fsw_obj( $event, 'install' ), $data );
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
 * @param string $type  Event type. For install.trial.* and user.trial.* the name IS the
 *                      authority — no payload sniffing needed, and none is reliable (those carry
 *                      no license object).
 */
function pd_fsw_is_trial( array $event, $type = '' ) {
	if ( false !== strpos( (string) $type, '.trial.' ) ) {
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

/**
 * TRIAL_SOURCE (guide C4): 'web' for a trial started on the website (user.trial.*), 'plugin' for
 * one started in wp-admin (install.trial.*), '' (not written) when the event name does not say.
 */
function pd_fsw_trial_source( $type ) {
	if ( 0 === strpos( (string) $type, 'user.trial.' ) ) {
		return 'web';
	}
	if ( 0 === strpos( (string) $type, 'install.trial.' ) ) {
		return 'plugin';
	}
	return '';
}

/**
 * FIRSTNAME from the Freemius user, only when the contact has none yet — the emails greet by it
 * ("Hi there" without it), and a name someone typed elsewhere is never replaced.
 *
 * @param array|null $contact Result of pd_fsw_get_contact().
 */
function pd_fsw_first_name_attr( $contact, array $event ) {
	if ( '' !== pd_fsw_contact_attr( $contact, 'FIRSTNAME' ) ) {
		return array();
	}
	$user = pd_fsw_obj( $event, 'user' );
	return empty( $user['first'] ) ? array() : array( 'FIRSTNAME' => sanitize_text_field( (string) $user['first'] ) );
}

/**
 * PRODUCT ('ch' | 'wb'), written whenever the webhook may add a contact. 'wb' is never
 * overwritten by 'ch': Win-Back needs Customer History Pro, so a Win-Back store has both, and it
 * came for Win-Back (its track B replaces C).
 *
 * @param array|null $contact Result of pd_fsw_get_contact().
 */
function pd_fsw_product_attr( $contact, $product ) {
	if ( 'ch' === $product && 'wb' === pd_fsw_contact_attr( $contact, 'PRODUCT' ) ) {
		return array();
	}
	return array( 'PRODUCT' => $product );
}

/** Comma-separated config value → array of trimmed event names. */
function pd_fsw_types( $const, $default ) {
	return array_filter( array_map( 'trim', explode( ',', (string) pd_fsw_cfg( $const, null, $default ) ) ) );
}

/* -------------------------------------------------------------------------
 * Routing — one branch per row of Setup v1 §4, for two products.
 *
 * ADD-ONLY: a branch joins lists and writes attributes; it never takes a contact off a list
 * (guide C4). Brevo's automations do all removing and exiting.
 *
 * Lists by product:          Customer History ('ch')    Win-Back ('wb')
 *   trial started             Trial — Active (trial)     Trial — Win-Back (trial_wb)
 *   paid                      Customers — Pro (pro)      Customers — Win-Back (pro_wb)
 *   free install, opted in    Free — Opted In (free)     — (Win-Back has no free plan)
 *   uninstalled               Uninstalled (uninstalled), either product
 *
 * PLAN and CH_TRIAL_END describe Customer History only; a Win-Back event never writes them.
 *
 * NOTE: the webhook never writes ONBOARDED (owned by the Brevo automations' last step),
 * PERSONAL_HOLD (set by hand before personal outreach) or OPTED_IN (set by Brevo at trial entry,
 * from FS_MARKETING — guide G2 d). Don't add them here.
 * ---------------------------------------------------------------------- */

/**
 * Route one event to Brevo actions.
 *
 * @param string $type    Freemius event type.
 * @param string $email   The user's email.
 * @param array  $event   Decoded envelope.
 * @param string $product 'ch' | 'wb', from pd_fsw_verify_product().
 * @return string processed | ignored | skipped. Throws RuntimeException on a Brevo failure (→ HTTP 500).
 */
function pd_fsw_route_event( $type, $email, array $event, $product = 'ch' ) {
	if ( ! $email ) {
		return 'ignored'; // Nothing to sync without an email.
	}
	$is_wb = ( 'wb' === $product );

	$install_type = pd_fsw_types( 'PD_FS_INSTALL_EVENTS', 'install.installed' );
	// Uninstall only: a deactivation is not a removal, and joining Uninstalled ends every track.
	$uninstall    = pd_fsw_types( 'PD_FS_UNINSTALL_EVENTS', 'install.uninstalled' );
	// user.trial.started = a trial started on the website (no install yet); install.trial.started =
	// one started inside the plugin.
	$trial_types  = pd_fsw_types( 'PD_FS_TRIAL_EVENT_TYPE', 'install.trial.started,user.trial.started,license.created,subscription.created' );
	// license.created without a trial flag covers dashboard-issued/gifted licenses, which fire no
	// payment event; for a normal purchase the extra sync is idempotent (same end state).
	$paid_types   = pd_fsw_types( 'PD_FS_PAID_EVENT_TYPES', 'subscription.created,payment.created,license.created' );
	$expired      = pd_fsw_types( 'PD_FS_TRIAL_EXPIRED_EVENTS', 'install.trial.expired,install.trial.cancelled,license.expired' );
	$extended     = pd_fsw_types( 'PD_FS_TRIAL_EXTENDED_EVENTS', 'install.trial.extended' );
	$cancelled    = pd_fsw_types( 'PD_FS_CANCEL_EVENT_TYPES', 'license.cancelled,subscription.cancelled,payment.refund' );
	$opted_in     = (string) pd_fsw_cfg( 'PD_FS_OPTED_IN_EVENT', null, 'user.marketing.opted_in' );
	$opted_out    = (string) pd_fsw_cfg( 'PD_FS_OPTED_OUT_EVENT', null, 'user.marketing.opted_out' );

	$is_trial = pd_fsw_is_trial( $event, $type );
	$optin    = pd_fsw_optin( $event );
	$contact  = pd_fsw_get_contact( $email ); // One lookup per event; null = not in Brevo yet.

	// Consent, written to both names: MARKETING_OPTIN (the newsletter segment) and FS_MARKETING
	// (guide C4/G2 d: Brevo derives OPTED_IN from it at trial entry). '' when the payload is silent.
	$consent = array( 'MARKETING_OPTIN' => $optin, 'FS_MARKETING' => $optin );
	// Who and where, plus what is written when the webhook may add the contact.
	$adds    = array_merge(
		array( 'FS_USER_ID' => pd_fsw_user_id( $event ), 'SITE_URL' => pd_fsw_site_url( $event ) ),
		pd_fsw_product_attr( $contact, $product ),
		pd_fsw_source_attr( $contact ),
		pd_fsw_first_name_attr( $contact, $event )
	);
	// INSTALL_STATUS=active only when the event is about an install (a website trial or purchase
	// can come before the plugin is installed).
	$active  = pd_fsw_obj( $event, 'install' ) ? array( 'INSTALL_STATUS' => 'active' ) : array();

	// --- Marketing opt-in / opt-out → flip the consent attributes only.
	if ( $type === $opted_in ) {
		// Opting in is itself grounds to create the contact (§4 creation rule).
		pd_fsw_sync( $email, array_merge( $consent, array( 'MARKETING_OPTIN' => 'yes', 'FS_MARKETING' => 'yes' ), $adds ), array(), true, $contact );
		return 'processed';
	}
	if ( $type === $opted_out ) {
		$done = pd_fsw_sync( $email, array( 'MARKETING_OPTIN' => 'no', 'FS_MARKETING' => 'no' ), array(), false, $contact );
		return $done ? 'processed' : 'skipped';
	}

	// --- Converted to paid (subscription OR one-time/lifetime — never rely on subscription.created alone).
	if ( in_array( $type, $paid_types, true ) && ! $is_trial ) {
		pd_fsw_sync(
			$email,
			array_merge( $consent, $adds, $active, $is_wb ? array() : array( 'PLAN' => 'pro' ) ),
			array( pd_fsw_list( $is_wb ? 'pro_wb' : 'pro' ) ),
			true,
			$contact
		);
		return 'processed';
	}

	// --- Trial started (in the plugin or on the website) → the product's trial list, regardless
	//     of opt-in (§4). Customer History's trial end also goes to CH_TRIAL_END, which Win-Back's
	//     track reads for email B4 — so a later Win-Back trial cannot overwrite it.
	if ( in_array( $type, $trial_types, true ) && $is_trial ) {
		list( $trial_start, $trial_end ) = pd_fsw_trial_dates( $event );
		$attr = array(
			'TRIAL_START'  => $trial_start,
			'TRIAL_END'    => $trial_end,
			'TRIAL_SOURCE' => pd_fsw_trial_source( $type ),
		);
		if ( ! $is_wb ) {
			$attr['PLAN']         = 'trial';
			$attr['CH_TRIAL_END'] = $trial_end;
		}
		pd_fsw_sync(
			$email,
			array_merge( $consent, $adds, $active, $attr ),
			array( pd_fsw_list( $is_wb ? 'trial_wb' : 'trial' ) ),
			true,
			$contact
		);
		return 'processed';
	}

	// --- Trial extended → refresh the end date only (and CH_TRIAL_END for Customer History, which
	//     B4's date-driven entry reads). TRIAL_START is deliberately untouched: an extension
	//     event's timestamp is not the trial start. Update-only and list-neutral.
	if ( in_array( $type, $extended, true ) ) {
		list( , $trial_end ) = pd_fsw_trial_dates( $event );
		$attr = array( 'TRIAL_END' => $trial_end );
		if ( ! $is_wb ) {
			$attr['CH_TRIAL_END'] = $trial_end;
		}
		$done = pd_fsw_sync( $email, $attr, array(), false, $contact );
		return $done ? 'processed' : 'skipped';
	}

	// --- Trial expired unconverted, or a licence cancelled/refunded. Update-only: someone who was
	//     never synced stays unsynced. No list changes: the contact stays on its trial or customers
	//     list, and Brevo's automations decide what follows. Customer History's PLAN goes back to
	//     free; a Win-Back event leaves PLAN alone (it is Customer History's).
	if ( in_array( $type, $expired, true ) || in_array( $type, $cancelled, true ) ) {
		if ( null === $contact ) {
			return 'skipped';
		}
		pd_fsw_sync( $email, array_merge( $consent, $is_wb ? array() : array( 'PLAN' => 'free' ) ), array(), false, $contact );
		return 'processed';
	}

	// --- Uninstall (either product) → flag it and join Uninstalled, which every track exits on.
	//     Never creates a contact.
	if ( in_array( $type, $uninstall, true ) ) {
		$done = pd_fsw_sync( $email, array( 'INSTALL_STATUS' => 'uninstalled' ), array( pd_fsw_list( 'uninstalled' ) ), false, $contact );
		return $done ? 'processed' : 'skipped';
	}

	// --- Install / reinstall.
	if ( in_array( $type, $install_type, true ) ) {
		$is_known = ( null !== $contact );
		if ( $is_wb ) {
			// Win-Back has no free plan: its install never creates a contact or joins Free — the
			// trial or purchase that follows does that.
			if ( ! $is_known ) {
				return 'skipped';
			}
			pd_fsw_sync( $email, array_merge( $consent, $adds, array( 'INSTALL_STATUS' => 'active' ) ), array(), false, $contact );
			return 'processed';
		}
		// Customer History: only syncs a free user who actually consented (§4 creation rule).
		if ( ! $is_known && 'yes' !== $optin ) {
			return 'skipped'; // Data minimisation: free + no consent is never stored.
		}
		$plan = pd_fsw_contact_attr( $contact, 'PLAN' );
		$attr = array( 'INSTALL_STATUS' => 'active' );
		// Don't demote a trial/pro contact to free on a reinstall.
		if ( ! in_array( $plan, array( 'trial', 'pro' ), true ) ) {
			$attr['PLAN'] = 'free';
		}
		$add = ( 'yes' === $optin && ! in_array( $plan, array( 'trial', 'pro' ), true ) ) ? array( pd_fsw_list( 'free' ) ) : array();
		pd_fsw_sync( $email, array_merge( $consent, $adds, $attr ), $add, true, $contact );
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
 * body against the secret key of the product the envelope names (constant-time). Runs before the
 * callback.
 */
function pd_fsw_authorize( WP_REST_Request $request ) {
	// 1) URL token.
	$token = pd_fsw_cfg( 'PD_FS_URL_TOKEN', 'pd_fs_url_token' );
	if ( ! $token || ! hash_equals( (string) $token, (string) $request->get_param( 'token' ) ) ) {
		pd_fsw_log( 'REJECTED bad token' );
		return new WP_Error( 'pd_fsw_bad_token', 'bad token', array( 'status' => 401 ) );
	}

	// 2) HMAC signature over the exact raw body, with that product's own secret.
	$product = pd_fsw_verify_product( $request->get_body(), (string) $request->get_header( 'x_signature' ) ); // WP normalises "X-Signature".
	if ( is_wp_error( $product ) ) {
		pd_fsw_log( 'REJECTED ' . $product->get_error_code() );
		return $product;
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

	// Already verified in pd_fsw_authorize(); asked again only to learn which product it was.
	$product = pd_fsw_verify_product( $raw, (string) $request->get_header( 'x_signature' ) );
	if ( is_wp_error( $product ) ) {
		return new WP_REST_Response( 'unauthorized', 401 );
	}

	pd_fsw_capture_payload( $type, $raw );

	try {
		$status = pd_fsw_route_event( $type, $email, $event, $product );
		pd_fsw_mark_processed( $id, $type, $email, $status );
		pd_fsw_log( "OK id=$id product=$product type=$type email=$email status=$status" );
		return new WP_REST_Response( 'ok', 200 );
	} catch ( Throwable $e ) {
		// Do NOT mark processed — let Freemius retry (or re-send from the dashboard) later.
		pd_fsw_log( "ERROR id=$id product=$product type=$type email=$email :: " . $e->getMessage() );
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
