<?php
/**
 * Minimal WooCommerce stand-ins for unit tests (no WordPress loaded).
 *
 * @package Asizor_Sales_Tax
 */

namespace Automattic\WooCommerce\Utilities {
	/**
	 * Records compatibility declarations.
	 */
	class FeaturesUtil {
		/**
		 * Declarations made, as [feature, file, positive].
		 *
		 * @var array
		 */
		public static $declared = array();

		/**
		 * Records one declaration.
		 *
		 * @param string $feature  Feature id.
		 * @param string $file     Plugin file.
		 * @param bool   $positive Compatible or not.
		 * @return bool
		 */
		public static function declare_compatibility( $feature, $file, $positive = true ) {
			self::$declared[] = array( $feature, $file, $positive );
			return true;
		}
	}
}

namespace Automattic\WooCommerce\Admin\Features\OnboardingTasks {
	/**
	 * Stand-in for the Home task base class.
	 */
	abstract class Task {
		/**
		 * The list the task was built for.
		 *
		 * @var mixed
		 */
		public $task_list;

		/**
		 * Builds the task.
		 *
		 * @param mixed $task_list Task list.
		 */
		public function __construct( $task_list = null ) {
			$this->task_list = $task_list;
		}
	}

	/**
	 * Stand-in for the task-list registry.
	 */
	class TaskLists {
		/**
		 * Tasks added, as [list id, task].
		 *
		 * @var array
		 */
		public static $added = array();

		/**
		 * Records a task.
		 *
		 * @param string $list_id List id.
		 * @param Task   $task    Task.
		 */
		public static function add_task( $list_id, $task ) {
			self::$added[] = array( $list_id, $task );
		}

		/**
		 * A list stand-in.
		 *
		 * @param string $id List id.
		 * @return string
		 */
		public static function get_list( $id ) {
			return 'list:' . $id;
		}
	}
}

namespace {
	/**
	 * Stand-in for WC_Tax (tax classes only).
	 */
	class WC_Tax {
		/**
		 * Tax classes as objects with slug and name.
		 *
		 * @var array
		 */
		public static $classes = array();

		/**
		 * The tax classes.
		 *
		 * @return array
		 */
		public static function get_tax_rate_classes() {
			return self::$classes;
		}
	}

	/**
	 * Stand-in for WC_Cache_Helper.
	 */
	class WC_Cache_Helper {
		/**
		 * Groups invalidated.
		 *
		 * @var string[]
		 */
		public static $invalidated = array();

		/**
		 * Records an invalidation.
		 *
		 * @param string $group Cache group.
		 */
		public static function invalidate_cache_group( $group ) {
			self::$invalidated[] = $group;
		}
	}

	/**
	 * Minimal WP_Error stand-in.
	 */
	class WP_Error {
		/**
		 * Error code.
		 *
		 * @var string
		 */
		public $code;

		/**
		 * Message.
		 *
		 * @var string
		 */
		public $message;

		/**
		 * Data.
		 *
		 * @var mixed
		 */
		public $data;

		/**
		 * Builds the error.
		 *
		 * @param string $code    Code.
		 * @param string $message Message.
		 * @param mixed  $data    Data.
		 */
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}
