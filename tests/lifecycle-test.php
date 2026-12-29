<?php
/**
 * Freemius → Brevo lifecycle live test, both products (CLI only — inert if it ever reaches a web server).
 *
 * Fires signed, synthetic Freemius events of Customer History (7511) and Win-Back (45267)
 * through the real REST endpoint, each signed with its own product's secret, then reads the
 * contact back from the real Brevo account after every step and asserts the attributes and
 * list membership. Lists are add-only: a check that a contact is still ON a list it joined
 * earlier is the proof that the webhook never takes anyone off one.
 *
 * Usage (from the theme directory, with MAMP/WordPress running and Settings → Brevo &
 * Freemius filled in):
 *
 *   php tests/lifecycle-test.php --inbox='you+test-{n}@example.com' --n=71 [--cleanup] [--keep-going]
 *
 * Five contacts are used, numbers n to n+4 of the --inbox pattern, so every address is one
 * you receive. No email is sent by this test; Brevo sends only if an automation is switched
 * on, which is why the preflight refuses to run while any automation exists, unless
 * --allow-automations is given.
 *
 * With no other flags it bootstraps the surrounding WordPress install (wp-load.php, four
 * directories up) and reads the endpoint URL, token, secrets, Brevo key and list IDs from
 * exactly the same config the webhook itself uses. Everything can be overridden, so the
 * same script can smoke-test the live server from anywhere:
 *
 *   php tests/lifecycle-test.php --inbox=… --n=… --url=https://webhook.puredevs.com \
 *     --token=… --secret=… --secret-wb=… --brevo-key=… \
 *     --list-free=9 --list-trial=5 --list-pro=6 --list-trial-wb=11 --list-pro-wb=12 --list-uninstalled=14
 *
 *   --cleanup             delete the five test contacts from Brevo at the end, pass or fail
 *   --keep-going          continue past a failed check instead of stopping
 *   --allow-automations   run even though Brevo holds automations (only when none is switched on)
 *   --wp-root=…           WordPress root, when not four directories above this file
 */

if ( 'cli' !== php_sapi_name() ) {
	exit;
}

error_reporting( E_ALL );

/* ------------------------------------------------------------------ config */

$opts = getopt( '', array(
	'inbox:', 'n:', 'url:', 'token:', 'secret:', 'secret-wb:', 'brevo-key:',
	'list-free:', 'list-trial:', 'list-pro:', 'list-trial-wb:', 'list-pro-wb:', 'list-uninstalled:',
	'product-ch:', 'product-wb:', 'wp-root:',
	'cleanup', 'keep-going', 'allow-automations',
) );

$inbox = isset( $opts['inbox'] ) ? trim( $opts['inbox'] ) : '';
$n0    = isset( $opts['n'] ) ? (int) $opts['n'] : 0;
if ( false === strpos( $inbox, '{n}' ) || $n0 < 1 || ! filter_var( str_replace( '{n}', (string) $n0, $inbox ), FILTER_VALIDATE_EMAIL ) ) {
	fwrite( STDERR, "Required: --inbox=<address pattern with {n}, e.g. you+test-{n}@example.com> --n=<first number>\n" );
	exit( 1 );
}
$addr = function ( $i ) use ( $inbox, $n0 ) {
	return str_replace( '{n}', (string) ( $n0 + $i ), $inbox );
};

$list_opts = array(
	'free' => 'list-free', 'trial' => 'list-trial', 'pro' => 'list-pro',
	'trial_wb' => 'list-trial-wb', 'pro_wb' => 'list-pro-wb', 'uninstalled' => 'list-uninstalled',
);

// Bootstrap WordPress only for the values not given on the command line.
$need_wp = false;
foreach ( array_merge( array( 'url', 'token', 'secret', 'secret-wb', 'brevo-key' ), array_values( $list_opts ) ) as $k ) {
	$need_wp = $need_wp || empty( $opts[ $k ] );
}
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

