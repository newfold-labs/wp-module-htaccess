<?php
/**
 * Run bootstrap.php in a fresh PHP process with NFD_HTACCESS_MANAGER_DISABLED set.
 *
 * A constant can't be undefined again, so BootstrapWPUnitTest runs this in a
 * child process (without WordPress) and reads the JSON it prints:
 * - registered:     how many modules bootstrap.php registered with the loader.
 * - callback_ran:   whether the module callback ran (it defines NFD_MODULE_HTACCESS_DIR).
 * - manager_booted: whether the Manager class was loaded (only `new Manager` loads it).
 *
 * Usage: php boot-with-constant.php <path to vendor/autoload.php>
 *
 * @package NewfoldLabs\WP\Module\Htaccess
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress function stand-ins for a process without WordPress.

// Command line only (tests/ ships with the package).
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'NFD_HTACCESS_MANAGER_DISABLED', true );

$nfd_htaccess_test_actions = array();

/**
 * Stand-in for add_action(): record the callback.
 *
 * @param string   $hook     Hook name.
 * @param callable $callback Callback.
 * @return void
 */
function add_action( $hook, $callback ) {
	$GLOBALS['nfd_htaccess_test_actions'][ $hook ][] = $callback;
}

/**
 * Stand-in for __(): return the text untranslated.
 *
 * @param string $text Text.
 * @return string
 */
function __( $text ) {
	return $text;
}

require __DIR__ . '/module-loader-stub.php';
require $argv[1];

// Run plugins_loaded as WordPress would, then the module callback as the loader would.
foreach ( $nfd_htaccess_test_actions['plugins_loaded'] ?? array() as $nfd_htaccess_test_callback ) {
	call_user_func( $nfd_htaccess_test_callback );
}
foreach ( $GLOBALS['nfd_htaccess_test_modules'] ?? array() as $nfd_htaccess_test_module ) {
	call_user_func( $nfd_htaccess_test_module['callback'], new NewfoldLabs\WP\ModuleLoader\Container() );
}

echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- no WordPress in this process.
	array(
		'registered'     => count( $GLOBALS['nfd_htaccess_test_modules'] ?? array() ),
		'callback_ran'   => defined( 'NFD_MODULE_HTACCESS_DIR' ),
		'manager_booted' => class_exists( 'NewfoldLabs\WP\Module\Htaccess\Manager', false ),
	)
);
