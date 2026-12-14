<?php
/**
 * Plugin bootstrap.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads the plugin's classes and registers its hooks.
 */
final class Asizor_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Asizor_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Returns the single instance.
	 *
	 * @return Asizor_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers the autoloader and the hooks.
	 */
	public function boot() {
		spl_autoload_register( array( __CLASS__, 'autoload' ) );
		$this->register_hooks();
	}

	/**
	 * Maps Asizor_Foo_Bar to includes/class-foo-bar.php (or includes/admin/class-foo-bar.php).
	 *
	 * @param string $class_name Class being loaded.
	 */
	public static function autoload( $class_name ) {
		if ( 0 !== strpos( $class_name, 'Asizor_' ) ) {
			return;
		}
		$file = 'class-' . strtolower( str_replace( '_', '-', substr( $class_name, 7 ) ) ) . '.php';
		foreach ( array( 'includes/', 'includes/admin/' ) as $dir ) {
			$path = ASIZOR_ST_DIR . $dir . $file;
			if ( is_readable( $path ) ) {
				require_once $path;
				return;
			}
		}
	}

	/**
	 * Registers hooks. Nothing that can reach the network is registered until the store is connected:
	 * connecting is the merchant's explicit consent to send order data to Asizor.
	 */
	public function register_hooks() {
		// Connect flow: reaches the network only after the merchant clicks Connect.
		add_action( 'admin_post_asizor_connect', array( 'Asizor_OAuth', 'handle_connect_request' ) );
		add_action( 'admin_init', array( 'Asizor_OAuth', 'maybe_handle_callback' ) );
		add_action( 'admin_notices', array( 'Asizor_Connection', 'reconnect_notice' ) );
		add_filter( 'debug_information', array( 'Asizor_Connection', 'debug_information' ) );
		// Only fires once a connection scheduled it.
		add_action( 'asizor_refresh_token', array( 'Asizor_Connection', 'scheduled_refresh' ), 10, 1 );
		add_action( 'admin_notices', array( 'Asizor_Site_Guard', 'notice' ) );
		add_action( 'admin_post_asizor_dismiss_site_notice', array( 'Asizor_Site_Guard', 'handle_dismiss' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'asizor', 'Asizor_CLI' );
		}

		// Settings section and Home task: render only, no network before connecting.
		add_filter( 'woocommerce_get_sections_tax', array( 'Asizor_Settings_Section', 'add_section' ) );
		add_action( 'woocommerce_settings_tax', array( 'Asizor_Settings_Section', 'output' ) );
		add_action( 'admin_enqueue_scripts', array( 'Asizor_Settings_Section', 'enqueue' ) );
		add_action( 'init', array( 'Asizor_Settings_Section', 'register_home_task' ) );

		// Fires only in the request that completes a connection (the merchant's consent): sends the home state as
		// the first collecting state, then loads 24 months of orders.
		add_action( 'asizor_connected', array( 'Asizor_Store_Settings_Sync', 'on_connected' ) );
		add_action( 'asizor_connected', array( 'Asizor_Backfill', 'on_connected' ) );

		if ( ! $this->is_connected() ) {
			return;
		}
		// Checkout tax: after WooCommerce computed its own totals, classic and block checkout alike.
		add_action( 'woocommerce_after_calculate_totals', array( 'Asizor_Calculator', 'maybe_apply' ), 20 );
		add_action( 'woocommerce_order_before_calculate_taxes', array( 'Asizor_Order_Taxes', 'before_calculate_taxes' ), 10, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( 'Asizor_Order_Taxes', 'after_calculate_totals' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order', array( 'Asizor_Checkout_Meta', 'on_create_order' ), 20, 1 );
		add_action( 'woocommerce_checkout_order_created', array( 'Asizor_Checkout_Meta', 'on_order_created' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( 'Asizor_Checkout_Meta', 'on_store_api_update' ), 20, 1 );
		add_action( 'admin_notices', array( 'Asizor_Incident', 'notice' ) );
		add_action( 'admin_post_asizor_dismiss_incident', array( 'Asizor_Incident', 'handle_dismiss' ) );
		// Order recording: hooks only enqueue Action Scheduler jobs; the API is called from those jobs.
		Asizor_Recorder::register();
		add_action( Asizor_Backfill::HOOK, array( 'Asizor_Backfill', 'batch' ), 10, 2 );
		// Settings actions that reach the API.
		add_action( 'admin_post_asizor_save_settings', array( 'Asizor_Settings_Section', 'handle_save' ) );
		add_action( 'admin_post_asizor_disconnect', array( 'Asizor_Settings_Section', 'handle_disconnect' ) );
		add_action( 'admin_post_asizor_test_order', array( 'Asizor_Settings_Section', 'handle_test_order' ) );
		add_action( Asizor_Store_Settings_Sync::HOOK, array( 'Asizor_Store_Settings_Sync', 'retry' ) );
		// Dashboard widget: renders GET /v1/store/status (cached 15 minutes), decides nothing itself.
		add_action( 'wp_dashboard_setup', array( 'Asizor_Dashboard_Widget', 'register' ) );
		add_action( 'admin_enqueue_scripts', array( 'Asizor_Dashboard_Widget', 'enqueue' ) );
		add_action( 'wp_ajax_asizor_dismiss_widget', array( 'Asizor_Dashboard_Widget', 'handle_dismiss' ) );
		add_action( 'admin_notices', array( 'Asizor_Notices', 'render' ) );
		add_action( 'wp_ajax_asizor_dismiss_notice', array( 'Asizor_Notices', 'handle_dismiss' ) );
	}

	/**
	 * Whether the merchant has connected the store.
	 *
	 * @return bool
	 */
	public function is_connected() {
		$connection = get_option( 'asizor_connection', array() );
		return is_array( $connection ) && ! empty( $connection['access_token'] );
	}
}
