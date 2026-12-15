<?php

namespace NewfoldLabs\WP\Module\Htaccess;

// phpcs:disable WordPress.WP.AlternativeFunctions -- tests build local fixture files with native file functions.

/**
 * Tests that .htaccess writes cannot truncate the file or lose other writers' changes.
 *
 * @covers \NewfoldLabs\WP\Module\Htaccess\Updater
 * @covers \NewfoldLabs\WP\Module\Htaccess\Scanner
 */
class UpdaterSafeWriteWPUnitTest extends \lucatume\WPBrowser\TestCase\WPTestCase {

	/**
	 * A complete, valid .htaccess.
	 *
	 * @var string
	 */
	const GOOD = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule . /index.php [L]\n</IfModule>\n# END WordPress\n";

	/**
	 * Body for the managed block.
	 *
	 * @var string
	 */
	const BODY = "# BEGIN Newfold Test\nHeader set X \"1\"\n# END Newfold Test";

	/**
	 * Per-test directory (the backup lives next to the file).
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Path of the .htaccess under test.
	 *
	 * @var string
	 */
	private $path;

	/**
	 * Create an isolated directory with a valid .htaccess.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		$this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nfd-htaccess-' . uniqid( '', true );
		mkdir( $this->dir );
		$this->path = $this->dir . DIRECTORY_SEPARATOR . '.htaccess';
		$this->put( $this->path, self::GOOD );
	}

	/**
	 * Remove the test directory.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		foreach ( (array) glob( $this->dir . DIRECTORY_SEPARATOR . '{,.}*', GLOB_BRACE ) as $file ) {
			if ( is_file( $file ) ) {
				chmod( $file, 0644 );
				wp_delete_file( $file );
			}
		}
		rmdir( $this->dir );
		parent::tearDown();
	}

	/**
	 * Write a fixture file.
	 *
	 * @param string $path File.
	 * @param string $data Contents.
	 * @return void
	 */
	private function put( $path, $data ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writing a local fixture.
		file_put_contents( $path, $data );
	}

	/**
	 * Read a fixture file.
	 *
	 * @param string $path File.
	 * @return string
	 */
	private function get( $path ) {
		clearstatcache();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local fixture.
		return file_exists( $path ) ? (string) file_get_contents( $path ) : '';
	}

	/**
	 * Path of the rolling backup.
	 *
	 * @return string
	 */
	private function backup_path() {
		return $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-backup';
	}

