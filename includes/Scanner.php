<?php
/**
 * Scanner for the Htaccess module.
 *
 * @package NewfoldLabs\WP\Module\Htaccess
 */

namespace NewfoldLabs\WP\Module\Htaccess;

/**
 * Scanner for the Htaccess module.
 *
 * Responsibilities:
 * - Diagnose the current .htaccess for whole-file sanity & HTTP reachability.
 * - Inspect ONLY the managed marker block for drift/corruption.
 * - Remediate our block by reapplying the composed NFD body via Updater.
 * - Restore the latest timestamped backup of the ENTIRE .htaccess, then verify,
 *   and finally re-check/remediate our NFD block.
 *
 * Notes:
 * - Day-to-day self-heal: validate/remediate ONLY the NFD block.
 * - Emergency restore: replace the ENTIRE file from a .bak, then validate and heal our block.
 *
 * @since 1.0.0
 */
class Scanner {
	/**
	 * Marker label used to bracket our managed section.
	 *
	 * @var string
	 */
	protected $marker;

	/**
	 * Updater service for marker-based writes.
	 *
	 * @var Updater
	 */
	protected $updater;

	/**
	 * Validator service for syntax checks.
	 *
	 * @var Validator
	 */
	protected $validator;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Updater   $updater   Updater instance.
	 * @param Validator $validator Validator instance.
	 * @param string    $marker    Optional marker label. Defaults to Config::marker().
	 */
	public function __construct( Updater $updater, Validator $validator, $marker = null ) {
		$this->updater   = $updater;
		$this->validator = $validator;
		$this->marker    = ( null !== $marker ) ? (string) $marker : Config::marker();
	}

	/**
	 * Diagnose current .htaccess (whole-file) + loopback HTTP reachability.
	 *
	 * Use this BEFORE doing risky operations (e.g., restore).
	 *
	 * @since 1.0.0
	 *
	 * @param Context $context Context snapshot.
	 * @return array {
	 *   @type bool     file_valid   True if whole-file validator passes.
	 *   @type string[] file_issues  Validator errors (empty if none).
	 *   @type int      http_status  HTTP status code from HEAD to home (0 if request failed).
	 *   @type bool     reachable    True if status is 200-399 (best-effort).
	 *   @type string   file_sha256  SHA-256 of the contents that were checked ('' if unread).
	 * }
	 */
	public function diagnose( $context ) {
		$result = array(
			'file_valid'  => false,
			'file_issues' => array(),
			'http_status' => 0,
			'reachable'   => false,
			'file_sha256' => '',
		);

		// The only early return: no path to check at all (the restore stops on
		// this too, before its unchanged-file check).
		$path = $this->get_htaccess_path();
		if ( '' === $path ) {
			$result['file_issues'][] = 'Could not resolve .htaccess path.';
			return $result;
		}

		// A missing or unreadable file reads as '' and is hashed like any other
		// contents, so a restore can still confirm it is unchanged under the lock.
		// The loopback probe below runs for it too.
		$raw                   = (string) $this->read_file( $path );
		$result['file_sha256'] = hash( 'sha256', $raw );
		$text                  = Text::normalize_lf( $raw, true );
		if ( '' === $text ) {
			$result['file_issues'][] = 'File is empty or unreadable.';
		} elseif ( $this->validator->is_valid( $text, array() ) ) {
			// Whole-file sanity (BEGIN/END balance, IfModule balance, flags/handlers).
			$result['file_valid'] = true;
		} else {
			$result['file_issues'] = $this->validator->get_errors();
		}

		// Loopback HTTP check. 500s from Apache due to bad .htaccess happen before PHP.
		$home = method_exists( $context, 'home_url' ) ? (string) $context->home_url() : '';

		// If home URL is not available, try site URL.
		if ( '' === $home && method_exists( $context, 'site_url' ) ) {
			$home = (string) $context->site_url();
		}

		if ( '' !== $home ) {
			// Ensure absolute, normalized URL ending with a slash.
			$probe_url = rtrim( $home, '/' ) . '/';
			$status    = $this->probe_http_status( $probe_url );
		} else {
			// No absolute URL available; skip probe.
			$status = 0;
		}

		$result['http_status'] = $status;
		$result['reachable']   = ( $status >= 200 && $status < 400 );

		return $result;
	}

