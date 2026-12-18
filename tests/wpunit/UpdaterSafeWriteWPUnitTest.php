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
		foreach ( (array) scandir( $this->dir ) as $name ) {
			$file = $this->dir . DIRECTORY_SEPARATOR . $name;
			if ( is_link( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removing a test symlink.
			} elseif ( is_file( $file ) ) {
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
	 * Skip permission tests when running as root (is_writable() is always true there).
	 *
	 * @return void
	 */
	private function skip_if_root() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'File permissions are not enforced for root.' );
		}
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
	 * Run $callback and collect every writeRefused reason it fires.
	 *
	 * @param callable $callback Code to run.
	 * @return array { 0: $callback's return value, 1: string[] reasons }
	 */
	private function collect_refusals( $callback ) {
		$reasons  = array();
		$listener = function ( $reason ) use ( &$reasons ) {
			$reasons[] = $reason;
		};
		add_action( 'newfold/htaccess/action/writeRefused', $listener );
		$result = call_user_func( $callback );
		remove_action( 'newfold/htaccess/action/writeRefused', $listener );
		return array( $result, $reasons );
	}

	/**
	 * Updater bound to the test file, with an optional post-write result and read override.
	 *
	 * @param bool|callable $post_write_issue What scan_for_issues() reports, or a callable returning it.
	 * @param callable|null $on_read          Optional filter for the locked read: fn( $fp, $raw ) => string|false.
	 * @param float         $lock_timeout     Seconds to wait for a lock.
	 * @return Updater
	 */
	private function updater( $post_write_issue = false, $on_read = null, $lock_timeout = 3.0 ) {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		return new class( $this->path, $post_write_issue, $on_read, $lock_timeout ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * Post-write result or callable.
			 *
			 * @var bool|callable
			 */
			private $issue;

			/**
			 * Read hook.
			 *
			 * @var callable|null
			 */
			private $on_read;
			public function __construct( $test_path, $issue, $on_read, $lock_timeout ) {
				parent::__construct();
				$this->test_path    = $test_path;
				$this->issue        = $issue;
				$this->on_read      = $on_read;
				$this->lock_timeout = $lock_timeout;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function scan_for_issues() {
				return is_callable( $this->issue ) ? (bool) call_user_func( $this->issue ) : (bool) $this->issue;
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

		$updater = $this->updater();
		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( 'The current .htaccess fails validation; not building on it.', $updater->get_last_error() );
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

		$this->assertTrue( $this->updater()->call( 'refresh_backup_with', $this->path, '' ) );
		$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
	}

	/**
	 * Rollback after a failed health check never restores a truncated backup.
	 *
	 * @return void
	 */
	public function test_restore_backup_refuses_a_truncated_backup() {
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
	public function test_restore_backup_restores_a_valid_backup_in_place() {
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
		chmod( $this->path, 0640 );

		$this->assertFalse( $this->updater( true )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		clearstatcache();
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
		$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
		$this->assertSame( 0640, fileperms( $this->path ) & 0777 );
	}

	/**
	 * Rollback restores the empty pre-write file, not an older backup.
	 *
	 * @return void
	 */
	public function test_rollback_of_an_empty_file_restores_empty_not_the_old_backup() {
		$old = "# BEGIN Old\nHeader set O \"0\"\n# END Old\n";
		$this->put( $this->path, '' );
		$this->put( $this->backup_path(), $old );

		$this->assertFalse( $this->updater( true )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( '', $this->get( $this->path ) );
		$this->assertSame( $old, $this->get( $this->backup_path() ) );
	}

	/**
	 * Rollback uses its own pre-write snapshot even if the shared backup was replaced meanwhile.
	 *
	 * @return void
	 */
	public function test_rollback_ignores_a_backup_replaced_by_another_request() {
		$other  = "# BEGIN Other\nHeader set Y \"2\"\n# END Other\n";
		$backup = $this->backup_path();
		$issue  = function () use ( $backup, $other ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- simulating a concurrent update.
			file_put_contents( $backup, $other );
			return true;
		};

		$this->assertFalse( $this->updater( $issue )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * Rollback does not undo a change another writer made after our write.
	 *
	 * @return void
	 */
	public function test_rollback_keeps_a_later_change_by_another_writer() {
		$other = "# BEGIN Other\nHeader set Y \"2\"\n# END Other\n";
		$path  = $this->path;
		$issue = function () use ( $path, $other ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- simulating another plugin.
			file_put_contents( $path, $other, LOCK_EX );
			return true;
		};

		$this->assertFalse( $this->updater( $issue )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( $other, $this->get( $this->path ) );
	}

	/**
	 * A locked writer in another process waits for us and its change is kept.
	 *
	 * @return void
	 */
	public function test_a_locked_writer_in_another_process_waits_and_is_kept() {
		if ( ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'proc_open() is not available.' );
		}

		$theirs     = "# BEGIN Theirs\nHeader set Z \"3\"\n# END Theirs\n";
		$path       = $this->path;
		$process    = null;
		$probe      = null;
		$seen_while = null;
		// The child first reports whether a non-blocking lock would block, then does a normal LOCK_EX write.
		$child   = '$f = fopen( $argv[1], "r" ); echo ( ! flock( $f, LOCK_SH | LOCK_NB, $wb ) && $wb ) ? "blocked" : "free", "\n"; fclose( $f ); file_put_contents( $argv[1], $argv[2], LOCK_EX );';
		$on_read = function ( $fp, $raw ) use ( &$process, &$probe, &$seen_while, $path, $theirs, $child ) {
			if ( null !== $process ) {
				return $raw; // Only on the first locked read.
			}
			$cmd = escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $child ) . ' ' . escapeshellarg( $path ) . ' ' . escapeshellarg( $theirs );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- spawns a second PHP process to test cross-process locking.
			$process = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ) ), $pipes );
			// Wait for the child's probe, which runs while we still hold the lock.
			$probe = trim( (string) fgets( $pipes[1] ) );
			fclose( $pipes[1] );
			usleep( 100000 );
			clearstatcache();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local fixture.
			$seen_while = (string) file_get_contents( $path );
			return $raw;
		};

		$this->assertTrue( $this->updater( false, $on_read )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		proc_close( $process );

		// The other process really was locked out while we held the lock ...
		$this->assertSame( 'blocked', $probe );
		$this->assertSame( self::GOOD, $seen_while );
		// ... and once we released it, its write landed on the live file.
		$this->assertSame( $theirs, $this->get( $this->path ) );
	}

	/**
	 * The other direction of the original race: another process is mid-write
	 * under LOCK_EX (like Really Simple Security). We wait and build on its
	 * finished file, never on the half it has written so far.
	 *
	 * @return void
	 */
	public function test_apply_waits_for_another_process_mid_write() {
		if ( ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'proc_open() is not available.' );
		}

		$theirs = self::GOOD . "# BEGIN Theirs\nHeader set Z \"3\"\n# END Theirs\n";
		$half   = (int) ( strlen( $theirs ) / 2 );
		// Truncate, write half, pause, write the rest: all while holding LOCK_EX.
		$child = '$f = fopen( $argv[1], "c+" ); flock( $f, LOCK_EX ); ftruncate( $f, 0 ); fwrite( $f, substr( $argv[2], 0, (int) $argv[3] ) ); fflush( $f ); echo "locked\n"; usleep( 300000 ); fwrite( $f, substr( $argv[2], (int) $argv[3] ) ); fflush( $f ); flock( $f, LOCK_UN );';
		$cmd   = escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $child ) . ' ' . escapeshellarg( $this->path ) . ' ' . escapeshellarg( $theirs ) . ' ' . $half;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- spawns a second PHP process to test cross-process locking.
		$process = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertSame( 'locked', trim( (string) fgets( $pipes[1] ) ) );
		fclose( $pipes[1] );

		$result = $this->updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' );
		proc_close( $process );

		$this->assertTrue( $result );
		$after = $this->get( $this->path );
		$this->assertStringStartsWith( $theirs, $after );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $after );
		$this->assertSame( $theirs, $this->get( $this->backup_path() ) );
	}

	/**
	 * A lock held elsewhere makes the update give up after the timeout, not hang.
	 *
	 * @return void
	 */
	public function test_a_held_lock_times_out_without_writing() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$holder = fopen( $this->path, 'r+' );
		$this->assertTrue( flock( $holder, LOCK_EX ) );

		$started = microtime( true );
		$result  = $this->updater( false, null, 0.3 )->apply_managed_block( self::BODY, 'example.com', '1.1.1' );
		$elapsed = microtime( true ) - $started;

		flock( $holder, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $holder );

		$this->assertFalse( $result );
		// One shared budget for the preview read and the exclusive lock: ~0.3s, not 0.6s.
		$this->assertLessThan( 0.5, $elapsed );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * Where the filesystem can't lock at all, the update fails closed.
	 *
	 * @return void
	 */
	public function test_no_write_when_locking_is_not_supported() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function acquire_lock( $fp, $operation, $deadline = null ) {
				return null;
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->backup_path() );
	}

	/**
	 * A short read that stops on a valid boundary is still refused.
	 *
	 * @return void
	 */
	public function test_apply_refuses_a_short_read_that_looks_valid() {
		$second = "# BEGIN Second\nHeader set S \"2\"\n# END Second\n";
		$this->put( $this->path, self::GOOD . $second );
		$on_read = function () {
			return self::GOOD;
		};

		$this->assertFalse( $this->updater( false, $on_read )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( self::GOOD . $second, $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->backup_path() );
	}

	/**
	 * Nothing is written when the file cannot be opened and locked.
	 *
	 * @return void
	 */
	public function test_no_write_when_the_file_cannot_be_locked() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function open_locked( $path, $deadline = null, $create = false ) {
				return false;
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * A call that changes nothing does not rewrite the file.
	 *
	 * @return void
	 */
	public function test_a_no_op_does_not_rewrite_the_file() {
		$updater = $this->updater();
		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$after_first = $this->get( $this->path );
		wp_delete_file( $this->backup_path() );

		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( $after_first, $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->backup_path() );
	}

	/**
	 * Scanner bound to the test file. Only the path, the loopback status and
	 * (optionally) the unlocked read are stubbed; diagnose(), read_file() and
	 * list_backups() otherwise run as in production.
	 *
	 * @param string|null    $htaccess_read What an unlocked read returns, or null to read the file.
	 * @param int            $http_status   Loopback status to report (0 = unreachable).
	 * @param Updater|null   $updater       Updater to use (default: the test updater).
	 * @param Validator|null $validator     Validator to use (default: a plain Validator).
	 * @return Scanner
	 */
	private function scanner( $htaccess_read = null, $http_status = 0, $updater = null, $validator = null ) {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		return new class( $updater ? $updater : $this->updater(), $validator ? $validator : new Validator(), $this->path, $htaccess_read, $http_status ) extends Scanner {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * What an unlocked read of .htaccess returns, or null to read the file.
			 *
			 * @var string|null
			 */
			private $htaccess_read;

			/**
			 * Loopback status to report.
			 *
			 * @var int
			 */
			private $http_status;
			public function __construct( Updater $updater, Validator $validator, $test_path, $htaccess_read, $http_status ) {
				parent::__construct( $updater, $validator );
				$this->test_path     = $test_path;
				$this->htaccess_read = $htaccess_read;
				$this->http_status   = $http_status;
			}
			protected function probe_http_status( $url ) {
				return $this->http_status;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function read_file( $path ) {
				if ( null !== $this->htaccess_read && $path === $this->test_path ) {
					return $this->htaccess_read;
				}
				return parent::read_file( $path );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
	}

	/**
	 * Context stub. Without a home URL, diagnose() makes no loopback request.
	 *
	 * @param string $home Home URL to report, or '' for none.
	 * @return object
	 */
	private function context( $home = '' ) {
		if ( '' !== $home ) {
			// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- two-method stub
			return new class() {
				public function host() {
					return 'example.com';
				}
				public function home_url() {
					return 'https://example.com';
				}
			};
			// phpcs:enable Squiz.Commenting.FunctionComment.Missing
		}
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

		$result = $this->scanner( null, 500 )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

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

		$result = $this->scanner( null, 500 )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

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

		$result = $this->scanner( null, 500 )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertSame( $broken, $this->get( $this->path ) );
	}

	/**
	 * A partial unlocked read does not make the daily restore replace the
	 * (different) file found under the lock.
	 *
	 * @return void
	 */
	public function test_daily_restore_rechecks_the_file_under_the_lock() {
		$this->put( $this->backup_path(), "# BEGIN Old\nHeader set O \"0\"\n# END Old\n" );
		$partial = substr( self::GOOD, 0, 60 );

		$result = $this->scanner( $partial, 500 )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertContains( 'File changed since it was checked; not restoring.', $result['full_file_issues'] );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * A later writer's different (also flagged) file is not replaced by the backup.
	 *
	 * @return void
	 */
	public function test_daily_restore_keeps_a_different_flagged_file_written_later() {
		$checked = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\n";
		$later   = self::GOOD . "# BEGIN custom redirects\nRedirect 301 /a /b\n";
		$this->put( $this->path, $later );
		$this->put( $this->backup_path(), self::GOOD );

		list( $result, $reasons ) = $this->collect_refusals(
			function () use ( $checked ) {
				return $this->scanner( $checked, 500 )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );
			}
		);

		$this->assertFalse( $result['restored'] );
		$this->assertContains( 'File changed since it was checked; not restoring.', $result['full_file_issues'] );
		$this->assertSame( array( 'File changed since it was checked; not restoring.' ), $reasons );
		$this->assertSame( $later, $this->get( $this->path ) );
	}

	/**
	 * A file the validator flags is not rolled back while the site serves fine.
	 *
	 * @return void
	 */
	public function test_daily_restore_skips_a_flagged_file_on_a_working_site() {
		$flagged = self::GOOD . "# BEGIN custom redirects\nRedirect 301 /a /b\n";
		$this->put( $this->path, $flagged );
		$this->put( $this->backup_path(), self::GOOD );

		$result = $this->scanner( null, 200 )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertContains( 'File fails validation but the site returned HTTP 200, not a 5xx; left as is, not restored (use --force to restore anyway).', $result['full_file_issues'] );
		$this->assertSame( $flagged, $this->get( $this->path ) );
	}

	/**
	 * A broken file on a site returning 5xx is restored.
	 *
	 * @return void
	 */
	public function test_daily_restore_restores_a_broken_file_on_a_failing_site() {
		$this->put( $this->path, "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\n" );
		$this->put( $this->backup_path(), self::GOOD );

		$result = $this->scanner( null, 500 )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertTrue( $result['restored'] );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * A failed loopback request (status 0) is not a reason to restore.
	 *
	 * @return void
	 */
	public function test_daily_restore_leaves_a_flagged_file_alone_when_the_loopback_fails() {
		$flagged = self::GOOD . "# BEGIN custom redirects\nRedirect 301 /a /b\n";
		$this->put( $this->path, $flagged );
		$this->put( $this->backup_path(), self::GOOD );

		$result = $this->scanner( null, 0 )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertSame( $flagged, $this->get( $this->path ) );
	}

	/**
	 * The CLI --force override restores a flagged file on a site that still loads.
	 *
	 * @return void
	 */
	public function test_forced_restore_restores_a_flagged_file_on_a_working_site() {
		$flagged = self::GOOD . "# BEGIN custom redirects\nRedirect 301 /a /b\n";
		$this->put( $this->path, $flagged );
		$this->put( $this->backup_path(), self::GOOD );

		$result = $this->scanner( null, 200 )->force_restore_latest_backup( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertTrue( $result['restored'] );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * Even forced, an invalid backup is never restored.
	 *
	 * @return void
	 */
	public function test_forced_restore_still_refuses_a_truncated_backup() {
		$flagged = self::GOOD . "# BEGIN custom redirects\nRedirect 301 /a /b\n";
		$this->put( $this->path, $flagged );
		$this->put( $this->backup_path(), substr( self::GOOD, 0, 60 ) );

		$result = $this->scanner( null, 0 )->force_restore_latest_backup( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertSame( $flagged, $this->get( $this->path ) );
	}

	/**
	 * Fragment patches() and the validator's filter never run while we hold the lock.
	 *
	 * @return void
	 */
	public function test_plugin_code_does_not_run_under_the_lock() {
		$path   = $this->path;
		$probes = array();
		$probe  = function () use ( $path, &$probes ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$fp       = fopen( $path, 'rb' );
			$free     = flock( $fp, LOCK_EX | LOCK_NB );
			$probes[] = $free ? 'free' : 'blocked';
			if ( $free ) {
				flock( $fp, LOCK_UN );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
		};

		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Fragment interface impl in anonymous class
		$fragment = new class( $probe ) implements Fragment {
			/**
			 * Probe callback.
			 *
			 * @var callable
			 */
			private $probe;
			public function __construct( $probe ) {
				$this->probe = $probe;
			}
			public function id() {
				return 'test-lock-probe';
			}
			public function priority() {
				return 50;
			}
			public function exclusive() {
				return false;
			}
			public function is_enabled( $context ) {
				return true;
			}
			public function render( $context ) {
				return '';
			}
			public function patches( $context ) {
				call_user_func( $this->probe );
				return array();
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
		$formats_filter = function ( $formats ) use ( $probe ) {
			call_user_func( $probe );
			return $formats;
		};

		$marker_filter = function ( $marker ) use ( $probe ) {
			call_user_func( $probe );
			return $marker;
		};

		Api::registry()->register( $fragment );
		add_filter( 'nfd_htaccess_known_block_formats', $formats_filter );
		add_filter( 'nfd_htaccess_marker_label', $marker_filter );
		$result = $this->updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' );
		remove_filter( 'nfd_htaccess_marker_label', $marker_filter );
		remove_filter( 'nfd_htaccess_known_block_formats', $formats_filter );
		Api::registry()->unregister( 'test-lock-probe' );

		$this->assertTrue( $result );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $this->path ) );
		$this->assertContains( 'free', $probes );
		$this->assertNotContains( 'blocked', $probes );
	}

	/**
	 * A backup that can't be read in full is never restored.
	 *
	 * @return void
	 */
	public function test_daily_restore_refuses_an_incomplete_backup_read() {
		$flagged = self::GOOD . "# BEGIN custom redirects\nRedirect 301 /a /b\n";
		$this->put( $this->path, $flagged );
		$this->put( $this->backup_path(), self::GOOD );

		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- override inherits the parent docblock
		$updater = new class() extends Updater {
			protected function is_complete_read( $fp, $buf ) {
				return false;
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertSame( '', $updater->read_complete_file( $this->backup_path() ) );

		$result = $this->scanner( null, 500, $updater )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertContains( 'Backup is empty or invalid; not restoring.', $result['full_file_issues'] );
		$this->assertSame( $flagged, $this->get( $this->path ) );
	}

	/**
	 * If a write fails part-way, the previous contents are put back.
	 *
	 * @return void
	 */
	public function test_a_failed_write_puts_the_previous_contents_back() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class() extends Updater {
			/**
			 * Calls to put_handle().
			 *
			 * @var int
			 */
			public $puts = 0;
			protected function put_handle( $fp, $data ) {
				++$this->puts;
				if ( 1 === $this->puts ) {
					// Simulate a write that stops half-way (e.g. disk full).
					rewind( $fp );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					fwrite( $fp, substr( $data, 0, 10 ) );
					ftruncate( $fp, 10 );
					return false;
				}
				return parent::put_handle( $fp, $data );
			}
			public function call( $method, ...$args ) {
				return $this->$method( ...$args );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$fp = $updater->call( 'open_locked', $this->path );
		$this->assertNotFalse( $fp );
		$ok = $updater->call( 'write_handle', $fp, "# BEGIN New\n# END New\n", self::GOOD );
		$updater->call( 'release_lock', $fp );

		$this->assertFalse( $ok );
		$this->assertSame( 2, $updater->puts );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * Without the shared lock (locking not supported) a read counts as failed.
	 *
	 * @return void
	 */
	public function test_read_without_a_lock_counts_as_failed() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- override inherits the parent docblock
		$updater = new class() extends Updater {
			protected function acquire_lock( $fp, $operation, $deadline = null ) {
				return null;
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertSame( '', $updater->read_complete_file( $this->path ) );
	}

	/**
	 * When the write and the put-back both fail, that is reported, not hidden.
	 *
	 * @return void
	 */
	public function test_a_failed_write_and_put_back_is_reported() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function put_handle( $fp, $data ) {
				// Every write stops part-way (e.g. disk full).
				rewind( $fp );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $fp, substr( $data, 0, 10 ) );
				ftruncate( $fp, 10 );
				return false;
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( 'could not be put back', $updater->get_last_error() );
		// The pending-write note stays, so the next run can recover.
		$this->assertFileExists( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending' );
	}

	/**
	 * A rollback that can't be written is reported as such, not as rolled back.
	 *
	 * @return void
	 */
	public function test_a_failed_rollback_is_reported() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function scan_for_issues() {
				return true;
			}
			protected function write_locked_unhooked( $path, $data, $guard = null, $create = false ) {
				$this->last_error = 'Timed out waiting for the .htaccess lock.';
				return false;
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		list( $result, $reasons ) = $this->collect_refusals(
			function () use ( $updater ) {
				return $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' );
			}
		);
		$this->assertFalse( $result );
		$this->assertStringStartsWith( 'The post-write health check failed and the rollback did not complete', $updater->get_last_error() );
		// One refusal per apply: the rollback inside it doesn't fire its own.
		$this->assertSame( array( $updater->get_last_error() ), $reasons );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $this->path ) );
	}

	/**
	 * After an interrupted write left a valid-looking partial file, the module
	 * neither builds on it nor backs it up, on any later run, until the file is
	 * resolved (here: put back from the backup by hand).
	 *
	 * @return void
	 */
	public function test_an_interrupted_write_is_quarantined_until_resolved() {
		$note    = $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending';
		$extra   = "# BEGIN X\nHeader set X \"1\"\n# END X\n# BEGIN Y\nHeader set Y \"1\"\n# END Y\n";
		$partial = self::GOOD . "# BEGIN X\nHeader set X \"1\"\n# END X\n";

		// State left by a process killed mid-write: the note (hash of what was
		// being written), the backup of the previous contents, and a live file
		// that stops at a block boundary.
		$this->put( $note, hash( 'sha256', self::GOOD . $extra ) );
		$this->put( $this->backup_path(), self::GOOD );
		$this->put( $this->path, $partial );

		$updater = $this->updater();
		for ( $run = 0; $run < 2; $run++ ) {
			$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
			$this->assertStringContainsString( 'may not have finished', $updater->get_last_error() );
			$this->assertSame( $partial, $this->get( $this->path ) );
			$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
			$this->assertFileExists( $note );
		}

		// Put back from the backup: the module carries on and the note is cleared.
		$this->put( $this->path, self::GOOD );
		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $this->path ) );
		$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
		$this->assertFileDoesNotExist( $note );
	}

	/**
	 * A note whose write did finish is cleared and the backup refreshed as usual.
	 *
	 * @return void
	 */
	public function test_a_note_for_a_finished_write_is_cleared() {
		$this->put( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending', hash( 'sha256', self::GOOD ) );

		$this->assertTrue( $this->updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
		$this->assertFileDoesNotExist( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending' );
	}

	/**
	 * A normal write leaves no pending-write note behind.
	 *
	 * @return void
	 */
	public function test_a_completed_write_leaves_no_pending_note() {
		$this->assertTrue( $this->updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertFileDoesNotExist( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending' );
	}

	/**
	 * A refused write fires the writeRefused action with the reason.
	 *
	 * @return void
	 */
	public function test_a_refused_write_fires_the_write_refused_action() {
		$this->put( $this->path, substr( self::GOOD, 0, 60 ) );
		$reasons  = array();
		$listener = function ( $reason ) use ( &$reasons ) {
			$reasons[] = $reason;
		};

		add_action( 'newfold/htaccess/action/writeRefused', $listener );
		$result = $this->updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' );
		remove_action( 'newfold/htaccess/action/writeRefused', $listener );

		$this->assertFalse( $result );
		$this->assertSame( array( 'The current .htaccess fails validation; not building on it.' ), $reasons );
	}

	/**
	 * A pending note is checked even when the block already matches (no-op shortcut).
	 *
	 * @return void
	 */
	public function test_a_pending_note_is_checked_on_a_no_op() {
		$note    = $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending';
		$updater = $this->updater();
		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$applied = $this->get( $this->path );

		// An earlier write that was meant to produce something else didn't finish.
		$this->put( $note, hash( 'sha256', $applied . "# BEGIN Z\n# END Z\n" ) );
		wp_delete_file( $this->backup_path() );

		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( 'may not have finished', $updater->get_last_error() );
		$this->assertFileExists( $note );
	}

	/**
	 * If another writer renames a new file over .htaccess while we hold the old
	 * one, we don't write the stale inode or back it up.
	 *
	 * @return void
	 */
	public function test_a_file_replaced_by_rename_is_not_written() {
		$theirs  = self::GOOD . "# BEGIN Theirs\nHeader set Z \"3\"\n# END Theirs\n";
		$path    = $this->path;
		$done    = false;
		$on_read = function ( $fp, $raw ) use ( $path, $theirs, &$done ) {
			if ( ! $done ) {
				$done = true;
				$tmp  = $path . '.other';
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- simulating another plugin.
				file_put_contents( $tmp, $theirs );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- simulating a rename-based writer.
				rename( $tmp, $path );
			}
			return $raw;
		};

		$updater = $this->updater( false, $on_read );
		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( 'replaced by another writer', $updater->get_last_error() );
		$this->assertSame( $theirs, $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->backup_path() );
	}

	/**
	 * A pending note that exists but can't be read fails closed.
	 *
	 * @return void
	 */
	public function test_an_unreadable_pending_note_fails_closed() {
		$this->skip_if_root();
		$note = $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending';
		$this->put( $note, hash( 'sha256', 'something else' ) );
		chmod( $note, 0000 );

		$updater = $this->updater();
		$result  = $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' );
		chmod( $note, 0644 );

		$this->assertFalse( $result );
		$this->assertStringContainsString( 'may not have finished', $updater->get_last_error() );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->backup_path() );
		$this->assertFileExists( $note );
	}

	/**
	 * An unreadable backup doesn't count as "put back to the backup" for an empty file.
	 *
	 * @return void
	 */
	public function test_an_unreadable_backup_does_not_clear_the_quarantine() {
		$this->skip_if_root();
		$note = $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending';
		$this->put( $note, hash( 'sha256', 'something else' ) );
		$this->put( $this->path, '' );
		$this->put( $this->backup_path(), self::GOOD );
		chmod( $this->backup_path(), 0000 );

		$updater = $this->updater();
		$result  = $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' );
		chmod( $this->backup_path(), 0644 );

		$this->assertFalse( $result );
		$this->assertStringContainsString( 'may not have finished', $updater->get_last_error() );
		$this->assertSame( '', $this->get( $this->path ) );
		$this->assertFileExists( $note );
	}

	/**
	 * Opening for an update never recreates a file that has disappeared.
	 *
	 * @return void
	 */
	public function test_open_locked_does_not_create_a_missing_file() {
		wp_delete_file( $this->path );
		$updater = $this->updater();

		$this->assertFalse( $updater->call( 'open_locked', $this->path ) );
		$this->assertFileDoesNotExist( $this->path );
	}

	/**
	 * A forced restore may recreate a deleted .htaccess from the validated backup.
	 *
	 * @return void
	 */
	public function test_forced_restore_recreates_a_deleted_file() {
		wp_delete_file( $this->path );
		$this->put( $this->backup_path(), self::GOOD );

		$result = $this->scanner( null, 0 )->force_restore_latest_backup( $this->context( 'https://example.com' ), array(), '1.1.1' );

		// diagnose() hashes the empty read of a missing file, so the unchanged-file check passes.
		$this->assertSame( hash( 'sha256', '' ), $result['precheck']['file_sha256'] );
		$this->assertTrue( $result['restored'] );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * A write whose read-back doesn't match is reported as a failure.
	 *
	 * @return void
	 */
	public function test_a_write_that_does_not_read_back_is_a_failure() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			/**
			 * Calls to put_handle().
			 *
			 * @var int
			 */
			public $puts = 0;
			protected function put_handle( $fp, $data ) {
				++$this->puts;
				if ( 1 === $this->puts ) {
					// Claims success but drops the last byte (e.g. a lost buffered write).
					parent::put_handle( $fp, substr( $data, 0, -1 ) );
					return true;
				}
				return parent::put_handle( $fp, $data );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( 'the previous contents were put back', $updater->get_last_error() );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending' );
	}

	/**
	 * A rename over .htaccess during our write is detected and reported.
	 *
	 * @return void
	 */
	public function test_a_rename_during_the_write_is_reported() {
		$theirs = self::GOOD . "# BEGIN Theirs\nHeader set Z \"3\"\n# END Theirs\n";
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path, $theirs ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * Replacement contents.
			 *
			 * @var string
			 */
			private $theirs;
			public function __construct( $test_path, $theirs ) {
				parent::__construct();
				$this->test_path = $test_path;
				$this->theirs    = $theirs;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function write_handle( $fp, $data, $previous = null ) {
				// Another writer renames a new file over the path mid-write.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				file_put_contents( $this->test_path . '.other', $this->theirs );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				rename( $this->test_path . '.other', $this->test_path );
				return parent::write_handle( $fp, $data, $previous );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( 'replaced by another writer during the write', $updater->get_last_error() );
		$this->assertSame( $theirs, $this->get( $this->path ) );
		// The backup holds the validated contents read before the write.
		$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
	}

	/**
	 * A restore skipped because the file was deleted after diagnosis creates nothing.
	 *
	 * @return void
	 */
	public function test_a_skipped_restore_does_not_create_the_file() {
		$flagged = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\n";
		$this->put( $this->backup_path(), self::GOOD );
		wp_delete_file( $this->path );

		// diagnose() saw a flagged file; by the time we lock, it's gone.
		$result = $this->scanner( $flagged, 500 )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertFileDoesNotExist( $this->path );
	}

	/**
	 * Another update by this module (holding .htaccess.nfd-lock) is waited for, not raced.
	 *
	 * @return void
	 */
	public function test_updates_by_this_module_are_serialized_on_the_module_lock() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$holder = fopen( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-lock', 'c' );
		$this->assertTrue( flock( $holder, LOCK_EX ) );

		$updater = $this->updater( false, null, 0.3 );
		$result  = $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' );

		flock( $holder, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $holder );

		$this->assertFalse( $result );
		$this->assertStringContainsString( 'another .htaccess update by this module', $updater->get_last_error() );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );

		// Once it's free, the update goes through and the lock is released again.
		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$probe = fopen( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-lock', 'c' );
		$this->assertTrue( flock( $probe, LOCK_EX | LOCK_NB ) );
		flock( $probe, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $probe );
	}

	/**
	 * A failed restore that puts back an interrupted file keeps the earlier quarantine.
	 *
	 * @return void
	 */
	public function test_a_failed_restore_keeps_an_earlier_quarantine() {
		$note  = $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending';
		$prior = hash( 'sha256', 'what an interrupted write meant to produce' );
		$this->put( $note, $prior );
		$this->put( $this->path, '' );
		$this->put( $this->backup_path(), self::GOOD );

		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- override inherits the parent docblock
		$failing = new class() extends Updater {
			/**
			 * Calls to put_handle().
			 *
			 * @var int
			 */
			public $puts = 0;
			protected function put_handle( $fp, $data ) {
				++$this->puts;
				// The restore write fails; the put-back of the previous contents works.
				return 1 === $this->puts ? false : parent::put_handle( $fp, $data );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		list( $result, $reasons ) = $this->collect_refusals(
			function () use ( $failing ) {
				return $this->scanner( null, 500, $failing )->force_restore_latest_backup( $this->context( 'https://example.com' ), array(), '1.1.1' );
			}
		);

		$this->assertFalse( $result['restored'] );
		// Fired once, by write_locked(); the Scanner doesn't fire it again.
		$this->assertCount( 1, $reasons );
		$this->assertStringStartsWith( 'Writing .htaccess failed', $reasons[0] );
		$this->assertSame( '', $this->get( $this->path ) );
		$this->assertSame( $prior, $this->get( $note ) );

		$updater = $this->updater();
		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( 'may not have finished', $updater->get_last_error() );
	}

	/**
	 * If the backup's tmp file isn't complete, the old backup is kept and nothing is written.
	 *
	 * @return void
	 */
	public function test_an_incomplete_backup_tmp_file_keeps_the_old_backup() {
		$old = "# BEGIN Old\nHeader set O \"0\"\n# END Old\n";
		$this->put( $this->backup_path(), $old );

		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function is_complete_tmp_file( $tmp, $data ) {
				return false; // e.g. a buffered write lost on flush.
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( 'Could not refresh the backup; .htaccess was not changed.', $updater->get_last_error() );
		$this->assertSame( $old, $this->get( $this->backup_path() ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
		$this->assertSame( array(), glob( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-backup.tmp-*' ) );
	}

	/**
	 * Every lock one apply takes, including the backup read that resolves a
	 * pending-write note, shares one deadline: a contended backup can't add a
	 * second wait while .htaccess is locked.
	 *
	 * @return void
	 */
	public function test_resolving_a_pending_note_stays_within_the_lock_budget() {
		// A manual restore: the file was put back from the backup, so the note
		// doesn't match the file and the backup has to be read to resolve it.
		$note = $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending';
		$this->put( $note, hash( 'sha256', 'an interrupted write' ) );
		$this->put( $this->backup_path(), self::GOOD );

		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * Deadline passed to each acquire_lock() call.
			 *
			 * @var array
			 */
			public $deadlines = array();
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function scan_for_issues() {
				return false;
			}
			protected function acquire_lock( $fp, $operation, $deadline = null ) {
				$this->deadlines[] = $deadline;
				return parent::acquire_lock( $fp, $operation, $deadline );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertFileDoesNotExist( $note );

		// Module lock, .htaccess lock, backup read: one shared, non-null deadline.
		$this->assertCount( 3, $updater->deadlines );
		$this->assertNotNull( $updater->deadlines[0] );
		$this->assertSame( array( $updater->deadlines[0] ), array_values( array_unique( $updater->deadlines, SORT_REGULAR ) ) );
	}

	/**
	 * A file replaced by rename() while the no-op preview reads it isn't taken
	 * as the file: the locked path reads the live file and updates it.
	 *
	 * @return void
	 */
	public function test_a_rename_during_the_preview_read_is_not_a_no_op() {
		$this->assertTrue( $this->updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );

		// Another writer's new file, without our block, renamed over .htaccess
		// after the preview opened the old one.
		$theirs = $this->dir . DIRECTORY_SEPARATOR . 'theirs.tmp';
		$this->put( $theirs, self::GOOD );

		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path, $theirs ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * File to rename over the test file once, on the first shared lock.
			 *
			 * @var string|null
			 */
			private $theirs;
			public function __construct( $test_path, $theirs ) {
				parent::__construct();
				$this->test_path = $test_path;
				$this->theirs    = $theirs;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function scan_for_issues() {
				return false;
			}
			protected function acquire_lock( $fp, $operation, $deadline = null ) {
				if ( LOCK_SH === $operation && null !== $this->theirs ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- simulating another writer.
					rename( $this->theirs, $this->test_path );
					$this->theirs = null;
				}
				return parent::acquire_lock( $fp, $operation, $deadline );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$live = $this->get( $this->path );
		$this->assertStringStartsWith( self::GOOD, $live );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $live );
	}

	/**
	 * A put-back after a failed write counts only if it reads back.
	 *
	 * @return void
	 */
	public function test_a_put_back_that_does_not_read_back_is_reported() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function put_handle( $fp, $data ) {
				// The write fails part-way; the put-back reports success but
				// leaves the file cut short (e.g. a buffered write lost on flush).
				rewind( $fp );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $fp, substr( $data, 0, 10 ) );
				ftruncate( $fp, 10 );
				return UpdaterSafeWriteWPUnitTest::GOOD === $data;
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( 'could not be put back', $updater->get_last_error() );
		$this->assertStringNotContainsString( 'were put back', $updater->get_last_error() );
		$this->assertFileExists( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending' );
	}

	/**
	 * A write that reports an error but reads back in full counts as written.
	 *
	 * @return void
	 */
	public function test_a_write_that_reads_back_in_full_counts_as_written() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * Calls to put_handle() so far.
			 *
			 * @var int
			 */
			private $puts = 0;
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function scan_for_issues() {
				return false;
			}
			protected function put_handle( $fp, $data ) {
				// The write lands in full but its last flush reports an error;
				// the put-back then fails before writing anything.
				if ( 1 === ++$this->puts ) {
					parent::put_handle( $fp, $data );
				}
				return false;
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( '', $updater->get_last_error() );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending' );
	}

	/**
	 * A file with no write bits is left alone even by a process that may write
	 * it anyway (root: WP-CLI --allow-root, container cron), by apply and restore.
	 *
	 * @return void
	 */
	public function test_a_read_only_file_is_left_alone_even_as_root() {
		$broken = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\n";
		$this->put( $this->backup_path(), self::GOOD );

		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$as_root = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function process_can_write( $path ) {
				return true; // Root may write anything, read-only or not.
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		chmod( $this->path, 0444 );
		$this->assertFalse( $as_root->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( '.htaccess is not writable by this user (read-only, or owned by another user); left as it is.', $as_root->get_last_error() );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );

		chmod( $this->path, 0644 );
		$this->put( $this->path, $broken );
		chmod( $this->path, 0444 );
		$result = $this->scanner( null, 500, $as_root )->force_restore_latest_backup( $this->context( 'https://example.com' ), array(), '1.1.1' );
		$this->assertFalse( $result['restored'] );
		$this->assertContains( '.htaccess is read-only; not restoring.', $result['full_file_issues'] );
		$this->assertSame( $broken, $this->get( $this->path ) );
	}

	/**
	 * Restore refusals fire writeRefused once each, like apply's; a guard that
	 * declines a write fires nothing.
	 *
	 * @return void
	 */
	public function test_restore_refusals_fire_the_write_refused_action() {
		$flagged = self::GOOD . "# BEGIN custom redirects\nRedirect 301 /a /b\n";
		$this->put( $this->path, $flagged );
		$this->put( $this->backup_path(), self::GOOD );

		// A restore the daily scan skips (invalid file, working site).
		list( , $reasons ) = $this->collect_refusals(
			function () {
				return $this->scanner( null, 200 )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );
			}
		);
		$this->assertSame( array( 'File fails validation but the site returned HTTP 200, not a 5xx; left as is, not restored (use --force to restore anyway).' ), $reasons );

		// A refused write_locked() (here: a read-only file).
		$updater = $this->updater();
		chmod( $this->path, 0444 );
		list( $written, $reasons ) = $this->collect_refusals(
			function () use ( $updater ) {
				return $updater->write_locked( $this->path, self::GOOD );
			}
		);
		chmod( $this->path, 0644 );
		$this->assertFalse( $written );
		$this->assertSame( array( '.htaccess is not writable by this user (read-only, or owned by another user); left as it is.' ), $reasons );

		// A guard that declines is a decision, not a refusal.
		list( $written, $reasons ) = $this->collect_refusals(
			function () use ( $updater ) {
				return $updater->write_locked( $this->path, self::GOOD, '__return_false' );
			}
		);
		$this->assertFalse( $written );
		$this->assertSame( array(), $reasons );
	}

	/**
	 * The restore asks the Updater whether .htaccess may be written (one rule
	 * for both), and says which problem it hit.
	 *
	 * @return void
	 */
	public function test_restore_uses_the_updaters_read_only_rule() {
		$broken = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\n";
		$this->put( $this->path, $broken );
		$this->put( $this->backup_path(), self::GOOD );

		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$says_no = new class() extends Updater {
			public function is_path_writable( $path ) {
				return false;
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$result = $this->scanner( null, 500, $says_no )->force_restore_latest_backup( $this->context( 'https://example.com' ), array(), '1.1.1' );
		$this->assertFalse( $result['restored'] );
		$this->assertContains( '.htaccess is read-only; not restoring.', $result['full_file_issues'] );
		$this->assertSame( $broken, $this->get( $this->path ) );

		wp_delete_file( $this->path );
		$result = $this->scanner( null, 500, $says_no )->force_restore_latest_backup( $this->context( 'https://example.com' ), array(), '1.1.1' );
		$this->assertFalse( $result['restored'] );
		$this->assertContains( 'Cannot create .htaccess (its folder is not writable); not restoring.', $result['full_file_issues'] );
		$this->assertFileDoesNotExist( $this->path );
	}

	/**
	 * The restore_backup() method (kept for extenders) says why it didn't
	 * restore, and reports it once, like the other write paths.
	 *
	 * @return void
	 */
	public function test_restore_backup_reports_why_it_did_not_restore() {
		$updater = $this->updater();

		list( $restored, $reasons ) = $this->collect_refusals(
			function () use ( $updater ) {
				return $updater->call( 'restore_backup', $this->path );
			}
		);
		$this->assertFalse( $restored );
		$this->assertSame( 'Backup is missing or unreadable; not restoring.', $updater->get_last_error() );
		$this->assertSame( array( 'Backup is missing or unreadable; not restoring.' ), $reasons );

		$this->put( $this->backup_path(), substr( self::GOOD, 0, 40 ) );
		list( $restored, $reasons ) = $this->collect_refusals(
			function () use ( $updater ) {
				return $updater->call( 'restore_backup', $this->path );
			}
		);
		$this->assertFalse( $restored );
		$this->assertSame( 'Backup is empty or invalid; not restoring.', $updater->get_last_error() );
		$this->assertSame( array( 'Backup is empty or invalid; not restoring.' ), $reasons );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * An emptied .htaccess on a working site gets the managed block back from
	 * the restore path: an empty file "fails validation" for diagnose(), but the
	 * Updater builds on it, so the block update must still be attempted.
	 *
	 * @return void
	 */
	public function test_an_emptied_file_on_a_working_site_gets_its_block_back() {
		$key = Options::get_option_name( 'saved_state' );
		$set = is_multisite() ? 'update_site_option' : 'update_option';
		$set( $key, array( 'body' => self::BODY ) );
		$this->put( $this->path, '' );

		$result = $this->scanner( null, 200 )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertTrue( $result['nfd_remediated'] );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $this->path ) );
		$this->assertStringContainsString( 'Header set X "1"', $this->get( $this->path ) );
	}

	/**
	 * An emptied or deleted .htaccess on a failing site is restored: on cPanel
	 * hosts the file can hold the PHP handler, so losing it can be what causes
	 * the 5xx. The block update after the restore sees the same 5xx and is
	 * rolled back, so the backup is what stays.
	 *
	 * @return void
	 */
	public function test_an_emptied_or_deleted_file_on_a_failing_site_is_restored() {
		$key = Options::get_option_name( 'saved_state' );
		$set = is_multisite() ? 'update_site_option' : 'update_option';
		$set( $key, array( 'body' => self::BODY ) );
		$this->put( $this->backup_path(), self::GOOD );

		foreach ( array( 'emptied', 'deleted' ) as $case ) {
			if ( 'emptied' === $case ) {
				$this->put( $this->path, '' );
			} else {
				wp_delete_file( $this->path );
			}

			$scanner = $this->scanner( null, 500, $this->updater( true ) );
			$result  = $scanner->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

			$this->assertSame( hash( 'sha256', '' ), $result['precheck']['file_sha256'], $case );
			$this->assertTrue( $result['restored'], $case );
			$this->assertFalse( $result['nfd_remediated'], $case );
			$this->assertSame( 'The post-write health check failed; rolled back to the previous contents.', $scanner->get_last_write_error(), $case );
			$this->assertSame( self::GOOD, $this->get( $this->path ), $case );
		}
	}

	/**
	 * A file made read-only while the update waits for its lock is left alone,
	 * for apply and restore writes, also when PHP runs as root.
	 *
	 * @return void
	 */
	public function test_a_file_made_read_only_while_waiting_for_the_lock_is_left_alone() {
		$cases = array(
			'as the file owner' => false,
			'as root'           => true,
		);
		foreach ( $cases as $case => $as_root ) {
			// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
			$updater = new class( $this->path, $as_root ) extends Updater {
				/**
				 * Test file.
				 *
				 * @var string
				 */
				private $test_path;

				/**
				 * Whether to act as root (is_writable() says yes to anything).
				 *
				 * @var bool
				 */
				private $as_root;
				public function __construct( $test_path, $as_root ) {
					parent::__construct();
					$this->test_path = $test_path;
					$this->as_root   = $as_root;
				}
				protected function get_htaccess_path() {
					return $this->test_path;
				}
				protected function process_can_write( $path ) {
					return $this->as_root ? true : parent::process_can_write( $path );
				}
				protected function acquire_lock( $fp, $operation, $deadline = null ) {
					// The owner runs chmod 444 while we wait for the .htaccess lock.
					if ( LOCK_EX === $operation && stream_get_meta_data( $fp )['uri'] === $this->test_path ) {
						chmod( $this->test_path, 0444 );
					}
					return parent::acquire_lock( $fp, $operation, $deadline );
				}
			};
			// phpcs:enable Squiz.Commenting.FunctionComment.Missing

			chmod( $this->path, 0644 );
			$this->put( $this->path, self::GOOD );

			$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ), $case );
			$this->assertSame( '.htaccess is not writable by this user (read-only, or owned by another user); left as it is.', $updater->get_last_error(), $case );
			$this->assertSame( self::GOOD, $this->get( $this->path ), $case );

			chmod( $this->path, 0644 );
			$this->assertFalse( $updater->write_locked( $this->path, self::GOOD . "# extra\n" ), $case );
			$this->assertSame( self::GOOD, $this->get( $this->path ), $case );
			$this->assertFileDoesNotExist( $this->path . '.nfd-pending', $case );
		}
	}

	/**
	 * The refresh_single_backup() kept for 1.1.0 subclasses backs up the current file.
	 *
	 * @return void
	 */
	public function test_refresh_single_backup_still_backs_up_the_file() {
		$this->assertTrue( $this->updater()->call( 'refresh_single_backup', $this->path ) );
		$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
	}

	/**
	 * The apply_fragment_patches() kept for 1.1.0 subclasses collects the
	 * fragments' patches and applies them.
	 *
	 * @return void
	 */
	public function test_apply_fragment_patches_still_applies_the_fragments_patches() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Fragment interface impl in anonymous class
		$fragment = new class() implements Fragment {
			public function id() {
				return 'patcher';
			}
			public function priority() {
				return 100;
			}
			public function exclusive() {
				return false;
			}
			public function is_enabled( $context ) {
				return true;
			}
			public function render( $context ) {
				return '';
			}
			public function patches( $context ) {
				return array(
					array(
						'scope'       => 'full',
						'pattern'     => '~^RewriteEngine On$~m',
						'replacement' => "RewriteEngine On\nRewriteBase /",
					),
				);
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$patched = $this->updater()->call( 'apply_fragment_patches', self::GOOD, array( $fragment ), null );

		$this->assertStringContainsString( "RewriteEngine On\nRewriteBase /\n", $patched );
	}

	/**
	 * The Scanner::copy_overwrite() kept unchanged for 1.1.0 subclasses copies a file.
	 *
	 * @return void
	 */
	public function test_copy_overwrite_still_copies_a_file() {
		$this->put( $this->backup_path(), self::GOOD );
		$this->put( $this->path, '' );
		$copy = new \ReflectionMethod( Scanner::class, 'copy_overwrite' );
		$copy->setAccessible( true );

		$this->assertTrue( $copy->invoke( $this->scanner(), $this->backup_path(), $this->path ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * A subclass's read_file() override (e.g. a plain read) doesn't weaken
	 * read_complete_file(), which the restore relies on for a full locked read.
	 *
	 * @return void
	 */
	public function test_read_complete_file_ignores_a_read_file_override() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class() extends Updater {
			protected function read_file( $path ) {
				return 'not the locked read';
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertSame( self::GOOD, $updater->read_complete_file( $this->path ) );
	}

	/**
	 * The restore checks the backup with the Scanner's own validator too, so a
	 * stricter one given to the Scanner can refuse a backup.
	 *
	 * @return void
	 */
	public function test_restore_checks_the_backup_with_the_scanners_validator() {
		$broken = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\n";
		$this->put( $this->path, $broken );
		$this->put( $this->backup_path(), self::GOOD . "# rejected by the strict validator\n" );
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$strict = new class() extends Validator {
			public function is_valid( $text, $exclusive_block_ids = array() ) {
				return parent::is_valid( $text, $exclusive_block_ids ) && false === strpos( (string) $text, 'rejected by the strict validator' );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$result = $this->scanner( null, 500, null, $strict )->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertContains( 'Backup is empty or invalid; not restoring.', $result['full_file_issues'] );
		$this->assertSame( $broken, $this->get( $this->path ) );
	}

	/**
	 * A forced restore of a missing .htaccess that can't take the file's lock
	 * leaves an empty .htaccess (opening it for the lock creates it). It isn't
	 * deleted: whoever holds the lock may be writing it. To Apache an empty
	 * .htaccess is the same as none.
	 *
	 * @return void
	 */
	public function test_a_failed_restore_of_a_missing_file_leaves_an_empty_file() {
		wp_delete_file( $this->path );
		$this->put( $this->backup_path(), self::GOOD );
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function acquire_lock( $fp, $operation, $deadline = null ) {
				// Another writer holds the new file's lock until we time out.
				if ( stream_get_meta_data( $fp )['uri'] === $this->test_path ) {
					return false;
				}
				return parent::acquire_lock( $fp, $operation, $deadline );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$result = $this->scanner( null, 0, $updater )->force_restore_latest_backup( $this->context( 'https://example.com' ), array(), '1.1.1' );

		$this->assertFalse( $result['restored'] );
		$this->assertStringContainsString( 'Timed out waiting for the .htaccess lock', implode( ' ', $result['full_file_issues'] ) );
		$this->assertFileExists( $this->path );
		$this->assertSame( '', $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->path . '.nfd-pending' );
	}

	/**
	 * Updater that records which files it would hand to the folder's owner.
	 *
	 * @return Updater
	 */
	private function owner_recording_updater() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		return new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * Files created through open_new_file().
			 *
			 * @var string[]
			 */
			public $owned = array();
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function open_new_file( $file, $open ) {
				$this->owned[] = basename( preg_replace( '/\.tmp-.*$/', '.tmp', $file ) );
				return parent::open_new_file( $file, $open );
			}
			protected function scan_for_issues() {
				return false; // Healthy: no loopback request in tests.
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
	}

	/**
	 * Files the module creates (lock file, backup and pending note via their
	 * tmp files) go to the folder's owner, so a root-run WP-CLI doesn't leave
	 * root-owned files the site's user can't open later. An existing
	 * .htaccess keeps its owner.
	 *
	 * @return void
	 */
	public function test_files_the_module_creates_go_to_the_folders_owner() {
		$updater = $this->owner_recording_updater();

		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );

		$this->assertContains( '.htaccess.nfd-lock', $updater->owned );
		$this->assertContains( '.htaccess.nfd-backup.tmp', $updater->owned );
		$this->assertContains( '.htaccess.nfd-pending.tmp', $updater->owned );
		$this->assertNotContains( '.htaccess', $updater->owned );

		// The lock file now exists, so a second update leaves it alone.
		$updater->owned = array();
		$this->assertTrue( $updater->apply_managed_block( self::BODY . "\n# changed", 'example.com', '1.1.1' ) );
		$this->assertNotContains( '.htaccess.nfd-lock', $updater->owned );
	}

	/**
	 * A .htaccess recreated by a restore goes to the folder's owner too.
	 *
	 * @return void
	 */
	public function test_a_recreated_htaccess_goes_to_the_folders_owner() {
		wp_delete_file( $this->path );
		$updater = $this->owner_recording_updater();

		$this->assertTrue( $updater->write_locked( $this->path, self::GOOD, null, true ) );
		$this->assertContains( '.htaccess', $updater->owned );
	}

	/**
	 * A lock file this user can't write (e.g. left by another user) is still
	 * locked through a read-only handle, so updates keep working.
	 *
	 * @return void
	 */
	public function test_a_lock_file_this_user_cannot_write_is_still_used() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Root can write any file.' );
		}
		$lock = dirname( $this->path ) . '/.htaccess.nfd-lock';
		$this->put( $lock, '' );
		chmod( $lock, 0444 );

		$this->assertTrue( $this->updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $this->path ) );
	}

	/**
	 * A backup this user can't write but that has write bits (e.g. left by
	 * root via WP-CLI on 1.1.0) is still replaced by rename; one made
	 * read-only on purpose (no write bits) is kept and the update refused.
	 *
	 * @return void
	 */
	public function test_a_backup_left_by_another_user_is_still_replaced() {
		$backup = $this->backup_path();
		$this->put( $backup, self::GOOD );
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path, $backup ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * Backup file, owned by "another user".
			 *
			 * @var string
			 */
			private $backup;
			public function __construct( $test_path, $backup ) {
				parent::__construct();
				$this->test_path = $test_path;
				$this->backup    = $backup;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function scan_for_issues() {
				return false;
			}
			protected function process_can_write( $path ) {
				return $path === $this->backup ? false : parent::process_can_write( $path );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ), $updater->get_last_error() );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $this->path ) );

		$before = $this->get( $this->path );
		chmod( $backup, 0444 );
		$this->assertFalse( $updater->apply_managed_block( self::BODY . "\n# changed", 'example.com', '1.1.1' ) );
		$this->assertSame( 'Could not refresh the backup; .htaccess was not changed.', $updater->get_last_error() );
		$this->assertSame( $before, $this->get( $this->path ) );
	}

	/**
	 * A symlink at the lock path is never followed (run as root, that could
	 * create or hand over a file elsewhere): the update is refused.
	 *
	 * @return void
	 */
	public function test_a_symlinked_lock_file_is_refused() {
		$elsewhere = $this->dir . '-elsewhere';
		symlink( $elsewhere, dirname( $this->path ) . '/.htaccess.nfd-lock' );
		$updater = $this->updater();

		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( 'The module lock file (.htaccess.nfd-lock) is a symlink; not writing.', $updater->get_last_error() );
		$this->assertFileDoesNotExist( $elsewhere );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * Restoring a missing .htaccess never creates a dangling symlink's target.
	 *
	 * @return void
	 */
	public function test_a_dangling_htaccess_symlink_is_not_followed() {
		$elsewhere = $this->dir . '-elsewhere';
		wp_delete_file( $this->path );
		symlink( $elsewhere, $this->path );
		$updater = $this->updater();

		$this->assertFalse( $updater->write_locked( $this->path, self::GOOD, null, true ) );
		$this->assertSame( '.htaccess is a symlink to a missing file; not creating it.', $updater->get_last_error() );
		$this->assertFileDoesNotExist( $elsewhere );
	}

	/**
	 * As root, a new file is opened while acting as the folder's owner and
	 * that user's primary group, then root again (even if the open throws);
	 * nothing is re-owned by path. An open that fails as that user is not
	 * retried as root; only when switching isn't possible is it opened as root.
	 *
	 * @return void
	 */
	public function test_new_files_are_created_as_the_folders_owner() {
		$dir = dirname( $this->path );
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class() extends Updater {
			/**
			 * What happened, in order.
			 *
			 * @var array
			 */
			public $log = array();

			/**
			 * Whether switching users works.
			 *
			 * @var bool
			 */
			public $can_switch = true;
			protected function running_as_root() {
				return true;
			}
			protected function primary_group( $uid, $dir ) {
				return 4242;
			}
			protected function switch_effective_user( $uid, $gid ) {
				$this->log[] = array( 'as', $uid, $gid );
				return $this->can_switch ? 7 : false;
			}
			protected function restore_effective_user( $egid ) {
				$this->log[] = array( 'back', $egid );
			}
			public function create( $file, $results ) {
				return $this->open_new_file(
					$file,
					function () use ( &$results ) {
						$this->log[] = 'open';
						$result      = array_shift( $results );
						if ( $result instanceof \Exception ) {
							throw $result;
						}
						return $result;
					}
				);
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
		$owner = fileowner( $dir );

		$this->assertSame( 'fp', $updater->create( $dir . '/new', array( 'fp' ) ) );
		$this->assertSame( array( array( 'as', $owner, 4242 ), 'open', array( 'back', 7 ) ), $updater->log );

		// Failing as the folder's owner (e.g. a link they swapped in): not retried as root.
		$updater->log = array();
		$this->assertFalse( $updater->create( $dir . '/new', array( false, 'fp' ) ) );
		$this->assertSame( array( array( 'as', $owner, 4242 ), 'open', array( 'back', 7 ) ), $updater->log );

		// An open that throws still switches back.
		$updater->log = array();
		try {
			$updater->create( $dir . '/new', array( new \RuntimeException( 'boom' ) ) );
			$this->fail( 'Expected the exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		$this->assertSame( array( array( 'as', $owner, 4242 ), 'open', array( 'back', 7 ) ), $updater->log );

		// Can't switch (e.g. no posix extension): opened as root.
		$updater->log        = array();
		$updater->can_switch = false;
		$this->assertSame( 'fp', $updater->create( $dir . '/new', array( 'fp' ) ) );
		$this->assertSame( array( array( 'as', $owner, 4242 ), 'open' ), $updater->log );
	}

	/**
	 * A handle opened through a symlink is told apart from the path itself.
	 *
	 * @return void
	 */
	public function test_opened_path_itself_tells_a_symlink_apart() {
		$link = dirname( $this->path ) . '/link-to-htaccess';
		symlink( $this->path, $link );
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- exposes a protected method
		$updater = new class() extends Updater {
			public function is_itself( $fp, $path ) {
				return $this->opened_path_itself( $fp, $path );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test handles.
		$direct  = fopen( $this->path, 'rb' );
		$through = fopen( $link, 'rb' );

		$this->assertTrue( $updater->is_itself( $direct, $this->path ) );
		$this->assertFalse( $updater->is_itself( $through, $link ) );
		fclose( $direct );
		fclose( $through );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * A symlink swapped in between the checks and fopen() is caught after
	 * opening, for the lock file and for a .htaccess being created.
	 *
	 * @return void
	 */
	public function test_a_symlink_swapped_in_while_opening_is_refused() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$swapped = new class( $this->path ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * Which opened path to report as a symlink.
			 *
			 * @var string
			 */
			public $swapped = '';
			public function __construct( $test_path ) {
				parent::__construct();
				$this->test_path = $test_path;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function opened_path_itself( $fp, $path ) {
				return basename( $path ) !== $this->swapped && parent::opened_path_itself( $fp, $path );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$swapped->swapped = '.htaccess.nfd-lock';
		$this->assertFalse( $swapped->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( 'The module lock file (.htaccess.nfd-lock) is a symlink; not writing.', $swapped->get_last_error() );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );

		wp_delete_file( $this->path );
		$swapped->swapped = '.htaccess';
		$this->assertFalse( $swapped->write_locked( $this->path, self::GOOD, null, true ) );
		$this->assertSame( '.htaccess is a symlink to a missing file; not creating it.', $swapped->get_last_error() );
		$this->assertSame( '', $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->path . '.nfd-pending' );

		// The module lock was released: the next write goes through.
		$swapped->swapped = '';
		$this->assertTrue( $swapped->write_locked( $this->path, self::GOOD, null, true ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * Updater that records the write steps and can pretend to run as root.
	 *
	 * @param bool          $root     Whether to act as root.
	 * @param callable|null $on_tmp   Called with the tmp path once it is written (before its mode is set).
	 * @param bool|null     $sync_ok  What syncing the live file reports (null: really sync).
	 * @param array         $options  'fail_write': the write fails and the previous contents are put back;
	 *                                'foreign_folder': report the folder as another user's;
	 *                                'fail_sync': tmp file names (e.g. '.htaccess.nfd-pending.tmp') whose sync fails;
	 *                                'fail_folder_sync': syncing the folder fails;
	 *                                'folder_owner': array( uid, gid ) to report as the folder's owner;
	 *                                'root_owned': files to report as owned by root (basenames).
	 * @return Updater
	 */
	private function step_recording_updater( $root = false, $on_tmp = null, $sync_ok = null, $options = array() ) {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		return new class( $this->path, $root, $on_tmp, $sync_ok, $options ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * Whether to act as root.
			 *
			 * @var bool
			 */
			private $root;

			/**
			 * Tmp file hook.
			 *
			 * @var callable|null
			 */
			private $on_tmp;

			/**
			 * Result to report for syncing the live file.
			 *
			 * @var bool|null
			 */
			private $sync_ok;

			/**
			 * Test options.
			 *
			 * @var array
			 */
			private $options;

			/**
			 * Steps taken, in order.
			 *
			 * @var string[]
			 */
			public $steps = array();
			public function __construct( $test_path, $root, $on_tmp, $sync_ok, $options ) {
				parent::__construct();
				$this->test_path = $test_path;
				$this->root      = $root;
				$this->on_tmp    = $on_tmp;
				$this->sync_ok   = $sync_ok;
				$this->options   = $options;
			}
			protected function owns_folder_of( $fp, $file ) {
				return empty( $this->options['foreign_folder'] ) && parent::owns_folder_of( $fp, $file );
			}
			protected function has_process_to_itself() {
				return empty( $this->options['threaded'] ) && parent::has_process_to_itself();
			}
			protected function owner_of( $path ) {
				return in_array( basename( $path ), $this->option_list( 'root_owned' ), true ) ? 0 : parent::owner_of( $path );
			}
			protected function folder_owner( $file ) {
				return array_key_exists( 'folder_owner', $this->options ) ? $this->options['folder_owner'] : parent::folder_owner( $file );
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function scan_for_issues() {
				return false;
			}
			protected function running_as_root() {
				return $this->root;
			}
			protected function is_complete_tmp_file( $tmp, $data ) {
				$complete = parent::is_complete_tmp_file( $tmp, $data );
				if ( $this->on_tmp ) {
					call_user_func( $this->on_tmp, $tmp );
				}
				return $complete;
			}
			protected function write_handle( $fp, $data, $previous = null ) {
				$this->steps[] = 'write .htaccess';
				if ( ! empty( $this->options['fail_write'] ) ) {
					$this->put_handle( $fp, (string) $previous );
					return false;
				}
				return parent::write_handle( $fp, $data, $previous );
			}
			protected function sync_handle( $fp ) {
				$path          = stream_get_meta_data( $fp )['uri'];
				$name          = basename( preg_replace( '/\.tmp-.*$/', '.tmp', $path ) );
				$this->steps[] = 'sync ' . $name;
				if ( in_array( $name, $this->option_list( 'fail_sync' ), true ) ) {
					return false;
				}
				return ( null === $this->sync_ok || '.htaccess' !== basename( $path ) ) ? parent::sync_handle( $fp ) : $this->sync_ok;
			}
			protected function sync_folder( $dir ) {
				$this->steps[] = 'sync folder';
				$synced        = parent::sync_folder( $dir );
				return empty( $this->options['fail_folder_sync'] ) ? $synced : false;
			}
			private function option_list( $key ) {
				return isset( $this->options[ $key ] ) ? (array) $this->options[ $key ] : array();
			}
			protected function delete_quietly( $file ) {
				$this->steps[] = 'delete ' . basename( $file );
				parent::delete_quietly( $file );
			}
			public function call( $method, ...$args ) {
				return $this->$method( ...$args );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
	}

	/**
	 * As root, a tmp file swapped for a symlink (the site's user owns the
	 * folder) never makes root change the permissions of the link's target:
	 * the mode is set when the file is created, not by chmod() afterwards.
	 *
	 * @return void
	 */
	public function test_as_root_a_swapped_tmp_file_cannot_redirect_a_chmod() {
		$victim = dirname( $this->path ) . '/victim';
		$this->put( $victim, 'not yours' );
		chmod( $victim, 0600 );
		$this->put( $this->backup_path(), self::GOOD );
		chmod( $this->backup_path(), 0644 );
		$swap = function ( $tmp ) use ( $victim ) {
			if ( false !== strpos( $tmp, '.nfd-backup.tmp-' ) ) {
				wp_delete_file( $tmp );
				symlink( $victim, $tmp );
			}
		};

		$this->step_recording_updater( true, $swap )->apply_managed_block( self::BODY, 'example.com', '1.1.1' );

		clearstatcache();
		$this->assertSame( 0600, fileperms( $victim ) & 0777 );
	}

	/**
	 * As root, a replaced backup or note keeps the old file's permissions
	 * (set through the umask), and the umask is put back afterwards.
	 *
	 * @return void
	 */
	public function test_as_root_a_replaced_backup_keeps_its_permissions() {
		$this->put( $this->backup_path(), self::GOOD );
		chmod( $this->backup_path(), 0640 );
		$umask = umask();

		$this->assertTrue( $this->step_recording_updater( true )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );

		clearstatcache();
		$this->assertSame( 0640, fileperms( $this->backup_path() ) & 0777 );
		$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
		$this->assertSame( $umask, umask() );
	}

	/**
	 * A symlink planted at the tmp path (fopen() follows a dangling one even
	 * in 'x' mode) gets nothing written through it.
	 *
	 * @return void
	 */
	public function test_nothing_is_written_through_a_planted_tmp_symlink() {
		$victim = dirname( $this->path ) . '/victim';
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $victim ) extends Updater {
			/**
			 * Where the planted link points.
			 *
			 * @var string
			 */
			private $victim;
			public function __construct( $victim ) {
				parent::__construct();
				$this->victim = $victim;
			}
			protected function create_tmp_file( $tmp, $mode ) {
				symlink( $this->victim, $tmp );
				return parent::create_tmp_file( $tmp, $mode );
			}
			public function write( $path, $data ) {
				return $this->write_file_atomic( $path, $data );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertFalse( $updater->write( $this->backup_path(), self::GOOD ) );
		$this->assertSame( '', $this->get( $victim ) );
		$this->assertFileDoesNotExist( $this->backup_path() );
		$this->assertSame( array( '.', '..', '.htaccess', 'victim' ), scandir( $this->dir ) );
	}

	/**
	 * The pending-write note is on disk before .htaccess is written, and is
	 * removed only after the new .htaccess is synced to disk.
	 *
	 * @return void
	 */
	public function test_the_pending_note_and_the_write_are_synced_in_order() {
		$updater = $this->step_recording_updater();

		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );

		$steps = $updater->steps;
		$at    = function ( $step, $from = 0 ) use ( $steps ) {
			$index = array_search( $step, array_slice( $steps, $from, null, true ), true );
			$this->assertNotFalse( $index, "Missing step: $step" );
			return $index;
		};

		$note_synced  = $at( 'sync .htaccess.nfd-pending.tmp' );
		$note_renamed = $at( 'sync folder', $note_synced );
		$write        = $at( 'write .htaccess', $note_renamed );
		$live_synced  = $at( 'sync .htaccess', $write );
		$at( 'delete .htaccess.nfd-pending', $live_synced );
		if ( function_exists( 'fsync' ) ) {
			$this->assertFileDoesNotExist( $this->path . '.nfd-pending' );
		}
	}

	/**
	 * If the new .htaccess can't be synced, the note stays; the next run
	 * checks the file against it, clears it and carries on.
	 *
	 * @return void
	 */
	public function test_an_unsynced_write_keeps_the_note_until_checked() {
		$this->assertTrue( $this->step_recording_updater( false, null, false )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertFileExists( $this->path . '.nfd-pending' );

		$this->assertTrue( $this->step_recording_updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertFileDoesNotExist( $this->path . '.nfd-pending' );
		$this->assertTrue( $this->step_recording_updater()->apply_managed_block( self::BODY . "\n# changed", 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( '# changed', $this->get( $this->path ) );
	}

	/**
	 * As root, a backup that is a symlink is not read (it could point at a
	 * file the site's user can't read), so it is never restored. Other users
	 * read it as before.
	 *
	 * @return void
	 */
	public function test_as_root_a_symlinked_backup_is_not_read() {
		$target = dirname( $this->path ) . '/elsewhere';
		$this->put( $target, self::GOOD );
		symlink( $target, $this->backup_path() );

		$this->assertSame( '', $this->step_recording_updater( true )->read_backup_file( $this->backup_path() ) );
		$this->assertFalse( $this->step_recording_updater( true )->call( 'restore_backup', $this->path ) );
		$this->assertSame( self::GOOD, $this->step_recording_updater( false )->read_backup_file( $this->backup_path() ) );

		$this->put( $this->path, '' );
		$result = $this->scanner( null, 200, $this->step_recording_updater( true ) )->force_restore_latest_backup( $this->context( 'https://example.com' ), array(), '1.1.1' );
		$this->assertFalse( $result['restored'] );
		$this->assertSame( '', $this->get( $this->path ) );
	}

	/**
	 * A restore or rollback (no deadline from the caller) waits for the module
	 * lock and the file lock within one budget, not one each.
	 *
	 * @return void
	 */
	public function test_a_restore_takes_both_locks_within_one_budget() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class() extends Updater {
			/**
			 * Deadlines each lock was given.
			 *
			 * @var array
			 */
			public $deadlines = array();
			protected function enter_module_lock( $path, $deadline = null ) {
				$this->deadlines['module'] = $deadline;
				return parent::enter_module_lock( $path, $deadline );
			}
			protected function acquire_lock( $fp, $operation, $deadline = null ) {
				if ( LOCK_EX === $operation ) {
					$this->deadlines['file'] = $deadline;
				}
				return parent::acquire_lock( $fp, $operation, $deadline );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
		$before = microtime( true );

		$this->assertTrue( $updater->write_locked( $this->path, self::GOOD ) );

		$this->assertIsFloat( $updater->deadlines['module'] );
		$this->assertSame( $updater->deadlines['module'], $updater->deadlines['file'] );
		$this->assertLessThanOrEqual( $before + 3.5, $updater->deadlines['module'] );
	}

	/**
	 * A process that doesn't own the folder (e.g. root without the posix
	 * extension) doesn't chmod() by path either: the folder's owner could
	 * swap the tmp file for a symlink.
	 *
	 * @return void
	 */
	public function test_no_chmod_by_path_in_a_folder_someone_else_owns() {
		$victim = dirname( $this->path ) . '/victim';
		$this->put( $victim, 'not yours' );
		chmod( $victim, 0600 );
		$this->put( $this->backup_path(), self::GOOD );
		chmod( $this->backup_path(), 0644 );
		$swap = function ( $tmp ) use ( $victim ) {
			if ( false !== strpos( $tmp, '.nfd-backup.tmp-' ) ) {
				wp_delete_file( $tmp );
				symlink( $victim, $tmp );
			}
		};

		$this->step_recording_updater( false, $swap, null, array( 'foreign_folder' => true ) )->apply_managed_block( self::BODY, 'example.com', '1.1.1' );

		clearstatcache();
		$this->assertSame( 0600, fileperms( $victim ) & 0777 );
	}

	/**
	 * In its own folder, a normal user still keeps the replaced backup's mode.
	 *
	 * @return void
	 */
	public function test_a_replaced_backup_keeps_its_permissions() {
		$this->put( $this->backup_path(), self::GOOD );
		chmod( $this->backup_path(), 0640 );

		$this->assertTrue( $this->step_recording_updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );

		clearstatcache();
		$this->assertSame( 0640, fileperms( $this->backup_path() ) & 0777 );
	}

	/**
	 * As root, a pending-write note that is a symlink is not read (it could
	 * point at a file the site's user can't read); other users read it as before.
	 *
	 * @return void
	 */
	public function test_as_root_a_symlinked_pending_note_is_not_read() {
		$target = dirname( $this->path ) . '/elsewhere';
		$this->put( $target, hash( 'sha256', self::GOOD ) );
		symlink( $target, $this->path . '.nfd-pending' );

		$this->assertFalse( $this->step_recording_updater( true )->call( 'read_pending_note', $this->path . '.nfd-pending' ) );
		$this->assertSame( hash( 'sha256', self::GOOD ), $this->step_recording_updater()->call( 'read_pending_note', $this->path . '.nfd-pending' ) );
		$this->assertNull( $this->step_recording_updater( true )->call( 'read_pending_note', $this->path . '.nfd-missing' ) );

		$root = $this->step_recording_updater( true );
		$this->assertFalse( $root->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * A note left by a write that did finish is cleared only after the file
	 * is synced to disk; if that sync fails, the note stays.
	 *
	 * @return void
	 */
	public function test_a_finished_writes_note_is_cleared_only_after_a_sync() {
		$this->put( $this->path . '.nfd-pending', hash( 'sha256', self::GOOD ) );
		$updater = $this->step_recording_updater();

		$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$cleared = array_search( 'delete .htaccess.nfd-pending', $updater->steps, true );
		$this->assertNotFalse( $cleared );
		$this->assertSame( 'sync .htaccess', $updater->steps[ $cleared - 1 ] );

		$this->put( $this->path, self::GOOD );
		$this->put( $this->path . '.nfd-pending', hash( 'sha256', self::GOOD ) );
		$unsynced = $this->step_recording_updater( false, null, false );
		$this->assertFalse( $unsynced->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( 'Could not sync .htaccess to disk to clear the pending-write note (.htaccess.nfd-pending); not writing. Will retry on the next run.', $unsynced->get_last_error() );
		$this->assertNotContains( 'delete .htaccess.nfd-pending', $unsynced->steps );
		$this->assertNotContains( 'write .htaccess', $unsynced->steps );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * After a failed write is put back, the note goes only once the put-back
	 * contents are synced to disk.
	 *
	 * @return void
	 */
	public function test_a_put_back_is_synced_before_the_note_goes() {
		$updater = $this->step_recording_updater( false, null, null, array( 'fail_write' => true ) );

		$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->path . '.nfd-pending' );
		$cleared = array_search( 'delete .htaccess.nfd-pending', $updater->steps, true );
		$this->assertSame( 'sync .htaccess', $updater->steps[ $cleared - 1 ] );

		$unsynced = $this->step_recording_updater( false, null, false, array( 'fail_write' => true ) );
		$this->assertFalse( $unsynced->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertFileExists( $this->path . '.nfd-pending' );

		// The file matches the backup, so the next run clears the note and writes.
		$this->assertTrue( $this->step_recording_updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertFileDoesNotExist( $this->path . '.nfd-pending' );
	}

	/**
	 * As root, a .htaccess that is a symlink is neither read into the backup
	 * nor written through: its target could be any file. Other users follow
	 * it, as WordPress core does.
	 *
	 * @return void
	 */
	public function test_as_root_a_symlinked_htaccess_is_not_followed() {
		$target = dirname( $this->path ) . '/target';
		$this->put( $target, self::GOOD );
		wp_delete_file( $this->path );
		symlink( $target, $this->path );
		$root = $this->step_recording_updater( true );

		$this->assertFalse( $root->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( ".htaccess is a symlink or a hard link, which is not followed when running as root (or as a user PHP can't identify); run this as the site's user.", $root->get_last_error() );
		$this->assertFalse( $root->write_locked( $this->path, "# BEGIN Other\n# END Other\n" ) );
		// Nothing read, so the backup is kept as it is (here: none).
		$root->call( 'refresh_single_backup', $this->path );
		$this->assertSame( self::GOOD, $this->get( $target ) );
		$this->assertFileDoesNotExist( $this->backup_path() );

		$this->assertTrue( $this->step_recording_updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $target ) );
		$this->assertTrue( is_link( $this->path ) );
	}

	/**
	 * If the pending-write note can't be synced to disk (the file or its
	 * folder), it doesn't count as recorded and .htaccess isn't written.
	 *
	 * @return void
	 */
	public function test_a_note_that_cannot_be_synced_stops_the_write() {
		$failures = array(
			'Could not record the pending write; .htaccess was not changed.' => array( 'fail_sync' => array( '.htaccess.nfd-pending.tmp' ) ),
			"Could not sync the pending-write note's folder to disk (the folder can't be opened for reading, or the filesystem doesn't support it); .htaccess was not changed." => array( 'fail_folder_sync' => true ),
		);
		foreach ( array( self::GOOD, '' ) as $start ) {
			foreach ( $failures as $reason => $options ) {
				$this->put( $this->path, $start );
				$updater = $this->step_recording_updater( false, null, null, $options );

				$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ), $reason );
				$this->assertSame( $reason, $updater->get_last_error() );
				$this->assertSame( $start, $this->get( $this->path ), $reason );
				$this->assertNotContains( 'write .htaccess', $updater->steps, $reason );
				// No note is left claiming a write that never happened.
				$this->assertFileDoesNotExist( $this->path . '.nfd-pending', $reason );
			}
		}

		// So the next run goes ahead (even from an empty file, which has no backup).
		$this->assertTrue( $this->step_recording_updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $this->path ) );
	}

	/**
	 * An earlier unresolved note survives a write whose own note couldn't be
	 * synced (e.g. a restore through write_locked()).
	 *
	 * @return void
	 */
	public function test_a_failed_note_sync_keeps_an_earlier_note() {
		$this->put( $this->path . '.nfd-pending', 'earlier' );
		$updater = $this->step_recording_updater( false, null, null, array( 'fail_folder_sync' => true ) );

		$this->assertFalse( $updater->write_locked( $this->path, "# BEGIN Other\n# END Other\n" ) );
		$this->assertSame( 'earlier', $this->get( $this->path . '.nfd-pending' ) );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * The backup alone doesn't need its folder synced (the note's folder sync
	 * covers it): a folder that can't be synced doesn't stop refreshing it.
	 *
	 * @return void
	 */
	public function test_a_folder_that_cannot_be_synced_does_not_stop_the_backup() {
		$updater = $this->step_recording_updater( false, null, null, array( 'fail_folder_sync' => true ) );

		$this->assertTrue( $updater->call( 'refresh_backup_with', $this->path ) );
		$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
	}

	/**
	 * Updater reporting a given effective user ID (null: can't be told).
	 *
	 * @param int|null $uid        Effective user ID.
	 * @param int|null $temp_owner Owner its new temporary files get (null: none can be made).
	 * @return Updater
	 */
	private function uid_updater( $uid, $temp_owner = null ) {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		return new class( $this->path, $uid, $temp_owner ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * Effective user ID to report.
			 *
			 * @var int|null
			 */
			private $uid;

			/**
			 * Temporary file owner to report.
			 *
			 * @var int|null
			 */
			private $temp;
			public function __construct( $test_path, $uid, $temp ) {
				parent::__construct();
				$this->test_path = $test_path;
				$this->uid       = $uid;
				$this->temp      = $temp;
			}
			protected function temp_file_owner() {
				return $this->temp;
			}
			protected function get_htaccess_path() {
				return $this->test_path;
			}
			protected function scan_for_issues() {
				return false;
			}
			protected function effective_uid() {
				return $this->uid;
			}
			public function call( $method, ...$args ) {
				return $this->$method( ...$args );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
	}

	/**
	 * When PHP can't tell which user it runs as (no posix extension, no
	 * /proc), a symlinked .htaccess is treated as it is for root: not
	 * followed. A known non-root user still follows it.
	 *
	 * @return void
	 */
	public function test_an_unknown_user_does_not_follow_a_symlinked_htaccess() {
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'Windows: no root, and the user is never treated as unknown.' );
		}
		$target = dirname( $this->path ) . '/target';
		$this->put( $target, self::GOOD );
		wp_delete_file( $this->path );
		symlink( $target, $this->path );

		$unknown = $this->uid_updater( null );
		$this->assertTrue( $unknown->call( 'might_run_as_root', $this->path ) );
		// Squashed root (files go to "nobody") is still treated as root.
		$this->assertTrue( $this->uid_updater( null, 65534 )->call( 'might_run_as_root', $this->path ) );
		$this->assertTrue( $this->uid_updater( null, 0 )->call( 'might_run_as_root', $this->path ) );
		// New files go to the folder's (non-root) owner: this is that user.
		$this->assertFalse( $this->uid_updater( null, fileowner( $this->dir ) )->call( 'might_run_as_root', $this->path ) );
		$this->assertFalse( $unknown->call( 'running_as_root' ) );
		$this->assertFalse( $unknown->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( self::GOOD, $this->get( $target ) );

		// Nor a symlinked backup or pending note.
		symlink( $target, $this->backup_path() );
		symlink( $target, $this->path . '.nfd-pending' );
		$this->assertSame( '', $unknown->read_backup_file( $this->backup_path() ) );
		$this->assertFalse( $unknown->call( 'read_pending_note', $this->path . '.nfd-pending' ) );
		unlink( $this->backup_path() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removing a test symlink.
		unlink( $this->path . '.nfd-pending' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removing a test symlink.

		$user = $this->uid_updater( 1000 );
		$this->assertFalse( $user->call( 'might_run_as_root', $this->path ) );
		$this->assertTrue( $user->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $target ) );
	}

	/**
	 * Without the posix extension, the effective user ID is read from
	 * /proc/self/status (the second "Uid:" field).
	 *
	 * @return void
	 */
	public function test_the_effective_uid_is_parsed_from_proc_status() {
		$updater = $this->uid_updater( null );
		$status  = "Name:\tphp\nUmask:\t0022\nUid:\t1000\t0\t0\t0\nGid:\t1000\t1000\t1000\t1000\n";

		$this->assertSame( 0, $updater->call( 'effective_uid_from_status', $status ) );
		$this->assertSame( 1000, $updater->call( 'effective_uid_from_status', str_replace( "1000\t0\t0\t0", "0\t1000\t1000\t1000", $status ) ) );
		$this->assertNull( $updater->call( 'effective_uid_from_status', "Name:\tphp\n" ) );
		$this->assertTrue( $this->uid_updater( 0 )->call( 'running_as_root' ) );
	}

	/**
	 * Without the posix extension the effective user is read from /proc on
	 * Linux and matches what posix reports; elsewhere it is unknown (null),
	 * never guessed from a temporary file's owner.
	 *
	 * @return void
	 */
	public function test_without_posix_the_effective_uid_comes_only_from_proc() {
		if ( ! function_exists( 'posix_geteuid' ) || '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'Needs posix to compare against.' );
		}
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- exposes protected methods
		$updater = new class() extends Updater {
			public function call( $method, ...$args ) {
				return $this->$method( ...$args );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- probing for /proc.
		$expected = is_string( @file_get_contents( '/proc/self/status' ) ) ? posix_geteuid() : null;
		$this->assertSame( $expected, $updater->call( 'effective_uid_without_posix' ) );
		$this->assertSame( posix_geteuid(), $updater->call( 'effective_uid' ) );
	}

	/**
	 * A folder that can't be opened to sync it counts as a failed sync, not
	 * as a platform that can't sync.
	 *
	 * @return void
	 */
	public function test_a_folder_that_cannot_be_opened_fails_the_sync() {
		$result = $this->uid_updater( 1000 )->call( 'sync_folder', $this->dir . '/missing-folder' );
		if ( function_exists( 'fsync' ) && '\\' !== DIRECTORY_SEPARATOR ) {
			$this->assertFalse( $result );
			$this->assertTrue( $this->uid_updater( 1000 )->call( 'sync_folder', $this->dir ) );
		} else {
			$this->assertNull( $result );
		}
	}

	/**
	 * As root the backup is made as the folder's owner, so a .htaccess that
	 * user can't read is left alone rather than copied where they can read it.
	 *
	 * @return void
	 */
	public function test_as_root_a_private_htaccess_is_not_copied_into_the_backup() {
		$me    = fileowner( $this->path );
		$group = filegroup( $this->path );
		$cases = array(
			// File mode, folder owner, whether the update may go ahead.
			array( 0600, array( $me, $group ), true ),
			array( 0600, array( $me + 1, $group + 1 ), false ),
			array( 0640, array( $me + 1, $group ), true ),
			array( 0604, array( $me + 1, $group + 1 ), false ),
			array( 0644, array( $me + 1, $group + 1 ), true ),
		);
		foreach ( $cases as $i => list( $mode, $owner, $allowed ) ) {
			$this->put( $this->path, self::GOOD );
			chmod( $this->path, $mode );
			wp_delete_file( $this->backup_path() );
			$updater = $this->step_recording_updater( true, null, null, array( 'folder_owner' => $owner ) );

			$this->assertSame( $allowed, $updater->apply_managed_block( self::BODY . "\n# $i", 'example.com', '1.1.1' ), "case $i" );
			if ( ! $allowed ) {
				$this->assertSame( ".htaccess can't be read by the site's user (the folder's owner), and its backup would be theirs; not writing as root. Run this as the file's owner, or make it readable by the site's user.", $updater->get_last_error(), "case $i" );
				$this->assertFileDoesNotExist( $this->backup_path(), "case $i" );
				$this->assertSame( self::GOOD, $this->get( $this->path ), "case $i" );
			}
		}

		// A root-owned folder: the backup stays root's, so nothing to protect.
		chmod( $this->path, 0600 );
		$this->assertTrue( $this->step_recording_updater( true, null, null, array( 'folder_owner' => null ) )->apply_managed_block( self::BODY . "\n# root folder", 'example.com', '1.1.1' ) );

		// An empty file makes no backup, so there's nothing to keep private.
		$this->put( $this->path, '' );
		chmod( $this->path, 0600 );
		$this->assertTrue( $this->step_recording_updater( true, null, null, array( 'folder_owner' => array( $me + 1, $group + 1 ) ) )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );

		// The 1.1.0 refresh_single_backup() is checked too.
		$this->put( $this->path, self::GOOD );
		chmod( $this->path, 0600 );
		wp_delete_file( $this->backup_path() );
		$legacy = $this->step_recording_updater( true, null, null, array( 'folder_owner' => array( $me + 1, $group + 1 ) ) );
		// The file isn't even read (see is_safe_to_read_as_root()), so no backup is made.
		$this->assertFalse( $legacy->call( 'refresh_single_backup', $this->path ) );
		$this->assertSame( ".htaccess can't be read by the site's user (the folder's owner), and its backup would be theirs; not writing as root. Run this as the file's owner, or make it readable by the site's user.", $legacy->get_last_error() );
		$this->assertFileDoesNotExist( $this->backup_path() );

		// Not root: nothing to check (the backup is this user's own).
		chmod( $this->path, 0600 );
		$this->assertTrue( $this->step_recording_updater( false, null, null, array( 'folder_owner' => array( $me + 1, $group + 1 ) ) )->apply_managed_block( self::BODY . "\n# user", 'example.com', '1.1.1' ) );
	}

	/**
	 * As root, a hard link is treated like a symlink: a hard-linked
	 * .htaccess is not written, and a hard-linked backup or note is not read
	 * (the site's user could link them to another file).
	 *
	 * @return void
	 */
	public function test_as_root_hard_links_are_not_followed() {
		$other = dirname( $this->path ) . '/other';
		$this->put( $other, self::GOOD );
		link( $other, $this->backup_path() );
		link( $other, $this->path . '.nfd-pending' );
		$root = $this->step_recording_updater( true );

		$this->assertSame( '', $root->read_backup_file( $this->backup_path() ) );
		$this->assertFalse( $root->call( 'read_pending_note', $this->path . '.nfd-pending' ) );
		$this->assertSame( self::GOOD, $this->step_recording_updater()->read_backup_file( $this->backup_path() ) );
		wp_delete_file( $this->backup_path() );
		wp_delete_file( $this->path . '.nfd-pending' );

		wp_delete_file( $this->path );
		link( $other, $this->path );
		$this->assertFalse( $root->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		$this->assertSame( ".htaccess is a symlink or a hard link, which is not followed when running as root (or as a user PHP can't identify); run this as the site's user.", $root->get_last_error() );
		$this->assertSame( self::GOOD, $this->get( $other ) );
	}

	/**
	 * As root, a backup or note the site's user couldn't read (e.g. a
	 * root-only file they hard-linked in, then removed the original) is not
	 * read, so it is never restored into their .htaccess.
	 *
	 * @return void
	 */
	public function test_as_root_a_backup_the_site_user_cannot_read_is_not_restored() {
		$me      = fileowner( $this->path );
		$group   = filegroup( $this->path );
		$foreign = array( 'folder_owner' => array( $me + 1, $group + 1 ) );
		$this->put( $this->backup_path(), self::GOOD );
		$this->put( $this->path . '.nfd-pending', hash( 'sha256', self::GOOD ) );
		chmod( $this->backup_path(), 0600 );
		chmod( $this->path . '.nfd-pending', 0600 );
		$root = $this->step_recording_updater( true, null, null, $foreign );

		$this->assertSame( '', $root->read_backup_file( $this->backup_path() ) );
		$this->assertFalse( $root->call( 'read_pending_note', $this->path . '.nfd-pending' ) );
		$this->put( $this->path, '' );
		$this->assertFalse( $root->call( 'restore_backup', $this->path ) );
		$unsafe = "The backup (.htaccess.nfd-backup) is a link, or the site's user couldn't read it; not using it as root.";
		$this->assertSame( $unsafe, $root->get_last_error() );
		$this->assertSame( '', $this->get( $this->path ) );
		$result = $this->scanner( null, 500, $root )->force_restore_latest_backup( $this->context( 'https://example.com' ), array(), '1.1.1' );
		$this->assertFalse( $result['restored'] );
		$this->assertContains( $unsafe, $result['full_file_issues'] );

		// Readable by the site's user: read as usual.
		chmod( $this->backup_path(), 0644 );
		$this->assertSame( self::GOOD, $root->read_backup_file( $this->backup_path() ) );
		$this->assertSame( self::GOOD, $this->step_recording_updater( false, null, null, $foreign )->read_backup_file( $this->backup_path() ) );
	}

	/**
	 * As root, a new backup or note is readable by the site's user whatever
	 * root's umask is, so a root-owned one (no posix extension) can still be
	 * restored later.
	 *
	 * @return void
	 */
	public function test_as_root_new_backups_are_readable_whatever_the_umask() {
		$umask = umask( 077 );
		try {
			$this->assertTrue( $this->step_recording_updater( true )->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
		} finally {
			umask( $umask );
		}
		clearstatcache();
		$this->assertSame( 0644, fileperms( $this->backup_path() ) & 0777 );

		// A root-owned one left owner-only by an earlier run is made readable
		// when root replaces it; the site user's own keep their mode.
		chmod( $this->backup_path(), 0600 );
		$this->assertTrue( $this->step_recording_updater( true, null, null, array( 'root_owned' => array( '.htaccess.nfd-backup' ) ) )->apply_managed_block( self::BODY . "\n# again", 'example.com', '1.1.1' ) );
		clearstatcache();
		$this->assertSame( 0644, fileperms( $this->backup_path() ) & 0777 );
		chmod( $this->backup_path(), 0600 );
		$this->assertTrue( $this->step_recording_updater( true )->apply_managed_block( self::BODY . "\n# once more", 'example.com', '1.1.1' ) );
		clearstatcache();
		$this->assertSame( 0600, fileperms( $this->backup_path() ) & 0777 );
	}

	/**
	 * A read refused as unsafe doesn't leave its reason on a later, ordinary
	 * read of a missing backup.
	 *
	 * @return void
	 */
	public function test_a_refused_read_does_not_stick() {
		$me    = fileowner( $this->path );
		$group = filegroup( $this->path );
		$root  = $this->step_recording_updater( true, null, null, array( 'folder_owner' => array( $me + 1, $group + 1 ) ) );
		$this->put( $this->backup_path(), self::GOOD );
		chmod( $this->backup_path(), 0600 );
		$this->assertSame( '', $root->read_backup_file( $this->backup_path() ) );
		$this->assertNotSame( '', $root->get_last_error() );

		wp_delete_file( $this->backup_path() );
		$this->assertSame( '', $root->read_backup_file( $this->backup_path() ) );
		$this->assertSame( '', $root->get_last_error() );
	}

	/**
	 * A backup is never more readable than .htaccess itself, as root or not
	 * (the owner can always read and write it); a stricter backup stays so.
	 *
	 * @return void
	 */
	public function test_a_backup_is_never_more_readable_than_its_source() {
		$cases = array(
			// .htaccess mode, existing backup mode (null: none), expected backup mode.
			array( 0600, null, 0600 ),
			array( 0640, null, 0640 ),
			array( 0644, null, 0644 ),
			array( 0640, 0644, 0640 ),
			array( 0644, 0600, 0600 ),
			array( 0444, null, 0644 ),
		);
		foreach ( array( false, true ) as $root ) {
			foreach ( $cases as $i => list( $source, $backup, $expected ) ) {
				chmod( $this->path, 0644 );
				$this->put( $this->path, self::GOOD );
				chmod( $this->path, $source );
				wp_delete_file( $this->backup_path() );
				if ( null !== $backup ) {
					$this->put( $this->backup_path(), self::GOOD );
					chmod( $this->backup_path(), $backup );
				}
				// A read-only .htaccess isn't updated, so back it up directly.
				$updater = $this->step_recording_updater( $root );
				$this->assertTrue( $updater->call( 'refresh_backup_with', $this->path ), "root=$root case $i" );
				clearstatcache();
				$this->assertSame( $expected, fileperms( $this->backup_path() ) & 0777, "root=$root case $i" );
			}
		}

		// As root, a root-owned backup is made readable for the site's user only
		// as far as .htaccess allows.
		chmod( $this->path, 0644 );
		$this->put( $this->path, self::GOOD );
		chmod( $this->path, 0600 );
		chmod( $this->backup_path(), 0600 );
		$this->step_recording_updater( true, null, null, array( 'root_owned' => array( '.htaccess.nfd-backup' ) ) )->call( 'refresh_backup_with', $this->path );
		clearstatcache();
		$this->assertSame( 0600, fileperms( $this->backup_path() ) & 0777 );
	}

	/**
	 * In a folder another user owns (no chmod() there), the backup is still
	 * created within .htaccess's permissions. Where the umask can't be used
	 * either (threaded PHP), a backup that would be more readable is refused,
	 * and .htaccess isn't changed.
	 *
	 * @return void
	 */
	public function test_in_a_folder_another_user_owns_the_backup_keeps_the_cap() {
		$umask = umask( 022 );
		try {
			foreach ( array( 0600, 0640, 0644 ) as $source ) {
				chmod( $this->path, 0644 );
				$this->put( $this->path, self::GOOD );
				chmod( $this->path, $source );
				wp_delete_file( $this->backup_path() );
				$updater = $this->step_recording_updater( false, null, null, array( 'foreign_folder' => true ) );
				$this->assertTrue( $updater->call( 'refresh_backup_with', $this->path ), "source $source" );
				clearstatcache();
				$this->assertSame( $source, fileperms( $this->backup_path() ) & 0777, "source $source" );
				$this->assertSame( 022, umask(), 'the umask is put back' );
			}

			// No umask either (threaded PHP): a 0644 backup of a 0600 file is refused.
			$options = array(
				'foreign_folder' => true,
				'threaded'       => true,
			);
			chmod( $this->path, 0644 );
			$this->put( $this->path, self::GOOD );
			chmod( $this->path, 0600 );
			$this->put( $this->backup_path(), self::GOOD );
			chmod( $this->backup_path(), 0600 );
			$updater = $this->step_recording_updater( false, null, null, $options );
			$this->assertFalse( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ) );
			$this->assertStringContainsString( 'readable by more users than .htaccess', $updater->get_last_error() );
			$this->assertSame( self::GOOD, $this->get( $this->path ) );
			$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
			clearstatcache();
			$this->assertSame( 0600, fileperms( $this->backup_path() ) & 0777 );
			$this->assertSame( array(), glob( $this->backup_path() . '.tmp-*' ) );

			// The same as root (no umask there either when threaded).
			$root = $this->step_recording_updater( true, null, null, array( 'threaded' => true ) );
			$this->assertFalse( $root->call( 'refresh_backup_with', $this->path ) );
			$this->assertStringContainsString( 'readable by more users than .htaccess', $root->get_last_error() );
			$this->assertSame( array(), glob( $this->backup_path() . '.tmp-*' ) );

			// Group write access alone (e.g. from a default ACL) isn't refused:
			// it doesn't make the contents readable by more users.
			chmod( $this->path, 0640 );
			umask( 007 );
			$this->assertTrue( $this->step_recording_updater( false, null, null, $options )->call( 'refresh_backup_with', $this->path ) );
			clearstatcache();
			$this->assertSame( 0660, fileperms( $this->backup_path() ) & 0777 );
			umask( 022 );

			// ...and one that the default permissions already satisfy is written.
			chmod( $this->path, 0644 );
			$this->assertTrue( $this->step_recording_updater( false, null, null, $options )->call( 'refresh_backup_with', $this->path ) );
		} finally {
			umask( $umask );
		}
	}
}
