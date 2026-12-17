<?php

namespace NewfoldLabs\WP\Module\Htaccess;

/**
 * Tests for Config class.
 *
 * @covers \NewfoldLabs\WP\Module\Htaccess\Config
 */
class ConfigWPUnitTest extends \lucatume\WPBrowser\TestCase\WPTestCase {

	/**
	 * Marker returns default when no filter override.
	 *
	 * @return void
	 */
	public function test_marker_returns_default() {
		$this->assertSame( 'NFD Htaccess', Config::marker() );
	}

	/**
	 * DEFAULT_MARKER constant matches marker() default.
	 *
	 * @return void
	 */
	public function test_default_marker_constant() {
		$this->assertSame( Config::DEFAULT_MARKER, Config::marker() );
	}

	/**
	 * The manager boots by default and the off-switch filter turns it off.
	 *
	 * @return void
	 */
	public function test_manager_enabled_follows_the_off_switch_filter() {
		$this->assertTrue( Config::manager_enabled() );

		add_filter( 'newfold/htaccess/filter/managerEnabled', '__return_false' );
		$disabled = Config::manager_enabled();
		remove_filter( 'newfold/htaccess/filter/managerEnabled', '__return_false' );

		$this->assertFalse( $disabled );
		$this->assertTrue( Config::manager_enabled() );
	}
}