	/**
	 * Scan ONLY the NFD managed block for drift/corruption.
	 *
	 * Semantics:
	 * - The authoritative comparison is based on the canonical BODY hash
	 *   (i.e., the content inside the managed markers with the two in-block
	 *   header lines removed, and a single optional blank line after them
	 *   ignored; inner "# BEGIN/# END ..." lines are KEPT). This matches
	 *   Updater::get_current_body_hash() and Manager's hashing behavior.
	 * - The header "STATE sha256: ..." (if present) is parsed and returned
	 *   as current_checksum for observability, but a stale header alone
	 *   does NOT cause a mismatch if the underlying BODY matches.
	 * - expected_checksum is the hash of the body the block is supposed to
	 *   hold, not the one recorded in the file.
	 *
	 * @since 1.0.0
	 * @since 1.1.0 Now compares canonical BODY hashes consistent with Updater/Manager.
	 *
	 * @param Context    $context   Context snapshot.
	 * @param Fragment[] $fragments Enabled NFD fragments to compare against.
	 * @return array {
	 *   @type string   status            One of 'ok', 'missing', 'mismatch', 'invalid', 'error'.
	 *   @type string[] issues            Human-readable issues detected (may be empty).
	 *   @type string   current_checksum  Checksum parsed from the in-block header (may be stale or empty).
	 *   @type string   expected_checksum Canonical BODY checksum of the expected body, used for the comparison.
	 *   @type bool     can_remediate     True if a remediation apply should fix drift.
	 * }
	 */
	public function scan( $context, $fragments ) {
		// Initialize the report scaffold.
		$report = array(
			'status'            => 'ok',
			'issues'            => array(),
			'current_checksum'  => '',
			'expected_checksum' => '',
			'can_remediate'     => false,
		);

		// Resolve .htaccess path early to fail fast if unavailable.
		$path = $this->get_htaccess_path();
		if ( '' === $path ) {
			$report['status']   = 'error';
			$report['issues'][] = 'Could not resolve .htaccess path.';
			return $report;
		}

		// Ensure WP helpers for marker parsing are available when needed.
		$this->ensure_wp_file_helpers();

		// Read current lines inside our managed marker block (without outer BEGIN/END).
		$current_lines = $this->extract_marker_lines( $path, $this->marker );

		// Track whether the managed block exists at all (used for status below).
		$has_block = ! empty( $current_lines );

		// Parse the header "STATE sha256: ..." (for observability only).
		$current_hash_header        = $this->extract_hash_from_lines( $current_lines );
		$report['current_checksum'] = $current_hash_header;

		// Build the EXPECTED BODY.
		$expected           = $this->expected_state( $context, $fragments );
		$expected_body_norm = $expected['body'];

		// An empty expected body means no source could describe the block:
		// nothing persisted, and nothing registered on this request. That is the
		// ordinary shape of a cron or WP-CLI request, not evidence the block is
		// wrong. Calling it drift would hand remediate() an empty body, and
		// Updater::apply_managed_block() deletes the block when it gets one.
		if ( '' === $expected_body_norm ) {
			if ( $has_block ) {
				$report['issues'][] = 'No expected body available; leaving the managed block alone.';
			}

			return $report;
		}

		// Validate the expected body; attempt remediation if invalid.
		if ( ! $this->validator->is_valid( $expected_body_norm, array() ) ) {
			$report['status']   = 'invalid';
			$report['issues'][] = 'Expected body did not pass validation: ' . implode( ' | ', $this->validator->get_errors() );

			// Try to remediate and re-validate (best effort).
			$expected_body_norm = $this->validator->remediate( $expected_body_norm );
			if ( ! $this->validator->is_valid( $expected_body_norm, array() ) ) {
				$report['issues'][] = 'Expected body remained invalid after remediation.';
				return $report;
			}
		}

		// Hash the body we expect. This used to hold the checksum read out of
		// the file's own header, which made the comparison below the block
		// against itself. A hand edit still showed up, because it moves the body
		// and leaves the header behind, but a change in what the code renders
		// never did.
		//
		// normalize_lf and not canonicalize_managed_body_for_hash: the on-disk
		// side canonicalizes a block that still carries its two header lines and
		// the blank after them, and those shifts are what the strips consume.
		// Run over a bare body they would eat its own first line instead, so a
		// body opening on a blank line, or on a comment reading "# Managed by",
		// would never match the same body on disk.
		$report['expected_checksum'] = hash( 'sha256', Text::normalize_lf( $expected_body_norm, true ) );

		// Compute CURRENT canonical BODY hash (ignores header, keeps inner markers).
		$current_body_hash = $this->get_current_body_hash(); // Returns '' if block missing/unreadable.

		// Decide status based on BODY hash comparison (authoritative).
		if ( ! $has_block || '' === $current_body_hash ) {
			// Managed block is missing or unreadable.
			$report['status']   = 'missing';
			$report['issues'][] = 'Managed NFD block not found or unreadable.';
		} elseif ( $current_body_hash !== $report['expected_checksum'] ) {
			// Managed block exists: compare canonical BODY hash.
			$report['status']   = 'mismatch';
			$report['issues'][] = 'Managed NFD block BODY hash mismatch (drift detected).';
		} else {
			$report['status'] = 'ok';
			// Optional: flag a stale header checksum without failing the scan.
			if ( '' !== $current_hash_header && $current_hash_header !== $report['expected_checksum'] ) {
				$report['issues'][] = 'Header checksum is stale; BODY matches expected. It will refresh on the next write.';
			}
		}

		// Remediation re-applies the expected body. Writing a composed one over a
		// block that is already there is the risk: it only holds what registered
		// on this request, and no request registers everything, so anything on
		// disk that is missing from the registry would be dropped. Creating a
		// block that is not there cannot lose anything, so that stays allowed.
		$report['can_remediate'] = ( 'missing' === $report['status'] )
			|| ( 'mismatch' === $report['status'] && $expected['from_saved_state'] );

		if ( 'mismatch' === $report['status'] && ! $expected['from_saved_state'] ) {
			$report['issues'][] = 'Drift detected against a composed body; not remediating without saved state.';
		}

		return $report;
	}

