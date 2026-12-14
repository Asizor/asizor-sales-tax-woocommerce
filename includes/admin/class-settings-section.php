<?php
/**
 * WooCommerce > Settings > Tax > Asizor.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's one settings screen: the connect box with three inline steps before connecting; once connected,
 * the status line, collecting states, ship-from, category mapping and a test order.
 *
 * The section renders inside WooCommerce's settings form, so its buttons post to admin-post.php through
 * formaction, each checked against the section nonce and manage_woocommerce.
 */
final class Asizor_Settings_Section {

	const ID    = 'asizor';
	const NONCE = 'asizor_settings';
	const FIELD = '_asizor_nonce';

	/**
	 * Adds the section to the Tax tab.
	 *
	 * @param array $sections Section id => label.
	 * @return array
	 */
	public static function add_section( $sections ) {
		$sections             = is_array( $sections ) ? $sections : array();
		$sections[ self::ID ] = __( 'Asizor', 'asizor-sales-tax' );
		return $sections;
	}

	/**
	 * URL of the section.
	 *
	 * @param array $args Extra query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=wc-settings&tab=tax&section=' . self::ID ) );
	}

	/**
	 * Whether the current admin screen is this section.
	 *
	 * @return bool
	 */
	public static function is_current() {
		global $current_section;
		return self::ID === $current_section;
	}

	/**
	 * Loads the section's stylesheet on the section only.
	 */
	public static function enqueue() {
		if ( self::is_current() ) {
			wp_enqueue_style( 'asizor-sales-tax-admin', plugins_url( 'assets/admin.css', ASIZOR_ST_DIR . 'asizor-sales-tax.php' ), array(), ASIZOR_ST_VERSION );
		}
	}

