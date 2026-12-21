<?php
/**
 * Run a PHP script in a fresh process (for tests that can't run in this one).
 *
 * @package NewfoldLabs\WP\Module\Htaccess
 */

namespace NewfoldLabs\WP\Module\Htaccess;

/**
 * Runs a script from tests/_data with vendor/autoload.php as its argument.
 */
trait RunsPhpScript {

	/**
	 * Run tests/_data/$name in a child PHP process.
	 *
	 * Notices (e.g. dev dependencies' deprecations) go to stderr, so stdout is
	 * only what the script prints. stderr goes to a file, so a chatty child
	 * can't fill a pipe we aren't reading yet.
	 *
	 * @param string   $name Script file name in tests/_data.
	 * @param string[] $args Extra arguments for the script (after the autoload path).
	 * @param string[] $ini  Extra php.ini settings for the child, e.g. array( 'disable_functions' => 'flock' ).
	 * @return array { @type int exit, @type string stdout, @type string stderr }
	 */
	private function run_php_script( $name, $args = array(), $ini = array() ) {
		if ( ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'proc_open() is not available.' );
		}
		$script   = dirname( __DIR__ ) . '/_data/' . $name;
		$autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
		$cmd      = escapeshellarg( PHP_BINARY ) . ' -d display_errors=stderr';
		foreach ( $ini as $key => $value ) {
			$cmd .= ' -d ' . escapeshellarg( $key . '=' . $value );
		}
		$cmd .= ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $autoload );
		foreach ( $args as $arg ) {
			$cmd .= ' ' . escapeshellarg( $arg );
		}

		$stderr_file = tempnam( get_temp_dir(), 'nfd-htaccess-php' );
		$pipes_spec  = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'file', $stderr_file, 'w' ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- the test needs a fresh PHP process.
		$process = proc_open( $cmd, $pipes_spec, $pipes );
		$this->assertIsResource( $process );
		$stdout = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing a proc_open() pipe.
		$exit   = proc_close( $process );
		$stderr = (string) file_get_contents( $stderr_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local temp file.
		wp_delete_file( $stderr_file );

		return array(
			'exit'   => $exit,
			'stdout' => (string) $stdout,
			'stderr' => $stderr,
		);
	}
}