$token   = tcfg( 'token', 'PD_FS_URL_TOKEN', 'pd_fs_url_token' );
$apikey  = tcfg( 'brevo-key', 'PD_BREVO_API_KEY', 'pd_brevo_api_key' );
$wp_prod = function_exists( 'pd_fsw_products' ) ? pd_fsw_products() : array();
$product = array(
	'ch' => array(
		'id'     => ! empty( $opts['product-ch'] ) ? (string) $opts['product-ch'] : ( isset( $wp_prod['ch'] ) ? $wp_prod['ch']['id'] : '7511' ),
		'secret' => tcfg( 'secret', 'PD_FS_SECRET_KEY', 'pd_fs_secret_key' ),
	),
	'wb' => array(
		'id'     => ! empty( $opts['product-wb'] ) ? (string) $opts['product-wb'] : ( isset( $wp_prod['wb'] ) ? $wp_prod['wb']['id'] : '45267' ),
		'secret' => tcfg( 'secret-wb', 'PD_FS_SECRET_KEY_WB', 'pd_fs_secret_key_wb' ),
	),
);

$lists = array();
foreach ( $list_opts as $role => $opt_key ) {
	$lists[ $role ] = (int) ( ! empty( $opts[ $opt_key ] ) ? $opts[ $opt_key ] : ( function_exists( 'pd_fsw_list' ) ? pd_fsw_list( $role ) : 0 ) );
}

if ( ! empty( $opts['url'] ) ) {
	$endpoint = rtrim( $opts['url'], '/' ) . '/wp-json/puredevs/v1/freemius';
} elseif ( function_exists( 'rest_url' ) ) {
	$endpoint = rest_url( 'puredevs/v1/freemius' ); // Correct even with plain permalinks.
} else {
	$endpoint = '';
}

