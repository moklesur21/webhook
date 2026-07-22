<?php
/**
 * Freemius → Brevo lifecycle live test (CLI only — inert if it ever reaches a web server).
 *
 * Fires signed, synthetic Freemius events through the real REST endpoint, then reads the
 * contact back from the real Brevo account after every step and asserts the attributes and
 * list membership required by docs/PureDevs_Brevo_Setup_v1.md §4.
 *
 * Usage (from the theme directory, with MAMP/WordPress running and Settings → Brevo &
 * Freemius filled in):
 *
 *   php tests/lifecycle-test.php --email=you+fswtest@gmail.com [--cleanup] [--keep-going]
 *
 * With no other flags it bootstraps the surrounding WordPress install (wp-load.php, four
 * directories up) and reads the endpoint URL, token, secret, Brevo key and list IDs from
 * exactly the same config the webhook itself uses. Everything can be overridden, so the
 * same script can smoke-test the live server from anywhere:
 *
 *   php tests/lifecycle-test.php --email=… --url=https://webhook.puredevs.com \
 *     --token=… --secret=… --brevo-key=… --list-free=9 --list-trial=5 --list-pro=6
 *
 *   --cleanup     delete the test contacts from Brevo after a fully green run
 *   --keep-going  continue past a failed check instead of stopping
 *   --wp-root=…   WordPress root, when not four directories above this file
 */

if ( 'cli' !== php_sapi_name() ) {
	exit;
}

error_reporting( E_ALL );

/* ------------------------------------------------------------------ config */

$opts = getopt( '', array(
	'email:', 'url:', 'token:', 'secret:', 'brevo-key:',
	'list-free:', 'list-trial:', 'list-pro:', 'list-suppressed:', 'wp-root:',
	'cleanup', 'keep-going',
) );

$email = isset( $opts['email'] ) ? trim( $opts['email'] ) : '';
if ( ! $email || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
	fwrite( STDERR, "Required: --email=<test address you can receive mail at>\n" );
	exit( 1 );
}

// Bootstrap WordPress only for the values not given on the command line.
$need_wp = empty( $opts['url'] ) || empty( $opts['token'] ) || empty( $opts['secret'] )
	|| empty( $opts['brevo-key'] ) || empty( $opts['list-free'] ) || empty( $opts['list-trial'] ) || empty( $opts['list-pro'] );
if ( $need_wp ) {
	// CLI PHP defaults to the system MySQL socket; point it at MAMP's when present, so the
	// local `DB_HOST=localhost` wp-config works without -d flags. No-op on a real server.
	$mamp_sock = '/Applications/MAMP/tmp/mysql/mysql.sock';
	if ( file_exists( $mamp_sock ) ) {
		ini_set( 'mysqli.default_socket', $mamp_sock );
		ini_set( 'pdo_mysql.default_socket', $mamp_sock );
	}
	$root    = isset( $opts['wp-root'] ) ? rtrim( $opts['wp-root'], '/' ) : dirname( __DIR__, 4 );
	$wp_load = $root . '/wp-load.php';
	if ( file_exists( $wp_load ) ) {
		require_once $wp_load; // Loads WP + this theme, so pd_fsw_cfg()/pd_fsw_list() exist.
	}
}

function tcfg( $opt_key, $const, $option ) {
	global $opts;
	if ( ! empty( $opts[ $opt_key ] ) ) {
		return (string) $opts[ $opt_key ];
	}
	return function_exists( 'pd_fsw_cfg' ) ? (string) pd_fsw_cfg( $const, $option ) : '';
}

$token  = tcfg( 'token', 'PD_FS_URL_TOKEN', 'pd_fs_url_token' );
$secret = tcfg( 'secret', 'PD_FS_SECRET_KEY', 'pd_fs_secret_key' );
$apikey = tcfg( 'brevo-key', 'PD_BREVO_API_KEY', 'pd_brevo_api_key' );

$lists = array();
foreach ( array( 'free' => 'list-free', 'trial' => 'list-trial', 'pro' => 'list-pro', 'suppressed' => 'list-suppressed' ) as $role => $opt_key ) {
	$lists[ $role ] = (int) ( ! empty( $opts[ $opt_key ] ) ? $opts[ $opt_key ] : ( function_exists( 'pd_fsw_list' ) ? pd_fsw_list( $role ) : 0 ) );
}
$suppressed = $lists['suppressed']; // Optional — 0 disables the uninstall parking assertions.
unset( $lists['suppressed'] );