	/**
	 * Remediate the NFD block by recomposing from fragments and writing via Updater.
	 *
	 * @since 1.0.0
	 *
	 * @param Context    $context   Context snapshot.
	 * @param Fragment[] $fragments Enabled NFD fragments to write.
	 * @param string     $version   Module version string for header.
	 * @return bool True on success, false on failure.
	 */
	public function remediate( $context, $fragments, $version ) {
		$expected      = $this->expected_state( $context, $fragments );
		$expected_body = $expected['body'];

		// Nothing to write from. Removing the block is Manager's job, through
		// unregistration and remove_canonical_block(), so an empty body here
		// only ever means the sources came up empty on this request.
		if ( '' === $expected_body ) {
			return false;
		}

		// Same rule the scan applies: a composed body may create a block that is
		// missing, but must not overwrite one that is already there.
		if ( ! $expected['from_saved_state'] && '' !== $this->get_current_body_hash() ) {
			return false;
		}

		// Validate/remediate expected body before writing.
		if ( ! $this->validator->is_valid( $expected_body, array() ) ) {
			$expected_body = $this->validator->remediate( $expected_body );
			if ( ! $this->validator->is_valid( $expected_body, array() ) ) {
				return false;
			}
		}

		// Only used for the "Managed by" comment line, which is not part of the
		// body hash. Cron builds the context conditionally and can hand over
		// null, so this must not be read before the guards above have run.
		$host = ( $context instanceof Context ) ? $context->host() : '';

		// Updater will embed header + checksum and no-op if identical. A composed
		// body goes through create_managed_block(), which checks again under the
		// lock that the block is still missing: the check above is unlocked, and
		// another process may add a block before the write.
		if ( ! $expected['from_saved_state'] ) {
			return (bool) $this->updater->create_managed_block( $expected_body, $host, $version );
		}
		return (bool) $this->updater->apply_managed_block( $expected_body, $host, $version );
	}

	/**
	 * Why the last write through the Updater was refused ('' if it wasn't).
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	public function get_last_write_error() {
		return (string) $this->updater->get_last_error();
	}

	/**
	 * Restore the latest .htaccess backup (ENTIRE FILE) with verification and NFD self-heal,
	 * only if the file fails validation and the site returns a 5xx.
	 *
	 * See restore_from_backup() for the steps and the result.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Also requires the 5xx; see force_restore_latest_backup() to waive it.
	 *
	 * @param Context    $context   Context snapshot.
	 * @param Fragment[] $fragments Enabled NFD fragments used to recompose our block.
	 * @param string     $version   Module version string for the NFD header.
	 * @return array See restore_from_backup().
	 */
	public function restore_latest_backup_verified( $context, $fragments, $version ) {
		return $this->restore_from_backup( $context, $fragments, $version, false );
	}

	/**
	 * Operator override (CLI --force): restore a file that fails validation even if
	 * the site isn't returning a 5xx. A valid file is never replaced, and backup
	 * validation, the lock and the unchanged-file check still apply.
	 *
	 * @since 1.2.0
	 *
	 * @param Context    $context   Context snapshot.
	 * @param Fragment[] $fragments Enabled NFD fragments used to recompose our block.
	 * @param string     $version   Module version string for the NFD header.
	 * @return array See restore_from_backup().
	 */
	public function force_restore_latest_backup( $context, $fragments, $version ) {
		return $this->restore_from_backup( $context, $fragments, $version, true );
	}

