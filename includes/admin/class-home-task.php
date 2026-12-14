<?php
/**
 * WooCommerce Home task: connect Asizor.
 *
 * Loaded only after Asizor_Settings_Section::register_home_task() confirmed the Task class exists.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Admin\Features\OnboardingTasks\Task;

/**
 * One task linking to the Asizor section until the store is connected.
 */
class Asizor_Home_Task extends Task {

	/**
	 * Task id.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'asizor-sales-tax-connect';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function get_title() {
		return __( 'Connect Asizor to charge the right sales tax', 'asizor-sales-tax' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function get_content() {
		return __( "Asizor works out the tax for each order from the customer's address, for all 50 states and DC.", 'asizor-sales-tax' );
	}

	/**
	 * Time estimate.
	 *
	 * @return string
	 */
	public function get_time() {
		return __( '1 minute', 'asizor-sales-tax' );
	}

	/**
	 * Where the task links.
	 *
	 * @return string
	 */
	public function get_action_url() {
		return Asizor_Settings_Section::url();
	}

	/**
	 * Done once connected.
	 *
	 * @return bool
	 */
	public function is_complete() {
		return ! in_array( Asizor_Connection::state(), array( 'not_connected', 'disconnected' ), true );
	}
}
