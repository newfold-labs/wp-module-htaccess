<?php
/**
 * Declare subclasses of Updater, Scanner and Migrator written against 1.1.0: every
 * method they could override, with its 1.1.0 signature.
 *
 * PHP 8 stops with a fatal error when it declares a class whose override isn't
 * compatible with the parent method (PHP 7 warns), so CompatibilityWPUnitTest
 * runs this in a child process and expects it to print "ok". It also checks
 * that each of these methods still exists on the parent and isn't private.
 *
 * Usage: php subclasses-of-1.1.0.php <path to vendor/autoload.php>
 *
 * @package NewfoldLabs\WP\Module\Htaccess
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting.FunctionComment.Missing, Generic.CodeAnalysis.UselessOverridingMethod.Found -- fixture: minimal subclasses.

namespace NewfoldLabs\WP\Module\Htaccess\Tests;

use NewfoldLabs\WP\Module\Htaccess\Migrator;
use NewfoldLabs\WP\Module\Htaccess\Scanner;
use NewfoldLabs\WP\Module\Htaccess\Updater;

// Command line only (tests/ ships with the package).
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

require $argv[1];

/**
 * An Updater subclass written against 1.1.0.
 */
class Updater_From_1_1_0 extends Updater {

	public function apply_managed_block( $body, $host, $version, $legacy_labels = array() ) {
		return parent::apply_managed_block( $body, $host, $version, $legacy_labels );
	}

	protected function apply_fragment_patches( $full_text, $fragments, $context ) {
		return parent::apply_fragment_patches( $full_text, $fragments, $context );
	}

	protected function build_block_lines( $body_norm, $host, $version, $body_hash, $applied_iso ) {
		return parent::build_block_lines( $body_norm, $host, $version, $body_hash, $applied_iso );
	}

	protected function get_htaccess_path() {
		return parent::get_htaccess_path();
	}

	protected function ensure_wp_file_helpers() {
		return parent::ensure_wp_file_helpers();
	}

	protected function get_backup_path( $path ) {
		return parent::get_backup_path( $path );
	}

	protected function refresh_single_backup( $path ) {
		return parent::refresh_single_backup( $path );
	}

	protected function restore_backup( $path ) {
		return parent::restore_backup( $path );
	}

	protected function read_file( $path ) {
		return parent::read_file( $path );
	}

	protected function write_file_atomic( $path, $data ) {
		return parent::write_file_atomic( $path, $data );
	}

	protected function scan_for_issues() {
		return parent::scan_for_issues();
	}

	protected function compute_body_hash_from_lines( $lines ) {
		return parent::compute_body_hash_from_lines( $lines );
	}

	public function get_current_body_hash() {
		return parent::get_current_body_hash();
	}

	protected function render_markered_block( $lines ) {
		return parent::render_markered_block( $lines );
	}

	protected function inject_or_replace_managed_block( $current, $lines ) {
		return parent::inject_or_replace_managed_block( $current, $lines );
	}

	protected function get_marker_regex_pair( $marker = null ) {
		return parent::get_marker_regex_pair( $marker );
	}

	protected function slice_inside_markers_preserve_comments( $buf, $marker ) {
		return parent::slice_inside_markers_preserve_comments( $buf, $marker );
	}

	protected function canonicalize_body_for_hash_keep_markers( $body_or_lines ) {
		return parent::canonicalize_body_for_hash_keep_markers( $body_or_lines );
	}
}

/**
 * A Scanner subclass written against 1.1.0.
 */
class Scanner_From_1_1_0 extends Scanner {

	public function diagnose( $context ) {
		return parent::diagnose( $context );
	}

	public function scan( $context, $fragments ) {
		return parent::scan( $context, $fragments );
	}

	public function remediate( $context, $fragments, $version ) {
		return parent::remediate( $context, $fragments, $version );
	}

	public function restore_latest_backup_verified( $context, $fragments, $version ) {
		return parent::restore_latest_backup_verified( $context, $fragments, $version );
	}

	public function list_backups() {
		return parent::list_backups();
	}

	protected function expected_state( $context, $fragments ) {
		return parent::expected_state( $context, $fragments );
	}

	protected function load_saved_body() {
		return parent::load_saved_body();
	}

	protected function extract_hash_from_lines( $lines ) {
		return parent::extract_hash_from_lines( $lines );
	}

	protected function extract_marker_lines( $path, $marker ) {
		return parent::extract_marker_lines( $path, $marker );
	}

	protected function get_htaccess_path() {
		return parent::get_htaccess_path();
	}

	protected function ensure_wp_file_helpers() {
		return parent::ensure_wp_file_helpers();
	}

	protected function read_file( $path ) {
		return parent::read_file( $path );
	}

	protected function probe_http_status( $url ) {
		return parent::probe_http_status( $url );
	}

	protected function copy_overwrite( $src, $dst ) {
		return parent::copy_overwrite( $src, $dst );
	}

	protected function scan_dir( $dir ) {
		return parent::scan_dir( $dir );
	}

	protected function get_current_body_hash() {
		return parent::get_current_body_hash();
	}

	protected function compute_body_hash_from_lines( $lines ) {
		return parent::compute_body_hash_from_lines( $lines );
	}

	protected function canonicalize_body_for_hash_keep_markers( $body_or_lines ) {
		return parent::canonicalize_body_for_hash_keep_markers( $body_or_lines );
	}
}

/**
 * A Migrator subclass written against 1.1.0.
 */
class Migrator_From_1_1_0 extends Migrator {

	public function remove_legacy_blocks( $text, $legacy_labels ) {
		return parent::remove_legacy_blocks( $text, $legacy_labels );
	}
}

// Each method above must still exist on the parent, and not be private
// (a subclass calling parent::method() would fail at run time).
$missing = array();
foreach ( array( Updater_From_1_1_0::class, Scanner_From_1_1_0::class, Migrator_From_1_1_0::class ) as $class ) {
	$parent = get_parent_class( $class );
	foreach ( ( new \ReflectionClass( $class ) )->getMethods() as $method ) {
		if ( $class !== $method->class ) {
			continue;
		}
		if ( ! method_exists( $parent, $method->name ) || ( new \ReflectionMethod( $parent, $method->name ) )->isPrivate() ) {
			$missing[] = $parent . '::' . $method->name . '()';
		}
	}
}

echo empty( $missing ) ? 'ok' : 'missing or private: ' . implode( ', ', $missing );