	/**
	 * Hooked on woocommerce_settings_tax: renders the section and hides WooCommerce's own Save button.
	 */
	public static function output() {
		if ( ! self::is_current() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$GLOBALS['hide_save_button'] = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce's documented switch.
		self::render();
	}

	/**
	 * Renders the section for the connection state.
	 */
	public static function render() {
		echo '<div class="asizor-settings">';
		self::render_notice();
		if ( in_array( Asizor_Connection::state(), array( 'not_connected', 'disconnected' ), true ) ) {
			self::render_steps( 1 );
			self::render_connect_box();
		} else {
			$step = self::setup_step();
			if ( $step ) {
				self::render_steps( $step );
			}
			self::render_connected();
		}
		echo '</div>';
	}

	/**
	 * Setup step once connected: 2 until the settings were saved once, 3 until a test order ran, then 0 (done).
	 *
	 * @return int
	 */
	public static function setup_step() {
		$settings = Asizor_Category_Map::settings();
		$setup    = isset( $settings['setup'] ) && is_array( $settings['setup'] ) ? $settings['setup'] : array();
		if ( empty( $setup['products'] ) ) {
			return 2;
		}
		return empty( $setup['tested'] ) ? 3 : 0;
	}

	/**
	 * Marks a setup step done.
	 *
	 * @param string $step products or tested.
	 */
	public static function mark_setup( $step ) {
		$settings          = Asizor_Category_Map::settings();
		$setup             = isset( $settings['setup'] ) && is_array( $settings['setup'] ) ? $settings['setup'] : array();
		$setup[ $step ]    = true;
		$settings['setup'] = $setup;
		Asizor_Store_Settings_Sync::save_settings( $settings );
	}

	/**
	 * The three-step progress indicator.
	 *
	 * @param int $current Current step (1-3).
	 */
	public static function render_steps( $current ) {
		$steps = array(
			1 => __( 'Connect', 'asizor-sales-tax' ),
			2 => __( 'Your products', 'asizor-sales-tax' ),
			3 => __( 'Try a test order', 'asizor-sales-tax' ),
		);
		echo '<ol class="asizor-steps">';
		foreach ( $steps as $number => $label ) {
			$class = $number < $current ? 'done' : ( $number === $current ? 'on' : '' );
			printf(
				'<li class="%1$s"%2$s>%3$s. %4$s</li>',
				esc_attr( $class ),
				$number === $current ? ' aria-current="step"' : '',
				esc_html( (string) $number ),
				esc_html( $label )
			);
		}
		echo '</ol>';
	}

	/**
	 * The connect box: what Asizor does, what it receives, and the Connect button.
	 */
	public static function render_connect_box() {
		echo '<div class="postbox asizor-connect"><div class="inside">';
		echo '<h2>' . esc_html__( 'Connect your store to Asizor', 'asizor-sales-tax' ) . '</h2>';
		echo '<p>' . esc_html__( "Asizor works out the tax for each order from the customer's address, for all 50 states and DC. Connecting takes about a minute: sign in or create a free account, and you're sent back here. No keys to copy.", 'asizor-sales-tax' ) . '</p>';
		if ( Asizor_OAuth::redirect_allowed( Asizor_OAuth::callback_url() ) ) {
			printf( '<p><a class="button button-primary button-hero" href="%1$s">%2$s</a></p>', esc_url( Asizor_OAuth::connect_url() ), esc_html__( 'Connect to Asizor', 'asizor-sales-tax' ) );
		} else {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Asizor needs your site to use https before it can connect, because the sign-in sends you back to this site. Turn on https for your site, then connect.', 'asizor-sales-tax' ) . '</p></div>';
			echo '<p><button type="button" class="button button-primary button-hero" disabled>' . esc_html__( 'Connect to Asizor', 'asizor-sales-tax' ) . '</button></p>';
		}
		printf(
			'<p class="description">%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a></p>',
			esc_html__( 'Asizor receives ship-to addresses, cart and order totals, and order IDs to calculate and record tax.', 'asizor-sales-tax' ),
			esc_url( 'https://asizor.com/trust' ),
			esc_html__( 'Learn more', 'asizor-sales-tax' )
		);
		echo '</div></div>';
	}

	/**
	 * The connected settings.
	 */
	public static function render_connected() {
		$connection = Asizor_Connection::get();
		$current    = Asizor_Store_Settings_Sync::current();
		$ship_from  = $current['ship_from'];
		$env        = 'development' === Asizor_Connection::environment() ? __( 'Development', 'asizor-sales-tax' ) : __( 'Production', 'asizor-sales-tax' );

		printf(
			'<p class="asizor-status"><span class="asizor-mark" aria-hidden="true"></span> %1$s</p>',
			esc_html(
				sprintf(
					/* translators: 1: site address, 2: Production or Development */
					__( 'Connected to Asizor as %1$s · %2$s', 'asizor-sales-tax' ),
					isset( $connection['site_host'] ) ? $connection['site_host'] : '',
					$env
				)
			)
		);
		if ( get_option( Asizor_Store_Settings_Sync::ERROR ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( "Your collecting states are saved here but Asizor hasn't received them yet. It will try again in a few minutes.", 'asizor-sales-tax' ) . '</p></div>';
		}
		self::render_backfill();

		wp_nonce_field( self::NONCE, self::FIELD );
		echo '<h2>' . esc_html__( 'Sales tax', 'asizor-sales-tax' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="asizor_collecting_states">' . esc_html__( 'States where you collect tax', 'asizor-sales-tax' ) . '</label></th><td>';
		echo '<select id="asizor_collecting_states" name="asizor[collecting_states][]" multiple="multiple" class="wc-enhanced-select asizor-states">';
		foreach ( self::us_states() as $code => $name ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $code ), selected( in_array( $code, $current['collecting_states'], true ), true, false ), esc_html( $name ) );
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Checkout charges tax only for customers in these states. Start with your home state and add a state once you register to collect there.', 'asizor-sales-tax' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Ship-from address', 'asizor-sales-tax' ) . '</th><td><fieldset class="asizor-address">';
		self::render_address_fields( 'asizor[ship_from]', 'asizor_ship_from', $ship_from );
		echo '<p class="description">' . esc_html__( 'Some states tax by where you ship from. Asizor uses this address for them.', 'asizor-sales-tax' ) . '</p></fieldset></td></tr>';
		echo '</tbody></table>';

		self::render_category_map();

		printf(
			'<p class="submit"><button type="submit" class="button button-primary" formaction="%1$s" name="action" value="asizor_save_settings">%2$s</button></p>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_html__( 'Save changes', 'asizor-sales-tax' )
		);

		Asizor_Test_Order::render( $ship_from );

		echo '<h2>' . esc_html__( 'Connection', 'asizor-sales-tax' ) . '</h2>';
		printf(
			'<p class="submit"><button type="submit" class="button" formaction="%1$s" name="action" value="asizor_disconnect">%2$s</button></p>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_html__( 'Disconnect', 'asizor-sales-tax' )
		);
	}

	/**
	 * Address inputs (line 1, city, state, ZIP); the country is always US.
	 *
	 * @param string $name    Input name prefix.
	 * @param string $id      Input id prefix.
	 * @param array  $address Values.
	 */
	public static function render_address_fields( $name, $id, array $address ) {
		$fields = array(
			'line1'       => __( 'Address', 'asizor-sales-tax' ),
			'city'        => __( 'City', 'asizor-sales-tax' ),
			'postal_code' => __( 'ZIP code', 'asizor-sales-tax' ),
		);
		foreach ( $fields as $key => $label ) {
			printf(
				'<label for="%1$s_%2$s">%3$s</label> <input type="text" id="%1$s_%2$s" name="%4$s[%2$s]" value="%5$s" /> ',
				esc_attr( $id ),
				esc_attr( $key ),
				esc_html( $label ),
				esc_attr( $name ),
				esc_attr( isset( $address[ $key ] ) ? (string) $address[ $key ] : '' )
			);
			if ( 'city' === $key ) {
				printf( '<label for="%1$s_state">%2$s</label> <select id="%1$s_state" name="%3$s[state]">', esc_attr( $id ), esc_html__( 'State', 'asizor-sales-tax' ), esc_attr( $name ) );
				foreach ( self::us_states() as $code => $state_name ) {
					printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $code ), selected( isset( $address['state'] ) ? $address['state'] : '', $code, false ), esc_html( $state_name ) );
				}
				echo '</select> ';
			}
		}
	}

	/**
	 * Tax class and product category mapping to Asizor categories.
	 */
	public static function render_category_map() {
		$settings  = Asizor_Category_Map::settings();
		$class_map = isset( $settings['class_map'] ) && is_array( $settings['class_map'] ) ? $settings['class_map'] : array();
		$cat_map   = isset( $settings['product_cat_map'] ) && is_array( $settings['product_cat_map'] ) ? $settings['product_cat_map'] : array();
		$options   = Asizor_Category_Map::options();

		echo '<h2>' . esc_html__( 'Product types', 'asizor-sales-tax' ) . '</h2>';
		echo '<p>' . esc_html__( 'Some states tax products differently (clothing, food, digital goods). Most stores only need the default. Not sure? Leave the default. You can set a single product on its edit screen.', 'asizor-sales-tax' ) . '</p>';
		if ( is_wp_error( $options ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( "Asizor's product types couldn't be loaded right now, so only the default is offered. Reload the page to try again.", 'asizor-sales-tax' ) . '</p></div>';
			$options = array();
		}

		echo '<table class="widefat striped asizor-map"><thead><tr><th scope="col">' . esc_html__( 'WooCommerce tax class', 'asizor-sales-tax' ) . '</th><th scope="col">' . esc_html__( 'Taxed as', 'asizor-sales-tax' ) . '</th></tr></thead><tbody>';
		foreach ( self::tax_classes() as $slug => $name ) {
			printf( '<tr><td><label for="asizor_class_%1$s">%2$s</label></td><td>', esc_attr( $slug ), esc_html( $name ) );
			self::render_category_select( 'asizor[class_map][' . $slug . ']', 'asizor_class_' . $slug, $options, isset( $class_map[ $slug ] ) ? (string) $class_map[ $slug ] : '' );
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		$terms = function_exists( 'get_terms' ) ? get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 200,
			)
		) : array();
		if ( ! is_array( $terms ) || ! $terms ) {
			return;
		}
		echo '<details class="asizor-cats"><summary>' . esc_html__( 'Optional: set a type by product category (overrides the tax class)', 'asizor-sales-tax' ) . '</summary>';
		echo '<table class="widefat striped asizor-map"><thead><tr><th scope="col">' . esc_html__( 'WooCommerce category', 'asizor-sales-tax' ) . '</th><th scope="col">' . esc_html__( 'Taxed as', 'asizor-sales-tax' ) . '</th></tr></thead><tbody>';
		foreach ( $terms as $term ) {
			$term_id = (int) $term->term_id;
			printf( '<tr><td><label for="asizor_cat_%1$d">%2$s</label></td><td>', esc_attr( (string) $term_id ), esc_html( $term->name ) );
			self::render_category_select( 'asizor[product_cat_map][' . $term_id . ']', 'asizor_cat_' . $term_id, $options, isset( $cat_map[ $term_id ] ) ? (string) $cat_map[ $term_id ] : '' );
			echo '</td></tr>';
		}
		echo '</tbody></table></details>';
	}

	/**
	 * One category dropdown; the empty value is general merchandise.
	 *
	 * @param string $name     Input name.
	 * @param string $id       Input id.
	 * @param array  $options  Category id => name.
	 * @param string $selected Saved value.
	 */
	public static function render_category_select( $name, $id, array $options, $selected ) {
		if ( '' !== $selected && ! isset( $options[ $selected ] ) ) {
			$options[ $selected ] = $selected; // Keep a saved value the list did not return.
		}
		printf( '<select id="%1$s" name="%2$s">', esc_attr( $id ), esc_attr( $name ) );
		printf( '<option value="">%s</option>', esc_html__( 'General merchandise (default)', 'asizor-sales-tax' ) );
		foreach ( $options as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $value ), selected( $selected, (string) $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * Progress of the past-orders load.
	 */
	public static function render_backfill() {
		$backfill = get_option( 'asizor_backfill', array() );
		if ( ! is_array( $backfill ) || empty( $backfill['status'] ) ) {
			return;
		}
		$loaded = isset( $backfill['loaded'] ) ? (int) $backfill['loaded'] : 0;
		switch ( $backfill['status'] ) {
			case 'running':
				/* translators: %d: orders loaded so far */
				$line = sprintf( __( 'Loading your past orders so Asizor can track where you sell: %d so far.', 'asizor-sales-tax' ), $loaded );
				break;
			case 'complete':
				/* translators: %d: orders loaded */
				$line = sprintf( __( 'Past orders loaded: %d.', 'asizor-sales-tax' ), $loaded );
				break;
			case 'stopped_at_allowance':
				/* translators: 1: orders loaded, 2: date of the first order not loaded */
				$line = sprintf( __( "Loaded %1\$d past orders. Orders before %2\$s weren't loaded because your plan's order history is full.", 'asizor-sales-tax' ), $loaded, isset( $backfill['skipped_before'] ) ? (string) $backfill['skipped_before'] : '' );
				break;
			case 'failed':
				/* translators: %d: orders loaded */
				$line = sprintf( __( 'Loading past orders stopped after %d because Asizor could not be reached. New orders are still recorded.', 'asizor-sales-tax' ), $loaded );
				break;
			default:
				return;
		}
		echo '<p class="asizor-backfill">' . esc_html( $line ) . '</p>';
	}

	/**
	 * Message after a redirect back to the section.
	 */
	public static function render_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flags set by our own redirects.
		$notice = isset( $_GET['asizor_notice'] ) ? sanitize_key( wp_unslash( $_GET['asizor_notice'] ) ) : '';
		$result = isset( $_GET['asizor_result'] ) ? sanitize_key( wp_unslash( $_GET['asizor_result'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$messages = array(
			'saved'             => array( 'success', __( 'Settings saved.', 'asizor-sales-tax' ) ),
			'sync_retry'        => array( 'warning', __( "Settings saved here, but Asizor couldn't be reached to update your collecting states. It will try again in 5 minutes.", 'asizor-sales-tax' ) ),
			'sync_failed'       => array( 'warning', __( 'Settings saved here, but Asizor did not accept your collecting states. Check them and save again.', 'asizor-sales-tax' ) ),
			'invalid_ship_from' => array( 'error', __( 'Nothing was saved: the ship-from address needs a US state and a 5-digit ZIP code.', 'asizor-sales-tax' ) ),
			'disconnected'      => array( 'success', __( 'Disconnected. Checkout uses your WooCommerce tax rates again.', 'asizor-sales-tax' ) ),
		);
		if ( 'connected' === $result ) {
			$notice = 'connected';

			$messages['connected'] = array( 'success', __( 'Connected. Checkout now calculates tax with Asizor for the states where you collect.', 'asizor-sales-tax' ) );
		} elseif ( '' !== $result ) {
			/* translators: %s: error code */
			$messages['result'] = array( 'error', sprintf( __( "The connection didn't finish (%s). Click Connect to try again.", 'asizor-sales-tax' ), $result ) );

			$notice = 'result';
		}
		if ( isset( $messages[ $notice ] ) ) {
			printf( '<div class="notice notice-%1$s inline"><p>%2$s</p></div>', esc_attr( $messages[ $notice ][0] ), esc_html( $messages[ $notice ][1] ) );
		}
	}

	/**
	 * Validates and stores the submitted settings, then syncs collecting states and ship-from.
	 *
	 * @param array $input Submitted asizor[...] values (already unslashed and cleaned).
	 * @return string Notice code for the redirect.
	 */
	public static function save( array $input ) {
		$ship_from = Asizor_Cart_Request::normalize_address(
			array_merge( isset( $input['ship_from'] ) && is_array( $input['ship_from'] ) ? $input['ship_from'] : array(), array( 'country' => 'US' ) )
		);
		if ( null === $ship_from ) {
			return 'invalid_ship_from';
		}
		$states = isset( $input['collecting_states'] ) && is_array( $input['collecting_states'] ) ? array_map( 'strtoupper', array_map( 'strval', $input['collecting_states'] ) ) : array();
		$states = array_values( array_unique( array_intersect( $states, explode( ' ', Asizor_Cart_Request::US_STATES ) ) ) );
		sort( $states );

		$settings                      = Asizor_Category_Map::settings();
		$settings['collecting_states'] = $states;
		$settings['ship_from']         = $ship_from;
		$settings['class_map']         = self::clean_map( isset( $input['class_map'] ) ? $input['class_map'] : array(), array_keys( self::tax_classes() ) );
		$settings['product_cat_map']   = self::clean_map( isset( $input['product_cat_map'] ) ? $input['product_cat_map'] : array(), null );
		$setup                         = isset( $settings['setup'] ) && is_array( $settings['setup'] ) ? $settings['setup'] : array();
		$setup['products']             = true;
		$settings['setup']             = $setup;
		Asizor_Store_Settings_Sync::save_settings( $settings );

		$result = Asizor_Store_Settings_Sync::push();
		if ( ! is_wp_error( $result ) ) {
			return 'saved';
		}
		return in_array( $result->get_error_code(), Asizor_Store_Settings_Sync::RETRYABLE, true ) ? 'sync_retry' : 'sync_failed';
	}

	/**
	 * Admin-post: save.
	 */
	public static function handle_save() {
		self::guard();
		$input = isset( $_POST['asizor'] ) && is_array( $_POST['asizor'] ) ? wc_clean( wp_unslash( $_POST['asizor'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		self::redirect( array( 'asizor_notice' => self::save( $input ) ) );
	}

	/**
	 * Admin-post: test order.
	 */
	public static function handle_test_order() {
		self::guard();
		$input = isset( $_POST['asizor_test'] ) && is_array( $_POST['asizor_test'] ) ? wc_clean( wp_unslash( $_POST['asizor_test'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		Asizor_Test_Order::run_and_store( $input );
		self::redirect( array(), 'asizor-test-order' );
	}

	/**
	 * Admin-post: disconnect.
	 */
	public static function handle_disconnect() {
		self::guard();
		Asizor_Connection::disconnect();
		self::redirect( array( 'asizor_notice' => 'disconnected' ) );
	}

	/**
	 * Capability and nonce check for every action.
	 */
	public static function guard() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You need permission to manage WooCommerce to change Asizor settings.', 'asizor-sales-tax' ), 403 );
		}
		check_admin_referer( self::NONCE, self::FIELD );
	}

	/**
	 * Registers the WooCommerce Home task when the task-list API exists (it is internal to WooCommerce and may move).
	 */
	public static function register_home_task() {
		$lists = 'Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists';
		if ( ! class_exists( $lists ) || ! class_exists( 'Automattic\WooCommerce\Admin\Features\OnboardingTasks\Task' ) ) {
			return;
		}
		$lists::add_task( 'extended', new Asizor_Home_Task( $lists::get_list( 'extended' ) ) );
	}

	/**
	 * The 50 states and DC, code => name.
	 *
	 * @return array<string,string>
	 */
	public static function us_states() {
		$names = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states( 'US' ) : array();
		$out   = array();
		foreach ( explode( ' ', Asizor_Cart_Request::US_STATES ) as $code ) {
			$out[ $code ] = isset( $names[ $code ] ) ? (string) $names[ $code ] : $code;
		}
		return $out;
	}

	/**
	 * WooCommerce tax classes, slug => name, the standard class first under the key 'standard'.
	 *
	 * @return array<string,string>
	 */
	public static function tax_classes() {
		$classes = array( 'standard' => __( 'Standard rate', 'asizor-sales-tax' ) );
		if ( class_exists( 'WC_Tax' ) ) {
			foreach ( WC_Tax::get_tax_rate_classes() as $class ) {
				$classes[ (string) $class->slug ] = (string) $class->name;
			}
		}
		return $classes;
	}

	/**
	 * Keeps non-empty category codes for allowed keys (null: any positive integer key).
	 *
	 * @param mixed         $map     Submitted map.
	 * @param string[]|null $allowed Allowed keys.
	 * @return array
	 */
	private static function clean_map( $map, $allowed ) {
		$out = array();
		foreach ( is_array( $map ) ? $map : array() as $key => $code ) {
			$code = is_scalar( $code ) ? trim( (string) $code ) : '';
			if ( ! preg_match( '/^[A-Za-z0-9_.\-]{1,64}$/', $code ) ) {
				continue;
			}
			if ( null === $allowed ) {
				if ( (int) $key > 0 ) {
					$out[ (int) $key ] = $code;
				}
			} elseif ( in_array( (string) $key, $allowed, true ) ) {
				$out[ (string) $key ] = $code;
			}
		}
		return $out;
	}

	/**
	 * Redirects back to the section and stops.
	 *
	 * @param array  $args   Query arguments.
	 * @param string $anchor Fragment.
	 */
	private static function redirect( array $args, $anchor = '' ) {
		wp_safe_redirect( self::url( $args ) . ( '' === $anchor ? '' : '#' . $anchor ) );
		exit;
	}
}