	/**
	 * Updater bound to the test file, with an optional post-write result and read override.
	 *
	 * @param bool          $post_write_issue What scan_for_issues() reports.
	 * @param callable|null $on_read          Optional filter for the locked read: fn( $fp, $raw ) => string|false.
	 * @return Updater
	 */
	private function updater( $post_write_issue = false, $on_read = null ) {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		return new class( $this->path, $post_write_issue, $on_read ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * Post-write result.
			 *
			 * @var bool
			 */
			private $issue;

			/**
			 * Read hook.
			 *
			 * @var callable|null
			 */
			private $on_read;
			public function __construct( $test_path, $issue, $on_read ) {
				parent::__construct();
				$this->test_path = $test_path;
				$this->issue     = $issue;
				$this->on_read   = $on_read;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function scan_for_issues() {
				return $this->issue;
			}
			protected function read_handle( $fp ) {
				$raw = parent::read_handle( $fp );
				return $this->on_read ? call_user_func( $this->on_read, $fp, $raw ) : $raw;
			}
			public function call( $method, ...$args ) {
				return $this->$method( ...$args );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
	}

	/**
	 * A normal update writes the block in place and backs up the old file.
	 *
	 * @return void
	 */
	public function test_apply_writes_in_place_and_keeps_permissions() {
		chmod( $this->path, 0640 );
		$inode = fileinode( $this->path );

		$this->assertTrue( $this->updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );

		clearstatcache();
		$this->assertStringContainsString( 'Header set X "1"', $this->get( $this->path ) );
		$this->assertStringContainsString( '# END WordPress', $this->get( $this->path ) );
		$this->assertSame( $inode, fileinode( $this->path ) );
		$this->assertSame( 0640, fileperms( $this->path ) & 0777 );
		$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
	}

	/**
	 * The exclusive lock is held while the file is read and rebuilt.
	 *
	 * A writer that locks the file must wait, so its change can't be overwritten
	 * by an older copy.
	 *
	 * @return void
	 */
	public function test_other_writers_are_locked_out_during_apply() {
		$other_got_lock = null;
		$path           = $this->path;
		$on_read        = function ( $fp, $raw ) use ( &$other_got_lock, $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$other          = fopen( $path, 'r+' );
			$other_got_lock = flock( $other, LOCK_EX | LOCK_NB );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $other );
			return $raw;
		};

		$this->assertTrue( $this->updater( false, $on_read )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertFalse( $other_got_lock );
	}

	/**
	 * A file cut off mid-block is never built on or copied into the backup.
	 *
	 * @return void
	 */
	public function test_apply_refuses_a_truncated_file() {
		$truncated = substr( self::GOOD, 0, 60 );
		$this->put( $this->path, $truncated );
		$this->put( $this->backup_path(), self::GOOD );

		$this->assertFalse( $this->updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( $truncated, $this->get( $this->path ) );
		$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
	}

	/**
	 * An empty read of a non-empty file is treated as a failed read.
	 *
	 * @return void
	 */
	public function test_apply_refuses_an_empty_read_of_a_non_empty_file() {
		$on_read = function () {
			return '';
		};

		$this->assertFalse( $this->updater( false, $on_read )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->backup_path() );
	}

	/**
	 * A failed locked read stops the update.
	 *
	 * @return void
	 */
	public function test_apply_stops_when_the_locked_read_fails() {
		$on_read = function () {
			return false;
		};

		$this->assertFalse( $this->updater( false, $on_read )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * A read-only .htaccess is left exactly as it is.
	 *
	 * @return void
	 */
	public function test_apply_leaves_a_read_only_file_alone() {
		chmod( $this->path, 0444 );

		$this->assertFalse( $this->updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		clearstatcache();
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
		$this->assertSame( 0444, fileperms( $this->path ) & 0777 );
	}

	/**
	 * A whitespace-only file is not an empty read and can be built on.
	 *
	 * @return void
	 */
	public function test_a_whitespace_only_file_is_a_safe_base() {
		$this->put( $this->path, "\n" );

		$this->assertTrue( $this->updater()->call( 'is_safe_base', $this->path, "\n" ) );
		$this->assertFalse( $this->updater()->call( 'is_safe_base', $this->path, '' ) );
	}

	/**
	 * An empty live file does not replace a good backup.
	 *
	 * @return void
	 */
	public function test_an_empty_file_does_not_replace_the_backup() {
		$this->put( $this->backup_path(), self::GOOD );
		$this->put( $this->path, '' );

		$this->assertTrue( $this->updater()->call( 'refresh_single_backup', $this->path, '' ) );
		$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
	}

	/**
	 * Rollback after a failed health check never restores a truncated backup.
	 *
	 * @return void
	 */
	public function test_rollback_refuses_a_truncated_backup() {
		$this->put( $this->backup_path(), substr( self::GOOD, 0, 60 ) );
		$before = $this->get( $this->path );

		$this->assertFalse( $this->updater()->call( 'restore_backup', $this->path ) );
		$this->assertSame( $before, $this->get( $this->path ) );
	}

	/**
	 * Rollback restores a valid backup in place.
	 *
	 * @return void
	 */
	public function test_rollback_restores_a_valid_backup_in_place() {
		chmod( $this->path, 0640 );
		$this->put( $this->path, "# BEGIN Other\nHeader set Y \"2\"\n# END Other\n" );
		$this->put( $this->backup_path(), self::GOOD );

		$this->assertTrue( $this->updater()->call( 'restore_backup', $this->path ) );
		clearstatcache();
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
		$this->assertSame( 0640, fileperms( $this->path ) & 0777 );
	}

	/**
	 * A failed post-write check rolls back to the pre-write file.
	 *
	 * @return void
	 */
	public function test_a_failed_health_check_rolls_back() {
		$this->assertFalse( $this->updater( true )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * Scanner bound to the test file.
	 *
	 * @return Scanner
	 */
	private function scanner() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		return new class( $this->updater(), new Validator(), $this->path ) extends Scanner {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;
			public function __construct( Updater $updater, Validator $validator, $test_path ) {
				parent::__construct( $updater, $validator );
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function read_file( $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local fixture.
				return file_exists( $path ) ? (string) file_get_contents( $path ) : '';
			}
			public function list_backups() {
				return file_exists( dirname( $this->test_path ) . '/.htaccess.nfd-backup' ) ? array( '.htaccess.nfd-backup' ) : array();
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
	}

	/**
	 * Context stub without a URL, so diagnose() makes no loopback request.
	 *
	 * @return object
	 */
	private function context() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- single-method stub
		return new class() {
			public function host() {
				return 'example.com';
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
	}

	/**
	 * The daily restore does not copy a truncated backup over the live file.
	 *
	 * @return void
	 */
	public function test_daily_restore_refuses_a_truncated_backup() {
		$broken = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\n";
		$this->put( $this->path, $broken );
		$this->put( $this->backup_path(), substr( self::GOOD, 0, 60 ) );

		$result = $this->scanner()->restore_latest_backup_verified( $this->context(), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertContains( 'Backup is empty or invalid; not restoring.', $result['full_file_issues'] );
		$this->assertSame( $broken, $this->get( $this->path ) );
	}

	/**
	 * The daily restore writes back a valid backup.
	 *
	 * @return void
	 */
	public function test_daily_restore_restores_a_valid_backup() {
		$this->put( $this->path, "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\n" );
		$this->put( $this->backup_path(), self::GOOD );

		$result = $this->scanner()->restore_latest_backup_verified( $this->context(), array(), '1.1.1' );

		$this->assertTrue( $result['restored'] );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * The daily restore leaves a read-only .htaccess alone.
	 *
	 * @return void
	 */
	public function test_daily_restore_leaves_a_read_only_file_alone() {
		$broken = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\n";
		$this->put( $this->path, $broken );
		$this->put( $this->backup_path(), self::GOOD );
		chmod( $this->path, 0444 );

		$result = $this->scanner()->restore_latest_backup_verified( $this->context(), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertSame( $broken, $this->get( $this->path ) );
	}
}