if ( ! empty( $opts['url'] ) ) {
	$endpoint = rtrim( $opts['url'], '/' ) . '/wp-json/puredevs/v1/freemius';
} elseif ( function_exists( 'rest_url' ) ) {
	$endpoint = rest_url( 'puredevs/v1/freemius' ); // Correct even with plain permalinks.
} else {
	$endpoint = '';
}

$missing = array();
foreach ( array( 'endpoint URL' => $endpoint, 'webhook token' => $token, 'secret key' => $secret, 'Brevo API key' => $apikey ) as $label => $val ) {
	if ( '' === $val ) {
		$missing[] = $label;
	}
}
foreach ( $lists as $role => $id ) {
	if ( ! $id ) {
		$missing[] = "$role list id";
	}
}
if ( $missing ) {
	fwrite( STDERR, "Missing config: " . implode( ', ', $missing ) . "\n" .
		"Fill in Settings → Brevo & Freemius (or pass --url/--token/--secret/--brevo-key/--list-*).\n" );
	exit( 1 );
}

/* -------------------------------------------------------------------- http */

function http_req( $method, $url, array $headers = array(), $body = null ) {
	$ch = curl_init( $url );
	curl_setopt_array( $ch, array(
		CURLOPT_CUSTOMREQUEST  => $method,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 30,
		CURLOPT_HTTPHEADER     => $headers,
	) );
	if ( null !== $body ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
	}
	$out  = curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$err  = curl_error( $ch );
	curl_close( $ch );
	if ( false === $out ) {
		return array( 'code' => 0, 'body' => 'transport: ' . $err );
	}
	return array( 'code' => $code, 'body' => (string) $out );
}

function brevo_req( $method, $path, $body = null ) {
	global $apikey;
	$headers = array( 'api-key: ' . $apikey, 'Accept: application/json' );
	if ( null !== $body ) {
		$body      = json_encode( $body );
		$headers[] = 'Content-Type: application/json';
	}
	return http_req( $method, 'https://api.brevo.com/v3' . $path, $headers, $body );
}

/**
 * POST one synthetic Freemius event. Returns the http result plus the id/raw used,
 * so a duplicate can be replayed byte-for-byte.
 */
function fire_event( $type, array $objects, array $flags = array() ) {
	global $endpoint, $token, $secret;
	static $seq = 0;
	$seq++;
	$id  = isset( $flags['id'] ) ? $flags['id'] : sprintf( 'fswtest-%s-%02d', substr( md5( uniqid( '', true ) ), 0, 10 ), $seq );
	// Real envelopes carry `created` (event time) — the webhook uses it as the trial-start fallback.
	$raw = isset( $flags['raw'] ) ? $flags['raw'] : json_encode( array( 'id' => $id, 'type' => $type, 'created' => gmdate( 'Y-m-d H:i:s' ), 'objects' => $objects ) );
	$sig = ! empty( $flags['bad_sig'] ) ? str_repeat( '0', 64 ) : hash_hmac( 'sha256', $raw, $secret );
	$url = $endpoint . ( false === strpos( $endpoint, '?' ) ? '?' : '&' )
		. 'token=' . rawurlencode( ! empty( $flags['bad_token'] ) ? 'wrong-token' : $token );
	$res        = http_req( 'POST', $url, array( 'Content-Type: application/json', 'X-Signature: ' . $sig ), $raw );
	$res['id']  = $id;
	$res['raw'] = $raw;
	return $res;
}

/* ---------------------------------------------------------------- checking */

$pass = 0;
$fail = 0;

function check( $name, $ok, $detail = '' ) {
	global $pass, $fail, $opts;
	if ( $ok ) {
		$pass++;
		echo "  PASS  $name\n";
		return;
	}
	$fail++;
	echo "  FAIL  $name" . ( $detail ? " — $detail" : '' ) . "\n";
	if ( ! isset( $opts['keep-going'] ) ) {
		finish();
	}
}

function finish() {
	global $pass, $fail;
	echo "\n" . str_repeat( '-', 60 ) . "\n";
	echo $fail ? "RESULT: $fail FAILED, $pass passed\n" : "RESULT: all $pass checks passed\n";
	exit( $fail ? 1 : 0 );
}

$attr_defs = array(); // name => definition, from the preflight; used to map category ids → labels.

