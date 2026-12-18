<?php
/**
 * Minimal stand-in for wp-module-loader (not a dev dependency of this module).
 *
 * Lets tests run bootstrap.php as the loader would: register() records each
 * module definition, and Container provides the plugin()->file that
 * Manager::boot() needs. Defined only if the real loader isn't loaded.
 *
 * @package NewfoldLabs\WP\Module\Htaccess
 */

namespace NewfoldLabs\WP\ModuleLoader;

if ( ! function_exists( __NAMESPACE__ . '\register' ) ) {
	/**
	 * Record a module definition in $GLOBALS['nfd_htaccess_test_modules'].
	 *
	 * @param array $module Module definition (name, callback, isActive, ...).
	 * @return void
	 */
	function register( $module ) {
		$GLOBALS['nfd_htaccess_test_modules'][] = $module;
	}
}

if ( ! class_exists( __NAMESPACE__ . '\Container' ) ) {
	require __DIR__ . '/module-loader-container-stub.php';
}
