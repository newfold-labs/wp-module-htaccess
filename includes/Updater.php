<?php
/**
 * Updater that manages ONLY the Newfold-managed block via markers,
 * leaving native WordPress rules and any other content untouched.
 *
 * Adds an in-block header and checksum, and skips writes if unchanged.
 *
 * @package NewfoldLabs\WP\Module\Htaccess
 */

namespace NewfoldLabs\WP\Module\Htaccess;

/**
 * Class Updater
 *
 * @since 1.0.0
 */
class Updater {

	/**
	 * Reason given when .htaccess is left alone because it is read-only.
	 *
	 * @var string
	 */
	private const READ_ONLY_ERROR = '.htaccess is not writable by this user (read-only, or owned by another user); left as it is.';

	/**
	 * Reason given when the module lock file is a symlink.
	 *
	 * @var string
	 */
	private const LOCK_LINK_ERROR = 'The module lock file (.htaccess.nfd-lock) is a symlink; not writing.';

	/**
	 * Reason given when a missing .htaccess is a dangling symlink.
	 *
	 * @var string
	 */
	private const DANGLING_LINK_ERROR = '.htaccess is a symlink to a missing file; not creating it.';

	/**
	 * Reason given when, running as root, .htaccess can't be read by the folder's owner.
	 *
	 * @var string
	 */
	private const PRIVATE_FILE_ERROR = '.htaccess can\'t be read by the site\'s user (the folder\'s owner), and its backup would be theirs; not writing as root. Run this as the file\'s owner, or make it readable by the site\'s user.';

	/**
	 * Reason given when, running as root, the backup is not read.
	 *
	 * @var string
	 */
	private const UNSAFE_BACKUP_ERROR = 'The backup (.htaccess.nfd-backup) is a link, or the site\'s user couldn\'t read it; not using it as root.';

	/**
	 * Reason given when the backup can't be kept from being more readable than .htaccess.
	 *
	 * @var string
	 */
	private const BACKUP_MODE_ERROR = 'Could not create the backup (.htaccess.nfd-backup) without it being readable by more users than .htaccess (for example, a default ACL or threaded PHP, in a folder another user owns); not writing. Run this as the folder\'s owner.';

	/**
	 * Reason given when, running as root, .htaccess is a symlink or a hard link.
	 *
	 * @var string
	 */
	private const ROOT_LINK_ERROR = '.htaccess is a symlink or a hard link, which is not followed when running as root (or as a user PHP can\'t identify); run this as the site\'s user.';

	/**
	 * Marker label used to bracket our managed section.
	 *
	 * @var string
	 */
	protected $marker;

	/**
	 * Seconds to keep retrying a file lock before giving up.
	 *
	 * @since 1.2.0
	 *
	 * @var float
	 */
	protected $lock_timeout = 3.0;

	/**
	 * Effective user ID found without the posix extension (false until looked up).
	 *
	 * @var int|null|false
	 */
	private $fallback_uid = false;

	/**
	 * Whether the last read_file_locked() with $no_link was refused as unsafe.
	 *
	 * @var bool
	 */
	private $read_refused = false;

	/**
	 * Owner of a new temporary file (false until looked up).
	 *
	 * @var int|null|false
	 */
	private $temp_owner = false;

	/**
	 * Validator reused for whole-file checks.
	 *
	 * @var Validator|null
	 */
	private $text_validator = null;

	/**
	 * Why the last write attempt (apply_managed_block() or write_locked()) didn't write ('' when it did or had nothing to do).
	 *
	 * @var string
	 */
	protected $last_error = '';

	/**
	 * Handle holding the module lock (.htaccess.nfd-lock) while a locked section runs, or null.
	 *
	 * @var resource|null
	 */
	private $module_lock = null;

	/**
	 * Updater constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param string|null $marker Optional custom marker label (defaults to Config::marker()).
	 */
	public function __construct( $marker = null ) {
		$this->marker = ( null !== $marker ) ? (string) $marker : Config::marker();
	}

	/**
	 * Apply (insert/replace) our managed block in .htaccess.
	 *
	 * The final block will look like:
	 *
	 *   # BEGIN NFD Htaccess
	 *   # Managed by Newfold Htaccess Manager vX.Y (example.com)
	 *   # STATE sha256: <body-hash> applied: 2025-08-27T15:03:34Z
	 *   <fragment-1>
	 *   <blank>
	 *   <fragment-2>
	 *   ...
	 *   # END NFD Htaccess
	 *
	 * @since 1.0.0
	 *
	 * @param string $body           Concatenated NFD fragments (no trailing newline required).
	 * @param string $host           Host label for header (e.g., example.com).
	 * @param string $version        Module version string for header.
	 * @param array  $legacy_labels  Optional array of legacy labels to remove (during Updater writes only).
	 * @return bool True on success, false on failure or no-op when unchanged.
	 */
	public function apply_managed_block( $body, $host, $version, $legacy_labels = array() ) {
		$written = $this->apply_managed_block_unhooked( $body, $host, $version, $legacy_labels );
		if ( ! $written ) {
			$this->report_refusal();
		}
		return $written;
	}

	/**
	 * The body of apply_managed_block(), without the refusal action.
	 *
	 * @since 1.2.0
	 *
	 * @param string $body          Concatenated NFD fragments.
	 * @param string $host          Host label for header.
	 * @param string $version       Module version string for header.
	 * @param array  $legacy_labels Optional legacy labels to remove.
	 * @return bool
	 */
	protected function apply_managed_block_unhooked( $body, $host, $version, $legacy_labels = array() ) {
		$this->last_error = '';

		$path = $this->get_htaccess_path();
		if ( '' === $path ) {
			$this->last_error = 'Could not resolve the .htaccess path.';
			return false;
		}

		$this->ensure_wp_file_helpers();

		// If the .htaccess file is missing, do nothing.
		if ( false === file_exists( $path ) ) {
			$this->last_error = '.htaccess does not exist.';
			return false;
		}

		// Fragment state is resolved before any lock is taken, so plugin code
		// (fragments, filters) runs while no lock is held.
		$context   = Context::from_wp( array() );
		$fragments = Api::registry()->enabled_fragments( $context );

		// Resolve everything that runs plugin code (fragment patches(), the
		// validator's known-formats filter) now, so none of it runs while the
		// exclusive lock is held below: a callback that touched .htaccess would
		// otherwise wait on our own lock.
		$patches = $this->collect_fragment_patches( $fragments, $context );
		$this->text_validator()->preload_filters();

		// One lock budget for the whole call (preview read + exclusive lock),
		// so a contended file costs at most $lock_timeout seconds in total.
		$deadline = microtime( true ) + (float) $this->lock_timeout;

		// Cheap pre-check without the exclusive lock: most calls (e.g. the
		// admin_init reconcile) change nothing and should not lock the file.
		// Skip the shortcut while a pending-write note exists: the locked path
		// must decide whether an earlier write finished.
		$note    = $this->get_pending_note_path( $path );
		$preview = file_exists( $note ) ? '' : $this->read_file_locked( $path, $deadline, true );
		// A note can appear while the shared-lock read waits: check again.
		clearstatcache( true, $note );
		if ( '' !== $preview && file_exists( $note ) ) {
			$preview = '';
		}
		if ( '' !== $preview ) {
			// A complete read under the shared lock that fails validation: the
			// locked path would refuse too, so don't take the exclusive lock.
			if ( ! $this->is_safe_base( $path, $preview ) ) {
				$this->last_error = 'The current .htaccess fails validation; not building on it.';
				return false;
			}
			$planned = $this->plan_managed_block( $preview, $body, $host, $version, $legacy_labels, $patches );
			if ( null === $planned ) {
				return true;
			}
		}

		// Hold an exclusive lock from the read until the write is done, so a
		// writer that also locks the file (WordPress core insert_with_markers(),
		// plugins using file_put_contents( ..., LOCK_EX )) can neither be read
		// half-written nor have its change overwritten by our older copy.
		// Opening fails for a read-only (e.g. 0444) .htaccess, which is left alone.
		$fp = $this->open_locked( $path, $deadline );
		if ( false === $fp ) {
			return false;
		}

		$current_raw = $this->read_handle( $fp );

		// Never build on a broken read or a broken file: writing it back would
		// make a truncation permanent (and copy it into the backup). A short read
		// can end on a valid boundary, so its length is checked against the file size.
		if ( ! $this->is_complete_read( $fp, $current_raw ) ) {
			$this->release_lock( $fp );
			$this->last_error = 'Could not read .htaccess in full; not writing.';
			return false;
		}

		// A writer that replaces the file by rename() leaves us holding the old
		// inode: writing it would change nothing live (or back up stale contents).
		// If that happens after this check, the write is reported as failed and
		// the backup holds the validated contents read before the write.
		if ( ! $this->is_same_file( $fp, $path ) ) {
			$this->release_lock( $fp );
			$this->last_error = '.htaccess was replaced by another writer while we waited; will retry on the next run.';
			return false;
		}

		// After an interrupted write the file could be a valid-looking partial
		// one: don't build on it or back it up until that's resolved.
		$this->last_error = '';
		if ( ! $this->last_write_finished( $path, $current_raw, $deadline, $fp ) ) {
			$this->release_lock( $fp );
			$this->last_error = '' !== $this->last_error ? $this->last_error : 'An earlier write to .htaccess may not have finished (.htaccess.nfd-pending is present and does not match the file); not writing until the file is checked. If .htaccess is correct, delete .htaccess.nfd-pending; otherwise restore it from .htaccess.nfd-backup.';
			return false;
		}

		if ( ! $this->is_safe_base( $path, $current_raw ) ) {
			$this->release_lock( $fp );
			$this->last_error = 'The current .htaccess fails validation; not building on it.';
			return false;
		}

		$final = $this->plan_managed_block( $current_raw, $body, $host, $version, $legacy_labels, $patches );
		if ( null === $final ) {
			$this->release_lock( $fp );
			return true;
		}

		if ( ! $this->refresh_backup_with( $path, $current_raw, true, $fp ) ) {
			$this->release_lock( $fp );
			$this->last_error = '' !== $this->last_error ? $this->last_error : 'Could not refresh the backup; .htaccess was not changed.';
			return false;
		}

		// replace_locked_contents() sets last_error itself, saying whether the
		// previous contents could be put back.
		$written = $this->replace_locked_contents( $fp, $path, $current_raw, $final );
		$this->release_lock( $fp );
		if ( ! $written ) {
			return false;
		}

		// Post-write health check (after releasing the lock: it makes a loopback
		// request). Roll back to the exact pre-write contents held in memory, not
		// the shared backup file: the backup is kept as is for an empty file, and
		// another request may have replaced it since. Roll back only if the file
		// still holds what we wrote, so another writer's later change is kept.
		if ( $this->scan_for_issues() ) {
			$changed_since = false;
			$rolled_back   = $this->write_locked_unhooked(
				$path,
				$current_raw,
				static function ( $current ) use ( $final, &$changed_since ) {
					$changed_since = ( $current !== $final );
					return ! $changed_since;
				}
			);
			if ( $rolled_back ) {
				$this->last_error = 'The post-write health check failed; rolled back to the previous contents.';
			} elseif ( $changed_since ) {
				$this->last_error = 'The post-write health check failed, but another writer changed .htaccess since; left their version in place.';
			} else {
				$reason           = $this->last_error;
				$this->last_error = trim( 'The post-write health check failed and the rollback did not complete; check .htaccess (the backup is .htaccess.nfd-backup). ' . $reason );
			}
			return false;
		}

		return true;
	}