function attr_norm( $name, $value ) {
	global $attr_defs;
	if ( isset( $attr_defs[ $name ]['enumeration'] ) && is_numeric( $value ) ) {
		foreach ( $attr_defs[ $name ]['enumeration'] as $e ) {
			if ( isset( $e['value'] ) && (int) $e['value'] === (int) $value ) {
				return strtolower( (string) $e['label'] );
			}
		}
	}
	return strtolower( trim( (string) $value ) );
}

/** Read the contact back from Brevo and assert attributes + list membership. */
function assert_contact( $step, $email, array $want_attrs, array $on_lists = array(), array $off_lists = array() ) {
	usleep( 1500000 ); // Give Brevo a moment to settle before the readback.
	$res = brevo_req( 'GET', '/contacts/' . rawurlencode( $email ) );
	if ( 200 !== $res['code'] ) {
		check( "$step: contact readback", false, "HTTP {$res['code']}: {$res['body']}" );
		return;
	}
	$contact = json_decode( $res['body'], true );
	$attrs   = isset( $contact['attributes'] ) && is_array( $contact['attributes'] ) ? $contact['attributes'] : array();
	$member  = isset( $contact['listIds'] ) && is_array( $contact['listIds'] ) ? array_map( 'intval', $contact['listIds'] ) : array();

	foreach ( $want_attrs as $key => $want ) {
		$got = array_key_exists( $key, $attrs ) ? attr_norm( $key, $attrs[ $key ] ) : '(unset)';
		$w   = strtolower( (string) $want );
		if ( in_array( $key, array( 'TRIAL_START', 'TRIAL_END' ), true ) ) {
			$ok = ( 0 === strpos( $got, $w ) ); // Date attrs may come back with a time part.
		} elseif ( is_numeric( $w ) && is_numeric( $got ) ) {
			$ok = ( (float) $got === (float) $w );
		} else {
			$ok = ( $got === $w );
		}
		check( "$step: $key = $want", $ok, "got: $got" );
	}
	foreach ( $on_lists as $label => $lid ) {
		check( "$step: ON list $label (#$lid)", in_array( (int) $lid, $member, true ), 'memberships: [' . implode( ',', $member ) . ']' );
	}
	foreach ( $off_lists as $label => $lid ) {
		check( "$step: OFF list $label (#$lid)", ! in_array( (int) $lid, $member, true ), 'memberships: [' . implode( ',', $member ) . ']' );
	}
}

/* --------------------------------------------------------------- preflight */

echo "Endpoint : $endpoint\n";
echo "Contact  : $email\n";
echo "Lists    : free=#{$lists['free']}  trial=#{$lists['trial']}  pro=#{$lists['pro']}"
	. ( $suppressed ? "  suppressed=#$suppressed" : '  (no suppressed list)' ) . "\n\n";

echo "PREFLIGHT\n";

$acct = brevo_req( 'GET', '/account' );
check( 'Brevo API key valid (GET /account)', 200 === $acct['code'], "HTTP {$acct['code']}: {$acct['body']}" );

$res = brevo_req( 'GET', '/contacts/attributes' );
check( 'fetched Brevo attribute definitions', 200 === $res['code'], "HTTP {$res['code']}" );
$defs = json_decode( $res['body'], true );
if ( isset( $defs['attributes'] ) ) {
	foreach ( $defs['attributes'] as $d ) {
		if ( isset( $d['name'] ) ) {
			$attr_defs[ strtoupper( $d['name'] ) ] = $d;
		}
	}
}
$required_attrs = array( 'FS_USER_ID', 'PLAN', 'MARKETING_OPTIN', 'INSTALL_STATUS', 'TRIAL_START', 'TRIAL_END', 'SITE_URL', 'SOURCE' );
$absent         = array_diff( $required_attrs, array_keys( $attr_defs ) );
check(
	'all 8 webhook-written attributes exist in Brevo (§3)',
	empty( $absent ),
	'missing: ' . implode( ', ', $absent ) . ' — create them in Brevo → Contacts → Settings → Contact attributes first'
);

$res       = brevo_req( 'GET', '/contacts/lists?limit=50' );
$list_defs = array();
if ( 200 === $res['code'] ) {
	$decoded = json_decode( $res['body'], true );
	foreach ( isset( $decoded['lists'] ) ? $decoded['lists'] : array() as $l ) {
		$list_defs[ (int) $l['id'] ] = $l['name'];
	}
}
$must_exist = $lists + ( $suppressed ? array( 'suppressed' => $suppressed ) : array() );
foreach ( $must_exist as $role => $lid ) {
	check(
		"list #$lid ($role) exists in Brevo",
		isset( $list_defs[ $lid ] ),
		'known lists: ' . json_encode( $list_defs )
	);
	if ( isset( $list_defs[ $lid ] ) ) {
		echo "        #$lid = \"{$list_defs[$lid]}\"\n";
	}
}