	/**
	 * Restore the latest .htaccess backup (ENTIRE FILE) with verification and NFD self-heal.
	 *
	 * Steps:
	 *  - Pre-check: whole-file validation + loopback HTTP HEAD; restore only if the file
	 *    fails validation and the site returns a 5xx ($force waives the 5xx).
	 *  - Restore latest backup over .htaccess.
	 *  - Validate the restored full file.
	 *  - Re-scan the NFD block and remediate it if needed.
	 *
	 * @since 1.2.0
	 *
	 * @param Context    $context   Context snapshot.
	 * @param Fragment[] $fragments Enabled NFD fragments used to recompose our block.
	 * @param string     $version   Module version string for the NFD header.
	 * @param bool       $force     Operator override (CLI --force): restore a file that fails
	 *                              validation even if the site isn't returning a 5xx.
	 *                              Backup validation, the lock and the unchanged-file check still apply.
	 * @return array {
	 *   @type bool     restored           True if a backup was restored.
	 *   @type string   restored_backup    Filename of the backup restored (if any).
	 *   @type bool     full_file_valid    True if whole-file validation passed after restore (or precheck when no restore).
	 *   @type string[] full_file_issues   Validator errors for the restored/current file (if any).
	 *   @type array    nfd_scan           Result of Scanner::scan() after (or without) restore.
	 *   @type bool     nfd_remediated     True if we re-applied our NFD block.
	 *   @type array    precheck           Diagnose() result prior to restore attempt.
	 * }
	 */
	protected function restore_from_backup( $context, $fragments, $version, $force ) {
		$result = array(
			'restored'         => false,
			'restored_backup'  => '',
			'full_file_valid'  => false,
			'full_file_issues' => array(),
			'nfd_scan'         => array(),
			'nfd_remediated'   => false,
			'precheck'         => array(),
		);

		// 1) Precheck current state.
		$pre                = (array) $this->diagnose( $context );
		$result['precheck'] = $pre;

		// Restore only a file that fails validation AND makes the site return a 5xx:
		// a validator false positive on a working site must not roll the file
		// back to an old backup, and a 5xx with a valid file is not a file problem.
		// A failed loopback (status 0: blocked request, SSL error, no home URL)
		// says nothing about the file, so it never triggers a restore.
		// An empty or missing file counts as failing: on cPanel hosts .htaccess
		// can hold the PHP handler, so losing it can be what causes the 5xx, and
		// restoring over an empty file loses nothing.
		// $force only waives the 5xx requirement: a valid file is never replaced.
		$bad_http      = isset( $pre['http_status'] ) && $pre['http_status'] >= 500 && $pre['http_status'] < 600;
		$needs_restore = empty( $pre['file_valid'] ) && ( $force || $bad_http );

		$path = $this->get_htaccess_path();
		if ( '' === $path ) {
			$this->refuse_restore( $result, 'Could not resolve .htaccess path.' );
			return $result;
		}

		// If we don't need restore, still ensure NFD block is healthy and return.
		if ( ! $needs_restore ) {
			$scan               = (array) $this->scan( $context, $fragments );
			$result['nfd_scan'] = $scan;

			if ( ! empty( $scan['can_remediate'] ) ) {
				$result['nfd_remediated'] = (bool) $this->remediate( $context, $fragments, $version );
			}

			$result['full_file_valid']  = (bool) $pre['file_valid'];
			$result['full_file_issues'] = (array) ( $pre['file_issues'] ?? array() );

			// The repair may have fixed the file (e.g. rebuilt the block in an
			// emptied one): report the file as it is now. precheck keeps the
			// original diagnosis.
			if ( $result['nfd_remediated'] && empty( $pre['file_valid'] ) ) {
				$this->check_current_file( $path, $result );
			}
			if ( empty( $result['full_file_valid'] ) ) {
				// Make the skipped restore visible (CLI warnings, writeRefused for the daily scan).
				$this->refuse_restore(
					$result,
					sprintf(
						'File fails validation but the site returned HTTP %d, not a 5xx; left as is, not restored (use --force to restore anyway).',
						(int) ( $pre['http_status'] ?? 0 )
					)
				);
			}
			return $result;
		}

		// 2) Resolve the single rolling backup.
		$backs = (array) $this->list_backups();
		if ( empty( $backs ) ) {
			$this->refuse_restore( $result, 'No backup found.' );
			return $result;
		}

		$backup_name = (string) $backs[0];
		$src         = dirname( $path ) . DIRECTORY_SEPARATOR . $backup_name;

		if ( ! is_readable( $src ) ) {
			$this->refuse_restore( $result, 'Backup is missing or unreadable.' );
			return $result;
		}

		// Respect a read-only .htaccess set by the site owner (same rule as the Updater's writes).
		if ( ! $this->updater->is_path_writable( $path ) ) {
			$this->refuse_restore(
				$result,
				file_exists( $path ) ? '.htaccess is read-only; not restoring.' : 'Cannot create .htaccess (its folder is not writable); not restoring.'
			);
			return $result;
		}

		// Only restore a backup that is non-empty and passes validation, and
		// restore exactly the contents that were validated (not a second read).
		// The backup is read under a shared lock and must be read in full: a
		// short read can end on a valid boundary and still pass validation.
		// One lock budget for the backup read and the write's two locks.
		$deadline   = $this->updater->lock_deadline();
		$backup_raw = (string) $this->updater->read_complete_file( $src, $deadline );
		if ( ! $this->is_restorable_backup( $backup_raw ) ) {
			$this->refuse_restore( $result, 'Backup is empty or invalid; not restoring.' );
			return $result;
		}

		// Write in place under an exclusive lock, like the Updater, and only if
		// the file still holds exactly the contents diagnose() judged broken: that
		// read is unlocked and may have caught another writer mid-write, and any
		// later change (valid or not) is someone else's and must not be replaced
		// by an old backup.
		$checked_sha = (string) ( $pre['file_sha256'] ?? '' );
		$changed     = false;
		$guard       = static function ( $current ) use ( $checked_sha, &$changed ) {
			if ( '' === $checked_sha || ! hash_equals( $checked_sha, hash( 'sha256', (string) $current ) ) ) {
				$changed = true;
				return false;
			}
			return true;
		};

		// $create: restoring a deleted .htaccess from the validated backup is allowed.
		if ( ! $this->updater->write_locked( $path, $backup_raw, $guard, true, $deadline ) ) {
			if ( $changed ) {
				$this->refuse_restore( $result, 'File changed since it was checked; not restoring.' );
			} else {
				// write_locked() has already fired writeRefused with its reason.
				$result['full_file_issues'][] = trim( 'Backup restore failed. ' . $this->updater->get_last_error() );
			}
			return $result;
		}

		$result['restored']        = true;
		$result['restored_backup'] = $backup_name;

		// 3) Validate restored file.
		$this->check_current_file( $path, $result );

		// 4) Re-scan and remediate NFD if needed.
		$scan               = (array) $this->scan( $context, $fragments );
		$result['nfd_scan'] = $scan;

		if ( ! empty( $scan['can_remediate'] ) ) {
			$result['nfd_remediated'] = (bool) $this->remediate( $context, $fragments, $version );
			if ( $result['nfd_remediated'] ) {
				$this->check_current_file( $path, $result );
			}
		}

		return $result;
	}

