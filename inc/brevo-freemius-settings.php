<?php
/**
 * Plugin Name: Brevo + Freemius Webhook Settings
 * Description: Adds Settings → Brevo & Freemius: the Brevo API key, the lifecycle list IDs, and the Freemius webhook token and each product's secret. Portable — drop it into any WordPress site.
 * Version:     1.0.0
 * Author:      PureDevs
 * License:     GPL-2.0-or-later
 * Text Domain: brevo-freemius-settings
 *
 * ---------------------------------------------------------------------------
 * WHAT THIS IS
 *
 * A self-contained settings screen for a Freemius → Brevo integration. It only stores values; the
 * code that consumes them lives elsewhere (in the PureDevs theme: inc/webhook.php for the Freemius
 * receiver, inc/forms.php for the lead-magnet form).
 *
 * HOW TO USE IT ON ANOTHER SITE
 *   - As a plugin:    copy to wp-content/plugins/brevo-freemius-settings.php and activate, or
 *   - As an mu-plugin: copy to wp-content/mu-plugins/ (loads automatically, cannot be deactivated), or
 *   - From a theme:   require_once get_theme_file_path( 'inc/brevo-freemius-settings.php' );
 *
 * OPTION KEYS are deliberately the pd_* names the webhook already reads — do not rename them without
 * updating the consumer. Function names use a pdbf_ prefix so this file can sit alongside the
 * PureDevs theme's inc/theme-options.php, which registers the same options in the Customizer.
 * Both UIs edit the same wp_options rows: same values, two places to edit them, no conflict.
 *
 * wp-config constants (PD_BREVO_API_KEY, PD_FS_SECRET_KEY, …) take precedence over anything saved
 * here. When one is defined, this screen shows the field disabled and says so.
 * ---------------------------------------------------------------------------
 *
 * @package brevo-freemius-settings
 */

defined( 'ABSPATH' ) || exit;

/** Settings group / page slug. */
defined( 'PDBF_GROUP' ) || define( 'PDBF_GROUP', 'pdbf_settings' );
defined( 'PDBF_PAGE' ) || define( 'PDBF_PAGE', 'pdbf-settings' );

/** REST route the Freemius webhook posts to — used to build the copy-paste URL on the settings page. */
defined( 'PDBF_WEBHOOK_ROUTE' ) || define( 'PDBF_WEBHOOK_ROUTE', 'puredevs/v1/freemius' );

// Everything below is wrapped in a function_exists guard so a second include is inert — a plain
// early `return` would not help, because top-level function declarations are bound at compile time.
if ( ! function_exists( 'pdbf_fields' ) ) :

/**
 * Every setting, in render order.
 *
 * key => [ section, label, type, sanitize_callback, description, wp-config constant ]
 * type: text | number | password
 */
