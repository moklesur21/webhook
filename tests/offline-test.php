<?php
/**
 * Offline test of the event router: no WordPress, no network, no key (CLI only).
 *
 *   php tests/offline-test.php [path to another functions.php]
 *
 * Runs pd_fsw_handle() on events shaped as Freemius sends them (its API's record of the sandbox
 * test of 29 Dec 2026) against a Brevo kept in memory. The optional path runs the same checks on
 * another version of the code, e.g. one written out with `git show a0eaefd:functions.php`.
 * The real endpoint and the real Brevo are tests/lifecycle-test.php's.
 */

if ( 'cli' !== php_sapi_name() ) {
	exit;
}
error_reporting( E_ALL );
date_default_timezone_set( 'UTC' );

define( 'ABSPATH', '/nonexistent/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'PD_BREVO_API_KEY', 'offline' );
define( 'PD_FS_SECRET_KEY', 'offline-ch' );
define( 'PD_FS_SECRET_KEY_WB', 'offline-wb' );
foreach ( array( 'FREE' => 9, 'TRIAL' => 5, 'PRO' => 6, 'TRIAL_WB' => 11, 'PRO_WB' => 12, 'UNINSTALLED' => 14 ) as $role => $id ) {
	define( "PD_BREVO_LIST_$role", $id );
}

/* ------------------------------------------------ WordPress, as far as used */

$brevo = array(); // email => array( attributes, listIds )
$stale = array(); // email => attributes a lookup still returns (Brevo's delay after a write)
$down  = false;   // true = Brevo answers 503

class WP_Error {
	public $code;
	public function __construct( $code ) { $this->code = $code; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->code; }
}
class WP_REST_Response {
	public $data;
	public $status;
	public function __construct( $data, $status ) { $this->data = $data; $this->status = $status; }
}
class WP_REST_Request {
	private $body;
	private $sig;
	public function __construct( $body, $sig ) { $this->body = $body; $this->sig = $sig; }
	public function get_body() { return $this->body; }
	public function get_header( $name ) { return $this->sig; }
}
/** The event table and the locks. */
class Offline_WPDB {
	public $prefix = 'wp_';
	public $rows   = array();
	public $locks  = array();
	public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
	public function query( $q ) {
		list( $sql, $a ) = $q;
		if ( false !== strpos( $sql, 'INSERT IGNORE' ) ) {
			if ( strlen( $a[3] ) > 20 ) { throw new RuntimeException( "status too long for the column: {$a[3]}" ); }
			$this->rows += array( $a[0] => array( 'event_id' => $a[0], 'event_type' => $a[1], 'email' => $a[2], 'status' => $a[3], 'created_at' => $a[4] ) );
		} elseif ( false !== strpos( $sql, 'RELEASE_LOCK' ) ) {
			unset( $this->locks[ $a[0] ] );
		} else {
			throw new RuntimeException( "unknown query: $sql" );
		}
	}
	public function get_var( $q ) {
		list( $sql, $a ) = $q;
		if ( false !== strpos( $sql, 'GET_LOCK' ) ) {
			if ( isset( $this->locks[ $a[0] ] ) ) { return '0'; }
			$this->locks[ $a[0] ] = true;
			return '1';
		}
		if ( ! preg_match( '/WHERE (.+?)( LIMIT 1)?$/', $sql, $m ) ) { throw new RuntimeException( "unknown query: $sql" ); }
		foreach ( $this->rows as $row ) {
			$hit = true;
			foreach ( explode( ' AND ', $m[1] ) as $i => $cond ) {
				list( $col, $op ) = explode( ' ', $cond );
				$hit = $hit && ( '=' === $op ? $row[ $col ] === $a[ $i ] : $row[ $col ] > $a[ $i ] );
			}
			if ( $hit ) { return '1'; }
		}
		return null;
	}
}
$wpdb = new Offline_WPDB();

function add_action() {}
function get_option( $k ) { return false; }
function update_option() {}
function get_transient( $k ) { return false; }
function set_transient() {}
function current_time( $f ) { return gmdate( 'Y-m-d H:i:s' ); }
function sanitize_email( $e ) { return $e; }
function sanitize_text_field( $s ) { return $s; }
function esc_url_raw( $u ) { return $u; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_remote_request( $url, $args ) {
	global $brevo, $stale, $down;
	if ( $down ) { return array( 'code' => 503, 'body' => 'down' ); }
	$path = substr( $url, strlen( 'https://api.brevo.com/v3' ) );
	if ( 'POST' === $args['method'] && '/contacts' === $path ) {
		$b   = json_decode( $args['body'], true );
		$old = isset( $brevo[ $b['email'] ] ) ? $brevo[ $b['email'] ] : array( 'attributes' => array(), 'listIds' => array() );
		$brevo[ $b['email'] ] = array(
			'attributes' => array_merge( $old['attributes'], isset( $b['attributes'] ) ? $b['attributes'] : array() ),
			'listIds'    => array_values( array_unique( array_merge( $old['listIds'], isset( $b['listIds'] ) ? $b['listIds'] : array() ) ) ),
		);
		return array( 'code' => 204, 'body' => '' );
	}
	if ( 'GET' === $args['method'] && 0 === strpos( $path, '/contacts/' ) && '/contacts/attributes' !== $path ) {
		$email = rawurldecode( substr( $path, 10 ) );
		if ( ! isset( $brevo[ $email ] ) ) { return array( 'code' => 404, 'body' => '' ); }
		$c = $brevo[ $email ];
		if ( isset( $stale[ $email ] ) ) { $c['attributes'] = $stale[ $email ]; }
		return array( 'code' => 200, 'body' => json_encode( $c ) );
	}
	return array( 'code' => 200, 'body' => '{"attributes":[]}' );
}

// The settings screen is not part of this test: leave its require out of the file that is run.
$file = isset( $argv[1] ) ? $argv[1] : dirname( __DIR__ ) . '/functions.php';
$code = preg_replace( '/^require_once .*brevo-freemius-settings\.php.*$/m', '', (string) file_get_contents( $file ), 1, $dropped );
if ( 1 !== $dropped ) {
	fwrite( STDERR, "Cannot read $file as the webhook's functions.php\n" );
	exit( 1 );
}
eval( '?>' . $code );

/* ------------------------------------------------------------------ checking */

$pass = 0;
$fail = 0;
function check( $name, $ok, $got = null ) {
	global $pass, $fail;
	$ok ? $pass++ : $fail++;
	echo ( $ok ? '  PASS  ' : '  FAIL  ' ) . $name . ( $ok || null === $got ? '' : ' — got: ' . json_encode( $got ) ) . "\n";
}
/** Start a case with an empty Brevo and an empty event table. */
function fresh( $title ) {
	global $brevo, $stale, $down, $wpdb;
	$brevo = array();
	$stale = array();
	$down  = false;
	$wpdb  = new Offline_WPDB();
	echo "\n$title\n";
}
function fire( $prod, $type, array $objects, $data = null, $created = null, $id = null ) {
	static $n = 0;
	$raw = json_encode( array(
		'id'         => null === $id ? 'offline-' . ( ++$n ) : $id,
		'type'       => $type,
		'plugin_id'  => 'wb' === $prod ? '45267' : '7511',
		'install_id' => isset( $objects['install'] ) ? $objects['install']['id'] : null,
		'created'    => null === $created ? CREATED : $created,
		'data'       => $data,
		'objects'    => $objects,
	) );
	return pd_fsw_handle( new WP_REST_Request( $raw, hash_hmac( 'sha256', $raw, 'offline-' . $prod ) ) );
}
function attr( $key ) {
	global $brevo;
	return isset( $brevo[ EMAIL ]['attributes'][ $key ] ) ? $brevo[ EMAIL ]['attributes'][ $key ] : '(unset)';
}
function expect( $attrs, $lists ) {
	global $brevo;
	foreach ( $attrs as $key => $want ) {
		check( "$key = $want", attr( $key ) === $want, attr( $key ) );
	}
	$got = isset( $brevo[ EMAIL ] ) ? $brevo[ EMAIL ]['listIds'] : array();
	sort( $got );
	sort( $lists );
	check( 'lists are exactly [' . implode( ',', $lists ) . ']', $got === $lists, $got );
}
/** Every order of a list of keys. */
function orders( array $keys ) {
	if ( count( $keys ) < 2 ) { return array( $keys ); }
	$out = array();
	foreach ( $keys as $i => $key ) {
		$rest = $keys;
		unset( $rest[ $i ] );
		foreach ( orders( array_values( $rest ) ) as $o ) { $out[] = array_merge( array( $key ), $o ); }
	}
	return $out;
}

/* -------------------------------------------------------------- the real shapes */

define( 'EMAIL', 'offline@example.com' );
define( 'CREATED', gmdate( 'Y-m-d' ) . ' 05:47:10' );
$t0        = strtotime( CREATED );
$today     = gmdate( 'Y-m-d', $t0 );
$end       = gmdate( 'Y-m-d', $t0 + 30 * 86400 );
$ended_now = gmdate( 'Y-m-d H:i:s', $t0 - 60 ); // What a purchase leaves in the install's trial_ends.
$in_a_year = gmdate( 'Y-m-d H:i:s', $t0 + 365 * 86400 );
$user      = array( 'id' => 900001, 'email' => EMAIL, 'first' => 'Off', 'is_marketing_allowed' => true );
$trial_lic = array( 'id' => '2100001', 'plan_id' => '79774', 'expiration' => "$end 05:47:10", 'is_cancelled' => false ); // No is_trial, no trial_ends.
$paid_lic  = array( 'id' => '2100002', 'plan_id' => '12279', 'expiration' => $in_a_year, 'is_cancelled' => false );
$tdata     = array( 'license_id' => '2100001', 'trial_plan_id' => '79774', 'days' => '30' );

foreach ( array( 'wb' => array( 11, 12 ), 'ch' => array( 5, 6 ) ) as $prod => $ids ) {
	$want = array( 'PRODUCT' => $prod, 'TRIAL_START' => $today, 'TRIAL_END' => $end, 'TRIAL_SOURCE' => 'web', 'PLAN' => 'ch' === $prod ? 'trial' : '(unset)', 'CH_TRIAL_END' => 'ch' === $prod ? $end : '(unset)' );
	$go   = array(
		'trial'   => function () use ( $prod, $user, $tdata ) { return fire( $prod, 'user.trial.started', array( 'user' => $user ), $tdata ); },
		'licence' => function () use ( $prod, $user, $trial_lic ) { return fire( $prod, 'license.created', array( 'user' => $user, 'license' => $trial_lic ), array( 'license_id' => '2100001' ) ); },
		'bare'    => function () use ( $prod, $user ) { return fire( $prod, 'license.created', array( 'user' => $user ), array( 'license_id' => '2100001' ) ); },
	);
	foreach ( array( array( 'trial', 'licence' ), array( 'licence', 'trial' ), array( 'trial', 'bare' ), array( 'bare', 'trial' ) ) as $order ) {
		fresh( "$prod website trial: " . implode( ', then ', $order ) . ' → the trial list only, its end from created + days' );
		foreach ( $order as $step ) { check( "$step answered 200", 200 === $go[ $step ]()->status ); }
		expect( $want, array( $ids[0] ) );
	}

	fresh( "$prod licence given from the dashboard for a year → the customers list" );
	fire( $prod, 'license.created', array( 'user' => $user, 'license' => $paid_lic ), array( 'license_id' => '2100002' ) );
	expect( array( 'PLAN' => 'ch' === $prod ? 'pro' : '(unset)', 'TRIAL_END' => '(unset)' ), array( $ids[1] ) );

	fresh( "$prod lifetime licence given from the dashboard → the customers list" );
	fire( $prod, 'license.created', array( 'user' => $user, 'license' => array( 'expiration' => null ) + $paid_lic ), array( 'license_id' => '2100002' ) );
	expect( array( 'PLAN' => 'ch' === $prod ? 'pro' : '(unset)', 'TRIAL_END' => '(unset)' ), array( $ids[1] ) );
}

fresh( 'An end across midnight: created 23:59:59 UTC → created + 30 days, not 31' );
fire( 'wb', 'user.trial.started', array( 'user' => $user ), $tdata, '2026-12-24 23:59:59' );
expect( array( 'TRIAL_START' => '2026-12-24', 'TRIAL_END' => '2027-01-23' ), array( 11 ) );

$install  = array( 'id' => 300001, 'user_id' => 900001, 'url' => 'https://offline.example.com', 'trial_plan_id' => '12279', 'trial_ends' => "$end 05:47:10" );
$after    = array( 'trial_ends' => $ended_now ) + $install;
$sub      = array( 'id' => '400001', 'license_id' => '2100002', 'trial_ends' => null );
$purchase = array(
	'subscription.created'    => array( 'user' => $user, 'install' => $after, 'subscription' => $sub, 'license' => $paid_lic ),
	'license.created'         => array( 'user' => $user, 'license' => $paid_lic ),
	'install.trial.cancelled' => array( 'user' => $user, 'install' => $after ),
	'payment.created'         => array( 'user' => $user, 'install' => $after ), // No licence object: read in the live body, 29 Dec 2026.
);
$bought   = array( 'PLAN' => 'pro', 'TRIAL_START' => $today, 'TRIAL_END' => $end, 'CH_TRIAL_END' => $end, 'TRIAL_SOURCE' => 'plugin' );

foreach ( orders( array_keys( $purchase ) ) as $order ) {
	fresh( 'Purchase after an in-plugin trial: ' . implode( ', ', $order ) );
	fire( 'ch', 'install.trial.started', array( 'user' => $user, 'install' => $install ) );
	foreach ( $order as $type ) { fire( 'ch', $type, $purchase[ $type ] ); }
	expect( $bought, array( 5, 6 ) );

	fresh( 'Purchase after a website trial: ' . implode( ', ', $order ) );
	fire( 'ch', 'user.trial.started', array( 'user' => $user ), $tdata );
	fire( 'ch', 'license.created', array( 'user' => $user, 'license' => $trial_lic ), array( 'license_id' => '2100001' ) );
	foreach ( $order as $type ) { fire( 'ch', $type, $purchase[ $type ] ); }
	expect( array( 'TRIAL_SOURCE' => 'web' ) + $bought, array( 5, 6 ) );
}

fresh( 'payment.created alone, on an install that still holds a trial end in the future → pro; the end stays' );
fire( 'ch', 'install.trial.started', array( 'user' => $user, 'install' => $install ) );
fire( 'ch', 'payment.created', array( 'user' => $user, 'install' => $install ) );
expect( $bought, array( 5, 6 ) );

fresh( 'Brevo still returns the old PLAN when install.trial.cancelled comes right after the payment → pro' );
fire( 'ch', 'install.trial.started', array( 'user' => $user, 'install' => $install ) );
$stale[ EMAIL ] = $brevo[ EMAIL ]['attributes'];
fire( 'ch', 'payment.created', $purchase['payment.created'] );
fire( 'ch', 'install.trial.cancelled', $purchase['install.trial.cancelled'] );
expect( $bought, array( 5, 6 ) );

fresh( 'The trial\'s start is handled after the purchase (a retry) → pro, with the trial\'s dates' );
fire( 'ch', 'payment.created', $purchase['payment.created'] );
fire( 'ch', 'install.trial.started', array( 'user' => $user, 'install' => $install ) );
expect( $bought, array( 5, 6 ) );

fresh( 'A website trial, a purchase, then the trial\'s own licence runs out → pro; the paid licence runs out → free' );
fire( 'ch', 'user.trial.started', array( 'user' => $user ), $tdata );
fire( 'ch', 'payment.created', $purchase['payment.created'] );
fire( 'ch', 'license.expired', array( 'user' => $user, 'license' => $trial_lic ) );
expect( array( 'PLAN' => 'pro' ), array( 5, 6 ) );
fire( 'ch', 'license.expired', array( 'user' => $user, 'license' => $paid_lic ) );
expect( array( 'PLAN' => 'free' ), array( 5, 6 ) );

fresh( 'A trial that ends unbought → free; a refund after a purchase → free' );
fire( 'ch', 'install.trial.started', array( 'user' => $user, 'install' => $install ) );
fire( 'ch', 'install.trial.expired', array( 'user' => $user, 'install' => $install ) );
expect( array( 'PLAN' => 'free' ), array( 5 ) );
fire( 'ch', 'payment.created', $purchase['payment.created'] );
expect( array( 'PLAN' => 'pro' ), array( 5, 6 ) );
fire( 'ch', 'payment.refund', $purchase['payment.created'] );
expect( array( 'PLAN' => 'free' ), array( 5, 6 ) );

fresh( 'A Win-Back purchase does not hide the end of a Customer History trial' );
fire( 'ch', 'install.trial.started', array( 'user' => $user, 'install' => $install ) );
fire( 'wb', 'payment.created', array( 'user' => $user ) );
fire( 'ch', 'install.trial.expired', array( 'user' => $user, 'install' => $install ) );
expect( array( 'PLAN' => 'free' ), array( 5, 12 ) );

fresh( 'A subscription still in its trial is no purchase' );
fire( 'ch', 'subscription.created', array( 'user' => $user, 'subscription' => array( 'trial_ends' => "$end 05:47:10" ) + $sub ) );
expect( array( 'PLAN' => '(unset)' ), array() );

fresh( 'Brevo down → 500, and the retry of the same event is handled; a third is a duplicate' );
$down = true;
check( 'answered 500', 500 === fire( 'ch', 'payment.created', $purchase['payment.created'], null, null, 'retry-1' )->status );
$down = false;
check( 'the retry answered ok', 'ok' === fire( 'ch', 'payment.created', $purchase['payment.created'], null, null, 'retry-1' )->data );
check( 'the third answered duplicate', 'duplicate' === fire( 'ch', 'payment.created', $purchase['payment.created'], null, null, 'retry-1' )->data );
expect( array( 'PLAN' => 'pro' ), array( 6 ) );
check( 'no lock is left behind', array() === $wpdb->locks, $wpdb->locks );

fresh( 'Another event of the same contact is being handled → 500, nothing written' );
$wpdb->locks[ 'pd_fsw_' . md5( EMAIL ) ] = true;
check( 'answered 500', 500 === fire( 'ch', 'payment.created', $purchase['payment.created'] )->status );
expect( array( 'PLAN' => '(unset)' ), array() );

echo "\n" . str_repeat( '-', 60 ) . "\n" . ( $fail ? "RESULT: $fail FAILED, $pass passed\n" : "RESULT: all $pass checks passed\n" );
exit( $fail ? 1 : 0 );