	/**
	 * Work out the new file contents for the managed block.
	 *
	 * Pure: reads nothing from disk and writes nothing.
	 *
	 * @since 1.2.0
	 *
	 * @param string  $current_raw   Current file contents.
	 * @param string  $body          Block body.
	 * @param string  $host          Host label for header.
	 * @param string  $version       Module version string for header.
	 * @param array   $legacy_labels Legacy labels to remove.
	 * @param array[] $patches       Fragment patches from collect_fragment_patches().
	 * @return string|null New contents, or null when nothing needs to change.
	 */
	protected function plan_managed_block( $current_raw, $body, $host, $version, $legacy_labels, $patches ) {
		// Normalize incoming body and compute checksum.
		$body_norm   = Text::normalize_lf( (string) $body, true );
		$body_hash   = hash( 'sha256', $body_norm );
		$applied_iso = gmdate( 'Y-m-d\TH:i:s\Z' );

		// Build the lines we intend to write inside our markers.
		$lines = $this->build_block_lines( $body_norm, $host, $version, $body_hash, $applied_iso );

		$current_full = Text::normalize_lf( (string) $current_raw, false );

		// Derive current block lines from the in-memory text (avoid extra disk IO).
		$pair  = $this->get_marker_regex_pair();
		$begin = $pair[0];
		$end   = $pair[1];

		$current_lines = array();
		if ( preg_match( $begin, $current_full, $mb, PREG_OFFSET_CAPTURE ) && preg_match( $end, $current_full, $me, PREG_OFFSET_CAPTURE ) ) {
			$start = $mb[0][1] + strlen( $mb[0][0] ) + 1; // after BEGIN line + newline
			$stop  = $me[0][1];                           // start of END line
			if ( $stop > $start ) {
				$inside        = substr( $current_full, $start, $stop - $start );
				$current_lines = explode( "\n", rtrim( $inside, "\n" ) );
			}
		}

		// Check if any legacy blocks exist that we plan to remove.
		$migrator   = new Migrator();
		$has_legacy = false;
		if ( is_array( $legacy_labels ) && ! empty( $legacy_labels ) ) {
			$probe      = $migrator->remove_legacy_blocks( $current_full, $legacy_labels );
			$has_legacy = ( ! empty( $probe['removed'] ) && $probe['removed'] > 0 );
		}

		// EMPTY BODY: delete the block instead of writing a blank block
		if ( '' === $body_norm ) {
			// If no block and no legacy to remove, nothing to do.
			if ( empty( $current_lines ) && ! $has_legacy ) {
				return null;
			}

			// Start from current file, remove legacy, then remove managed block (all in-memory).
			$after_mig = $has_legacy ? $migrator->remove_legacy_blocks( $current_full, $legacy_labels ) : array( 'text' => $current_full );
			$txt       = $after_mig['text'];

			// Remove the managed block entirely (in-memory).
			if ( preg_match( $begin, $txt, $mb, PREG_OFFSET_CAPTURE ) && preg_match( $end, $txt, $me, PREG_OFFSET_CAPTURE ) ) {
				$start = $mb[0][1];
				$stop  = $me[0][1] + strlen( $me[0][0] );
				if ( $stop > $start ) {
					$txt = substr( $txt, 0, $start ) . substr( $txt, $stop );
				}
			}

			// Run patch cleanup/reapply with current enabled fragments
			$txt = $this->apply_patches( $txt, $patches );

			$txt = Text::collapse_excess_blanks( $txt );
			$txt = Text::ensure_single_trailing_newline( $txt );

			return $txt;
		}
		// EMPTY BODY

		// Remove legacy blocks (in-memory).
		$after_mig = $has_legacy
		? $migrator->remove_legacy_blocks( $current_full, $legacy_labels )
		: array(
			'text'    => $current_full,
			'removed' => 0,
		);

		// Inject/replace the managed block (in-memory).
		$final = $this->inject_or_replace_managed_block( $after_mig['text'], $lines );

		// Apply fragment patches now (operate on the full file text).
		$final = $this->apply_patches( $final, $patches );

		// Normalize once for a clean compare
		$final_norm   = Text::normalize_lf( (string) $final, false );
		$current_norm = Text::normalize_lf( (string) $current_full, false );

		// Reuse current STATE line (sha + applied timestamp) for the compare,
		// so we don't rewrite just to bump the timestamp.
		$state_re = '/^\s*#\s*STATE\s+sha256:\s*[0-9a-f]{64}\s+applied:\s+.+$/mi';

		$current_state = null;
		if ( preg_match( $state_re, $current_norm, $m ) ) {
			$current_state = $m[0];
		}

		$final_for_compare = $final_norm;
		if ( null !== $current_state ) {
			// Replace the STATE line in the candidate with the current file's STATE line.
			$final_for_compare = preg_replace( $state_re, $current_state, $final_for_compare, 1 );
		}

		// If nothing really changed (ignoring timestamp), no-op.
		if ( $final_for_compare === $current_norm ) {
			return null;
		}

		// No-op if the patched result equals what's currently on disk.
		if ( $final === $current_full ) {
			return null;
		}

		return $final;
	}

	/**
	 * Collect the regex patches of enabled fragments (their optional patches()).
	 *
	 * Runs fragment code, so call it before taking a lock on .htaccess.
	 *
	 * @since 1.2.0
	 *
	 * @param Fragment[] $fragments Enabled fragments.
	 * @param mixed      $context   Optional context.
	 * @return array[] Patch arrays (scope, pattern, replacement, limit), in fragment order.
	 */
	protected function collect_fragment_patches( $fragments, $context ) {
		$patches = array();
		foreach ( (array) $fragments as $fragment ) {
			if ( ! $fragment instanceof Fragment || ! method_exists( $fragment, 'patches' ) ) {
				continue;
			}
			foreach ( (array) $fragment->patches( $context ) as $patch ) {
				if ( is_array( $patch ) ) {
					$patches[] = $patch;
				}
			}
		}
		return $patches;
	}

	/**
	 * Apply regex patches provided by fragments (optional patches()).
	 *
	 * No longer called by this class, which collects the patches before taking
	 * the lock and applies them with apply_patches(); kept with its 1.1.0
	 * signature so existing subclasses stay compatible.
	 *
	 * @since 1.0.0
	 *
	 * @param string     $full_text Complete .htaccess text (LF normalized preferred).
	 * @param Fragment[] $fragments Enabled fragments.
	 * @param mixed      $context   Optional context.
	 * @return string
	 */
	protected function apply_fragment_patches( $full_text, $fragments, $context ) {
		return $this->apply_patches( $full_text, $this->collect_fragment_patches( $fragments, $context ) );
	}

	/**
	 * Apply regex patches collected beforehand by collect_fragment_patches().
	 *
	 * Pure text work: no plugin code runs here, so it is safe under the lock.
	 *
	 * @since 1.2.0
	 *
	 * @param string  $full_text Complete .htaccess text (LF normalized preferred).
	 * @param array[] $patches   Patches from collect_fragment_patches().
	 * @return string
	 */
	protected function apply_patches( $full_text, $patches ) {
		$text = (string) $full_text;

		// Normalize to LF so anchors behave.
		$text = Text::normalize_lf( (string) $text, false );

		// --- Robust, id-agnostic removal of all NFD PATCH blocks (no regex backflips) ---
		$lines    = preg_split( '/\n/', (string) $text );
		$out      = array();
		$in_patch = false;
		$removed  = 0;

		for ( $i = 0, $n = count( $lines ); $i < $n; $i++ ) {
			$line = $lines[ $i ];

			// BEGIN marker?
			if ( ! $in_patch && preg_match( '/^\s*#\s*NFD\s+PATCH\b.*\bBEGIN\b/i', $line ) ) {
				// Eat a single preceding blank from the already-built output, if any.
				if ( ! empty( $out ) && '' === trim( end( $out ) ) ) {
					array_pop( $out );
				}
				$in_patch = true;
				++$removed;
				continue; // skip the BEGIN line
			}

			if ( $in_patch ) {
				// END marker? (consume it + one following blank line, if present)
				if ( preg_match( '/^\s*#\s*NFD\s+PATCH\b.*\bEND\b/i', $line ) ) {
					// If next line exists and is blank, skip it too.
					if ( $i + 1 < $n && '' === trim( $lines[ $i + 1 ] ) ) {
						++$i;
					}
					$in_patch = false;
				}
				continue; // skip any line while inside a patch block
			}

			$out[] = $line;
		}

		$text = implode( "\n", $out );

		// 4) Tidy spacing.
		$text = Text::collapse_excess_blanks( $text );
		// remove a single leading blank line if any
		$text = preg_replace( '~^\h*\R~u', '', (string) $text, 1 );
		$text = Text::ensure_single_trailing_newline( $text );

		// Identify ranges for scoped patching (WordPress + managed).
		$wp_begin = '~^[ \t]*#\s*BEGIN\s+WordPress\s*$~m';
		$wp_end   = '~^[ \t]*#\s*END\s+WordPress\s*$~m';

		$managed_label = $this->marker;
		$mg_begin      = '~^[ \t]*#\s*BEGIN\s+' . preg_quote( $managed_label, '~' ) . '\s*$~m';
		$mg_end        = '~^[ \t]*#\s*END\s+' . preg_quote( $managed_label, '~' ) . '\s*$~m';

		$wp_range = null;
		if ( preg_match( $wp_begin, $text, $m1, PREG_OFFSET_CAPTURE ) && preg_match( $wp_end, $text, $m2, PREG_OFFSET_CAPTURE ) ) {
			$start = $m1[0][1];
			$stop  = $m2[0][1] + strlen( $m2[0][0] );
			if ( $stop > $start ) {
				$wp_range = array( $start, $stop );
			}
		}

		$mg_range = null;
		if ( preg_match( $mg_begin, $text, $m3, PREG_OFFSET_CAPTURE ) && preg_match( $mg_end, $text, $m4, PREG_OFFSET_CAPTURE ) ) {
			$start = $m3[0][1];
			$stop  = $m4[0][1] + strlen( $m4[0][0] );
			if ( $stop > $start ) {
				$mg_range = array( $start, $stop );
			}
		}

		// Re-apply patches from currently enabled fragments.
		foreach ( (array) $patches as $patch ) {
			$scope       = isset( $patch['scope'] ) ? (string) $patch['scope'] : 'full';
			$pattern     = isset( $patch['pattern'] ) ? (string) $patch['pattern'] : '';
			$replacement = isset( $patch['replacement'] ) ? (string) $patch['replacement'] : '';
			$limit       = isset( $patch['limit'] ) ? (int) $patch['limit'] : -1;

			if ( '' === $pattern ) {
				continue;
			}

			if ( 'full' === $scope ) {
				$patched = preg_replace( $pattern, $replacement, $text, $limit );
				if ( null !== $patched ) {
					$text = $patched;
				}
				continue;
			}

			$range = null;
			if ( 'wp_block' === $scope && null !== $wp_range ) {
				$range = $wp_range;
			} elseif ( 'managed_block' === $scope && null !== $mg_range ) {
				$range = $mg_range;
			}

			if ( null === $range ) {
				continue;
			}

			list( $seg_start, $seg_stop ) = $range;
			$segment                      = substr( $text, $seg_start, $seg_stop - $seg_start );
			$patched                      = preg_replace( $pattern, $replacement, $segment, $limit );
			if ( null === $patched ) {
				continue;
			}

			$text = substr( $text, 0, $seg_start ) . $patched . substr( $text, $seg_stop );

			// Adjust ranges if sizes changed.
			$delta = strlen( $patched ) - strlen( $segment );
			if ( 'wp_block' === $scope && null !== $wp_range ) {
				$wp_range = array( $wp_range[0], $wp_range[1] + $delta );
			}
			if ( 'managed_block' === $scope && null !== $mg_range ) {
				$mg_range = array( $mg_range[0], $mg_range[1] + $delta );
			}
		}
		$text = Text::collapse_excess_blanks( $text );
		$text = Text::ensure_single_trailing_newline( $text );
		return $text;
	}

