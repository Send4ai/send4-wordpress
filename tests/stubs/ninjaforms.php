<?php
/**
 * Hand-written Ninja Forms stubs, for static analysis only.
 *
 * Ninja Forms is free, but it is not a dev dependency: Send4_Adapter_Ninjaforms
 * reads its tables with $wpdb rather than calling its model API, so the only
 * plugin symbols the adapter names are the two it checks for in is_available().
 * They are declared here so PHPStan can resolve those checks.
 *
 * @see https://github.com/Saturday-Drive/ninja-forms
 * @package Send4
 */

/**
 * The plugin's main class.
 */
final class Ninja_Forms {

	/**
	 * Plugin version.
	 */
	const VERSION = '3.16.2';

	/**
	 * Version of the nf3_* tables. Present from 3.x on.
	 */
	const DB_VERSION = '1.4';

	/**
	 * The plugin instance.
	 *
	 * @return Ninja_Forms
	 */
	public static function instance() {}
}

/**
 * The plugin instance.
 *
 * @return Ninja_Forms
 */
function Ninja_Forms() {} // phpcs:ignore
