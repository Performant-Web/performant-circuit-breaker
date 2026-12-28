# Rollback

How to go back to an earlier version of Performant Circuit Breaker, what the plugin leaves on the site, and what turning it off stops. Each claim names the code that proves it.

## Stop blocking without removing the plugin

Tools → Circuit Breaker → Blocking, choose "Off: only watch", or run `wp circuit-breaker mode off`. Calls are still watched and listed, and from the next call on nothing is blocked. Host states are kept, not reset. (`src/Policy/Mode.php`, `update()`; `src/Request/Gate.php`; `src/Cli/Command.php`)

## Going back to the previous zip

- **0.1.0 is the first release.** There is no earlier zip, so undoing it means deactivating and deleting the plugin (see below).
- **A later release:** keep the previous version's zip before you update. To go back:
  1. Turn on "Keep the trip log when the plugin is deleted" if you want the logs kept (see below).
  2. Deactivate Performant Circuit Breaker.
  3. Plugins → Add New → Upload Plugin, upload the previous zip, choose "Replace current with uploaded", and activate.
- The release notes for a later version must say whether its database changes can be read by the version before it. This page is updated when that happens.

## Deactivating

Deactivating stops watching and blocking at once. It keeps your data.

- Watching and blocking stop, because the plugin's hooks are not loaded while it is inactive. (`src/Lifecycle.php`, `deactivate()`)
- Every host that is paused is released. Each release is recorded in the trip log as "released", and the trial locks are removed. (`src/Lifecycle.php`, `release()`)
- The early-loader file, `wp-content/mu-plugins/performant-circuit-breaker-loader.php`, stays in place but does nothing while the plugin is inactive. (`src/Loader/MuInstaller.php`, the file's contents)
- Nothing is scheduled, so there are no cron events to stop. (`grep` for `wp_schedule` finds none in `src/`.)

## What the plugin stores

Per site, on a network each site has its own copy.

| Where | What | Removed on delete |
| --- | --- | --- |
| Table `{prefix}perfbreaker_log` | The trip log: trips, trials, recoveries and releases. Up to 1,000 rows and 30 days. | Yes, unless "keep the trip log" is on |
| Table `{prefix}perfbreaker_requests` | The request log: one row per outside call (host, plugin, time, duration, result). Same limits. | Yes, unless "keep the trip log" is on |
| Option `perfbreaker_mode` | Blocking mode, chosen hosts, the shortened-timeout setting, and the plugin rules. | Yes |
| Option `perfbreaker_never_block` | Your never-block list, and the payment hosts you chose to unprotect. | Yes |
| Option `perfbreaker_hosts` | Each host's state, counts, last error and calling plugin. Autoloaded. | Yes |
| Option `perfbreaker_keep_data` | The "keep the trip log" setting. | Kept when the setting is on |
| Option `perfbreaker_db_version` | The schema version. | Kept when the setting is on |
| Options `perfbreaker_lock_<hash>` | Trial locks, held for 30 seconds at most. | Yes |
| Early-loader file | `wp-content/mu-plugins/performant-circuit-breaker-loader.php`, written only by the plugin. | Yes, if it carries the plugin's marker line, even when "keep" is on |

Not stored: transients, user meta, post meta and cron events. Lock entries in a persistent object cache expire after 30 seconds. (`src/Lifecycle.php`, `install()` and `remove_data()`; `src/State/Store.php`, `acquire_lock()`; `src/Loader/MuInstaller.php`, `is_ours()`)

## Deleting the plugin (uninstall)

Deleting the plugin runs `uninstall.php`.

- With "keep the trip log" off, it removes every `perfbreaker_*` option and transient on the site, drops both tables, and removes the early-loader file if it is ours. (`uninstall.php`, `src/Lifecycle.php`, `remove_data()`)
- With "keep the trip log" on, both tables and the two options `perfbreaker_keep_data` and `perfbreaker_db_version` are kept. The settings and host states are still removed, as the settings screen says. The early-loader file is still removed. (`src/Lifecycle.php`, `remove_data()`; `src/Admin/SettingsForm.php`)
- On a network, the data is removed on every site, and the early-loader file is removed once for the network. A deleted site's tables are dropped with it. (`src/Lifecycle.php`, `uninstall()` and `drop_tables()`)

## If something goes wrong

- Calls are being blocked when they should not be: set the mode to off (above). Then check the never-block list.
- The plugin itself breaks a page: deactivate it. Deactivating is the fastest stop, and it keeps the data.
- Data is in the way of a fresh start: deactivate, delete with "keep the trip log" off, and install again.