	/**
	 * Validate the file as it is now and put the outcome in the result's
	 * full_file_valid and full_file_issues.
	 *
	 * @since 1.2.0
	 *
	 * @param string $path   .htaccess path.
	 * @param array  $result Restore result, updated in place.
	 * @return void
	 */
	protected function check_current_file( $path, array &$result ) {
		$text = Text::normalize_lf( (string) $this->read_file( $path ), true );
		if ( '' === $text ) {
			$result['full_file_valid']  = false;
			$result['full_file_issues'] = array( 'File is empty or unreadable.' );
		} elseif ( $this->validator->is_valid( $text, array() ) ) {
			$result['full_file_valid']  = true;
			$result['full_file_issues'] = array();
		} else {
			$result['full_file_valid']  = false;
			$result['full_file_issues'] = (array) $this->validator->get_errors();
		}
	}

	/**
	 * Whether backup contents are fit to restore: the Updater's rule (not empty,
	 * valid) and this Scanner's own validator, which may be stricter.
	 *
	 * @since 1.2.0
	 *
	 * @param string $text Backup contents.
	 * @return bool
	 */
	protected function is_restorable_backup( $text ) {
		return $this->updater->is_restorable_backup( $text )
			&& $this->validator->is_valid( Text::normalize_lf( (string) $text, true ), array() );
	}

	/**
	 * Record why a restore of an invalid file didn't happen, and fire
	 * newfold/htaccess/action/writeRefused with the reason (as the Updater does
	 * for refused writes), so a skipped daily restore is visible to monitoring.
	 *
	 * @since 1.2.0
	 *
	 * @param array  $result Restore result; the reason is added to full_file_issues.
	 * @param string $reason Why the file was not restored.
	 * @return void
	 */
	protected function refuse_restore( array &$result, $reason ) {
		$result['full_file_issues'][] = $reason;
		if ( function_exists( 'do_action' ) ) {
			do_action( 'newfold/htaccess/action/writeRefused', $reason );
		}
	}