	/**
	 * Build the full set of lines for the NFD block (header + body).
	 *
	 * @param string $body_norm  Normalized body text.
	 * @param string $host       Host label.
	 * @param string $version    Version string.
	 * @param string $body_hash  sha256 of body_norm.
	 * @param string $applied_iso UTC timestamp.
	 * @return array
	 */
	protected function build_block_lines( $body_norm, $host, $version, $body_hash, $applied_iso ) {
		$header = array(
			'# Managed by Newfold Htaccess Manager v' . $version . ' (' . $host . ')',
			'# STATE sha256: ' . $body_hash . ' applied: ' . $applied_iso,
		);

		$body_lines = ( '' === $body_norm ) ? array() : explode( "\n", $body_norm );

		// Separate header and body with a blank line if body exists.
		$lines = $header;
		if ( ! empty( $body_lines ) ) {
			$lines[] = '';
			$lines   = array_merge( $lines, $body_lines );
		}

		return $lines;
	}

	/**
	 * Locate .htaccess via WP helpers with ABSPATH fallback.
	 *
	 * @return string
	 */
	protected function get_htaccess_path() {
		$path = '';

		if ( function_exists( 'get_home_path' ) ) {
			$home = get_home_path();
			if ( is_string( $home ) && '' !== $home ) {
				$path = rtrim( $home, "/\\ \t\n\r\0\x0B" ) . DIRECTORY_SEPARATOR . '.htaccess';
			}
		}

		if ( '' === $path && defined( 'ABSPATH' ) ) {
			$path = rtrim( ABSPATH, "/\\ \t\n\r\0\x0B" ) . DIRECTORY_SEPARATOR . '.htaccess';
		}

		return $path;
	}

