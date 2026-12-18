<?php

namespace NewfoldLabs\WP\Module\Htaccess;

/**
 * Code written against the previous release keeps working.
 *
 * @covers \NewfoldLabs\WP\Module\Htaccess\Updater
 * @covers \NewfoldLabs\WP\Module\Htaccess\Scanner
 */
class CompatibilityWPUnitTest extends \lucatume\WPBrowser\TestCase\WPTestCase {

	use RunsPhpScript;

	/**
	 * Subclasses of Updater and Scanner written against 1.1.0 still load.
	 *
	 * PHP 8 stops with a fatal error on an incompatible override (PHP 7 only
	 * warns), so the subclasses are declared in a child process.
	 *
	 * @return void
	 */
	public function test_subclasses_written_against_1_1_0_still_load() {
		$run = $this->run_php_script( 'subclasses-of-1.1.0.php' );

		$this->assertSame( 0, $run['exit'], $run['stderr'] );
		$this->assertStringNotContainsString( 'Declaration of', $run['stderr'] );
		$this->assertSame( 'ok', $run['stdout'], $run['stderr'] );
	}
}
