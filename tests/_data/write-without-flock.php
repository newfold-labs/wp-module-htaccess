<?php
/**
 * Try a locked write on a host that disables flock() (disable_functions).
 *
 * PHP can't disable a function at run time, so UpdaterSafeWriteWPUnitTest runs
 * this in a child process started with -d disable_functions=flock. It prints
 * "<flock|no-flock>|<written|not-written>|<last error>".
 *
 * Usage: php -d disable_functions=flock write-without-flock.php <path to vendor/autoload.php> <file>
 *
 * @package NewfoldLabs\WP\Module\Htaccess
 */

namespace NewfoldLabs\WP\Module\Htaccess\Tests;

use NewfoldLabs\WP\Module\Htaccess\Updater;

// Command line only (tests/ ships with the package).
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

require $argv[1];

$updater = new Updater();
$written = $updater->write_locked( $argv[2], "# changed\n" );

echo ( function_exists( 'flock' ) ? 'flock' : 'no-flock' ) . '|' . ( $written ? 'written' : 'not-written' ) . '|' . $updater->get_last_error();