$missing = array();
foreach ( array(
	'endpoint URL'                => $endpoint,
	'webhook token'               => $token,
	'Customer History secret key' => $product['ch']['secret'],
	'Win-Back secret key'         => $product['wb']['secret'],
	'Brevo API key'               => $apikey,
) as $label => $val ) {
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
	fwrite( STDERR, 'Missing config: ' . implode( ', ', $missing ) . "\n" .
		"Fill in Settings → Brevo & Freemius (or pass --url/--token/--secret/--secret-wb/--brevo-key/--list-*).\n" );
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
 * POST one synthetic Freemius event of $prod ('ch' | 'wb'), shaped like a real envelope
 * (plugin_id at the top) and signed with that product's secret. Returns the http result plus
 * the id/raw used, so a duplicate can be replayed byte-for-byte.
 *
 * `data` and `install_id` are as Freemius's API records them: no install on a website trial or on
 * any license.created, and nothing on a trial's licence that says it is a trial.
 *
 * Flags: data, id, raw (replay), bad_token, bad_sig, sign_as (another product's key), plugin_id.
 */
function fire_event( $prod, $type, array $objects, array $flags = array() ) {
	global $endpoint, $token, $product;
	static $seq = 0;
	$seq++;
	$id  = isset( $flags['id'] ) ? $flags['id'] : sprintf( 'fswtest-%s-%02d', substr( md5( uniqid( '', true ) ), 0, 10 ), $seq );
	$raw = isset( $flags['raw'] ) ? $flags['raw'] : json_encode( array(
		'id'        => $id,
		'type'      => $type,
		'plugin_id' => isset( $flags['plugin_id'] ) ? $flags['plugin_id'] : $product[ $prod ]['id'],
		// Real envelopes carry `created` (event time) — the webhook uses it as the trial-start fallback.
		'created'   => gmdate( 'Y-m-d H:i:s' ),
		'install_id' => isset( $objects['install']['id'] ) ? $objects['install']['id'] : null,
		'data'      => isset( $flags['data'] ) ? $flags['data'] : null,
		'objects'   => $objects,
		'is_live'   => false,
	) );
	$key = $product[ isset( $flags['sign_as'] ) ? $flags['sign_as'] : $prod ]['secret'];
	$sig = ! empty( $flags['bad_sig'] ) ? str_repeat( '0', 64 ) : hash_hmac( 'sha256', $raw, $key );
	$url = $endpoint . ( false === strpos( $endpoint, '?' ) ? '?' : '&' )
		. 'token=' . rawurlencode( ! empty( $flags['bad_token'] ) ? 'wrong-token' : $token );
	$res        = http_req( 'POST', $url, array( 'Content-Type: application/json', 'X-Signature: ' . $sig ), $raw );
	$res['id']  = $id;
	$res['raw'] = $raw;
	return $res;
}

/** Fire an event that must be accepted (HTTP 200). */
function fire_ok( $prod, $type, array $objects, $data = null ) {
	$res = fire_event( $prod, $type, $objects, array( 'data' => $data ) );
	check( "$prod $type accepted (200)", 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
	return $res;
}

/* ---------------------------------------------------------------- checking */

$pass     = 0;
$fail     = 0;
$contacts = array(); // Every address this run may have created, for --cleanup.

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
	global $pass, $fail, $opts, $contacts;
	if ( isset( $opts['cleanup'] ) && $contacts ) {
		echo "\nCLEANUP — deleting the test contacts from Brevo, then reading each back\n";
		foreach ( array_unique( $contacts ) as $addr ) {
			$del  = brevo_req( 'DELETE', '/contacts/' . rawurlencode( $addr ) );
			usleep( 500000 );
			$read = brevo_req( 'GET', '/contacts/' . rawurlencode( $addr ) );
			$gone = in_array( $del['code'], array( 204, 404 ), true ) && 404 === $read['code'];
			echo '  ' . ( $gone ? 'gone  ' : 'FAILED' ) . "  $addr (delete HTTP {$del['code']}, read-back HTTP {$read['code']})\n";
			if ( ! $gone ) {
				$fail++;
			}
		}
	} elseif ( $contacts ) {
		echo "\n(Contacts left in Brevo so you can inspect them — rerun with --cleanup to remove.)\n";
	}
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

/**
 * Read the contact back from Brevo and assert attributes + list membership.
 * An expected value of '(unset)' asserts the attribute was never written.
 */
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
		if ( in_array( $key, array( 'TRIAL_START', 'TRIAL_END', 'CH_TRIAL_END' ), true ) && '(unset)' !== $w ) {
			$ok = ( 0 === strpos( $got, $w ) ); // Date attrs may come back with a time part.
		} elseif ( is_numeric( $w ) && is_numeric( $got ) ) {
			$ok = ( (float) $got === (float) $w );
		} else {
			$ok = ( $got === $w );
		}
		check( "$step: $key = $want", $ok, "got: $got" );
	}
	foreach ( $on_lists as $label => $lid ) {
		check( "$step: ON $label (#$lid)", in_array( (int) $lid, $member, true ), 'memberships: [' . implode( ',', $member ) . ']' );
	}
	foreach ( $off_lists as $label => $lid ) {
		check( "$step: OFF $label (#$lid)", ! in_array( (int) $lid, $member, true ), 'memberships: [' . implode( ',', $member ) . ']' );
	}
}

/** Assert Brevo has no contact for this address (never created). */
function assert_absent( $step, $email ) {
	usleep( 1500000 );
	$res = brevo_req( 'GET', '/contacts/' . rawurlencode( $email ) );
	check( "$step: no Brevo contact was created (404)", 404 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
}

/* --------------------------------------------------------------- preflight */

$c1 = $addr( 0 ); // Customer History, in-plugin lifecycle
$c2 = $addr( 1 ); // Customer History, free install without consent
$c3 = $addr( 2 ); // Customer History, website trial
$c4 = $addr( 3 ); // Win-Back store: both trials, Win-Back purchase
$c5 = $addr( 4 ); // Win-Back, in-plugin trial

$L = array(
	'Free'                 => $lists['free'],
	'Trial — Active'       => $lists['trial'],
	'Customers — Pro'      => $lists['pro'],
	'Trial — Win-Back'     => $lists['trial_wb'],
	'Customers — Win-Back' => $lists['pro_wb'],
	'Uninstalled'          => $lists['uninstalled'],
);
/** Pick lists by label: pick( 'Free', 'Trial — Active' ) → [ label => id ]. */
function pick() {
	global $L;
	return array_intersect_key( $L, array_flip( func_get_args() ) );
}

echo "Endpoint : $endpoint\n";
echo "Products : ch=#{$product['ch']['id']}  wb=#{$product['wb']['id']}\n";
echo "Contacts : $c1 … $c5\n";
echo 'Lists    : ' . implode( '  ', array_map( function ( $k, $v ) { return "$k=#$v"; }, array_keys( $L ), $L ) ) . "\n\n";

echo "PREFLIGHT\n";

$acct = brevo_req( 'GET', '/account' );
check( 'Brevo API key valid (GET /account)', 200 === $acct['code'], "HTTP {$acct['code']}: {$acct['body']}" );

$wf       = brevo_req( 'GET', '/automation/workflows' );
$wf_data  = 200 === $wf['code'] ? json_decode( $wf['body'], true ) : null;
$wf_count = is_array( $wf_data ) && isset( $wf_data['total_workflows_count'] ) ? (int) $wf_data['total_workflows_count'] : -1;
check(
	'Brevo holds no automation, so no test contact can be emailed (or --allow-automations)',
	0 === $wf_count || isset( $opts['allow-automations'] ),
	"HTTP {$wf['code']}, automations: $wf_count — switch every automation off, then rerun with --allow-automations"
);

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
$required_attrs = array( 'FS_USER_ID', 'PLAN', 'MARKETING_OPTIN', 'FS_MARKETING', 'INSTALL_STATUS', 'TRIAL_START', 'TRIAL_END', 'TRIAL_SOURCE', 'CH_TRIAL_END', 'PRODUCT', 'SITE_URL', 'SOURCE', 'FIRSTNAME' );
$absent         = array_diff( $required_attrs, array_keys( $attr_defs ) );
check(
	'all ' . count( $required_attrs ) . ' webhook-written attributes exist in Brevo',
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
foreach ( $L as $label => $lid ) {
	check( "list #$lid ($label) exists in Brevo", isset( $list_defs[ $lid ] ), 'known lists: ' . json_encode( $list_defs ) );
	if ( isset( $list_defs[ $lid ] ) ) {
		echo "        #$lid = \"{$list_defs[$lid]}\"\n";
	}
}

foreach ( array( $c1, $c2, $c3, $c4, $c5 ) as $addr_i ) {
	$res = brevo_req( 'GET', '/contacts/' . rawurlencode( $addr_i ) );
	check( "$addr_i is not in Brevo before the run", 404 === $res['code'], "HTTP {$res['code']} — delete it first, or pick another --n" );
}

// Auth negatives double as the endpoint-reachability probe. None of these may create anything.
$site     = 'https://fswtest.example.com';
$user1    = array( 'id' => 987654, 'email' => $c1, 'first' => 'Test', 'is_marketing_allowed' => true );
$install1 = array( 'id' => 111222, 'user_id' => 987654, 'url' => $site );
$objs1    = array( 'user' => $user1, 'install' => $install1 );

$res = fire_event( 'ch', 'install.installed', $objs1, array( 'bad_token' => true ) );
check( 'bad URL token rejected with 401', 401 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
$res = fire_event( 'ch', 'install.installed', $objs1, array( 'bad_sig' => true ) );
check( 'bad HMAC signature rejected with 401', 401 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
$res = fire_event( 'wb', 'install.installed', $objs1, array( 'sign_as' => 'ch' ) );
check( 'Win-Back event signed with Customer History\'s key rejected with 401', 401 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
$res = fire_event( 'ch', 'install.installed', $objs1, array( 'sign_as' => 'wb' ) );
check( 'Customer History event signed with Win-Back\'s key rejected with 401', 401 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
$res = fire_event( 'ch', 'install.installed', $objs1, array( 'plugin_id' => '99999' ) );
check( 'event of an unknown product rejected with 401', 401 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
$contacts[] = $c1; // From here on, c1 may exist.
assert_absent( 'AUTH', $c1 );

/* ------------------------------------------------- Customer History (7511) */

$day       = 86400;
$today     = gmdate( 'Y-m-d' );
$trial_end = gmdate( 'Y-m-d', time() + 30 * $day );
$extended  = gmdate( 'Y-m-d', time() + 37 * $day );
$next_year = gmdate( 'Y-m-d', time() + 365 * $day );

echo "\nCH 1 — free install with marketing opt-in → Free, PLAN=free, PRODUCT=ch\n";
fire_ok( 'ch', 'install.installed', $objs1 );
assert_contact(
	'CH1', $c1,
	array( 'PRODUCT' => 'ch', 'PLAN' => 'free', 'INSTALL_STATUS' => 'active', 'MARKETING_OPTIN' => 'yes', 'FS_MARKETING' => 'yes', 'SOURCE' => 'freemius', 'FIRSTNAME' => 'Test', 'FS_USER_ID' => 987654, 'SITE_URL' => $site ),
	pick( 'Free' ),
	pick( 'Trial — Active', 'Customers — Pro', 'Trial — Win-Back', 'Uninstalled' )
);

echo "\nCH 2 — trial started in the plugin → Trial — Active, dates from the payload, CH_TRIAL_END, still on Free\n";
// Shaped like the real captured payload: trial_ends on the install object, NO trial_starts —
// TRIAL_START must come from the envelope's created (event time), never install.created.
$trial_install = $install1 + array( 'trial_plan_id' => '12279', 'trial_ends' => "$trial_end 00:10:00", 'created' => '2020-01-01 00:00:00' );
fire_ok( 'ch', 'install.trial.started', array( 'user' => $user1, 'install' => $trial_install ) );
assert_contact(
	'CH2', $c1,
	array( 'PLAN' => 'trial', 'TRIAL_START' => $today, 'TRIAL_END' => $trial_end, 'CH_TRIAL_END' => $trial_end, 'TRIAL_SOURCE' => 'plugin', 'PRODUCT' => 'ch' ),
	pick( 'Trial — Active', 'Free' ),
	pick( 'Trial — Win-Back' )
);

echo "\nCH 3 — reinstall during the trial → PLAN stays trial (never demoted)\n";
fire_ok( 'ch', 'install.installed', $objs1 );
assert_contact( 'CH3', $c1, array( 'PLAN' => 'trial', 'INSTALL_STATUS' => 'active' ), pick( 'Trial — Active' ) );

echo "\nCH 4 — trial extended → TRIAL_END and CH_TRIAL_END refreshed, TRIAL_START untouched\n";
$trial_install['trial_ends'] = "$extended 00:10:00";
fire_ok( 'ch', 'install.trial.extended', array( 'user' => $user1, 'install' => $trial_install ) );
assert_contact( 'CH4', $c1, array( 'PLAN' => 'trial', 'TRIAL_START' => $today, 'TRIAL_END' => $extended, 'CH_TRIAL_END' => $extended ), pick( 'Trial — Active' ) );

echo "\nCH 5 — purchase during the trial, its four events in Freemius's order → Customers — Pro, PLAN=pro, the trial's end not moved; still on Trial — Active and Free (add-only)\n";
// The install still holds a trial end after the purchase, set to a minute before it.
$paid_license    = array( 'id' => 333001, 'expiration' => "$next_year 00:10:00" );
$bought_install  = array( 'trial_ends' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ) + $trial_install;
$bought_sub      = array( 'id' => 333101, 'license_id' => 333001, 'trial_ends' => null );
$cancelled_trial = array( 'user' => $user1, 'install' => $bought_install );
fire_ok( 'ch', 'subscription.created', array( 'user' => $user1, 'install' => $bought_install, 'subscription' => $bought_sub ) );
fire_ok( 'ch', 'license.created', array( 'user' => $user1, 'license' => $paid_license ), array( 'license_id' => '333001' ) );
fire_ok( 'ch', 'install.trial.cancelled', $cancelled_trial );
fire_ok( 'ch', 'payment.created', array( 'user' => $user1, 'install' => $bought_install, 'license' => $paid_license ) );
assert_contact(
	'CH5', $c1,
	array( 'PLAN' => 'pro', 'INSTALL_STATUS' => 'active', 'TRIAL_START' => $today, 'TRIAL_END' => $extended, 'CH_TRIAL_END' => $extended ),
	pick( 'Customers — Pro', 'Trial — Active', 'Free' ),
	pick( 'Customers — Win-Back' )
);

echo "\nCH 5b — the same install.trial.cancelled, this time after the payment → PLAN stays pro\n";
fire_ok( 'ch', 'install.trial.cancelled', $cancelled_trial );
assert_contact( 'CH5b', $c1, array( 'PLAN' => 'pro', 'TRIAL_END' => $extended, 'CH_TRIAL_END' => $extended ), pick( 'Customers — Pro' ) );

echo "\nCH 6 — licence cancelled → PLAN=free; still on Customers — Pro (Brevo decides what follows)\n";
fire_ok( 'ch', 'license.cancelled', array( 'user' => $user1, 'install' => $install1, 'license' => $paid_license ) );
assert_contact( 'CH6', $c1, array( 'PLAN' => 'free' ), pick( 'Customers — Pro' ) );

echo "\nCH 7 — dashboard-issued (gifted) license.created → PLAN=pro\n";
$gift_license = array( 'id' => 444001, 'expiration' => "$next_year 00:10:00" );
fire_ok( 'ch', 'license.created', array( 'user' => $user1, 'license' => $gift_license ), array( 'license_id' => '444001' ) );
assert_contact( 'CH7', $c1, array( 'PLAN' => 'pro' ), pick( 'Customers — Pro' ) );

echo "\nCH 8 — paid licence expires → PLAN=free; still on Customers — Pro\n";
fire_ok( 'ch', 'license.expired', array( 'user' => $user1, 'install' => $install1, 'license' => $gift_license ) );
assert_contact( 'CH8', $c1, array( 'PLAN' => 'free' ), pick( 'Customers — Pro' ) );

echo "\nCH 9 — uninstall → Uninstalled, INSTALL_STATUS=uninstalled\n";
fire_ok( 'ch', 'install.uninstalled', $objs1 );
assert_contact( 'CH9', $c1, array( 'INSTALL_STATUS' => 'uninstalled', 'PLAN' => 'free' ), pick( 'Uninstalled', 'Customers — Pro' ) );

echo "\nCH 10 — reinstall → INSTALL_STATUS=active; still on Uninstalled (add-only)\n";
fire_ok( 'ch', 'install.installed', $objs1 );
assert_contact( 'CH10', $c1, array( 'INSTALL_STATUS' => 'active', 'PLAN' => 'free' ), pick( 'Uninstalled', 'Free' ) );

echo "\nCH 11 — marketing opt-out → MARKETING_OPTIN=no, FS_MARKETING=no\n";
fire_ok( 'ch', 'user.marketing.opted_out', array( 'user' => array( 'id' => 987654, 'email' => $c1, 'is_marketing_allowed' => false ) ) );
assert_contact( 'CH11', $c1, array( 'MARKETING_OPTIN' => 'no', 'FS_MARKETING' => 'no' ) );

echo "\nCH 12 — marketing opt-in → MARKETING_OPTIN=yes, FS_MARKETING=yes\n";
$last = fire_ok( 'ch', 'user.marketing.opted_in', array( 'user' => $user1 ) );
assert_contact( 'CH12', $c1, array( 'MARKETING_OPTIN' => 'yes', 'FS_MARKETING' => 'yes', 'PRODUCT' => 'ch' ) );

echo "\nCH 13 — replay of the exact same event id → deduplicated\n";
$res = fire_event( 'ch', 'user.marketing.opted_in', array(), array( 'id' => $last['id'], 'raw' => $last['raw'] ) );
check( 'duplicate answered 200', 200 === $res['code'], "HTTP {$res['code']}: {$res['body']}" );
check( 'body says duplicate', false !== strpos( $res['body'], 'duplicate' ), "body: {$res['body']}" );

echo "\nCH 14 — free install WITHOUT consent → contact never created (data minimisation)\n";
$contacts[] = $c2;
fire_ok( 'ch', 'install.installed', array(
	'user'    => array( 'id' => 987655, 'email' => $c2, 'is_marketing_allowed' => false ),
	'install' => array( 'id' => 111223, 'user_id' => 987655, 'url' => $site ),
) );
assert_absent( 'CH14', $c2 );

echo "\nCH 15 — trial started on the website (user.trial.started and license.created, no install yet) → Trial — Active only, TRIAL_SOURCE=web, end = created + days\n";
$contacts[] = $c3;
$user3      = array( 'id' => 987656, 'email' => $c3, 'first' => 'Web', 'is_marketing_allowed' => true );
$web_ch     = array( 'id' => 555001, 'plan_id' => '12279', 'expiration' => gmdate( 'Y-m-d H:i:s', time() + 30 * $day ) );
fire_ok( 'ch', 'user.trial.started', array( 'user' => $user3 ), array( 'license_id' => '555001', 'trial_plan_id' => '12279', 'days' => '30' ) );
fire_ok( 'ch', 'license.created', array( 'user' => $user3, 'license' => $web_ch ), array( 'license_id' => '555001' ) );
assert_contact(
	'CH15', $c3,
	array( 'PRODUCT' => 'ch', 'PLAN' => 'trial', 'TRIAL_SOURCE' => 'web', 'TRIAL_START' => $today, 'TRIAL_END' => $trial_end, 'CH_TRIAL_END' => $trial_end, 'FS_MARKETING' => 'yes', 'SOURCE' => 'freemius', 'FIRSTNAME' => 'Web', 'INSTALL_STATUS' => '(unset)' ),
	pick( 'Trial — Active' ),
	pick( 'Free', 'Customers — Pro', 'Trial — Win-Back' )
);

echo "\nCH 16 — trial expires unconverted → PLAN=free; still on Trial — Active\n";
fire_ok( 'ch', 'install.trial.expired', array( 'user' => $user3, 'install' => array( 'id' => 111224, 'user_id' => 987656, 'url' => $site ) ) );
assert_contact( 'CH16', $c3, array( 'PLAN' => 'free' ), pick( 'Trial — Active' ) );

/* ---------------------------------------------------------- Win-Back (45267) */

$wb_end      = gmdate( 'Y-m-d', time() + 30 * $day );
$wb_extended = gmdate( 'Y-m-d', time() + 44 * $day );
$ch_end4     = gmdate( 'Y-m-d', time() + 31 * $day ); // CH trial started a day later: its own end date.
$site4       = 'https://wbtest.example.com';
$user4       = array( 'id' => 987657, 'email' => $c4, 'first' => 'Both', 'is_marketing_allowed' => true );
$install4wb  = array( 'id' => 111225, 'user_id' => 987657, 'url' => $site4, 'trial_plan_id' => '79774', 'trial_ends' => "$wb_end 00:10:00" );
$install4ch  = array( 'id' => 111226, 'user_id' => 987657, 'url' => $site4, 'trial_plan_id' => '12279', 'trial_ends' => "$ch_end4 00:10:00" );

echo "\nWB 1 — Win-Back trial started on the website → Trial — Win-Back, PRODUCT=wb, TRIAL_SOURCE=web; no Customer History list or PLAN\n";
$contacts[] = $c4;
// The licence first here, the trial first in CH 15: Freemius sends both in the same second.
fire_ok( 'wb', 'license.created', array( 'user' => $user4, 'license' => array( 'id' => 666001, 'plan_id' => '79774', 'expiration' => gmdate( 'Y-m-d H:i:s', time() + 30 * $day ) ) ), array( 'license_id' => '666001' ) );
fire_ok( 'wb', 'user.trial.started', array( 'user' => $user4 ), array( 'license_id' => '666001', 'trial_plan_id' => '79774', 'days' => '30' ) );
assert_contact(
	'WB1', $c4,
	array( 'PRODUCT' => 'wb', 'TRIAL_SOURCE' => 'web', 'TRIAL_START' => $today, 'TRIAL_END' => $wb_end, 'FS_MARKETING' => 'yes', 'FIRSTNAME' => 'Both', 'PLAN' => '(unset)', 'CH_TRIAL_END' => '(unset)' ),
	pick( 'Trial — Win-Back' ),
	pick( 'Trial — Active', 'Free', 'Customers — Pro', 'Customers — Win-Back' )
);

echo "\nWB 2 — the same store starts Customer History Pro's trial in the plugin → Trial — Active, CH_TRIAL_END; PRODUCT stays wb\n";
fire_ok( 'ch', 'install.trial.started', array( 'user' => $user4, 'install' => $install4ch ) );
assert_contact(
	'WB2', $c4,
	array( 'PRODUCT' => 'wb', 'PLAN' => 'trial', 'CH_TRIAL_END' => $ch_end4, 'TRIAL_SOURCE' => 'plugin' ),
	pick( 'Trial — Active', 'Trial — Win-Back' )
);

echo "\nWB 3 — Win-Back trial extended → TRIAL_END refreshed; CH_TRIAL_END untouched\n";
$install4wb['trial_ends'] = "$wb_extended 00:10:00";
fire_ok( 'wb', 'install.trial.extended', array( 'user' => $user4, 'install' => $install4wb ) );
assert_contact( 'WB3', $c4, array( 'TRIAL_END' => $wb_extended, 'CH_TRIAL_END' => $ch_end4 ), pick( 'Trial — Win-Back' ) );

echo "\nWB 4 — Win-Back payment → Customers — Win-Back; not Customers — Pro; PLAN (Customer History's) untouched\n";
$wb_license = array( 'id' => 777001, 'expiration' => "$next_year 00:10:00" );
fire_ok( 'wb', 'payment.created', array( 'user' => $user4, 'install' => $install4wb, 'license' => $wb_license ) );
assert_contact(
	'WB4', $c4,
	array( 'PRODUCT' => 'wb', 'PLAN' => 'trial' ),
	pick( 'Customers — Win-Back', 'Trial — Win-Back', 'Trial — Active' ),
	pick( 'Customers — Pro' )
);

echo "\nWB 5 — Win-Back licence cancelled → nothing of Customer History's changes; lists kept\n";
fire_ok( 'wb', 'license.cancelled', array( 'user' => $user4, 'install' => $install4wb, 'license' => $wb_license ) );
assert_contact( 'WB5', $c4, array( 'PLAN' => 'trial', 'CH_TRIAL_END' => $ch_end4 ), pick( 'Customers — Win-Back', 'Trial — Active' ) );

echo "\nWB 6 — Win-Back uninstalled → Uninstalled, INSTALL_STATUS=uninstalled\n";
fire_ok( 'wb', 'install.uninstalled', array( 'user' => $user4, 'install' => $install4wb ) );
assert_contact( 'WB6', $c4, array( 'INSTALL_STATUS' => 'uninstalled' ), pick( 'Uninstalled', 'Customers — Win-Back' ) );

$user5    = array( 'id' => 987658, 'email' => $c5, 'first' => 'Plugin', 'is_marketing_allowed' => true );
$install5 = array( 'id' => 111227, 'user_id' => 987658, 'url' => 'https://wbplugin.example.com' );

echo "\nWB 7 — Win-Back install with opt-in, contact unknown → never created (no free plan, no Free list)\n";
$contacts[] = $c5;
fire_ok( 'wb', 'install.installed', array( 'user' => $user5, 'install' => $install5 ) );
assert_absent( 'WB7', $c5 );

echo "\nWB 8 — Win-Back trial started in the plugin → Trial — Win-Back, TRIAL_SOURCE=plugin\n";
fire_ok( 'wb', 'install.trial.started', array( 'user' => $user5, 'install' => $install5 + array( 'trial_plan_id' => '79774', 'trial_ends' => "$wb_end 00:10:00" ) ) );
assert_contact(
	'WB8', $c5,
	array( 'PRODUCT' => 'wb', 'TRIAL_SOURCE' => 'plugin', 'TRIAL_START' => $today, 'TRIAL_END' => $wb_end, 'INSTALL_STATUS' => 'active', 'FS_MARKETING' => 'yes', 'SOURCE' => 'freemius', 'PLAN' => '(unset)', 'CH_TRIAL_END' => '(unset)' ),
	pick( 'Trial — Win-Back' ),
	pick( 'Free', 'Trial — Active' )
);

echo "\nWB 9 — Win-Back trial expires → lists kept, PLAN still unset\n";
fire_ok( 'wb', 'install.trial.expired', array( 'user' => $user5, 'install' => $install5 ) );
assert_contact( 'WB9', $c5, array( 'PLAN' => '(unset)' ), pick( 'Trial — Win-Back' ) );

echo "\nWB 10 — gifted Win-Back licence (license.created) → Customers — Win-Back\n";
fire_ok( 'wb', 'license.created', array( 'user' => $user5, 'license' => array( 'id' => 777002, 'expiration' => "$next_year 00:10:00" ) ), array( 'license_id' => '777002' ) );
assert_contact( 'WB10', $c5, array( 'PRODUCT' => 'wb', 'PLAN' => '(unset)' ), pick( 'Customers — Win-Back', 'Trial — Win-Back' ), pick( 'Customers — Pro' ) );

echo "\nWB 11 — marketing opt-out from Win-Back → FS_MARKETING=no\n";
fire_ok( 'wb', 'user.marketing.opted_out', array( 'user' => array( 'id' => 987658, 'email' => $c5, 'is_marketing_allowed' => false ) ) );
assert_contact( 'WB11', $c5, array( 'MARKETING_OPTIN' => 'no', 'FS_MARKETING' => 'no' ) );

finish();
