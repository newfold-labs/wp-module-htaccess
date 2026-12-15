---
name: wp-module-htaccess
title: Integration
description: How the module registers and integrates.
updated: 2026-12-15
---

# Integration

The module registers with the Newfold Module Loader via bootstrap.php. Other modules (e.g. wp-module-performance) use its API to register .htaccess fragments. The host plugin typically depends on it when using performance or other modules that need .htaccess rules.

## Third-party block formats

Before writing, the validator checks that BEGIN/END markers balance. Some plugins open their block without `# BEGIN`. These are accepted when listed in `Validator::KNOWN_BLOCK_FORMATS` (opening comment text => END label). It ships with Wordfence (`# Wordfence WAF` ... `# END Wordfence WAF`).

Use the `nfd_htaccess_known_block_formats` filter to change the list. The array you return replaces the defaults, so add to `$formats` rather than returning a new array. An empty array turns the list off, and anything other than an array falls back to the defaults. Matching is exact and case-sensitive.

```php
add_filter( 'nfd_htaccess_known_block_formats', function ( $formats ) {
	$formats['Acme Rules'] = 'Acme Rules'; // "# Acme Rules" ... "# END Acme Rules"
	return $formats;
} );
```

## Safe writes

The module only writes `.htaccess` when it is safe to:

- It holds an exclusive lock on `.htaccess` from the read until the write is done, the same way WordPress core's `insert_with_markers()` does. Writers that also lock the file (core, plugins using `file_put_contents( ..., LOCK_EX )`) wait for it, so it never reads their half-written file or overwrites their change with an older copy.
- It waits up to 3 seconds for the lock. If the lock is still held after that, it skips the write and tries again on the next run. If the filesystem doesn't support locking at all, it carries on without the lock and relies on the validation checks below.
- Plugin fragments and the request context are worked out before the lock is taken, and an unlocked read first checks whether anything would change, so a no-op run doesn't lock or rewrite the file.
- It writes in place (overwrite from the start, then trim to the new length), so the file keeps its inode, owner and permissions. A reader that doesn't lock the file (for example Apache) could see the file mid-write. Each write is a single short `fwrite`, so that window is small, and it's the same trade-off core makes.
- It does not write if the read came back empty while the file on disk is not empty, or if the current file fails whole-file validation (for example a file cut off in the middle of a block).
- It refreshes `.htaccess.nfd-backup` only from content that validates, and an empty `.htaccess` never replaces the backup.
- It never restores an empty or invalid backup, and it restores exactly the contents it validated, in place under the lock.
- Rollback after a failed health check only restores if the file still holds what this module just wrote, so a change another writer made in the meantime is kept.
- The daily scan restores the backup only when the file fails validation **and** the site is returning HTTP 5xx. A failed request to the site itself (blocked, SSL error) is not enough. It re-checks the file under the lock before it writes. A flagged file on a working site is left alone, so a validator false positive can't roll a working file back to an older backup.
- It leaves a read-only `.htaccess` (for example `chmod 444`) alone.

## Turning the module off

To stop the module from touching `.htaccess` at all, leaving the file exactly as it is, use either:

```php
define( 'NFD_HTACCESS_MANAGER_DISABLED', true ); // wp-config.php
```

```php
add_filter( 'newfold/htaccess/filter/managerEnabled', '__return_false' );
```

Both skip booting the manager: no admin, shutdown or cron writes and no deactivation clean-up. Set the constant in `wp-config.php`, or add the filter from a plugin or mu-plugin. Don't add it from a theme, because themes load after the module has booted. Setting `wp-module-htaccess` to `false` in the `newfold_active_modules` option has the same effect.

An `nfd_htaccess_daily_scan` event that was already scheduled stays in the cron list while the module is off, but nothing handles it, so it does nothing.
