---
name: wp-module-htaccess
title: Integration
description: How the module registers and integrates.
updated: 2026-12-18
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
- It waits up to 3 seconds in total for its locks (one budget shared by the pre-check read, the exclusive lock and, after an interrupted write, the backup read that resolves it). If the file is still locked after that, it skips the write and tries again on the next run. A rollback after a failed health check has its own 3-second budget (the lock is released for the loopback request, which can take longer than that); if it can't get the lock in time it reports that the rollback did not complete. If the filesystem doesn't support locking at all, it fails closed: it doesn't read or write the file without a lock, because a size or validation check alone can't catch a writer paused at a valid-looking point.
- Plugin code runs before the lock is taken: the request context, enabled fragments, each fragment's `patches()` and the validator's `nfd_htaccess_known_block_formats` filter are all resolved first, so a callback that touches `.htaccess` can't wait on our own lock. A read under a shared lock first checks whether anything would change, so a no-op run doesn't lock or rewrite the file.
- Before each in-place write it notes a hash of the new contents in `.htaccess.nfd-pending` (like the backup, Apache won't serve `.ht*` files) and removes the note once the file is in a known state. If a write is interrupted (process killed, or the write and its put-back both fail), the note stays and the module stops writing: it neither builds on nor backs up a file that could be a valid-looking partial one. It resumes once the file matches what was being written or is put back to the backup's contents; it never rewrites the file from the note. `wp newfold htaccess apply` reports this state. This covers an interrupted process. On PHP 8.1+ (which has `fsync()`) the steps are also synced to disk in order: the note before `.htaccess` is written, and the new `.htaccess` before the note is removed (if that sync fails the note stays until a later run finds the file matches and syncs it). If the note (or its folder) can't be synced, `.htaccess` isn't written and the note is put back as it was, so nothing is left claiming a write that never happened. The backup's rename isn't synced on its own: the note's folder sync, right after it, covers both. That covers a power loss as far as the filesystem and disks honour `fsync()` (on Linux; macOS's `fsync()` doesn't flush the disk's own cache, and Windows can't sync the folder). Older PHP can't sync files, so there a power loss is not covered.
- It writes in place (overwrite from the start, then trim to the new length), so the file keeps its inode, owner and permissions. A reader that doesn't lock the file (for example Apache) could see the file mid-write. Each write is a single short `fwrite`, so that window is small, and it's the same trade-off core makes.
- It does not write if the read is shorter than the file (a short read can stop on a valid boundary), if it came back empty while the file on disk is not empty, or if the current file fails whole-file validation (for example a file cut off in the middle of a block).
- It refreshes `.htaccess.nfd-backup` only from content that validates, and an empty `.htaccess` never replaces the backup. The backup is never more readable than `.htaccess`: its group and others' permissions are capped at the file's (its owner can always read and write it), set as its temporary file is created (through the umask, put back straight after), so its contents are never more readable, even for a moment. Before anything is written, the module checks that the new file isn't readable by more users than `.htaccess`. That can still happen in a folder another user owns, where `chmod()` isn't safe: a default ACL overrides the umask, and a threaded (ZTS) web server doesn't change the umask, which is process-wide. Then the backup isn't written and neither is `.htaccess`, with a reason (run it as the folder's owner). Write access from an ACL alone isn't refused. As root without the posix extension the backup stays root-owned, so with a `.htaccess` others can't read it is root-only too, and restores run as root refuse it (see below) until the site's user refreshes it.
- It never restores an empty or invalid backup, and it restores exactly the contents it validated, in place under the lock. The backup is read under a shared lock and must be read in full (a short read is treated as unreadable).
- Rollback after a failed health check puts back the exact pre-write contents it held in memory (even an empty file), not the shared backup file, which another request may have replaced. It only does so if the file still holds what this module just wrote, so a change another writer made in the meantime is kept.
- The daily scan restores the backup only when the file fails validation **and** the site is returning HTTP 5xx. A failed request to the site itself (blocked, SSL error) is not enough. An empty or missing file counts as failing validation: on cPanel hosts `.htaccess` can hold the PHP handler, so losing it can itself cause the 5xx, and restoring over an empty file loses nothing. To stop an emptied or deleted file from being restored, delete `.htaccess.nfd-backup` (or make an emptied file read-only, see below). Under the lock it restores only if the file still holds exactly the contents it checked, so any later change by another writer is kept. A flagged file on a working site is left alone, so a validator false positive can't roll a working file back to an older backup; the skipped restore is reported in the result (and shown by `wp newfold htaccess restore`, where `--force` restores an invalid file anyway).
- Restoring a missing `.htaccess` (`wp newfold htaccess restore` on a 5xx or with `--force`, or the daily scan on a 5xx) has to create it to lock it. If the restore then fails (for example the lock can't be taken), an empty `.htaccess` may be left behind rather than deleted (another writer may be waiting to write it); to Apache an empty file is the same as none.
- Files it creates while running as root (for example WP-CLI with `--allow-root`) belong to the folder owner, with the group a file they create there gets, so later updates by the site's own user can still open and replace them. They are created while acting as that user (PHP's posix extension; not in a threaded web server, where switching user would affect other requests, so they stay root's), never handed over with `chown` afterwards: that goes by path, and the site's user could swap in a link to another file in between. If that open fails, it is not retried as root. Because the backup is made as that user, a `.htaccess` they can't read (for example root-owned `0600`) is left alone when running as root, rather than copied where they could read it. This is judged from the file's mode bits (owner, group, others; for a group other than the user's primary one, both group and others must allow reading); ACLs aren't considered. Without the posix extension, or in a root-owned folder, they stay root-owned: the site user can still use the lock file and replace the backup and note, but not write a `.htaccess` root had to recreate, or read a backup or note root wrote with owner-only permissions. The backup and note are written under an unguessable temporary name, and nothing is written if that name turns out to be a symlink. They are created with their final permissions already set, through the umask (put back straight after), and also changed by path in a folder the process owns. A threaded (ZTS) web server doesn't change the umask, which is process-wide, as root or not. If it's also writing in a folder another user owns, where changing permissions by path isn't safe, a replaced note gets the process's default permissions, and a backup that would be more readable than `.htaccess` isn't written (see above). As root (or when PHP can't tell which user it runs as: no posix extension and no readable `/proc`, unless its new files go to the folder's own non-root owner; on such hardened hosts a web request may therefore refuse a symlinked `.htaccess` too), it doesn't read a backup or note that is a symlink, has another hard link, or that the site's user couldn't read themselves (it could be a file of root's they linked in; without the posix extension, root is found from `/proc`), and it doesn't follow a `.htaccess` that is a symlink or has another hard link: it neither backs up nor writes the other file, and reports that it should be run as the site's user. Other users follow a symlinked `.htaccess`, as WordPress core does. It refuses a symlink at the lock path, or a dangling one at `.htaccess` (checked before and after opening; PHP follows symlinks when opening, so a link swapped in at that exact moment may get an empty file created (as the folder's owner when root can act as that user, otherwise as root), but nothing is written to it). It never changes any file's owner. A lock file left by another user is still used (through a read-only handle), and a backup left by another user is replaced by rename, unless it has no write bits (for example `chmod 444`): then it is kept and the update stops with "Could not refresh the backup". A `.htaccess` owned by another user that this user can't write is left alone, as WordPress core leaves it: a root-owned `.htaccess` is a common way to stop the web user changing it. 1.1.0 replaced such a file by rename; to let the module update it again, give it back to the site user (`chown`).
- It leaves a read-only `.htaccess` (no write bits in its mode, for example `chmod 444`; an ACL that grants write access doesn't count) alone, on apply and restore, checking again once it holds the lock (in case the file was made read-only while it waited), even when PHP runs as root (for example WP-CLI with `--allow-root`, or cron in a container), where `is_writable()` alone would say yes.
- The module's own updates are serialized on `.htaccess.nfd-lock` (an empty lock file next to `.htaccess` that no other writer renames), so its backup and pending-write note stay consistent even if another writer replaces `.htaccess` between two updates.
- A write counts as done only if the file reads back exactly as intended; otherwise it puts the previous contents back and verifies them, keeping the pending-write note if it can't. `flock()` coordinates with writers that lock the file, but it can't stop a writer that replaces `.htaccess` with `rename()`: the module checks it still holds the live file after each read and before and after writing. A file replaced mid-read counts as a failed read, and a replacement during a write is reported as a failed write (their version stays live; the backup then holds the validated contents the module read before the write).
- If a write fails, it puts the previous contents back and says whether that worked; a rollback that can't be written, or that finds another writer's change, is reported as such. When it refuses to write, the reason is kept (`Updater::get_last_error()`), `wp newfold htaccess apply` / `remediate` print it (`restore` lists its own reasons as warnings in its table output), and the `newfold/htaccess/action/writeRefused` action fires with it once per refused attempt (after all locks are released), for logging or monitoring. That covers apply and restore alike, including a restore the daily scan skips, so an invalid file left in place is visible there too. One daily run can report the same invalid file more than once (each refused block update, and the skipped restore).

### Manual recovery

The automatic and CLI restores never replace a file that passes validation. If `.htaccess` validates but the site still returns a 5xx (for example a directive Apache rejects, or a cut that happens to land on a block boundary), restore by hand:

1. `wp newfold htaccess list_backups` to see the backup.
2. Compare it with the live file (`diff .htaccess .htaccess.nfd-backup`).
3. Pause anything else that writes `.htaccess` (for example a security or caching plugin, and this module: see [Turning the module off](#turning-the-module-off)), so nothing overwrites the restore or reads it half-written.
4. If the backup is the version you want, copy it over the live file. Where `flock` is available, copy under the same lock WordPress core and this module use:

   ```sh
   flock .htaccess -c 'cat .htaccess.nfd-backup > .htaccess'
   ```

   Otherwise `cp .htaccess.nfd-backup .htaccess`. Both write in place, so the file keeps its owner and permissions.
5. Check the site, then switch the paused writers back on.

If `.htaccess.nfd-pending` is present (an earlier write may not have finished), the module won't write until it's resolved: put the backup back as above, or, if the live file is correct, delete `.htaccess.nfd-pending`.

## Turning the module off

To stop the module from touching `.htaccess` at all, leaving the file exactly as it is, use either:

```php
define( 'NFD_HTACCESS_MANAGER_DISABLED', true ); // wp-config.php
```

```php
add_filter( 'newfold/htaccess/filter/managerEnabled', '__return_false' );
```

Both skip booting the manager: no admin, shutdown or cron writes and no deactivation clean-up. Set the constant in `wp-config.php`, or add the filter from a plugin, mu-plugin or the theme's `functions.php` (the module loader boots modules on `after_setup_theme`, after all of these have loaded). Setting `wp-module-htaccess` to `false` in the `newfold_active_modules` option has the same effect. The module loader saves that option at the end of every request, so change it with plugins skipped, or the loader writes the old value back:

```sh
wp option patch update newfold_active_modules wp-module-htaccess false --format=json --skip-plugins --skip-themes
```

A request already running when you change it can still write the old value back as it ends, so check it stuck a few seconds later:

```sh
wp option pluck newfold_active_modules wp-module-htaccess --format=json --skip-plugins --skip-themes
```

An `nfd_htaccess_daily_scan` event that was already scheduled stays in the cron list while the module is off, but nothing handles it, so it does nothing. Other modules can keep calling `Api::register()` while it's off; their fragments are kept in the `early_fragments` site option, one entry per fragment ID kept in place, so it doesn't grow and isn't rewritten when nothing changed, and they're applied if the module is switched back on.