function pdbf_fields() {
	return array(
		'pd_brevo_api_key'         => array(
			'section'  => 'pdbf_brevo',
			'label'    => __( 'Brevo API key (v3)', 'brevo-freemius-settings' ),
			'type'     => 'password',
			'sanitize' => 'sanitize_text_field',
			'desc'     => __( 'Brevo → SMTP &amp; API → API keys. Starts with "xkeysib-".', 'brevo-freemius-settings' ),
			'constant' => 'PD_BREVO_API_KEY',
		),
		'pd_brevo_list_id'         => array(
			'section'  => 'pdbf_brevo',
			'label'    => __( 'List ID — Leads (lead magnet)', 'brevo-freemius-settings' ),
			'type'     => 'number',
			'sanitize' => 'absint',
			'desc'     => __( 'Website PDF / newsletter signups.', 'brevo-freemius-settings' ),
			'constant' => 'PD_BREVO_LIST_LEADS',
		),
		'pd_brevo_list_free'       => array(
			'section'  => 'pdbf_brevo',
			'label'    => __( 'List ID — Free — Opted In', 'brevo-freemius-settings' ),
			'type'     => 'number',
			'sanitize' => 'absint',
			'desc'     => __( 'Free users who consented. Triggers the Welcome automation.', 'brevo-freemius-settings' ),
			'constant' => 'PD_BREVO_LIST_FREE',
		),
		'pd_brevo_list_trial'      => array(
			'section'  => 'pdbf_brevo',
			'label'    => __( 'List ID — Trial — Active (Customer History)', 'brevo-freemius-settings' ),
			'type'     => 'number',
			'sanitize' => 'absint',
			'desc'     => __( 'Anyone on a Pro trial. Triggers the trial sequence.', 'brevo-freemius-settings' ),
			'constant' => 'PD_BREVO_LIST_TRIAL',
		),
		'pd_brevo_list_pro'        => array(
			'section'  => 'pdbf_brevo',
			'label'    => __( 'List ID — Customers — Pro (Customer History)', 'brevo-freemius-settings' ),
			'type'     => 'number',
			'sanitize' => 'absint',
			'desc'     => __( 'Paying and lifetime licences.', 'brevo-freemius-settings' ),
			'constant' => 'PD_BREVO_LIST_PRO',
		),
		'pd_brevo_list_trial_wb'   => array(
			'section'  => 'pdbf_brevo',
			'label'    => __( 'List ID — Trial — Win-Back', 'brevo-freemius-settings' ),
			'type'     => 'number',
			'sanitize' => 'absint',
			'desc'     => __( 'Anyone on a Win-Back trial. Triggers the Win-Back trial track.', 'brevo-freemius-settings' ),
			'constant' => 'PD_BREVO_LIST_TRIAL_WB',
		),
		'pd_brevo_list_pro_wb'     => array(
			'section'  => 'pdbf_brevo',
			'label'    => __( 'List ID — Customers — Win-Back', 'brevo-freemius-settings' ),
			'type'     => 'number',
			'sanitize' => 'absint',
			'desc'     => __( 'Paying Win-Back licences.', 'brevo-freemius-settings' ),
			'constant' => 'PD_BREVO_LIST_PRO_WB',
		),
		'pd_brevo_list_uninstalled' => array(
			'section'  => 'pdbf_brevo',
			'label'    => __( 'List ID — Uninstalled', 'brevo-freemius-settings' ),
			'type'     => 'number',
			'sanitize' => 'absint',
			'desc'     => __( 'Either plugin uninstalled. Every automation exits on it.', 'brevo-freemius-settings' ),
			'constant' => 'PD_BREVO_LIST_UNINSTALLED',
		),
		'pd_fs_url_token'          => array(
			'section'  => 'pdbf_freemius',
			'label'    => __( 'Webhook URL token', 'brevo-freemius-settings' ),
			'type'     => 'password',
			'sanitize' => 'sanitize_text_field',
			'desc'     => __( 'Any random 32+ character string. It must match the ?token= value in the URL you register with Freemius.', 'brevo-freemius-settings' ),
			'constant' => 'PD_FS_URL_TOKEN',
		),
		'pd_fs_secret_key'         => array(
			'section'  => 'pdbf_freemius',
			'label'    => __( 'Secret key — Customer History (7511)', 'brevo-freemius-settings' ),
			'type'     => 'password',
			'sanitize' => 'sanitize_text_field',
			'desc'     => __( 'Freemius → Customer History → Settings → Secret Key. Verifies the X-Signature HMAC on this product\'s events.', 'brevo-freemius-settings' ),
			'constant' => 'PD_FS_SECRET_KEY',
		),
		'pd_fs_secret_key_wb'      => array(
			'section'  => 'pdbf_freemius',
			'label'    => __( 'Secret key — Win-Back (45267)', 'brevo-freemius-settings' ),
			'type'     => 'password',
			'sanitize' => 'sanitize_text_field',
			'desc'     => __( 'Freemius → Win-Back → Settings → Secret Key. Each product signs its events with its own key.', 'brevo-freemius-settings' ),
			'constant' => 'PD_FS_SECRET_KEY_WB',
		),
	);
}

/**
 * Read one of these settings: wp-config constant first, then the stored option.
 *
 * Mirrors pd_fsw_cfg() in the PureDevs theme's inc/webhook.php — that consumer does its own lookup,
 * so this helper is only here to make the file useful standalone.
 *
 * @param string $key     Option key from pdbf_fields().
 * @param mixed  $default Returned when neither source has a value.
 * @return mixed
 */
function pdbf_opt( $key, $default = '' ) {
	$fields = pdbf_fields();
	if ( isset( $fields[ $key ]['constant'] ) ) {
		$const = $fields[ $key ]['constant'];
		if ( defined( $const ) && '' !== constant( $const ) && null !== constant( $const ) ) {
			return constant( $const );
		}
	}
	$value = get_option( $key, $default );
	return ( '' === $value || false === $value || null === $value ) ? $default : $value;
}

/** True when a wp-config constant is overriding this option (so the stored value is ignored). */
function pdbf_is_overridden( $key ) {
	$fields = pdbf_fields();
	$const  = isset( $fields[ $key ]['constant'] ) ? $fields[ $key ]['constant'] : '';
	return ( $const && defined( $const ) && '' !== constant( $const ) );
}

