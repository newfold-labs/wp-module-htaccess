<?php

namespace NewfoldLabs\WP\Module\Htaccess;

use NewfoldLabs\WP\ModuleLoader\Container;

/**
 * Boots the module through bootstrap.php, as the module loader does, with and
 * without each off switch.
 *
 * The loader isn't a dev dependency, so tests/_data/module-loader-stub.php
 * stands in for its register() and Container.
 *
 * @covers \NewfoldLabs\WP\Module\Htaccess\Config
 * @covers \NewfoldLabs\WP\Module\Htaccess\Manager
 */
class BootstrapWPUnitTest extends \lucatume\WPBrowser\TestCase\WPTestCase {

	use RunsPhpScript;

	/**
	 * Api's static state (manager, registry) before the test, put back afterwards.
	 *
	 * @var array
	 */
	private $api_before = array();

	/**
	 * Load the loader stand-in; skip if the real loader is installed.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		$this->api_before = array(
			'manager'  => $this->api_static( 'manager' ),
			'registry' => $this->api_static( 'registry' ),
		);

		$stub = dirname( __DIR__ ) . '/_data/module-loader-stub.php';
		require_once $stub;
		$register = new \ReflectionFunction( 'NewfoldLabs\WP\ModuleLoader\register' );
		if ( realpath( $register->getFileName() ) !== realpath( $stub ) ) {
			$this->markTestSkipped( 'The real module loader is loaded; these tests use the stand-in.' );
		}
		$this->set_api_static( 'manager', null );
	}

	/**
	 * Put Api's static state back (WordPress hooks are restored by the parent).
	 *
	 * Booting also defines NFD_MODULE_HTACCESS_DIR and NFD_MODULE_HTACCESS_VERSION,
	 * as on a live site; constants can't be undefined, so they stay for later tests.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		foreach ( $this->api_before as $name => $value ) {
			$this->set_api_static( $name, $value );
		}
		unset( $GLOBALS['nfd_htaccess_test_modules'] );
		parent::tearDown();
	}

	/**
	 * By default the module registers under the loader's switch key and boots.
	 *
	 * @return void
	 */
	public function test_the_module_boots_by_default() {
		$module = $this->boot_module();

		// The key the loader's newfold_active_modules switch uses.
		$this->assertSame( 'wp-module-htaccess', $module['name'] );
		$this->assertTrue( $module['isActive'] );

		$manager = $this->api_static( 'manager' );
		$this->assertInstanceOf( Manager::class, $manager );
		$this->assertSame( PHP_INT_MAX, has_action( 'admin_init', array( $manager, 'reconcile_saved_block' ) ) );
		$this->assertSame( 2, has_action( 'shutdown', array( $manager, 'maybe_apply_on_shutdown' ) ) );
		$this->assertTrue( has_action( 'nfd_htaccess_daily_scan' ) );
	}

	/**
	 * The managerEnabled filter stops the manager from booting: no hooks, no cron.
	 *
	 * @return void
	 */
	public function test_the_filter_stops_the_module_from_booting() {
		add_filter( 'newfold/htaccess/filter/managerEnabled', '__return_false' );

		$this->boot_module();

		$this->assertNull( $this->api_static( 'manager' ) );
		$this->assertSame( 0, $this->count_manager_callbacks() );
		$this->assertFalse( has_action( 'nfd_htaccess_daily_scan' ) );
	}

	/**
	 * NFD_HTACCESS_MANAGER_DISABLED stops the manager from booting.
	 *
	 * Runs in a child process, since a constant can't be undefined again.
	 *
	 * @return void
	 */
	public function test_the_constant_stops_the_module_from_booting() {
		$run = $this->run_php_script( 'boot-with-constant.php' );

		$this->assertSame( 0, $run['exit'], $run['stderr'] );
		$this->assertSame(
			array(
				'registered'     => 1,
				'callback_ran'   => true,
				'manager_booted' => false,
			),
			json_decode( $run['stdout'], true ),
			$run['stderr']
		);
	}

	/**
	 * Run bootstrap.php's plugins_loaded callback, then the module callback, as the loader would.
	 *
	 * @return array The module definition passed to register().
	 */
	private function boot_module() {
		$GLOBALS['nfd_htaccess_test_modules'] = array();

		// Only bootstrap.php's callback should run; the hooks are restored after the test.
		remove_all_actions( 'plugins_loaded' );
		include dirname( __DIR__, 2 ) . '/bootstrap.php';
		do_action( 'plugins_loaded' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, Newfold.NamingConventions.ValidHookName.MissingVendorPrefix -- core's hook, fired as WordPress would.

		$this->assertCount( 1, $GLOBALS['nfd_htaccess_test_modules'] );
		$module = $GLOBALS['nfd_htaccess_test_modules'][0];
		call_user_func( $module['callback'], new Container() );

		return $module;
	}

	/**
	 * How many registered hook callbacks belong to a Manager.
	 *
	 * @return int
	 */
	private function count_manager_callbacks() {
		global $wp_filter;
		$count = 0;
		foreach ( $wp_filter as $hook ) {
			foreach ( $hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Manager ) {
						++$count;
					}
				}
			}
		}
		return $count;
	}

	/**
	 * Read one of Api's static properties.
	 *
	 * @param string $name Property name ('manager' or 'registry').
	 * @return mixed
	 */
	private function api_static( $name ) {
		$property = new \ReflectionProperty( Api::class, $name );
		$property->setAccessible( true );
		return $property->getValue();
	}

	/**
	 * Set one of Api's static properties directly (Api::set_manager() requires a
	 * Manager and flushes early fragments).
	 *
	 * @param string $name  Property name ('manager' or 'registry').
	 * @param mixed  $value Value.
	 * @return void
	 */
	private function set_api_static( $name, $value ) {
		$property = new \ReflectionProperty( Api::class, $name );
		$property->setAccessible( true );
		$property->setValue( null, $value );
	}
}