	/**
	 * Ensure WordPress marker helper functions are loaded.
	 *
	 * @return void
	 */
	protected function ensure_wp_file_helpers() {
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		if ( ! function_exists( 'wp_delete_file' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
	}

	/**
	 * Compute the single backup file path for the given .htaccess.
	 *
	 * Uses a stable filename in the same directory to avoid creating many backups.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Htaccess file path.
	 * @return string Backup path.
	 */
	protected function get_backup_path( $path ) {
		$dir  = dirname( (string) $path );
		$name = '.htaccess.nfd-backup';
		return rtrim( $dir, "/\\ \t\n\r\0\x0B" ) . DIRECTORY_SEPARATOR . $name;
	}

	/**
	 * Refresh the single backup file to reflect the current .htaccess contents.
	 *
	 * This keeps exactly one backup (".htaccess.nfd-backup") that always contains
	 * the most recent pre-write state, avoiding filesystem bloat while ensuring
	 * we can roll back the last change.
	 *
	 * No longer called by apply_managed_block(), which backs up the contents it
	 * already read under the lock with refresh_backup_with(); kept with its
	 * 1.1.0 signature so existing subclasses stay compatible.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Only replaces the backup with contents that validate; never with an empty file.
	 *              Reads .htaccess with read_file_locked() and writes the backup with
	 *              write_file_atomic_capped(), so read_file() and write_file_atomic()
	 *              overrides no longer apply.
	 *
	 * @param string $path Htaccess file path.
	 * @return bool True if the backup is up to date (or was kept), false on failure.
	 */
	protected function refresh_single_backup( $path ) {
		return $this->refresh_backup_with( $path );
	}

	/**
	 * Refresh the single backup from contents the caller already holds.
	 *
	 * @since 1.2.0
	 *
	 * @param string        $path      Htaccess file path.
	 * @param string|null   $current   Contents already read under the lock. Read from disk when null.
	 * @param bool          $validated Whether $current already passed is_safe_base().
	 * @param resource|null $fp        The locked .htaccess handle $current was read from, if any.
	 * @return bool True if the backup is up to date (or was kept), false on failure.
	 *
	 * The backup is written with write_file_atomic_capped(), never more
	 * readable than .htaccess, so a write_file_atomic() override doesn't apply.
	 */
	protected function refresh_backup_with( $path, $current = null, $validated = false, $fp = null ) {
		$backup = $this->get_backup_path( $path );

		if ( null === $current ) {
			// Not read_file() (a subclass may override it with a plain read): a
			// full locked read that, as root, won't follow a symlink.
			$current = $this->read_file_locked( $path, null, true );
			// Refused as unsafe for root (a link, or private to root): no backup.
			if ( $this->read_refused ) {
				$this->last_error = $this->folder_owner_can_read( $path ) ? self::ROOT_LINK_ERROR : self::PRIVATE_FILE_ERROR;
				return false;
			}
		}

		// An empty file has nothing worth keeping: leave the existing backup
		// in place rather than replace a good copy with nothing.
		if ( '' === trim( (string) $current ) ) {
			return true;
		}

		// Only replace the backup with content that is known-good, so a bad
		// read can never overwrite the last good copy.
		if ( ! $validated && ! $this->is_safe_base( $path, $current ) ) {
			return false;
		}

		// As root the backup is created as the folder's owner: don't copy a
		// .htaccess they can't read into it.
		if ( ! $this->folder_owner_can_read( $path, $fp ) ) {
			$this->last_error = self::PRIVATE_FILE_ERROR;
			return false;
		}

		// Overwrite or create the single backup with the latest contents, never
		// more readable than .htaccess itself (owner-only if that's unknown).
		clearstatcache( true, (string) $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unknown mode falls back to owner-only.
		$source = null !== $fp ? fstat( $fp ) : @stat( (string) $path );
		return $this->write_file_atomic_capped( $backup, $current, is_array( $source ) ? (int) $source['mode'] : 0600 );
	}


	/**
	 * Restore the backup over the current .htaccess.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Validates the backup and writes it in place under the lock.
	 *              No longer used by apply_managed_block(), which rolls back to its in-memory
	 *              pre-write snapshot; kept for subclasses and callers. Reads the backup with
	 *              read_backup_file(), so a read_file() override no longer applies here.
	 *
	 * @param string $path Htaccess file path.
	 * @return bool True on success, false otherwise.
	 */
	protected function restore_backup( $path ) {
		$this->last_error = '';
		$backup           = $this->get_backup_path( $path );
		if ( ! is_readable( $backup ) ) {
			$this->last_error = 'Backup is missing or unreadable; not restoring.';
			$this->report_refusal();
			return false;
		}
		// Not read_file() (a subclass may override it with a plain read): a
		// full locked read that, as root, won't follow a symlink.
		$buf = $this->read_backup_file( $backup );

		// Never restore an empty or invalid backup over the live file.
		if ( ! $this->is_restorable_backup( $buf ) ) {
			$this->last_error = '' !== $this->last_error ? $this->last_error : 'Backup is empty or invalid; not restoring.';
			$this->report_refusal();
			return false;
		}

		return $this->write_locked( $path, $buf );
	}

	/**
	 * Whether backup contents are fit to restore: not empty and valid.
	 *
	 * @since 1.2.0
	 *
	 * @param string $text Backup contents.
	 * @return bool
	 */
	public function is_restorable_backup( $text ) {
		return '' !== trim( (string) $text ) && $this->is_valid_text( $text );
	}

	/**
	 * Read a file's contents safely. Returns empty string on failure.
	 *
	 * apply_managed_block() and read_complete_file() read with read_file_locked(),
	 * so overriding this no longer changes what they read.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Reads under a shared lock (see read_file_locked()).
	 *
	 * @param string $path File path.
	 * @return string
	 */
	protected function read_file( $path ) {
		return $this->read_file_locked( $path );
	}

	/**
	 * Read a file's contents under a shared lock. Returns empty string on failure.
	 *
	 * @since 1.2.0
	 *
	 * @param string     $path      File path.
	 * @param float|null $deadline  Optional microtime() by which the lock must be taken.
	 * @param bool       $no_link   As root, don't read the file through a link, or one the
	 *                              site's user couldn't read (see is_safe_to_read_as_root()).
	 * @return string
	 */
	protected function read_file_locked( $path, $deadline = null, $no_link = false ) {
		$this->read_refused = false;
		$path               = (string) $path;
		if ( '' === $path || ! is_readable( $path ) ) {
			return '';
		}
		// Read under a shared lock so we wait for writers that take an
		// exclusive lock (WordPress core insert_with_markers(), plugins using
		// file_put_contents( ..., LOCK_EX )) instead of seeing a half-written file.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = fopen( $path, 'rb' );
		if ( false === $fp ) {
			return '';
		}
		$this->read_refused = $no_link && ! $this->is_safe_to_read_as_root( $fp, $path );
		if ( $this->read_refused ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			return '';
		}
		// Without the shared lock (timed out, or locking not supported) the read
		// could catch a writer mid-write at a valid-looking length, so treat it as
		// failed rather than read unlocked.
		$locked = $this->acquire_lock( $fp, LOCK_SH, $deadline );
		if ( true !== $locked ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			return '';
		}
		$buf = stream_get_contents( $fp );
		// A writer that replaced the file by rename() while we opened it leaves
		// us reading the old copy: treat that as a failed read, not the file.
		if ( ! $this->is_complete_read( $fp, $buf ) || ! $this->is_same_file( $fp, $path ) ) {
			$buf = '';
		}
		flock( $fp, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );
		return (string) $buf;
	}

	/**
	 * Open a file for an in-place update and take an exclusive lock on it.
	 *
	 * The file is updated in place (like WordPress core's insert_with_markers())
	 * rather than replaced, so other writers that lock the same file stay
	 * serialized with us and the owner's permissions are kept.
	 *
	 * @since 1.2.0
	 *
	 * @param string     $path     File path.
	 * @param float|null $deadline Optional microtime() by which the lock must be taken.
	 * @param bool       $create   Create the file if it is missing; otherwise a missing file fails.
	 * @return resource|false Locked handle, or false if the file is not writable or cannot be locked.
	 */
	protected function open_locked( $path, $deadline = null, $create = false ) {
		$path = (string) $path;
		if ( '' === $path || ! $this->is_path_writable( $path ) ) {
			$this->last_error = self::READ_ONLY_ERROR;
			return false;
		}
		// One budget for both locks below (e.g. a restore, or the rollback
		// after a failed health check, which runs after the apply's budget).
		if ( null === $deadline ) {
			$deadline = microtime( true ) + (float) $this->lock_timeout;
		}
		// Serialize this module's own updates on a lock file nobody renames, so the
		// backup and pending-write note stay consistent even if another writer
		// replaces .htaccess (a new inode) between two of our updates.
		if ( ! $this->enter_module_lock( $path, $deadline ) ) {
			return false;
		}
		clearstatcache( true, $path );
		if ( ! $create && ! file_exists( $path ) ) {
			$this->leave_module_lock();
			$this->last_error = '.htaccess does not exist.';
			return false;
		}
		// A missing .htaccess is only created as a plain file here: a dangling
		// symlink would have us create its target, wherever that is.
		$existed = file_exists( $path );
		if ( ! $existed && is_link( $path ) ) {
			$this->leave_module_lock();
			$this->last_error = self::DANGLING_LINK_ERROR;
			return false;
		}
		// 'r+' unless creating on purpose: an update never recreates a file that
		// disappeared meanwhile.
		$open = static function () use ( $path, $create ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			return fopen( $path, $create ? 'c+' : 'r+' );
		};
		$fp   = $existed ? $open() : $this->open_new_file( $path, $open );
		if ( false === $fp ) {
			$this->leave_module_lock();
			$this->last_error = 'Could not open .htaccess for writing.';
			return false;
		}
		// A file just created must be the path itself. As root, an existing
		// one must be too, and its only link: through a symlink or a hard link,
		// root would read another file into the site user's backup and write
		// the block into it.
		$bad_link = $existed
			? $this->might_run_as_root( $path ) && ! $this->opened_its_only_link( $fp, $path )
			: ! $this->opened_path_itself( $fp, $path );
		if ( $bad_link ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			$this->leave_module_lock();
			$this->last_error = $existed ? self::ROOT_LINK_ERROR : self::DANGLING_LINK_ERROR;
			return false;
		}
		// Fail closed: if the lock times out, or the filesystem can't lock at all,
		// don't write. Without the lock a concurrent writer's change could be lost
		// or a valid-looking partial file built on, and validation can't catch both.
		$locked = $this->acquire_lock( $fp, LOCK_EX, $deadline );
		if ( true !== $locked ) {
			$this->last_error = ( null === $locked )
				? 'The filesystem does not support file locking; not writing without a lock.'
				: 'Timed out waiting for the .htaccess lock (another process held it); will retry on the next run.';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			$this->leave_module_lock();
			return false;
		}
		// The owner may have made the file read-only while we waited for the
		// locks (a chmod doesn't take them), so check again before any write.
		clearstatcache( true, $path );
		if ( ! $this->is_path_writable( $path ) ) {
			$this->release_lock( $fp );
			$this->last_error = self::READ_ONLY_ERROR;
			return false;
		}
		return $fp;
	}

	/**
	 * Take the module lock (.htaccess.nfd-lock next to .htaccess).
	 *
	 * @since 1.2.0
	 *
	 * @param string     $path     .htaccess path.
	 * @param float|null $deadline Optional microtime() by which the lock must be taken.
	 * @return bool
	 */
	protected function enter_module_lock( $path, $deadline = null ) {
		if ( null !== $this->module_lock ) {
			return true;
		}
		$lock_path = rtrim( dirname( (string) $path ), "/\\ \t\n\r\0\x0B" ) . DIRECTORY_SEPARATOR . '.htaccess.nfd-lock';
		// Never go through a symlink at the lock path: run as root, that could
		// create a file somewhere else. PHP's fopen() follows
		// symlinks, so this is checked before opening and again after (a link
		// swapped in at that moment may get an empty file created, but nothing
		// is locked or written through it).
		clearstatcache( true, $lock_path );
		if ( is_link( $lock_path ) ) {
			$this->last_error = self::LOCK_LINK_ERROR;
			return false;
		}
		$existed = file_exists( $lock_path );
		// A lock file this user can't write (e.g. created by another user) can
		// still be locked through a read-only handle.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
		$mode = ( $existed && ! is_writable( $lock_path ) ) ? 'r' : 'c';
		$open = static function () use ( $lock_path, $mode ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			return fopen( $lock_path, $mode );
		};
		$fp   = $existed ? $open() : $this->open_new_file( $lock_path, $open );
		if ( false === $fp ) {
			$this->last_error = 'Could not open the module lock file (.htaccess.nfd-lock); not writing.';
			return false;
		}
		// A symlink swapped in since the check above is refused too.
		if ( ! $this->opened_path_itself( $fp, $lock_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			$this->last_error = self::LOCK_LINK_ERROR;
			return false;
		}
		$locked = $this->acquire_lock( $fp, LOCK_EX, $deadline );
		if ( true !== $locked ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			$this->last_error = ( null === $locked )
				? 'The filesystem does not support file locking; not writing without a lock.'
				: 'Timed out waiting for another .htaccess update by this module; will retry on the next run.';
			return false;
		}
		$this->module_lock = $fp;
		return true;
	}

	/**
	 * Release the module lock, if held.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	protected function leave_module_lock() {
		if ( null === $this->module_lock ) {
			return;
		}
		flock( $this->module_lock, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $this->module_lock );
		$this->module_lock = null;
	}

	/**
	 * Take a lock without blocking forever.
	 *
	 * Retries a non-blocking flock() until $lock_timeout seconds have passed, so a
	 * stuck lock holder (or a callback that touches .htaccess while we hold the
	 * lock) costs a bounded wait instead of hanging the request.
	 *
	 * @since 1.2.0
	 *
	 * @param resource   $fp        Open handle.
	 * @param int        $operation LOCK_SH or LOCK_EX.
	 * @param float|null $deadline  Optional microtime() to give up at; defaults to now + $lock_timeout.
	 * @return bool|null True when locked, false on timeout, null when the filesystem does not support locking.
	 */
	protected function acquire_lock( $fp, $operation, $deadline = null ) {
		if ( null === $deadline ) {
			$deadline = microtime( true ) + (float) $this->lock_timeout;
		}
		do {
			$would_block = 0;
			if ( flock( $fp, $operation | LOCK_NB, $would_block ) ) {
				return true;
			}
			if ( ! $would_block ) {
				return null;
			}
			usleep( 50000 );
		} while ( microtime( true ) < $deadline );

		return false;
	}

	/**
	 * Release a handle from open_locked().
	 *
	 * @since 1.2.0
	 *
	 * @param resource $fp Locked handle.
	 * @return void
	 */
	protected function release_lock( $fp ) {
		fflush( $fp );
		flock( $fp, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );
		$this->leave_module_lock();
	}

	/**
	 * Read the whole file through a locked handle.
	 *
	 * @since 1.2.0
	 *
	 * @param resource $fp Locked handle.
	 * @return string|false Contents, or false on failure.
	 */
	protected function read_handle( $fp ) {
		if ( ! rewind( $fp ) ) {
			return false;
		}
		$buf = stream_get_contents( $fp );
		return is_string( $buf ) ? $buf : false;
	}

	/**
	 * Whether an open handle still refers to the file at $path (same device and inode).
	 *
	 * @since 1.2.0
	 *
	 * @param resource $fp   Open handle.
	 * @param string   $path File path.
	 * @return bool
	 */
	protected function is_same_file( $fp, $path ) {
		$open = fstat( $fp );
		clearstatcache( true, (string) $path );
		$live = stat( (string) $path );
		if ( ! is_array( $open ) || ! is_array( $live ) ) {
			return false;
		}
		return $open['dev'] === $live['dev'] && $open['ino'] === $live['ino'];
	}

	/**
	 * Whether a read returned the whole file: a string as long as the file is.
	 *
	 * A short read can stop on a valid boundary and pass validation, so the
	 * length is compared with the size of the open handle.
	 *
	 * @since 1.2.0
	 *
	 * @param resource     $fp  Handle the text was read from.
	 * @param string|false $buf Contents read.
	 * @return bool
	 */
	protected function is_complete_read( $fp, $buf ) {
		if ( ! is_string( $buf ) ) {
			return false;
		}
		$stat = fstat( $fp );
		return is_array( $stat ) && isset( $stat['size'] ) && strlen( $buf ) === (int) $stat['size'];
	}

	/**
	 * Replace a locked file's contents in place, noting the write first.
	 *
	 * A pending-write note (.htaccess.nfd-pending, holding a hash of the new
	 * contents) is written before the in-place write and removed once the file
	 * is in a known state (the new contents, or the previous ones put back).
	 * If the process dies mid-write, the note stays, and last_write_finished()
	 * keeps the backup from being refreshed from a possibly partial file.
	 *
	 * @since 1.2.0
	 *
	 * @param resource $fp       Locked handle.
	 * @param string   $path     File path.
	 * @param string   $previous Current (pre-write) contents.
	 * @param string   $data     New contents.
	 * @return bool True when the new contents were written in full.
	 */
	protected function replace_locked_contents( $fp, $path, $previous, $data ) {
		$note = $this->get_pending_note_path( $path );

		// An unresolved note from an earlier interrupted write must survive this
		// write unless this write resolves it (the file ends up as $data).
		$prior_note = $this->read_pending_note( $note );
		if ( false === $prior_note ) {
			$this->last_error = 'An earlier pending-write note exists but cannot be read; not writing.';
			return false;
		}

		if ( ! $this->record_pending_note( $note, hash( 'sha256', (string) $data ) ) ) {
			// .htaccess wasn't touched, so a note that did land (e.g. only the
			// folder sync failed) must not be left claiming it was.
			$this->put_note_back( $note, $prior_note );
			return false;
		}

		$ok = $this->write_handle( $fp, $data, $previous );

		// Trust only what reads back: success means the file now holds exactly
		// $data, and a put-back counts only if the previous contents read back.
		$now = $this->read_handle( $fp );
		if ( ! $ok && (string) $data === $now ) {
			// A flush reported an error, but the new contents read back in full.
			$ok = true;
		} elseif ( ! $ok ) {
			$this->last_error = ( (string) $previous === $now )
				? 'Writing .htaccess failed; the previous contents were put back.'
				: 'Writing .htaccess failed and the previous contents could not be put back; .htaccess may be incomplete. Left the pending-write note in place. Restore .htaccess from .htaccess.nfd-backup.';
		} elseif ( (string) $data !== $now ) {
			$ok = false;
			if ( $this->put_handle( $fp, (string) $previous ) && (string) $previous === $this->read_handle( $fp ) ) {
				$now              = (string) $previous;
				$this->last_error = 'Writing .htaccess reported success but the file did not read back as written; the previous contents were put back.';
			} else {
				$this->last_error = 'Writing .htaccess reported success but the file did not read back as written, and the previous contents could not be confirmed; left the pending-write note in place. Restore .htaccess from .htaccess.nfd-backup.';
			}
		}
		if ( is_string( $now ) && (string) $data === $now ) {
			// The note goes only once the new contents are on disk. If they
			// can't be synced the note stays, and the next run clears it after
			// checking the file against it (last_write_finished()).
			if ( false !== $this->sync_handle( $fp ) ) {
				$this->delete_quietly( $note );
			}
		} elseif ( is_string( $now ) && (string) $previous === $now ) {
			// Back to the pre-write file: restore the earlier note if there was
			// one (that file may itself be an interrupted write), else clear it.
			if ( null !== $prior_note || false !== $this->sync_handle( $fp ) ) {
				$this->put_note_back( $note, $prior_note );
			}
		}

		// flock() can't stop another process from renaming a new file over the
		// path. If that happened during our write, our change isn't live: report it.
		if ( $ok && ! $this->is_same_file( $fp, $path ) ) {
			$ok               = false;
			$this->last_error = '.htaccess was replaced by another writer during the write; their version is live and this change did not apply.';
		}
		return $ok;
	}

	/**
	 * Whether this module's last in-place write to $path is known to have finished.
	 *
	 * True (and the note is cleared) when there is no pending-write note, the
	 * file holds exactly what the note says was being written, or the file was
	 * put back to the backup's contents. False means the last write may have
	 * been interrupted, or the file couldn't be synced to disk before clearing
	 * the note (last_error says so): the module then neither builds on the
	 * file nor backs it up, and the note stays until the file is resolved.
	 *
	 * @since 1.2.0
	 *
	 * @param string        $path     File path.
	 * @param string        $current  Contents read under the lock.
	 * @param float|null    $deadline Optional microtime() by which the backup's lock must be taken (the caller's lock budget).
	 * @param resource|null $fp       The locked .htaccess handle, synced to disk before the note is cleared.
	 * @return bool
	 */
	protected function last_write_finished( $path, $current, $deadline = null, $fp = null ) {
		$note = $this->get_pending_note_path( $path );
		clearstatcache( true, $note );
		if ( ! file_exists( $note ) ) {
			return true;
		}
		// A note we can't read (e.g. written by another system user) is treated
		// as an unfinished write: fail closed rather than ignore it.
		$expected = $this->read_pending_note( $note );
		if ( ! is_string( $expected ) || '' === trim( $expected ) ) {
			return false;
		}
		$finished = hash_equals( trim( $expected ), hash( 'sha256', (string) $current ) );
		if ( ! $finished ) {
			// Put back to the pre-write contents (e.g. a manual restore). The
			// backup is never empty, so an empty read means it couldn't be read.
			// The backup is read within the caller's lock budget, since .htaccess
			// is locked while this runs.
			$backup   = $this->read_file_locked( $this->get_backup_path( $path ), $deadline, true );
			$finished = '' !== $backup && $backup === (string) $current;
		}
		if ( ! $finished ) {
			return false;
		}
		// The file is in a known state, but that may so far be only in memory
		// (e.g. the process was killed before syncing it): sync it first, and
		// don't build on it until that works.
		if ( null !== $fp && false === $this->sync_handle( $fp ) ) {
			$this->last_error = 'Could not sync .htaccess to disk to clear the pending-write note (.htaccess.nfd-pending); not writing. Will retry on the next run.';
			return false;
		}
		$this->delete_quietly( $note );
		return true;
	}

	/**
	 * Write a pending-write note and make sure it is on disk (file and folder,
	 * where PHP can sync them) before .htaccess is written.
	 *
	 * The folder sync also covers the backup, refreshed just before in the
	 * same folder.
	 *
	 * @since 1.2.0
	 *
	 * @param string $note Note path.
	 * @param string $text Note contents.
	 * @return bool False (with last_error set) if it isn't known to be on disk.
	 */
	protected function record_pending_note( $note, $text ) {
		if ( ! $this->write_file_atomic( $note, $text ) ) {
			$this->last_error = 'Could not record the pending write; .htaccess was not changed.';
			return false;
		}
		if ( false === $this->sync_folder( dirname( $note ) ) ) {
			$this->last_error = 'Could not sync the pending-write note\'s folder to disk (the folder can\'t be opened for reading, or the filesystem doesn\'t support it); .htaccess was not changed.';
			return false;
		}
		return true;
	}

	/**
	 * Put a pending-write note back as it was before this write: the earlier
	 * note's contents, or no note.
	 *
	 * @since 1.2.0
	 *
	 * @param string      $note       Note path.
	 * @param string|null $prior_note Earlier contents, or null if there was none.
	 * @return void
	 */
	protected function put_note_back( $note, $prior_note ) {
		if ( null === $prior_note ) {
			$this->delete_quietly( $note );
		} elseif ( $this->read_pending_note( $note ) !== $prior_note ) {
			$this->write_file_atomic( $note, $prior_note );
		}
	}

	/**
	 * Read a pending-write note.
	 *
	 * As root, a note that is a symlink is not read: the site's user owns the
	 * folder and could point it at a file they can't read, whose contents a
	 * put-back would then copy into a new note they own.
	 *
	 * @since 1.2.0
	 *
	 * @param string $note Note path.
	 * @return string|false|null Its contents; false if it exists but can't be read; null if there is none.
	 */
	protected function read_pending_note( $note ) {
		clearstatcache( true, $note );
		if ( ! file_exists( $note ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = is_readable( $note ) ? fopen( $note, 'rb' ) : false;
		if ( false === $fp ) {
			return false;
		}
		$text = $this->is_safe_to_read_as_root( $fp, $note ) ? stream_get_contents( $fp ) : false;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );
		return $text;
	}

	/**
	 * Path of the pending-write note for a file.
	 *
	 * Like the backup, it starts with ".ht", which Apache refuses to serve by default.
	 *
	 * @since 1.2.0
	 *
	 * @param string $path File path.
	 * @return string
	 */
	protected function get_pending_note_path( $path ) {
		return rtrim( dirname( (string) $path ), "/\\ \t\n\r\0\x0B" ) . DIRECTORY_SEPARATOR . '.htaccess.nfd-pending';
	}

	/**
	 * Delete a file without running WordPress filters (safe while a lock is held).
	 *
	 * @since 1.2.0
	 *
	 * @param string $file File path.
	 * @return void
	 */
	protected function delete_quietly( $file ) {
		if ( file_exists( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- wp_delete_file() runs a filter, and this can run under the .htaccess lock.
			unlink( $file );
		}
	}

	/**
	 * Replace the contents of a locked file in place.
	 *
	 * If the write fails part-way, the previous contents are written back. Whether
	 * that worked is for the caller to confirm by reading the file back.
	 *
	 * @since 1.2.0
	 *
	 * @param resource    $fp       Locked handle.
	 * @param string      $data     New contents.
	 * @param string|null $previous Contents to put back if the write fails.
	 * @return bool True when the new contents were written in full.
	 */
	protected function write_handle( $fp, $data, $previous = null ) {
		$data = (string) $data;
		if ( $this->put_handle( $fp, $data ) ) {
			return true;
		}
		if ( null !== $previous ) {
			$this->put_handle( $fp, (string) $previous );
		}
		return false;
	}

	/**
	 * Replace the contents of a locked handle with data.
	 *
	 * @since 1.2.0
	 *
	 * @param resource $fp   Locked handle.
	 * @param string   $data Contents.
	 * @return bool
	 */
	protected function put_handle( $fp, $data ) {
		// Overwrite from the start, then cut to length: a reader that doesn't
		// lock (e.g. Apache) never sees an empty file.
		if ( ! rewind( $fp ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$bytes = fwrite( $fp, $data );
		if ( strlen( $data ) !== $bytes || ! fflush( $fp ) ) {
			return false;
		}
		return ftruncate( $fp, strlen( $data ) ) && fflush( $fp );
	}

	/**
	 * Replace a file's contents in place under an exclusive lock.
	 *
	 * Used for restores, so they serialize with other writers and keep permissions.
	 * The optional guard sees the contents read under the lock and decides whether
	 * to go ahead, so a decision made from an earlier (unlocked) read is re-checked.
	 *
	 * @since 1.2.0
	 *
	 * @param string        $path   File path.
	 * @param string        $data   New contents.
	 * @param callable|null $guard  Optional fn( string $current ): bool. Return false to skip the write.
	 * @param bool          $create Create the file if it is missing (restoring a deleted .htaccess).
	 * @return bool True when written.
	 */
	public function write_locked( $path, $data, $guard = null, $create = false ) {
		$written = $this->write_locked_unhooked( $path, $data, $guard, $create );
		if ( ! $written ) {
			$this->report_refusal();
		}
		return $written;
	}

	/**
	 * The body of write_locked(), without the refusal action (for use inside
	 * apply_managed_block(), which reports its own refusal).
	 *
	 * @since 1.2.0
	 *
	 * @param string        $path   File path.
	 * @param string        $data   New contents.
	 * @param callable|null $guard  Optional fn( string $current ): bool. Return false to skip the write.
	 * @param bool          $create Create the file if it is missing.
	 * @return bool True when written.
	 */
	protected function write_locked_unhooked( $path, $data, $guard = null, $create = false ) {
		$this->last_error = '';

		// Don't create a missing file unless the guard would accept a missing
		// (empty) file; it is checked again under the lock below.
		clearstatcache( true, (string) $path );
		if ( $create && ! file_exists( $path ) && null !== $guard && ! call_user_func( $guard, '' ) ) {
			return false;
		}

		$fp = $this->open_locked( $path, null, $create );
		if ( false === $fp ) {
			return false;
		}
		$current = $this->read_handle( $fp );
		if ( ! $this->is_complete_read( $fp, $current ) ) {
			$this->release_lock( $fp );
			$this->last_error = 'Could not read .htaccess in full; not writing.';
			return false;
		}
		if ( ! $this->is_same_file( $fp, $path ) ) {
			$this->release_lock( $fp );
			$this->last_error = '.htaccess was replaced by another writer while we waited; not writing.';
			return false;
		}
		if ( null !== $guard && ! call_user_func( $guard, $current ) ) {
			$this->release_lock( $fp );
			return false;
		}
		$ok = $this->replace_locked_contents( $fp, $path, $current, $data );
		$this->release_lock( $fp );
		return $ok;
	}

	/**
	 * Whether the destination may be written.
	 *
	 * A missing file counts as writable when its directory is. An existing file
	 * must be writable by this process and have a write bit set: a file with
	 * none (e.g. chmod 444) was made read-only on purpose and is left alone,
	 * even when running as root (e.g. WP-CLI --allow-root, container cron), where
	 * is_writable() alone says yes.
	 *
	 * @since 1.2.0
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	public function is_path_writable( $path ) {
		$path = (string) $path;
		clearstatcache( true, $path );
		if ( file_exists( $path ) ) {
			return $this->has_write_bits( $path ) && $this->process_can_write( $path );
		}
		return $this->process_can_write( dirname( $path ) );
	}

	/**
	 * Whether a file's mode has any write bit (none means made read-only on purpose).
	 *
	 * @since 1.2.0
	 *
	 * @param string $path Existing file.
	 * @return bool
	 */
	protected function has_write_bits( $path ) {
		$perms = fileperms( $path );
		return false !== $perms && 0 !== ( $perms & 0222 );
	}

	/**
	 * Whether this process may write a path (is_writable()).
	 *
	 * @since 1.2.0
	 *
	 * @param string $path File or directory path.
	 * @return bool
	 */
	protected function process_can_write( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
		return is_writable( $path );
	}

	/**
	 * Create a file through $open, owned from the start by its folder's owner
	 * when running as root (e.g. WP-CLI with --allow-root, or cron in a container).
	 *
	 * Otherwise the lock file, backup, pending-write note or a recreated
	 * .htaccess would belong to root, and later updates by the site's own user
	 * (web requests) couldn't open or replace them. The file is created while
	 * acting as that user (effective user and group), not handed over with
	 * chown() afterwards: that goes by path, and the site's user (who owns the
	 * folder) could swap in a link to another file in between. Opened as that
	 * user, a link they swapped in only reaches what they could open anyway,
	 * so an open that fails as the user is not retried as root. If acting as
	 * the user isn't possible (no posix extension), the file is created as
	 * root and left root-owned; nothing is re-owned.
	 * Files that already exist are never passed here, so an owner's choice is kept.
	 *
	 * @since 1.2.0
	 *
	 * @param string   $file File to create.
	 * @param callable $open fn(): resource|false that opens (creates) it.
	 * @return resource|false
	 */
	protected function open_new_file( $file, $open ) {
		// Switching user is process-wide: not done while other requests share
		// the process (threaded PHP); the file is then created as root.
		$owner = $this->running_as_root() && $this->has_process_to_itself() ? $this->folder_owner( $file ) : null;
		if ( null !== $owner ) {
			$egid = $this->switch_effective_user( $owner[0], $owner[1] );
			if ( false !== $egid ) {
				try {
					return call_user_func( $open );
				} finally {
					$this->restore_effective_user( $egid );
				}
			}
		}
		return call_user_func( $open );
	}

	/**
	 * As root, whether the folder's owner (the site's user) could read a file
	 * themselves. Root must not copy a file they can't read into one they own
	 * (the backup, made as them; or .htaccess, from a restored backup or a
	 * put-back note). Always true when not running as root.
	 *
	 * Unix checks the owner's bits for the owner, the group's for members of
	 * the file's group, and the others' for anyone else. The folder owner's
	 * secondary groups aren't known here, so for a file outside their primary
	 * group both the group and others' bits must allow reading (fail closed).
	 * ACLs aren't considered.
	 *
	 * @since 1.2.0
	 *
	 * @param string        $path File path.
	 * @param resource|null $fp   Its open handle, if any (checked rather than the path).
	 * @return bool
	 */
	protected function folder_owner_can_read( $path, $fp = null ) {
		if ( ! $this->running_as_root() ) {
			return true;
		}
		$owner = $this->folder_owner( $path );
		clearstatcache( true, (string) $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file is handled below.
		$stat = null !== $fp ? fstat( $fp ) : @stat( (string) $path );
		if ( null === $owner || ! is_array( $stat ) ) {
			// A root-owned folder: the backup stays root's too.
			return null === $owner;
		}
		$mode = (int) $stat['mode'];
		if ( (int) $stat['uid'] === $owner[0] ) {
			return 0 !== ( $mode & 0400 );
		}
		if ( (int) $stat['gid'] === $owner[1] ) {
			return 0 !== ( $mode & 0040 );
		}
		return 0044 === ( $mode & 0044 );
	}

	/**
	 * The user and group a file created in $file's folder should get: the
	 * folder's owner and that user's primary group. Null for a root-owned
	 * folder (nothing to hand over) or when they can't be read.
	 *
	 * @since 1.2.0
	 *
	 * @param string $file File in the folder.
	 * @return int[]|null array( uid, gid ).
	 */
	protected function folder_owner( $file ) {
		$dir = dirname( (string) $file );
		clearstatcache( true, $dir );
		$uid = fileowner( $dir );
		if ( false === $uid || 0 === $uid ) {
			return null;
		}
		$gid = $this->primary_group( $uid, $dir );
		return false === $gid ? null : array( (int) $uid, (int) $gid );
	}

	/**
	 * Act as another user (effective user and group) until
	 * restore_effective_user(). Root only.
	 *
	 * Root's supplementary groups stay in effect meanwhile; the only thing
	 * done as the user is opening a new file, after the symlink checks.
	 *
	 * @since 1.2.0
	 *
	 * @param int $uid User ID.
	 * @param int $gid Group ID.
	 * @return int|false The previous effective group ID, or false if it didn't switch.
	 */
	protected function switch_effective_user( $uid, $gid ) {
		if ( ! function_exists( 'posix_seteuid' ) || ! function_exists( 'posix_setegid' ) || ! function_exists( 'posix_getegid' ) ) {
			return false;
		}
		$egid = posix_getegid();
		// The group first: once the user is no longer root it can't be changed.
		if ( ! posix_setegid( (int) $gid ) ) {
			return false;
		}
		if ( ! posix_seteuid( (int) $uid ) ) {
			posix_setegid( $egid );
			return false;
		}
		return $egid;
	}

	/**
	 * Act as root again after switch_effective_user().
	 *
	 * @since 1.2.0
	 *
	 * @param int $egid Effective group ID to go back to.
	 * @return void
	 */
	protected function restore_effective_user( $egid ) {
		posix_seteuid( 0 );
		posix_setegid( (int) $egid );
	}

	/**
	 * The primary group of a user (the group their own files get), or the
	 * folder's group when it can't be looked up. On cPanel the site folder's
	 * group is often the web server's (public_html is user:nobody), so the
	 * folder's group (even a setgid one) is deliberately not used first.
	 *
	 * @since 1.2.0
	 *
	 * @param int    $uid User ID.
	 * @param string $dir Folder to fall back to.
	 * @return int|false
	 */
	protected function primary_group( $uid, $dir ) {
		if ( function_exists( 'posix_getpwuid' ) ) {
			$user = posix_getpwuid( (int) $uid );
			if ( is_array( $user ) && isset( $user['gid'] ) ) {
				return (int) $user['gid'];
			}
		}
		return filegroup( $dir );
	}

	/**
	 * Whether an open handle is the file at $path itself, not a symlink's target.
	 *
	 * @since 1.2.0
	 *
	 * @param resource $fp   Open handle.
	 * @param string   $path Path it was opened by.
	 * @return bool
	 */
	protected function opened_path_itself( $fp, $path ) {
		$open = fstat( $fp );
		clearstatcache( true, (string) $path );
		$here = lstat( (string) $path );
		if ( ! is_array( $open ) || ! is_array( $here ) ) {
			return false;
		}
		return $open['dev'] === $here['dev'] && $open['ino'] === $here['ino'];
	}

	/**
	 * Whether a file in the site's folder may be read when running as root
	 * (always, otherwise).
	 *
	 * The site's user owns the folder, so a link they plant (symlink or hard
	 * link) could point at any file, and root would then copy it into a file
	 * they own (a restored .htaccess, a backup or a note). So, as root (or
	 * as a user PHP can't identify), only the path's own single-link file is
	 * read, and only if the site's user could read it themselves.
	 *
	 * @since 1.2.0
	 *
	 * @param resource $fp   Open handle.
	 * @param string   $path Path it was opened by.
	 * @return bool
	 */
	protected function is_safe_to_read_as_root( $fp, $path ) {
		if ( $this->might_run_as_root( $path ) && ! $this->opened_its_only_link( $fp, $path ) ) {
			return false;
		}
		return $this->folder_owner_can_read( $path, $fp );
	}

	/**
	 * Whether an open handle is the file at $path itself and that file has no
	 * other hard link (one the site's user could have made to another file).
	 *
	 * @since 1.2.0
	 *
	 * @param resource $fp   Open handle.
	 * @param string   $path Path it was opened by.
	 * @return bool
	 */
	protected function opened_its_only_link( $fp, $path ) {
		$open = fstat( $fp );
		return is_array( $open ) && 1 === (int) $open['nlink'] && $this->opened_path_itself( $fp, $path );
	}

	/**
	 * Whether write_file_atomic() may replace $path.
	 *
	 * The backup and the pending-write note are this module's own files,
	 * replaced by rename(), which needs the folder to be writable, not the
	 * file: one left by another user (e.g. root via WP-CLI on an older version)
	 * is still replaced. Only one with no write bits, made read-only on
	 * purpose, is kept.
	 *
	 * @since 1.2.0
	 *
	 * @param string $path Target file.
	 * @return bool
	 */
	protected function can_replace_by_rename( $path ) {
		clearstatcache( true, $path );
		if ( file_exists( $path ) && ! $this->has_write_bits( $path ) ) {
			return false;
		}
		return $this->process_can_write( dirname( $path ) );
	}

	/**
	 * Whether this process is known to run as root.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	protected function running_as_root() {
		return 0 === $this->effective_uid();
	}

	/**
	 * Whether this process may run as root, for links in $path's folder: it
	 * does, or its user can't be told (see effective_uid()). Links there are
	 * then treated as untrusted, the same as for root.
	 *
	 * An unknown user that creates files owned by the folder's (non-root)
	 * owner is that owner: root's files are never remapped to the site's
	 * user (root squashing gives them to "nobody").
	 *
	 * @since 1.2.0
	 *
	 * @param string $path A file in the folder.
	 * @return bool
	 */
	protected function might_run_as_root( $path ) {
		if ( $this->running_as_root() ) {
			return true;
		}
		if ( null !== $this->effective_uid() || '\\' === DIRECTORY_SEPARATOR ) {
			return false;
		}
		$creates_as = $this->temp_file_owner();
		$dir        = dirname( (string) $path );
		clearstatcache( true, $dir );
		return null === $creates_as || 0 === $creates_as || fileowner( $dir ) !== $creates_as;
	}

	/**
	 * Owner of a new temporary file (who this process creates files as), or null.
	 *
	 * @since 1.2.0
	 *
	 * @return int|null
	 */
	protected function temp_file_owner() {
		if ( false === $this->temp_owner ) {
			$this->temp_owner = null;
			// Silenced: open_basedir may refuse the temporary folder.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$fp = @tmpfile();
			if ( false !== $fp ) {
				$stat = fstat( $fp );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				$this->temp_owner = is_array( $stat ) ? (int) $stat['uid'] : null;
			}
		}
		return $this->temp_owner;
	}

	/**
	 * The effective user ID of this process, or null if it can't be told.
	 *
	 * Uses the posix extension (hosts may disable it), else /proc/self/status
	 * on Linux. Nothing else is taken as proof (a temporary file's owner can
	 * be remapped, e.g. root squashed on NFS): unknown is null, which
	 * might_run_as_root() treats as root unless new files go to the site
	 * folder's own (non-root) owner. Windows has no root.
	 *
	 * @since 1.2.0
	 *
	 * @return int|null
	 */
	protected function effective_uid() {
		if ( function_exists( 'posix_geteuid' ) ) {
			return posix_geteuid();
		}
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			return null;
		}
		if ( false === $this->fallback_uid ) {
			$this->fallback_uid = $this->effective_uid_without_posix();
		}
		return $this->fallback_uid;
	}

	/**
	 * The effective user ID found without the posix extension, or null.
	 *
	 * @since 1.2.0
	 *
	 * @return int|null
	 */
	protected function effective_uid_without_posix() {
		// Silenced: open_basedir or a missing /proc must not raise a warning.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- small local status file.
		$status = @file_get_contents( '/proc/self/status' );
		return is_string( $status ) ? $this->effective_uid_from_status( $status ) : null;
	}

	/**
	 * The effective user ID in a /proc/<pid>/status text ("Uid: real effective saved fs").
	 *
	 * @since 1.2.0
	 *
	 * @param string $status Status text.
	 * @return int|null
	 */
	protected function effective_uid_from_status( $status ) {
		return preg_match( '/^Uid:\s+\d+\s+(\d+)/m', (string) $status, $m ) ? (int) $m[1] : null;
	}

	/**
	 * Run the whole-file validator on a text.
	 *
	 * @since 1.2.0
	 *
	 * @param string $text File contents.
	 * @return bool
	 */
	protected function is_valid_text( $text ) {
		return $this->text_validator()->is_valid( Text::normalize_lf( (string) $text, true ), array() );
	}

	/**
	 * The Validator this updater reuses for whole-file checks.
	 *
	 * @since 1.2.0
	 *
	 * @return Validator
	 */
	protected function text_validator() {
		if ( null === $this->text_validator ) {
			$this->text_validator = new Validator();
		}
		return $this->text_validator;
	}

	/**
	 * Why the last write attempt (apply_managed_block() or write_locked()) didn't write, for the CLI and logs.
	 *
	 * @since 1.2.0
	 *
	 * @return string Empty when the last call wrote or had nothing to change.
	 */
	public function get_last_error() {
		return (string) $this->last_error;
	}

	/**
	 * Fire newfold/htaccess/action/writeRefused with the last error, if there is one.
	 *
	 * Called by the public write methods after every lock has been released, so
	 * listeners (logging, monitoring) can't deadlock on .htaccess. A guard that
	 * declined a write leaves no error and fires nothing.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	protected function report_refusal() {
		if ( '' !== $this->last_error && function_exists( 'do_action' ) ) {
			do_action( 'newfold/htaccess/action/writeRefused', $this->last_error );
		}
	}

	/**
	 * Read a whole file under a shared lock, or '' if it can't be read completely.
	 *
	 * For callers outside the Updater (e.g. the Scanner reading the backup before
	 * a restore): a short read can end on a valid boundary and still validate.
	 *
	 * @since 1.2.0
	 *
	 * @param string $path File path.
	 * @return string
	 */
	public function read_complete_file( $path ) {
		// Not read_file(): a subclass may override that with a plain read.
		return $this->read_file_locked( $path );
	}

	/**
	 * Read the backup in full under a shared lock, or '' if it can't be read
	 * completely. As root it isn't read if it's a link or the site's user
	 * couldn't read it (see is_safe_to_read_as_root()); get_last_error() then
	 * says so.
	 *
	 * @since 1.2.0
	 *
	 * @param string $backup Backup path.
	 * @return string
	 */
	public function read_backup_file( $backup ) {
		$this->last_error = '';
		$text             = $this->read_file_locked( $backup, null, true );
		if ( $this->read_refused ) {
			$this->last_error = self::UNSAFE_BACKUP_ERROR;
		}
		return $text;
	}

	/**
	 * Whether text read from $path is safe to build on (or to back up).
	 *
	 * Rejects reads that came back empty although the file on disk is not,
	 * and contents that fail whole-file validation (e.g. a file cut mid-block).
	 * A file holding only whitespace is not an empty read and is accepted.
	 *
	 * @since 1.2.0
	 *
	 * @param string $path Path the text was read from.
	 * @param string $text Contents read.
	 * @return bool
	 */
	protected function is_safe_base( $path, $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			clearstatcache( true, (string) $path );
			$size = file_exists( $path ) ? (int) filesize( $path ) : 0;
			return 0 === $size;
		}
		return $this->is_valid_text( $text );
	}

	/**
	 * Write file contents atomically where possible.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Refuses a target made read-only, or a folder it can't write in.
	 *
	 * @param string $path Destination path.
	 * @param string $data Contents to write.
	 * @return bool True on success.
	 */
	protected function write_file_atomic( $path, $data ) {
		return $this->write_file_atomic_capped( $path, $data, null );
	}

	/**
	 * Write file contents atomically, never more readable than $max_mode allows.
	 *
	 * @since 1.2.0
	 *
	 * @param string   $path     Destination path.
	 * @param string   $data     Contents to write.
	 * @param int|null $max_mode Mode whose group and others' bits the file may not exceed
	 *                           (its owner can always read and write it), or null for no cap.
	 * @return bool True on success.
	 */
	protected function write_file_atomic_capped( $path, $data, $max_mode ) {
		$path = (string) $path;
		if ( ! $this->can_replace_by_rename( $path ) ) {
			return false;
		}

		// An unguessable name, so no one can plant a symlink there in advance.
		try {
			$tmp = $path . '.tmp-' . bin2hex( random_bytes( 8 ) );
		} catch ( \Exception $e ) {
			return false;
		}

		// Capture existing mode to preserve permissions (not a symlink's target's).
		$mode = null;
		if ( file_exists( $path ) && ! is_link( $path ) ) {
			$mode = fileperms( $path );
			// As root, one left root-owned (e.g. no posix extension, umask 077)
			// is made readable by the site's user, so restores can use it (see
			// is_safe_to_read_as_root()), unless a cap below forbids that.
			if ( $this->running_as_root() && 0 === $this->owner_of( $path ) ) {
				$mode |= 0044;
			}
		}
		// The cap wins over both (e.g. a backup never more readable than its source).
		if ( null !== $max_mode ) {
			$mode = ( ( null === $mode ? 0644 : $mode & 0777 ) & ( (int) $max_mode & 0066 ) ) | 0600;
		}

		// Write tmp file (binary, no truncation surprises).
		$fp = $this->create_tmp_file( $tmp, $mode );
		if ( false === $fp ) {
			return false;
		}
		// PHP's fopen() follows a dangling symlink even in 'x' mode: write
		// nothing unless the handle is the new file itself.
		if ( ! $this->opened_path_itself( $fp, $tmp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			$this->delete_quietly( $tmp );
			return false;
		}
		// Set the mode before anything is written, so the contents are never
		// more readable than intended. As root it was set when the file was
		// created (see create_tmp_file()). chmod() goes by path and follows
		// symlinks, so it is safe only in a folder no one else can swap the
		// tmp file in: one this user owns.
		if ( null !== $mode && ! $this->running_as_root() && $this->owns_folder_of( $fp, $tmp ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			chmod( $tmp, $mode & 0777 );
		}
		// Fail closed if the file is readable beyond the cap anyway (a default
		// ACL, which overrides the umask; or threaded PHP, where the umask isn't
		// changed), in a folder another user owns, where chmod() isn't safe.
		if ( null !== $max_mode && ! $this->is_readable_within( $fp, $max_mode ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			$this->delete_quietly( $tmp );
			$this->last_error = self::BACKUP_MODE_ERROR;
			return false;
		}
		$bytes = fwrite( $fp, (string) $data );
		// A short write (e.g. a full disk) would leave a truncated backup.
		if ( strlen( (string) $data ) !== $bytes ) {
			fclose( $fp );
			$this->delete_quietly( $tmp );
			return false;
		}
		// Every step must succeed, and the tmp file must hold all of $data,
		// before it may replace the target.
		// Synced to disk where PHP can (8.1+): a sync that fails counts as a
		// failed write, so nothing relies on a file that may not be on disk.
		$flushed = fflush( $fp ) && false !== $this->sync_handle( $fp );
		$closed  = fclose( $fp );
		if ( ! $flushed || ! $closed || ! $this->is_complete_tmp_file( $tmp, (string) $data ) ) {
			$this->delete_quietly( $tmp );
			return false;
		}

		// Atomic replace (the tmp file sits in the same directory, and PHP's
		// rename() replaces an existing target on every platform). There is no
		// copy-in-place fallback: a failed or short copy could damage the target.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( rename( $tmp, $path ) ) {
			return true;
		}

		$this->delete_quietly( $tmp );
		return false;
	}


	/**
	 * Create write_file_atomic()'s tmp file, failing if anything is already there.
	 *
	 * The tmp file is created with its final permissions already set (the
	 * given mode; as root, 0644 for a new file) through the umask, so its
	 * contents are never more readable than intended, even for a moment.
	 * chmod() afterwards isn't enough: it goes by path and follows symlinks,
	 * so in a folder another user owns they could swap the tmp file for a
	 * symlink and have this process change the permissions of its own files
	 * (any file, as root). The umask is process-wide, so it is changed only
	 * where no other request shares the process (see has_process_to_itself()),
	 * and put back straight after.
	 *
	 * @since 1.2.0
	 *
	 * @param string   $tmp  Tmp file path.
	 * @param int|null $mode fileperms() of the file being replaced, or null for a new file.
	 * @return resource|false
	 */
	protected function create_tmp_file( $tmp, $mode ) {
		$open = static function () use ( $tmp ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			return fopen( $tmp, 'xb' );
		};
		// As root, a new file with no mode given (the pending note; a backup
		// always gets one, capped by .htaccess) is 0644 whatever root's umask
		// is: if it ends up root-owned (no posix extension), the site's user
		// must still be able to read it (see is_safe_to_read_as_root()).
		if ( null === $mode && $this->running_as_root() ) {
			$mode = 0644;
		}
		if ( null === $mode || ! $this->has_process_to_itself() ) {
			return $this->open_new_file( $tmp, $open );
		}
		// Read and write bits only: neither file is ever executed.
		$previous = umask( 0777 & ~( $mode & 0666 ) );
		try {
			return $this->open_new_file( $tmp, $open );
		} finally {
			umask( $previous );
		}
	}

	/**
	 * Whether this request has the PHP process to itself, so it may briefly
	 * change process-wide state (the umask; as root, the effective user).
	 *
	 * True in WP-CLI and in PHP builds that serve one request per process
	 * (PHP-FPM, CGI, prefork mod_php). False in a threaded (ZTS) web server,
	 * where the change would also apply to other requests' threads.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	protected function has_process_to_itself() {
		return 'cli' === PHP_SAPI || ! ( defined( 'PHP_ZTS' ) && PHP_ZTS );
	}

	/**
	 * Whether an open file is readable by no more users than $max_mode allows
	 * (its group and others' read bits).
	 *
	 * Always true on Windows, where file modes only reflect the read-only flag.
	 *
	 * @since 1.2.0
	 *
	 * @param resource $fp       Open handle.
	 * @param int      $max_mode Mode whose group and others' read bits the file may not exceed.
	 * @return bool
	 */
	protected function is_readable_within( $fp, $max_mode ) {
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			return true;
		}
		$stat = fstat( $fp );
		return is_array( $stat ) && 0 === ( $stat['mode'] & 0044 & ~( (int) $max_mode & 0044 ) );
	}

	/**
	 * Whether a freshly written tmp file holds exactly $data's length.
	 *
	 * @since 1.2.0
	 *
	 * @param string $tmp  Tmp file path.
	 * @param string $data Data written.
	 * @return bool
	 */
	protected function is_complete_tmp_file( $tmp, $data ) {
		clearstatcache( true, $tmp );
		return file_exists( $tmp ) && strlen( (string) $data ) === filesize( $tmp );
	}

	/**
	 * Whether the user that owns a newly created file also owns its folder.
	 *
	 * @since 1.2.0
	 *
	 * @param resource $fp   Handle of a file this process just created.
	 * @param string   $file Its path.
	 * @return bool
	 */
	protected function owns_folder_of( $fp, $file ) {
		$stat = fstat( $fp );
		return is_array( $stat ) && fileowner( dirname( (string) $file ) ) === $stat['uid'];
	}

	/**
	 * A file's owner (user ID), or false.
	 *
	 * @since 1.2.0
	 *
	 * @param string $path File path.
	 * @return int|false
	 */
	protected function owner_of( $path ) {
		return fileowner( (string) $path );
	}

	/**
	 * Flush an open file to disk (fsync(), PHP 8.1+).
	 *
	 * @since 1.2.0
	 *
	 * @param resource $fp Open handle.
	 * @return bool|null Whether it synced; null when PHP can't (before 8.1).
	 */
	protected function sync_handle( $fp ) {
		if ( ! function_exists( 'fsync' ) ) {
			return null;
		}
		return fsync( $fp );
	}

	/**
	 * Flush a folder's entries (a rename into it) to disk, where PHP and the
	 * platform allow it (PHP 8.1+, not Windows).
	 *
	 * @since 1.2.0
	 *
	 * @param string $dir Folder.
	 * @return bool|null Whether it synced; null when PHP (before 8.1) or the platform (Windows) can't.
	 */
	protected function sync_folder( $dir ) {
		if ( ! function_exists( 'fsync' ) || '\\' === DIRECTORY_SEPARATOR ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- a folder handle, only to fsync it.
		$dh = @fopen( (string) $dir, 'r' );
		if ( false === $dh ) {
			// PHP can open a folder here, so this is a failure, not "unsupported".
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failure is reported to the caller.
		$synced = @fsync( $dh );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $dh );
		return $synced;
	}

	/**
	 * Run a post-write health check using the Scanner.
	 *
	 * Criteria for "issues":
	 * - Whole-file validator fails, OR
	 * - Loopback HTTP status indicates server error (5xx).
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if issues were detected; false if file appears healthy.
	 */
	protected function scan_for_issues() {
		// Build a minimal context snapshot for the scanner.
		$context = class_exists( __NAMESPACE__ . '\Context' )
			? Context::from_wp( array() )
			: null;

		$scanner   = new Scanner( $this, new Validator() );
		$diagnosis = $scanner->diagnose( $context );

		$bad_file = ( empty( $diagnosis['file_valid'] ) );
		$bad_http = ( isset( $diagnosis['http_status'] ) && $diagnosis['http_status'] >= 500 && $diagnosis['http_status'] < 600 );

		return ( $bad_file || $bad_http );
	}

	/**
	 * Compute sha256 of the BODY within a marker block (ignores header comments).
	 *
	 * @since 1.0.0
	 *
	 * @param array $lines Lines inside the block (without BEGIN/END).
	 * @return string
	 */
	protected function compute_body_hash_from_lines( $lines ) {
		if ( ! is_array( $lines ) ) {
			return '';
		}

		$state_index = -1;
		foreach ( $lines as $i => $line ) {
			if ( preg_match( '/^\s*#\s*STATE\s+sha256:\s*[0-9a-f]{64}\b/i', $line ) ) {
				$state_index = $i;
				break;
			}
		}

		$start = ( -1 === $state_index ) ? 0 : $state_index + 1;
		if ( $start < count( $lines ) && '' === trim( $lines[ $start ] ) ) {
			++$start; // skip single blank separator after header
		}

		$body = implode( "\n", array_slice( $lines, $start ) );
		$body = Text::normalize_lf( $body, true );

		return hash( 'sha256', $body );
	}

	/**
	 * Return the sha256 of the BODY currently inside the managed block on disk,
	 * ignoring the in-block header. Returns '' if the block is missing.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	/**
	 * Return the sha256 of the BODY currently inside the managed block on disk,
	 * ignoring only the in-block STATE/header line. Returns '' if the block is missing.
	 *
	 * Includes any inner fragment markers (e.g. "# BEGIN Something" ... "# END Something")
	 * so the hash matches bodies that were persisted/written with those markers.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_current_body_hash() {
		$path = $this->get_htaccess_path();
		if ( '' === $path ) {
			return '';
		}

		$full = $this->read_file( $path );
		if ( '' === $full ) {
			return '';
		}

		$inside = Text::extract_from_markers_text( $full, $this->marker );
		if ( '' === $inside ) {
			return '';
		}

		return hash( 'sha256', Text::canonicalize_managed_body_for_hash( $inside ) );
	}

	/**
	 * Build the full block text including BEGIN/END markers from body lines.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $lines Lines to place inside markers.
	 * @return string
	 */
	protected function render_markered_block( $lines ) {
		$payload = implode( "\n", (array) $lines );
		$payload = rtrim( $payload, "\n" );
		$out     = '# BEGIN ' . $this->marker . "\n" . $payload . "\n# END " . $this->marker . "\n";
		return $out;
	}

	/**
	 * Replace existing managed block or append a new one, returning full file text.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $current Full existing .htaccess (LF-normalized).
	 * @param string[] $lines   Lines for inside the NFD markers.
	 * @return string
	 */
	protected function inject_or_replace_managed_block( $current, $lines ) {
		$txt = (string) $current;

		$pair  = $this->get_marker_regex_pair();
		$begin = $pair[0];
		$end   = $pair[1];

		$block = $this->render_markered_block( $lines );

		// If there is an existing block, replace it.
		if ( preg_match( $begin, $txt, $mb, PREG_OFFSET_CAPTURE ) && preg_match( $end, $txt, $me, PREG_OFFSET_CAPTURE ) ) {
			$start = $mb[0][1];
			$stop  = $me[0][1] + strlen( $me[0][0] );
			if ( $stop > $start ) {
				$txt = substr( $txt, 0, $start ) . $block . substr( $txt, $stop );
			}
		} else {
			// Append with a separating newline if needed.
			if ( '' !== rtrim( $txt, "\n" ) ) {
				$txt .= "\n";
			}
			$txt .= $block;
		}

		// Normalize spacing and ensure trailing newline.
		$txt = Text::collapse_excess_blanks( $txt );

		return Text::ensure_single_trailing_newline( $txt );
	}

	/**
	 * Return regex patterns for BEGIN/END markers for a marker label.
	 *
	 * @since 1.0.0
	 *
	 * @param string|null $marker Override (defaults to $this->marker).
	 * @return array{string,string} { $begin, $end }
	 */
	protected function get_marker_regex_pair( $marker = null ) {
		$label = preg_quote( ( null !== $marker ? (string) $marker : $this->marker ), '/' );
		return array(
			'/^[ \t]*#\s*BEGIN\s+' . $label . '[ \t]*$/m',
			'/^[ \t]*#\s*END\s+' . $label . '[ \t]*$/m',
		);
	}

	/**
	 * Return the raw text inside "# BEGIN <marker>" ... "# END <marker>".
	 * Preserves *all* lines (including comment lines) between the markers.
	 *
	 * @param string $buf    Full file contents (LF normalized recommended).
	 * @param string $marker Marker label, e.g. "NFD Htaccess".
	 * @return string Inside text (without BEGIN/END lines), or '' if not found/invalid.
	 */
	protected function slice_inside_markers_preserve_comments( $buf, $marker ) {
		$buf = (string) $buf;
		if ( '' === $buf ) {
			return '';
		}

		$begin = '/^\s*#\s*BEGIN\s+' . preg_quote( (string) $marker, '/' ) . '\s*$/m';
		$end   = '/^\s*#\s*END\s+' . preg_quote( (string) $marker, '/' ) . '\s*$/m';

		if ( ! preg_match( $begin, $buf, $mb, PREG_OFFSET_CAPTURE ) ) {
			return '';
		}
		if ( ! preg_match( $end, $buf, $me, PREG_OFFSET_CAPTURE ) ) {
			return '';
		}

		$start = $mb[0][1] + strlen( $mb[0][0] );
		// Move past the newline after the BEGIN line if present.
		if ( isset( $buf[ $start ] ) && "\n" === $buf[ $start ] ) {
			++$start;
		}
		$stop = $me[0][1];
		if ( $stop <= $start ) {
			return '';
		}

		return substr( $buf, $start, $stop - $start );
	}

	/**
	 * Canonicalize the managed body for hashing:
	 * - drop the two in-block header lines ("Managed by...", "STATE sha256: ...")
	 * - drop a single blank line immediately after those headers (if present)
	 * - KEEP any nested "# BEGIN/# END" lines (we want them hashed)
	 * - normalize to LF and trim trailing newlines
	 *
	 * @param string|string[] $body_or_lines Body text or array of lines.
	 * @since 1.0.0
	 *
	 * @return string
	 */
	protected function canonicalize_body_for_hash_keep_markers( $body_or_lines ) {
		if ( is_array( $body_or_lines ) ) {
			$lines = $body_or_lines;
		} else {
			$norm  = Text::normalize_lf( (string) $body_or_lines, false );
			$lines = explode( "\n", $norm );
		}

		// Remove the two header lines if present.
		if ( isset( $lines[0] ) && preg_match( '/^\s*#\s*Managed by\b/i', $lines[0] ) ) {
			array_shift( $lines );
		}
		if ( isset( $lines[0] ) && preg_match( '/^\s*#\s*STATE\s+sha256:/i', $lines[0] ) ) {
			array_shift( $lines );
		}
		// Optional single blank separator after header.
		if ( isset( $lines[0] ) && '' === trim( $lines[0] ) ) {
			array_shift( $lines );
		}

		$canon = implode(
			"\n",
			array_map(
				static function ( $ln ) {
					return rtrim( (string) $ln, "\r\n" ); },
				$lines
			)
		);

		return rtrim( Text::normalize_lf( $canon, false ), "\n" );
	}
}