/** Register the settings, sections and fields. */
function pdbf_register_settings() {
	add_settings_section(
		'pdbf_brevo',
		__( 'Brevo', 'brevo-freemius-settings' ),
		'pdbf_section_brevo',
		PDBF_PAGE
	);
	add_settings_section(
		'pdbf_freemius',
		__( 'Freemius webhook', 'brevo-freemius-settings' ),
		'pdbf_section_freemius',
		PDBF_PAGE
	);

	foreach ( pdbf_fields() as $key => $field ) {
		register_setting(
			PDBF_GROUP,
			$key,
			array(
				'type'              => ( 'number' === $field['type'] ) ? 'integer' : 'string',
				'sanitize_callback' => $field['sanitize'],
				'default'           => '',
			)
		);
		add_settings_field(
			$key,
			esc_html( $field['label'] ),
			'pdbf_render_field',
			PDBF_PAGE,
			$field['section'],
			array( 'key' => $key, 'label_for' => $key )
		);
	}
}
add_action( 'admin_init', 'pdbf_register_settings' );

/** Intro copy for the Brevo section. */
function pdbf_section_brevo() {
	echo '<p>' . esc_html__( 'A list ID is the number in the list URL in Brevo (…/contacts/list/123). Leave a list blank to disable the moves that use it.', 'brevo-freemius-settings' ) . '</p>';
}

/** Intro copy for the Freemius section. */
function pdbf_section_freemius() {
	echo '<p>' . esc_html__( 'These values authenticate incoming Freemius events: one URL token for the endpoint, and one secret key per product. Each must match the Freemius dashboard.', 'brevo-freemius-settings' ) . '</p>';
}

/** Render one input. */
function pdbf_render_field( $args ) {
	$fields = pdbf_fields();
	$key    = $args['key'];
	if ( ! isset( $fields[ $key ] ) ) {
		return;
	}
	$field      = $fields[ $key ];
	$overridden = pdbf_is_overridden( $key );
	$value      = $overridden ? '' : (string) get_option( $key, '' );
	$type       = ( 'number' === $field['type'] ) ? 'number' : ( 'password' === $field['type'] ? 'password' : 'text' );
	$class      = ( 'number' === $type ) ? 'small-text' : 'regular-text';

	printf(
		'<input type="%1$s" id="%2$s" name="%2$s" value="%3$s" class="%4$s" autocomplete="off"%5$s />',
		esc_attr( $type ),
		esc_attr( $key ),
		esc_attr( $value ),
		esc_attr( $class ),
		$overridden ? ' disabled="disabled"' : ''
	);

	if ( $overridden ) {
		printf(
			'<p class="description" style="color:#b32d2e"><strong>%s</strong></p>',
			sprintf(
				/* translators: %s: PHP constant name. */
				esc_html__( 'Set in wp-config.php as %s — anything saved here is ignored.', 'brevo-freemius-settings' ),
				esc_html( $field['constant'] )
			)
		);
	} elseif ( ! empty( $field['desc'] ) ) {
		printf( '<p class="description">%s</p>', wp_kses( $field['desc'], array( 'code' => array(), 'strong' => array(), 'em' => array(), 'a' => array( 'href' => array() ) ) ) );
	}
}

/** Add Settings → Brevo & Freemius. */
function pdbf_admin_menu() {
	add_options_page(
		__( 'Brevo &amp; Freemius', 'brevo-freemius-settings' ),
		__( 'Brevo &amp; Freemius', 'brevo-freemius-settings' ),
		'manage_options',
		PDBF_PAGE,
		'pdbf_render_page'
	);
}
add_action( 'admin_menu', 'pdbf_admin_menu' );

/** The settings page. */
function pdbf_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$token        = (string) pdbf_opt( 'pd_fs_url_token' );
	$webhook_url  = rest_url( PDBF_WEBHOOK_ROUTE );
	$webhook_url .= ( $token ? '?token=' . rawurlencode( $token ) : '?token=' . __( 'SET-A-TOKEN-BELOW', 'brevo-freemius-settings' ) );
	?>
	<div class="wrap">
		<h1><?php echo esc_html__( 'Brevo &amp; Freemius', 'brevo-freemius-settings' ); ?></h1>

		<h2><?php echo esc_html__( 'Webhook endpoint', 'brevo-freemius-settings' ); ?></h2>
		<p><?php echo esc_html__( 'Register this URL in the Freemius dashboard, under Webhooks, for each product (Customer History and Win-Back):', 'brevo-freemius-settings' ); ?></p>
		<p>
			<input type="text" readonly="readonly" class="large-text code" onfocus="this.select()"
				value="<?php echo esc_attr( $webhook_url ); ?>" />
		</p>
		<p class="description">
			<?php echo esc_html__( 'Requires pretty permalinks (Settings → Permalinks — anything but "Plain") and a reachable public URL. It only responds once the token and the product secret keys below are set.', 'brevo-freemius-settings' ); ?>
		</p>

		<form action="options.php" method="post">
			<?php
			settings_fields( PDBF_GROUP );
			do_settings_sections( PDBF_PAGE );
			submit_button();
			?>
		</form>
	</div>
	<?php
}

endif; // ! function_exists( 'pdbf_fields' )
