<?php
/**
 * Stand-in for the loader's Container (see module-loader-stub.php).
 *
 * @package NewfoldLabs\WP\Module\Htaccess
 */

namespace NewfoldLabs\WP\ModuleLoader;

/**
 * Container stand-in: only what Manager::boot() uses.
 */
class Container {

	/**
	 * The host plugin; boot() registers its deactivation hook on ->file.
	 *
	 * @return object
	 */
	public function plugin() {
		return (object) array( 'file' => __FILE__ );
	}
}
