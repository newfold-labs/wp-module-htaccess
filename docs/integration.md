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

- It holds an exclusive lock on `.htaccess` from the read until the write is done and updates the file in place, the same way WordPress core's `insert_with_markers()` does. Writers that also lock the file (core, plugins using `file_put_contents( ..., LOCK_EX )`) wait for it, so it never reads their half-written file or overwrites their change with an older copy. If the lock can't be taken, it doesn't write.
- It does not write if the read came back empty while the file on disk is not empty, or if the current file fails whole-file validation (for example a file cut off in the middle of a block).
- It refreshes `.htaccess.nfd-backup` only from content that validates, and an empty `.htaccess` never replaces the backup.
- It never restores an empty or invalid backup (rollback after a failed write, and the daily scan), and it restores exactly the contents it validated, in place under the lock.
- It leaves a read-only `.htaccess` (for example `chmod 444`) alone.

## Turning the module off

To stop the module from touching `.htaccess` at all, leaving the file exactly as it is, use either:

```php
define( 'NFD_HTACCESS_MANAGER_DISABLED', true ); // wp-config.php
```

```php
add_filter( 'newfold/htaccess/filter/managerEnabled', '__return_false' );
```

Both skip booting the manager: no admin, shutdown or cron writes and no deactivation clean-up. Setting `wp-module-htaccess` to `false` in the `newfold_active_modules` option has the same effect.