// Auth negatives double as the endpoint-reachability probe.
$user_obj = array( 'id' => 987654, 'email' => $email, 'is_marketing_allowed' => true );
$site     = 'https://fswtest.example.com';
$install  = array( 'id' => 111222, 'user_id' => 987654, 'url' => $site );

$res = fire_event( 'install.installed', array( 'user' => $user_obj, 'install' => $install ), array( 'bad_token' => true ) );
check( 'bad URL token rejected with 401', 401 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );

$res = fire_event( 'install.installed', array( 'user' => $user_obj, 'install' => $install ), array( 'bad_sig' => true ) );
check( 'bad HMAC signature rejected with 401', 401 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );

/* --------------------------------------------------------------- lifecycle */

$day       = 86400;
$today     = gmdate( 'Y-m-d' );
$trial_end = gmdate( 'Y-m-d', time() + 30 * $day );
$extended  = gmdate( 'Y-m-d', time() + 37 * $day );
$next_year = gmdate( 'Y-m-d', time() + 365 * $day );

echo "\nSTEP 1 — free install with marketing opt-in → Free list, PLAN=free\n";
$res = fire_event( 'install.installed', array( 'user' => $user_obj, 'install' => $install ) );
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
assert_contact(
	'S1', $email,
	array( 'PLAN' => 'free', 'INSTALL_STATUS' => 'active', 'MARKETING_OPTIN' => 'yes', 'SOURCE' => 'freemius', 'FS_USER_ID' => 987654, 'SITE_URL' => $site ),
	array( 'Free' => $lists['free'] ),
	array( 'Trial' => $lists['trial'], 'Pro' => $lists['pro'] )
);

echo "\nSTEP 2 — trial starts → Trial list, off Free, dates from payload\n";
// Shaped like the real captured payload: trial_ends on the install object, NO trial_starts —
// TRIAL_START must come from the envelope's created (event time), never install.created.
$trial_install = $install + array( 'trial_plan_id' => '12279', 'trial_ends' => "$trial_end 00:10:00", 'created' => '2020-01-01 00:00:00' );
$res           = fire_event( 'install.trial.started', array( 'user' => $user_obj, 'install' => $trial_install ) );
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
assert_contact(
	'S2', $email,
	array( 'PLAN' => 'trial', 'TRIAL_START' => $today, 'TRIAL_END' => $trial_end ),
	array( 'Trial' => $lists['trial'] ),
	array( 'Free' => $lists['free'] )
);

echo "\nSTEP 3 — trial extended → TRIAL_END refreshed, TRIAL_START untouched, lists untouched\n";
$trial_install['trial_ends'] = "$extended 00:10:00";
$res                         = fire_event( 'install.trial.extended', array( 'user' => $user_obj, 'install' => $trial_install ) );
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
assert_contact( 'S3', $email, array( 'PLAN' => 'trial', 'TRIAL_START' => $today, 'TRIAL_END' => $extended ), array( 'Trial' => $lists['trial'] ) );

echo "\nSTEP 4 — payment → Pro list, off Trial/Free, PLAN=pro\n";
$paid_license = array( 'id' => 333001, 'is_trial' => false, 'expiration' => "$next_year 00:10:00" );
$res          = fire_event( 'payment.created', array( 'user' => $user_obj, 'install' => $install, 'license' => $paid_license ) );
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
assert_contact(
	'S4', $email,
	array( 'PLAN' => 'pro', 'INSTALL_STATUS' => 'active' ),
	array( 'Pro' => $lists['pro'] ),
	array( 'Trial' => $lists['trial'], 'Free' => $lists['free'] )
);

echo "\nSTEP 5 — license cancelled → back to free, off Pro, on Free (opted in)\n";
$res = fire_event( 'license.cancelled', array( 'user' => $user_obj, 'install' => $install, 'license' => $paid_license ) );
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
assert_contact(
	'S5', $email,
	array( 'PLAN' => 'free' ),
	array( 'Free' => $lists['free'] ),
	array( 'Pro' => $lists['pro'], 'Trial' => $lists['trial'] )
);

