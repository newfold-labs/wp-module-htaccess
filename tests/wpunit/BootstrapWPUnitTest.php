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
		if ( ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'proc_open() is not available.' );
		}
		$script   = dirname( __DIR__ ) . '/_data/boot-with-constant.php';
		$autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
		// Notices (e.g. dev dependencies' deprecations) go to stderr, so stdout is only the JSON.
		$cmd = escapeshellarg( PHP_BINARY ) . ' -d display_errors=stderr ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $autoload );

		// stderr goes to a file, so a chatty child can't fill a pipe we aren't reading yet.
		$stderr_file = tempnam( get_temp_dir(), 'nfd-htaccess-boot' );
		$pipes_spec  = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'file', $stderr_file, 'w' ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- the constant needs a fresh PHP process.
		$process = proc_open( $cmd, $pipes_spec, $pipes );
		$this->assertIsResource( $process );
		$stdout = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing a proc_open() pipe.
		$exit   = proc_close( $process );
		$stderr = (string) file_get_contents( $stderr_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local temp file.
		wp_delete_file( $stderr_file );

		$this->assertSame( 0, $exit, (string) $stderr );
		$this->assertSame(
			array(
				'registered'     => 1,
				'callback_ran'   => true,
				'manager_booted' => false,
			),
			json_decode( (string) $stdout, true ),
			(string) $stderr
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
