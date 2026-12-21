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

	use RunsPhpScript;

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

		// A legacy block to remove: the migration step protects the managed
		// block by its marker, which must not come from the filter under the lock.
		$this->put( $this->path, self::GOOD . "# BEGIN Legacy Test\nHeader set Y \"1\"\n# END Legacy Test\n" );

		Api::registry()->register( $fragment );
		add_filter( 'nfd_htaccess_known_block_formats', $formats_filter );
		add_filter( 'nfd_htaccess_marker_label', $marker_filter );
		$result = $this->updater()->apply_managed_block( self::BODY, 'example.com', '1.1.1', array( 'Legacy Test' ) );
		remove_filter( 'nfd_htaccess_marker_label', $marker_filter );
		remove_filter( 'nfd_htaccess_known_block_formats', $formats_filter );
		Api::registry()->unregister( 'test-lock-probe' );

		$this->assertTrue( $result );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $this->path ) );
		$this->assertStringNotContainsString( 'Legacy Test', $this->get( $this->path ) );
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
			protected function write_locked_unhooked( $path, $data, $guard = null, $create = false, $deadline = null ) {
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
		$this->assertSame( '.htaccess is not writable (read-only?); left as it is.', $as_root->get_last_error() );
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
		$this->assertSame( array( '.htaccess is not writable (read-only?); left as it is.' ), $reasons );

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

		$scanner                  = $this->scanner( null, 200 );
		list( $result, $reasons ) = $this->collect_refusals(
			function () use ( $scanner ) {
				return $scanner->restore_latest_backup_verified( $this->context( 'https://example.com' ), array(), '1.1.1' );
			}
		);

		$this->assertFalse( $result['restored'] );
		$this->assertTrue( $result['nfd_remediated'] );
		$this->assertStringContainsString( '# BEGIN NFD Htaccess', $this->get( $this->path ) );
		$this->assertStringContainsString( 'Header set X "1"', $this->get( $this->path ) );
		// The report describes the repaired file; precheck keeps the diagnosis.
		$this->assertTrue( $result['full_file_valid'] );
		$this->assertSame( array(), $result['full_file_issues'] );
		$this->assertFalse( $result['precheck']['file_valid'] );
		$this->assertSame( array(), $reasons );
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
			$this->assertSame( '.htaccess is not writable (read-only?); left as it is.', $updater->get_last_error(), $case );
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
	 * A lock file, backup or note left by another user (e.g. WP-CLI run as
	 * root) doesn't block later updates: the lock is taken through a
	 * read-only handle, and the backup is replaced by rename, as in 1.1.0.
	 *
	 * @return void
	 */
	public function test_files_left_by_another_user_do_not_block_updates() {
		$lock = dirname( $this->path ) . '/.htaccess.nfd-lock';
		$this->put( $lock, '' );
		chmod( $lock, 0444 );
		$this->put( $this->backup_path(), "# old backup\n" );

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
				return false;
			}
			protected function process_can_write( $path ) {
				// The backup belongs to another user; its folder is still ours.
				return '.htaccess.nfd-backup' !== basename( $path ) && parent::process_can_write( $path );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		try {
			$this->assertTrue( $updater->apply_managed_block( self::BODY, 'example.com', '1.1.1' ), $updater->get_last_error() );
			$this->assertStringContainsString( self::BODY, $this->get( $this->path ) );
			$this->assertSame( self::GOOD, $this->get( $this->backup_path() ) );
		} finally {
			chmod( $lock, 0644 );
		}
	}

	/**
	 * Fragment that renders a fixed body.
	 *
	 * @param string $id   Fragment id.
	 * @param string $body Rendered rules.
	 * @return Fragment
	 */
	private function fragment( $id, $body ) {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Fragment interface impl in anonymous class
		return new class( $id, $body ) implements Fragment {
			/**
			 * Fragment id.
			 *
			 * @var string
			 */
			private $id;

			/**
			 * Rendered rules.
			 *
			 * @var string
			 */
			private $body;
			public function __construct( $id, $body ) {
				$this->id   = $id;
				$this->body = $body;
			}
			public function id() {
				return $this->id;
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
				return $this->body;
			}
			public function patches( $context ) {
				return array();
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing
	}

	/**
	 * A composed body only creates a missing block: if another process adds a
	 * block after the scan's unlocked check, the locked read sees it and the
	 * block (with fragments this request didn't register) is kept.
	 *
	 * @return void
	 */
	public function test_a_block_added_after_the_scan_is_kept() {
		$key    = Options::get_option_name( 'saved_state' );
		$delete = is_multisite() ? 'delete_site_option' : 'delete_option';
		$delete( $key );

		$theirs = self::GOOD . "# BEGIN NFD Htaccess\n# BEGIN A\nHeader set A \"1\"\n# END A\n\n# BEGIN B\nHeader set B \"1\"\n# END B\n# END NFD Htaccess\n";

		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path, $theirs ) extends Updater {
			/**
			 * Test file.
			 *
			 * @var string
			 */
			private $test_path;

			/**
			 * What the other process writes before we get the lock.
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
			protected function open_locked( $path, $deadline = null, $create = false ) {
				if ( null !== $this->theirs ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the other writer.
					file_put_contents( $path, $this->theirs, LOCK_EX );
					$this->theirs = null;
				}
				return parent::open_locked( $path, $deadline, $create );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$scanner   = $this->scanner( null, 200, $updater );
		$fragments = array( $this->fragment( 'a', "# BEGIN A\nHeader set A \"1\"\n# END A" ) );

		$this->assertFalse( $scanner->remediate( $this->context(), $fragments, '1.1.1' ) );
		$this->assertSame( $theirs, $this->get( $this->path ) );
		$this->assertFileDoesNotExist( $this->backup_path() );
		$this->assertStringContainsString( 'already has a managed block', $updater->get_last_error() );

		// A block already there before the call is left alone too (caught by
		// the pre-check read, before the exclusive lock).
		$this->assertFalse( $updater->create_managed_block( "# BEGIN A\nHeader set A \"1\"\n# END A", 'example.com', '1.1.1' ) );
		$this->assertSame( $theirs, $this->get( $this->path ) );

		// With no block on disk, the composed body is still written.
		$this->put( $this->path, self::GOOD );
		$this->assertTrue( $scanner->remediate( $this->context(), $fragments, '1.1.1' ) );
		$this->assertStringContainsString( 'Header set A "1"', $this->get( $this->path ) );
	}

	/**
	 * On a host that disables flock() (disable_functions), locking reports
	 * "not supported" instead of a fatal error, and nothing is written.
	 *
	 * @return void
	 */
	public function test_a_host_with_flock_disabled_does_not_write() {
		$run = $this->run_php_script( 'write-without-flock.php', array( $this->path ), array( 'disable_functions' => 'flock' ) );

		$this->assertSame( 'no-flock|not-written|File locking is not available (the filesystem does not support it, or flock() is disabled); not writing without a lock.', $run['stdout'], $run['stderr'] );
		$this->assertSame( self::GOOD, $this->get( $this->path ) );
	}

	/**
	 * A read-back that is shorter than the file doesn't count as the new
	 * contents: the pending-write note stays.
	 *
	 * @return void
	 */
	public function test_a_short_read_back_does_not_clear_the_pending_note() {
		$long = self::GOOD . str_repeat( "# padding line\n", 600 );
		$this->put( $this->path, $long );

		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class() extends Updater {
			/**
			 * Contents of the first write, once it has run.
			 *
			 * @var string|null
			 */
			private $written = null;
			protected function put_handle( $fp, $data ) {
				if ( null === $this->written ) {
					// The write lands but the truncate fails.
					$this->written = $data;
					rewind( $fp );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					fwrite( $fp, $data );
					fflush( $fp );
				}
				// The put-back fails too.
				return false;
			}
			protected function read_handle( $fp ) {
				$raw = parent::read_handle( $fp );
				// A short read that stops right after the new contents.
				return ( null !== $this->written && is_string( $raw ) ) ? substr( $raw, 0, strlen( $this->written ) ) : $raw;
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$this->assertFalse( $updater->write_locked( $this->path, self::GOOD ) );
		$this->assertStringContainsString( 'could not be put back', $updater->get_last_error() );
		$this->assertFileExists( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending' );
		$this->assertSame( strlen( $long ), strlen( $this->get( $this->path ) ) );
	}

	/**
	 * A put-back that fails part-way is judged by reading the file again, not
	 * by an earlier read: the pending-write note stays.
	 *
	 * @return void
	 */
	public function test_a_failed_put_back_is_read_back_before_clearing_the_note() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class() extends Updater {
			/**
			 * Number of put_handle() calls.
			 *
			 * @var int
			 */
			private $puts = 0;
			protected function put_handle( $fp, $data ) {
				++$this->puts;
				if ( 1 === $this->puts ) {
					return parent::put_handle( $fp, $data );
				}
				// The put-back stops part-way.
				rewind( $fp );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $fp, substr( $data, 0, 10 ) );
				ftruncate( $fp, 10 );
				return false;
			}
			protected function read_handle( $fp ) {
				// Right after the write, the read-back shows the old contents.
				return 1 === $this->puts ? UpdaterSafeWriteWPUnitTest::GOOD : parent::read_handle( $fp );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		// Same length as the old contents, so the stale read-back looks complete.
		$this->assertFalse( $updater->write_locked( $this->path, str_replace( 'On', 'Up', self::GOOD ) ) );
		$this->assertStringContainsString( 'could not be confirmed', $updater->get_last_error() );
		$this->assertFileExists( $this->dir . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending' );
	}

	/**
	 * A restore takes all its locks (backup read, module lock, .htaccess lock)
	 * within one budget, and so does a plain locked write.
	 *
	 * @return void
	 */
	public function test_a_restore_shares_one_lock_deadline() {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- overrides inherit the parent docblocks
		$updater = new class( $this->path ) extends Updater {
			/**
			 * Deadlines passed to acquire_lock().
			 *
			 * @var array
			 */
			public $deadlines = array();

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
				$this->deadlines[] = $deadline;
				return parent::acquire_lock( $fp, $operation, $deadline );
			}
		};
		// phpcs:enable Squiz.Commenting.FunctionComment.Missing

		$broken = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\n";
		$this->put( $this->path, $broken );
		$this->put( $this->backup_path(), self::GOOD );

		$result = $this->scanner( null, 500, $updater )->force_restore_latest_backup( $this->context(), array(), '1.1.1' );

		$this->assertTrue( $result['restored'] );
		// The backup read and the restore's two locks (the scans that follow take their own).
		$restore = array_slice( $updater->deadlines, 0, 3 );
		$this->assertCount( 3, $restore );
		$this->assertNotNull( $restore[0] );
		$this->assertSame( $restore[0], $restore[1] );
		$this->assertSame( $restore[0], $restore[2] );

		$updater->deadlines = array();
		$this->assertTrue( $updater->write_locked( $this->path, self::GOOD . "# changed\n" ) );
		$this->assertCount( 2, $updater->deadlines );
		$this->assertNotNull( $updater->deadlines[0] );
		$this->assertSame( $updater->deadlines[0], $updater->deadlines[1] );
	}
}
