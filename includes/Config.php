<?php
namespace NewfoldLabs\WP\Module\Htaccess;

/**
 * Module configuration (constants & hooks).
 *
 * @since 1.0.0
 */
final class Config {

	/**
	 * Default marker label.
	 *
	 * @since 1.0.0
	 */
	const DEFAULT_MARKER = 'NFD Htaccess';

	/**
	 * Resolve the marker label, allowing a WP filter override.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function marker() {
		$marker = self::DEFAULT_MARKER;

		// Allow site owners / tests to override the label.
		if ( function_exists( 'apply_filters' ) ) {
			$marker = (string) apply_filters( 'nfd_htaccess_marker_label', $marker );
		}

		return $marker;
	}

	/**
	 * Whether the manager should boot (the supported off switch).
	 *
	 * Off when NFD_HTACCESS_MANAGER_DISABLED is true (wp-config.php) or the
	 * newfold/htaccess/filter/managerEnabled filter returns false (added by a
	 * plugin, mu-plugin or theme: the loader boots modules on after_setup_theme).
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	public static function manager_enabled() {
		if ( defined( 'NFD_HTACCESS_MANAGER_DISABLED' ) && NFD_HTACCESS_MANAGER_DISABLED ) {
			return false;
		}
		if ( function_exists( 'apply_filters' ) ) {
			return (bool) apply_filters( 'newfold/htaccess/filter/managerEnabled', true );
		}
		return true;
	}
}