	/**
	 * Copy a file over another (overwrite).
	 *
	 * Unchanged from 1.1.0 and no longer used: restores write the validated
	 * backup contents in place under the lock (Updater::write_locked()). This
	 * is a plain, unlocked copy with no validation; kept for subclasses.
	 *
	 * @since 1.0.0
	 * @deprecated 1.2.0 Use Updater::write_locked() for .htaccess.
	 *
	 * @param string $src Source path.
	 * @param string $dst Destination path.
	 * @return bool
	 */
	protected function copy_overwrite( $src, $dst ) {
		// Prefer WP_Filesystem if available.
		if ( function_exists( 'WP_Filesystem' ) ) {
			global $wp_filesystem;

			if ( ! $wp_filesystem ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				WP_Filesystem();
			}

			if ( $wp_filesystem && is_object( $wp_filesystem ) ) {
				$ok = $wp_filesystem->copy( $src, $dst, true, FS_CHMOD_FILE );
				return (bool) $ok;
			}
		}

		// Fallback to native copy + chmod.
		$ok = copy( $src, $dst );
		if ( $ok && function_exists( 'chmod' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			chmod( $dst, 0644 );
		}
		return (bool) $ok;
	}

	/**
	 * List the single rolling .htaccess backup in the home directory.
	 *
	 * Filename: .htaccess.nfd-backup
	 *
	 * @since 1.0.0
	 *
	 * @return string[] Either ['.htaccess.nfd-backup'] or [] if not present.
	 */
	public function list_backups() {
		$path = $this->get_htaccess_path();
		if ( '' === $path ) {
			return array();
		}

		$dir         = dirname( $path );
		$single_name = '.htaccess.nfd-backup';
		$single_full = rtrim( $dir, "/\\ \t\n\r\0\x0B" ) . DIRECTORY_SEPARATOR . $single_name;

		return is_readable( $single_full ) ? array( $single_name ) : array();
	}



	/**
	 * Body the managed block is supposed to hold.
	 *
	 * Saved state comes first, the same order Manager::apply_canonical_state()
	 * and Manager::reconcile_saved_block() use. The registry only holds what
	 * registered on the current request, and most consumers register on
	 * admin_init, which cron never reaches. Composing from it there would build
	 * an expected body out of whatever happened to be present.
	 *
	 * Composing is the fallback for a site that has not persisted state yet.
	 *
	 * @since 1.1.0
	 *
	 * @param Context    $context   Context snapshot.
	 * @param Fragment[] $fragments Enabled NFD fragments.
	 * @return array {
	 *   @type string $body             LF-normalized body with no trailing newline.
	 *   @type bool   $from_saved_state True when it came from saved state.
	 * }
	 */
	protected function expected_state( $context, $fragments ) {
		$saved = $this->load_saved_body();

		if ( '' !== $saved ) {
			return array(
				'body'             => Text::normalize_lf( $saved, true ),
				'from_saved_state' => true,
			);
		}

		return array(
			'body'             => Text::normalize_lf( Composer::compose_body_only( $fragments, $context ), true ),
			'from_saved_state' => false,
		);
	}

	/**
	 * Read the composed body held in saved state.
	 *
	 * @since 1.1.0
	 *
	 * @return string Body text, or '' when nothing has been persisted.
	 */
	protected function load_saved_body() {
		$key = Options::get_option_name( 'saved_state' );

		if ( ! $key || ! function_exists( 'get_option' ) ) {
			return '';
		}

		$payload = ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site_option' ) )
			? get_site_option( $key, array() )
			: get_option( $key, array() );

		if ( ! is_array( $payload ) || ! isset( $payload['body'] ) || ! is_string( $payload['body'] ) ) {
			return '';
		}

		return $payload['body'];
	}

	/**
	 * Extract the NFD block’s checksum from marker lines.
	 *
	 * @since 1.0.0
	 *
	 * @param array $lines Lines inside the marker block.
	 * @return string sha256 or empty string.
	 */
	protected function extract_hash_from_lines( $lines ) {
		if ( ! is_array( $lines ) ) {
			return '';
		}
		foreach ( $lines as $line ) {
			if ( preg_match( '/^\s*#\s*STATE\s+sha256:\s*([0-9a-f]{64})\b/i', $line, $m ) ) {
				return (string) $m[1];
			}
		}
		return '';
	}

	/**
	 * Extract lines inside a marker block from an .htaccess file.
	 *
	 * Preserves all inner lines (including nested # BEGIN/# END and comment lines).
	 * Falls back to WP core extract_from_markers() if the Text helper isn't available.
	 *
	 * @since 1.0.0
	 * @since 1.1.0 Use Text::extract_from_markers_raw() for consistent parsing.
	 *
	 * @param string $path   Absolute .htaccess path.
	 * @param string $marker Marker label.
	 * @return string[] Lines inside the block (without the outer BEGIN/END) or empty array.
	 */
	protected function extract_marker_lines( $path, $marker ) {
		$path   = (string) $path;
		$marker = (string) $marker;

		if ( '' === $path || '' === $marker ) {
			return array();
		}

		// Prefer our own extractor (preserves all inner content).
		if ( class_exists( __NAMESPACE__ . '\Text' ) && method_exists( __NAMESPACE__ . '\Text', 'extract_from_markers_raw' ) ) {
			$buf = $this->read_file( $path );
			if ( '' === $buf ) {
				return array();
			}
			$lines = Text::extract_from_markers_raw( $buf, $marker );
			return is_array( $lines ) ? $lines : array();
		}

		// Fallback to WP core behavior (skips comment lines inside the block).
		$this->ensure_wp_file_helpers();
		if ( function_exists( 'extract_from_markers' ) ) {
			$lines = extract_from_markers( $path, $marker );
			return is_array( $lines ) ? $lines : array();
		}

		return array();
	}

	/**
	 * Resolve .htaccess path via WordPress helper with ABSPATH fallback.
	 *
	 * @since 1.0.0
	 *
	 * @return string Absolute path or empty string.
	 */
	/**
	 * Resolve .htaccess path via WordPress helper with ABSPATH fallback.
	 * Prefers a Context-provided path if available.
	 *
	 * @since 1.0.0
	 *
	 * @return string Absolute path or empty string.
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

		// Just return the computed path; callers decide whether it's readable.
		return (string) $path;
	}


	/**
	 * Ensure WP marker helpers are available.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	protected function ensure_wp_file_helpers() {
		if ( ! function_exists( 'insert_with_markers' ) || ! function_exists( 'extract_from_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
	}

	/**
	 * Read an entire file into a string, preferring WP_Filesystem.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Absolute path.
	 * @return string File contents or empty string on failure.
	 */
	protected function read_file( $path ) {
		$path = (string) $path;
		if ( '' === $path ) {
			return '';
		}

		// Prefer WP_Filesystem if available and initialized.
		if ( function_exists( 'WP_Filesystem' ) ) {
			global $wp_filesystem;

			if ( ! $wp_filesystem ) {
				// Bootstrap FS API (quietly).
				require_once ABSPATH . 'wp-admin/includes/file.php';
				WP_Filesystem();
			}

			if ( $wp_filesystem && is_object( $wp_filesystem ) ) {
				if ( ! $wp_filesystem->exists( $path ) || ! $wp_filesystem->is_readable( $path ) ) {
					return '';
				}
				$buf = $wp_filesystem->get_contents( $path );
				return is_string( $buf ) ? $buf : '';
			}
		}

		// Fallback: native read with explicit guards (no @ suppression).
		if ( ! is_readable( $path ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$buf = file_get_contents( $path );

		return is_string( $buf ) ? $buf : '';
	}

	/**
	 * HEAD request to detect 5xx quickly (best-effort).
	 *
	 * Tries HEAD first, then falls back to GET if HEAD is blocked.
	 * Uses secure defaults and follows a few redirects.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url Absolute URL to test.
	 * @return int HTTP status code (0 if request failed).
	 */
	protected function probe_http_status( $url ) {
		if ( ! function_exists( 'wp_remote_request' ) ) {
			return 0;
		}

		// Secure and resilient defaults.
		$args = array(
			'method'      => 'HEAD',
			'timeout'     => 5,
			'redirection' => 3, // follow a few redirects
			'blocking'    => true,
			'sslverify'   => true, // prefer secure by default
			'user-agent'  => 'Newfold Htaccess Scanner',
		);

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			// Some environments block HEAD; try a short GET as fallback.
			$args['method'] = 'GET';
			$response       = wp_remote_request( $url, $args );
			if ( is_wp_error( $response ) ) {
				return 0;
			}
		}

		return (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Lightweight directory scan (names only).
	 *
	 * Prefers WP_Filesystem; falls back to native ops.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir Directory path.
	 * @return string[] Filenames (no paths).
	 */
	protected function scan_dir( $dir ) {
		$dir  = (string) $dir;
		$list = array();

		// Prefer WP_Filesystem if available and initialized.
		if ( function_exists( 'WP_Filesystem' ) ) {
			global $wp_filesystem;

			if ( ! $wp_filesystem ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				WP_Filesystem();
			}

			if ( $wp_filesystem && is_object( $wp_filesystem ) ) {
				$entries = $wp_filesystem->dirlist( $dir );
				if ( is_array( $entries ) ) {
					foreach ( array_keys( $entries ) as $name ) {
						if ( '.' === $name || '..' === $name ) {
							continue;
						}
						$list[] = $name;
					}
				}
				return $list;
			}
		}

		// Fallback: native directory functions (guarded; minimal phpcs ignores).
		if ( ! is_dir( $dir ) || ! is_readable( $dir ) ) {
			return $list;
		}

		$dh = opendir( $dir );
		if ( false === $dh ) {
			return $list;
		}

		// Pre-read to avoid assignment in the while condition.
		$name = readdir( $dh );
		while ( false !== $name ) {
			if ( '.' !== $name && '..' !== $name ) {
				$list[] = $name;
			}

			$name = readdir( $dh );
		}

		closedir( $dh );

		return $list;
	}

	/**
	 * Return the sha256 of the BODY currently inside the managed block on disk,
	 * ignoring the in-block header (same semantics as Updater::get_current_body_hash()).
	 *
	 * @since 1.1.0
	 *
	 * @return string sha256 or '' if block missing/unreadable.
	 */
	protected function get_current_body_hash() {
		$path = $this->get_htaccess_path();
		if ( '' === $path ) {
			return '';
		}

		$full = $this->read_file( $path );
		if ( '' === $full ) {
			return '';
		}

		// Prefer Text helper used by Updater if available.
		if ( class_exists( __NAMESPACE__ . '\Text' ) && method_exists( __NAMESPACE__ . '\Text', 'extract_from_markers_text' ) ) {
			$inside = Text::extract_from_markers_text( $full, $this->marker );
			if ( '' === $inside ) {
				return '';
			}
			if ( method_exists( __NAMESPACE__ . '\Text', 'canonicalize_managed_body_for_hash' ) ) {
				return hash( 'sha256', Text::canonicalize_managed_body_for_hash( $inside ) );
			}
			// Fallback to local canonicalizer if Text helper missing.
			return hash( 'sha256', $this->canonicalize_body_for_hash_keep_markers( $inside ) );
		}

		// Fallback path: extract with our existing extractor, then canonicalize.
		$lines = $this->extract_marker_lines( $path, $this->marker );
		if ( empty( $lines ) ) {
			return '';
		}
		return $this->compute_body_hash_from_lines( $lines );
	}

	/**
	 * Compute sha256 from block lines, ignoring the two header lines and a single blank after them,
	 * but KEEPING any inner "# BEGIN/# END" lines — matches Updater semantics.
	 *
	 * @since 1.1.0
	 *
	 * @param array $lines Lines inside the marker block (without outer BEGIN/END).
	 * @return string
	 */
	protected function compute_body_hash_from_lines( $lines ) {
		if ( ! is_array( $lines ) ) {
			return '';
		}

		// Drop "Managed by..." if present.
		if ( isset( $lines[0] ) && preg_match( '/^\s*#\s*Managed by\b/i', $lines[0] ) ) {
			array_shift( $lines );
		}
		// Drop "STATE sha256: ..." if present.
		if ( isset( $lines[0] ) && preg_match( '/^\s*#\s*STATE\s+sha256:/i', $lines[0] ) ) {
			array_shift( $lines );
		}
		// Optional single blank after header.
		if ( isset( $lines[0] ) && '' === trim( $lines[0] ) ) {
			array_shift( $lines );
		}

		$body = implode(
			"\n",
			array_map(
				static function ( $ln ) {
					return rtrim( (string) $ln, "\r\n" ); },
				$lines
			)
		);
		$body = Text::normalize_lf( $body, false );
		$body = rtrim( $body, "\n" );

		return hash( 'sha256', $body );
	}

	/**
	 * Local canonicalizer for hashing when Text::canonicalize_managed_body_for_hash() isn't available.
	 *
	 * @since 1.1.0
	 *
	 * @param string|string[] $body_or_lines Body string or lines array.
	 * @return string
	 */
	protected function canonicalize_body_for_hash_keep_markers( $body_or_lines ) {
		$lines = is_array( $body_or_lines ) ? $body_or_lines : explode( "\n", Text::normalize_lf( (string) $body_or_lines, false ) );
		if ( isset( $lines[0] ) && preg_match( '/^\s*#\s*Managed by\b/i', $lines[0] ) ) {
			array_shift( $lines );
		}
		if ( isset( $lines[0] ) && preg_match( '/^\s*#\s*STATE\s+sha256:/i', $lines[0] ) ) {
			array_shift( $lines );
		}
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