echo "\nSTEP 6 — dashboard-issued (gifted) license.created → Pro again [fix 1a]\n";
$gift_license = array( 'id' => 444001, 'is_trial' => false, 'expiration' => "$next_year 00:10:00" );
$res          = fire_event( 'license.created', array( 'user' => $user_obj, 'install' => $install, 'license' => $gift_license ) );
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
assert_contact(
	'S6', $email,
	array( 'PLAN' => 'pro' ),
	array( 'Pro' => $lists['pro'] ),
	array( 'Free' => $lists['free'], 'Trial' => $lists['trial'] )
);

echo "\nSTEP 7 — paid license expires → off Pro, back to Free [fix 1b]\n";
$res = fire_event( 'license.expired', array( 'user' => $user_obj, 'install' => $install, 'license' => $gift_license ) );
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
assert_contact(
	'S7', $email,
	array( 'PLAN' => 'free' ),
	array( 'Free' => $lists['free'] ),
	array( 'Pro' => $lists['pro'] )
);

echo "\nSTEP 8 — uninstall → INSTALL_STATUS=uninstalled" . ( $suppressed ? ', parked on Suppressed' : '' ) . "\n";
$res = fire_event( 'install.uninstalled', array( 'user' => $user_obj, 'install' => $install ) );
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
assert_contact(
	'S8', $email,
	array( 'INSTALL_STATUS' => 'uninstalled', 'PLAN' => 'free' ),
	$suppressed ? array( 'Suppressed' => $suppressed ) : array()
);

echo "\nSTEP 9 — reinstall → INSTALL_STATUS=active, plan not demoted" . ( $suppressed ? ', un-suppressed' : '' ) . "\n";
$res = fire_event( 'install.installed', array( 'user' => $user_obj, 'install' => $install ) );
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
assert_contact(
	'S9', $email,
	array( 'INSTALL_STATUS' => 'active', 'PLAN' => 'free' ),
	array( 'Free' => $lists['free'] ),
	$suppressed ? array( 'Suppressed' => $suppressed ) : array()
);

echo "\nSTEP 10 — marketing opt-out → MARKETING_OPTIN=no\n";
$optout_user = array( 'id' => 987654, 'email' => $email, 'is_marketing_allowed' => false );
$res         = fire_event( 'user.marketing.opted_out', array( 'user' => $optout_user ) );
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
assert_contact( 'S10', $email, array( 'MARKETING_OPTIN' => 'no' ) );

echo "\nSTEP 11 — marketing opt-in → MARKETING_OPTIN=yes\n";
$res  = fire_event( 'user.marketing.opted_in', array( 'user' => $user_obj ) );
$last = $res;
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
assert_contact( 'S11', $email, array( 'MARKETING_OPTIN' => 'yes' ) );

echo "\nSTEP 12 — replay of the exact same event id → deduplicated\n";
$res = fire_event( 'user.marketing.opted_in', array(), array( 'id' => $last['id'], 'raw' => $last['raw'] ) );
check( 'duplicate answered 200', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
check( 'body says duplicate', false !== strpos( $res['body'], 'duplicate' ), "body: {$res['body']}" );

echo "\nSTEP 13 — free install WITHOUT consent → contact never created (data minimisation)\n";
$email2 = preg_replace( '/@/', '+noconsent@', $email, 1 );
$res    = fire_event(
	'install.installed',
	array(
		'user'    => array( 'id' => 987655, 'email' => $email2, 'is_marketing_allowed' => false ),
		'install' => array( 'id' => 111223, 'user_id' => 987655, 'url' => $site ),
	)
);
check( 'webhook accepted (200)', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
usleep( 1500000 );
$res = brevo_req( 'GET', '/contacts/' . rawurlencode( $email2 ) );
check( 'no Brevo contact was created (404)', 404 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );

/* ----------------------------------------------------------------- cleanup */

if ( isset( $opts['cleanup'] ) && ! $fail ) {
	echo "\nCLEANUP — deleting test contacts from Brevo\n";
	foreach ( array( $email, $email2 ) as $addr ) {
		$res = brevo_req( 'DELETE', '/contacts/' . rawurlencode( $addr ) );
		echo '  ' . ( in_array( $res['code'], array( 204, 404 ), true ) ? 'ok    ' : 'FAILED' ) . "  $addr (HTTP {$res['code']})\n";
	}
} elseif ( ! $fail ) {
	echo "\n(Contacts left in Brevo so you can inspect them — rerun with --cleanup to remove.)\n";
}

finish();
