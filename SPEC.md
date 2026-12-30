# SPEC: Performant Circuit Breaker

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-circuit-breaker` (free on WordPress.org: not confirmed, the plugin URL redirected to search when checked 2026-12-24; recheck before submission) |
| Status | approved 2026-12-24 |
| Category | site-health-performance |
| Last updated | 2026-12-28 (release gate: readme text, rollback note, both log tables at install) |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-circuit-breaker.md` (figures of 2026-12-24) |
| Prefix | `perfbreaker_` (options, hooks, tables); namespace `Performant\CircuitBreaker`; REST `performant-circuit-breaker/v1`; CLI `wp circuit-breaker` |

## 1. One-liner

When a service your site calls is slow or down, stop calling it for a while, fail fast, then retry. Watches first; blocks only when you say so.

(143 characters, within WordPress.org's 150-character limit for the short description. Every copy of this sentence matches it: README.md, readme.txt, composer.json, package.json, the plugin header. The repo About text in `.github/repo-meta.json` is applied by hand at the release gate.)

## 2. The problem and who has it

A plugin calls a licence server or an API. The host is slow or down. Every page or wp-admin screen that makes the call waits for the timeout (core's default is 5 seconds), again and again. The owner sees a slow dashboard and does not know which host or which plugin is the cause.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner or admin | Find which outside host is hanging the site, and stop it hurting every request | The slow screen gets fast; nothing important stops working; they can see what happened |
| Developer or agency | Protect client sites from a vendor's outage without writing a filter per host | Safe defaults; per-host control; WP-CLI |

## 3. Evidence: the pains we fix

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | A licence or API host that is down hangs wp-admin: "cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received" | [support thread, 2023](https://wordpress.org/support/topic/license-server-api-call-is-timing-out/) | After repeated failures the host's calls fail at once (F3) |
| P2 | The Events and News widget: "RSS Error: WP HTTP Error: cURL error 28: Resolving timed out after 10030 milliseconds" | WordPress.org forum threads, 2026-12-24 (research file lists them) | Same; the screen names the host and the plugin (F5) |
| P3 | The only fix is a hand-written filter for one slow host, after the damage | [write-up](https://www.kevinleary.net/blog/most-common-cause-slow-wordpress-admin) | The breaker finds and handles it by itself (F2, F3) |
| P4 | Core HTTP calls block, default timeout 5 seconds | [Delicious Brains](https://deliciousbrains.com/api-bottlenecks-in-wordpress/); core tickets [#27776](https://core.trac.wordpress.org/ticket/27776), [#63547](https://core.trac.wordpress.org/ticket/63547) | Fail fast (F3), one trial call to recover (F4) |

Not found: any thread asking for a "breaker". The pain is shown; a request for this tool is not.

## 4. Competitors and our angle

Public facts from each plugin's own page, read 2026-12-24.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [HTTP Requests Manager](https://wordpress.org/plugins/http-requests-manager/) | 1,000+ | 2026-12-04 | 5.0 (8) | Logs requests with time; "Smart block" with a 2 s timeout, 3 requests per page, block after 3 s of page time; rules by domain or plugin | Fixed per-page numbers; no memory between pages of which host failed; no retry |
| [ReqLock](https://wordpress.org/plugins/reqlock/) | 30+ | 2026-06-08 | none | One switch makes outside calls fail; allow-list; detected hosts | A manual switch, not a response to failures |
| [NetShield, Request Blocker](https://wordpress.org/plugins/netshield-blocker/) | 0+ | 2026-05-11 | none | Scans 27 common hosts and blocks unreachable ones | One-time scan of fixed hosts; no live measurement; no retry |
| [BlackSwan, Block External Request](https://wordpress.org/plugins/blackswan-block-external-request/) | 40+ | 2026-04-13 | 5.0 (1) | Block or allow-list | Manual |
| [API Request Monitor](https://wordpress.org/plugins/kaiizen-api-request-monitor/) | 10+ | 2026-12-09 | 5.0 (1) | Logs outgoing calls and times | Observes only |

Core's `WP_HTTP_BLOCK_EXTERNAL` and `WP_ACCESSIBLE_HOSTS` constants block all, or all but a list, with no failure logic. Two other plugins named "circuit breaker" count PHP fatal errors and deactivate plugins; they do not touch HTTP.

**Our angle in one sentence:** it remembers, per host, which outside service failed, stops calling it for a while, and tries it again by itself, and by default it only watches.

**Parity with the closest competitor's free version** (HTTP Requests Manager, read 2026-12-24):

| Their free version | Ours (v0.1 / later / not doing) | Where |
| --- | --- | --- |
| Log requests with host, time, calling plugin | v0.1 | F1, F5 |
| Per-request timeout lowered (2 s) | later (only for a trial call in v0.1) | F4 |
| Cap of requests per page | not doing: a per-page count is not failure memory | §7 |
| Block after page time passes 3 s | not doing, same reason | §7 |
| Block or allow by domain | v0.1: the owner's never-block list and per-host block | F2, F6 |
| Block or allow by plugin | later | §7 |
| Block all but wordpress.org | not doing: core's `WP_ACCESSIBLE_HOSTS` does it | §7 |
| Must-use loader to catch early calls | v0.1 | F7 |
| Per-request timeout lowered for a failing host (the row "Per-request timeout lowered (2 s)" above, now written) | v0.2 | F13 |
| Block or allow by plugin (the row "Block or allow by plugin" above, now written) | v0.2 | F14 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | circuit breaker |
| Tags (up to 5) | circuit breaker, http requests, timeout, external requests, performance |
| Other phrases for the readme | "cURL error 28", "operation timed out", slow wp-admin, license server down, fail fast |

How these were chosen: from the error texts in §3 and the competitors' tags. No keyword volume data was available; the head phrase "circuit breaker" also finds two unrelated plugins about PHP fatals, so the readme says "for outside HTTP calls" in its first line.

## 6. Must never

1. **Never make things worse.** A fresh install only watches and reports. It blocks nothing until the owner switches blocking on (F2).
2. **Never block WordPress.org** (`api.wordpress.org`, `downloads.wordpress.org`, `wordpress.org`), so updates and the plugin directory keep working, even with blocking on for everything.
3. **Never block the site's own address** (loopback, WP-Cron spawn, REST loopback, Site Health tests).
4. **Never block a host on the owner's never-block list.**
5. **Never block a payment gateway host by default** (the shipped list in §9). The owner may remove one deliberately.
6. **Never send anything off the site.** No telemetry. Stored and shown: host names and counts only. Never a full URL, path, query string, header, body or key.
7. **Never fail silently.** A blocked call returns a `WP_Error` with a clear message that names the host and says when the next trial is (STANDARDS N10).
8. **Never add a query or any work on a page that makes no outside call** (F8).
9. **Never let a trial call hang:** it uses a short timeout (§9).
10. **Never count a reachable host as failed** for an HTTP 4xx answer, or a 5xx answer other than 502, 503, 504 (those mean the host answered).
11. **Never edit other plugins** or their settings (STANDARDS N9). Blocking happens only through the documented `pre_http_request` filter.

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| Watch every call made through the WordPress HTTP API, per host | yes |
| Trip per host on repeated failures or timeouts in a window (F3) | yes |
| Blocking: off, all hosts, or chosen hosts | yes (default off) |
| Pause, then one trial call to recover (F4) | yes |
| Never-block list: the owner's, plus the built-in WordPress.org, own-site and payment lists | yes |
| Screen: host, state, last error, calling plugin, "Try now" | yes |
| WP-CLI: `wp circuit-breaker list`, `try`, `reset`, `mode` | yes |
| Must-use loader (owner action) so early calls are seen | yes |
| Own failure log with retention and cap | yes |
| Copy diagnostics (CORE C8) | yes |

| Capability | In v0.2 |
| --- | --- |
| Outbound request log: one row per outside call, host and counts only (F12) | yes |
| Shorter timeout for a host that has started failing, off by default (F13) | yes |
| Rules per calling plugin: never block its calls, or pause its calls to a failing host (F14) | yes |

**Not doing (v1), and why:**
- Calls not made through the WordPress HTTP API: raw cURL, SDKs with their own client, `file_get_contents`, calls from the browser. The plugin cannot see them; the screen says so (F9).
- Per-page request caps or page-time limits: they are not failure memory.
- Fake responses: a blocked call returns an error, never invented data.
- Alerts (email or chat when a host trips): not in free. A Pro candidate, built in the Pro repo; free sends no email and makes no outside call (§6 rule 6, §13). Decided 2026-12-30 (issue #125).
- Shared state across servers: not in free. A Pro candidate. Servers that share one database already share the state (§9); only setups with separate databases need more. Decided 2026-12-30 (issue #125).
- Network-wide state on multisite (one host's trip applying to every site): not in free. State stays per site (§11). Revisit after feedback from the first users. Decided 2026-12-30 (issue #125).
- DNS or TLS problems outside PHP.

## 8. User flows and acceptance criteria

1. **F1. Watch (default).** Install → use the site → open the screen.
   - [ ] Given a fresh install, when a plugin calls `https://api.example.test/x`, then the screen lists host `api.example.test` with state "Watching" and the call is not blocked.
   - [ ] Given a call to `https://api.example.test/x?key=SECRET`, then nothing stored or shown contains `SECRET` or `/x`.
   - [ ] Given a call that is a loopback request, then it is not listed as a host to act on.
2. **F2. Switch blocking on.** Settings → mode "Block failing hosts: all" or "chosen hosts".
   - [ ] Given mode off, when a host reaches the trip rule, then it shows "Would be paused" and calls still go through.
   - [ ] Given mode "all", when a host trips, then calls to it are paused (F3).
   - [ ] Given mode "chosen hosts" and host B not chosen, when B trips, then B shows "Would be paused" and is not blocked.
3. **F3. A dead host trips.** Mode on; host unreachable.
   - [ ] Given 5 failures (timeout, connection error, DNS error, HTTP 502, 503 or 504) within 60 seconds for one host, when the fifth is counted, then the host's state is Open.
   - [ ] Given state Open, when any code calls that host, then `pre_http_request` returns a `WP_Error` (code `perfbreaker_open`) at once, without a network call, and its message names the host and the minutes until the next trial.
   - [ ] Given 4 failures in the window then a success, then the count resets and the host stays Closed.
   - [ ] Given a 404 or 401 answer five times, then the host stays Closed.
4. **F4. Recovery.**
   - [ ] Given state Open for 5 minutes, when the next call to the host arrives, then exactly one call goes through, with a timeout of 3 seconds at most (state Trial); other calls meanwhile still fail at once.
   - [ ] Given the trial succeeds, then the state is Closed and the failure count is zero.
   - [ ] Given the trial fails, then the state is Open again and the pause doubles, up to 60 minutes.
   - [ ] Given two requests arrive together while Open and due, then only one becomes the trial (a lock, not two trials).
5. **F5. Read the screen.** Tools → Circuit Breaker.
   - [ ] Given hosts in several states, then each row shows host, state, last error text, when, the calling plugin (from the call's file path; "unknown" when it can't be told), and "Try now".
   - [ ] Given the owner presses "Try now" on an Open host, then one call is made and the row updates; with no capability `manage_options` the request is refused.
   - [ ] Given no calls recorded, then an empty state says what is watched and what is not.
6. **F6. Never-block host.**
   - [ ] Given `licence.example.test` is on the owner's never-block list, when it fails 50 times, then calls to it still go through and its row says "Never blocked".
   - [ ] Given `api.wordpress.org` fails repeatedly with mode "all", then its calls still go through.
   - [ ] Given a request to the site's own address fails repeatedly, then it is never blocked.
   - [ ] Given a payment host from the shipped list fails repeatedly with mode "all", then it is never blocked; given the owner removes it from the protected list, then it can trip.
7. **F7. Must-use loader.** Owner presses "Install early loader".
   - [ ] Given the owner presses it, then one file is written to `mu-plugins`, and "Remove" deletes it; given the folder is not writable, the screen says so and shows the file's contents to place by hand.
   - [ ] Given uninstall, then the file is removed if we wrote it.
8. **F8. No cost without a call.**
   - [ ] Given a front-end page that makes no outside call, then it adds 0 queries and 0 bytes of our output (§10).
   - [ ] Given a call whose host is Closed and healthy, then the call adds 0 queries (state read from a cached copy), and recording happens once at shutdown.
9. **F9. What it can't see.**
   - [ ] Given the screen, then a notice states: calls made with raw cURL, SDKs with their own client, or the browser are not seen.
10. **F10. WP-CLI.**
   - [ ] Given `wp circuit-breaker list`, then it prints the same hosts and states as the screen, with `--format=json`.
   - [ ] Given `wp circuit-breaker try <host>` or `reset <host>` or `mode <off|all|chosen>`, then it does what the screen does.
11. **F11. A drill.** With a test filter that makes a host fail, then recover.
   - [ ] Given the host fails and later recovers, then the log shows tripped, trial, closed, in order.
12. **F12. Request log (v0.2).** Tools → Circuit Breaker → tab "Request log". Lists outside calls, not their content.
   - [ ] Given a plugin calls `https://api.example.test/x?key=SECRET`, then the tab shows one row: host `api.example.test`, calling plugin (as F5), time, duration in milliseconds, and the result (HTTP status code, or timeout, connection, DNS or TLS). Nothing stored or shown contains `SECRET` or `/x`.
   - [ ] Given a call blocked by an Open host, then its row's result says "Blocked, no network call" and its duration is shown as "–".
   - [ ] Given a request that makes no outside call, then it writes no row (F8).
   - [ ] Given a request that makes three outside calls, then three rows are written together in one batch at shutdown.
   - [ ] Given rows older than the day limit or beyond the row limit (the trip log's limits, §9), then the oldest rows are removed.
   - [ ] Given no calls recorded yet, then the empty state says that outside calls made through the WordPress HTTP API are listed from now on, and the F9 notice is shown.
   - [ ] Given the log table cannot be read, then the tab shows an error notice that names the table; it never shows an empty table in its place.
   - [ ] Given a user without `manage_options`, then the tab and its REST data are refused, as in F5.
13. **F13. Shorter timeout for a failing host (v0.2).** Screen → Settings → "Shorten the timeout for a host that is starting to fail" (off by default).
   - [ ] Given the setting is off, or the mode is "off", then no call's timeout is changed, ever (§6 rule 1).
   - [ ] Given the setting is on, mode "all", and a host with 2 failures in the window (not yet Open), when code calls it with a 30 s timeout, then the call goes out with a 2 s timeout, and the row says "Timeout shortened".
   - [ ] Given the same host and a call that asks for 1 s, then the timeout stays 1 s: the limit only lowers, never raises.
   - [ ] Given a host with no failures in the window, a host on any never-block list (the owner's, WordPress.org, the site's own address, a payment host), a trial call, or a streamed download (`stream` set), then its timeout is never changed.
   - [ ] Given mode "chosen hosts" and the failing host not chosen, then its timeout is not changed and its row shows "Would be paused".
   - [ ] Given a shortened call times out, then it counts as a failure like any timeout and its logged error says the shortened limit was used (F12 shows the result "Timeout, shortened"); given it succeeds, then the count resets as in F3.
   - [ ] Given a value outside 1–10 seconds is saved, then the save is refused with a message that names the allowed range; nothing is saved.
   - [ ] Given a user without `manage_options` posts the setting, then the route refuses it.
14. **F14. Rules per calling plugin (v0.2).** Screen → panel "Plugin rules": a list of the plugins seen making outside calls (the folder names F5 already shows), each with a choice: "No rule" (default), "Never block its calls", or "Pause its calls to a failing host".
   - [ ] Given plugin `license-plugin` is set to "Never block its calls" and a host it calls is Open, when it calls that host, then the call goes through; given another plugin calls the same host, then that call is paused as before.
   - [ ] Given plugin `chatty-plugin` is set to "Pause its calls to a failing host", mode "chosen hosts", and a failing host that is not chosen, then `chatty-plugin`'s calls to it are paused, other plugins' calls to it are not, and the paused call's `WP_Error` message names the host, the plugin and the minutes until the next trial.
   - [ ] Given mode "off", then no plugin rule blocks anything: "Pause" rules show "Would be paused".
   - [ ] Given a plugin set to "Pause" calls WordPress.org, the site's own address, a host on the owner's never-block list or a payment host, then the call goes through: the built-in lists and the owner's host list win over any plugin rule (§6 rules 2 to 5).
   - [ ] Given the plugin cannot be told from the call stack ("unknown"), then no plugin rule applies to the call.
   - [ ] Given no plugin has made an outside call yet, then the panel's empty state says plugins appear here after their first outside call; given a rule names a plugin no longer seen, then the rule is kept and shown as "Not seen lately", with a "Remove rule" button.
   - [ ] Given a saved rule list that fails validation (an unknown choice, a folder name with a path), then nothing is saved and the panel shows the error; given a user without `manage_options`, then the panel and its REST route are refused.

## 9. Design

**Components** (CORE: C1 Bootstrap, C2 Settings, C3 Admin UI kit, C4 REST base, C6 Event log, C8 Copy diagnostics, C12 Lifecycle, C13 Privacy helpers are used, not listed again):

| # | Component | Responsibility | Depends on |
| --- | --- | --- | --- |
| 1 | `Request\Gate` | `pre_http_request`: decide pass, block or trial; `mark_trial()` lets an owner's Try now through an open host | Policy, State |
| 2 | `Request\Observer` | `http_api_debug`: measure and classify the result | Classifier, Recorder |
| 3 | `Request\Classifier` | failure, success or ignore (§6 rule 10); timeouts | none |
| 4 | `Host\Normaliser` | host name only (lower-case, no port, no path or query) | none |
| 5 | `Policy\NeverBlock` | WordPress.org, own site, payment list, owner's list | Settings |
| 6 | `Policy\Mode` | off, all, chosen hosts | Settings |
| 7 | `State\Store` | per-host state (§ below), shared lock for the trial | WordPress options |
| 8 | `State\Recorder` | buffers counts in memory, writes once at shutdown | Store |
| 9 | `Caller\Resolver` | which plugin made the call, from the call stack file path | none |
| 10 | `Admin\HostsScreen` | table of hosts, "Try now", mode, never-block list | Store, Mode |
| 11 | `Cli\Command` | `wp circuit-breaker` | Store |
| 12 | `Loader\MuInstaller` | writes or removes the early-loader file | none |
| 13 | `Log\Trips` | trip, trial and recovery events with retention | C6 |
| 14 | `Log\Requests` (v0.2) | one row per outside call (host, plugin, time, duration, result), buffered and written in one batch at shutdown; prunes with the trip log's limits; no URL, path, query or body | C6, Recorder |
| 15 | `Admin\RequestLogTab` (v0.2) | the "Request log" tab on the Circuit Breaker screen: paged list, 50 rows a page, empty, error and permission states | Requests, C3 |
| 16 | `Rest\Routes` | the REST routes: `try`, `reset` (409 while a trial holds the host's lock, else closes it), `settings` (validates everything before saving; returns the save error); one host-row shape | Store, Mode, NeverBlock, Probe, HostRow |
| 17 | `Request\Probe` | "Try now": one HEAD over HTTPS to a known host, trial timeout, under the trial lock; an open host fires `trial` before the call, as Gate does | Store, Gate, Classifier |
| 18 | `Admin\HostRow` | one row shape and its `status` values `never_blocked`, `watching`, `paused`, `would_pause`, shared by the screen, REST and WP-CLI | Policy |
| 19 | `Request\TimeoutLimiter` (v0.2) | `http_request_args` at a late priority: lowers a call's `timeout` for a host that has started failing (F13); never raises it, never touches a trial, a streamed download or a never-block host; reads state from the autoloaded option, 0 queries | Policy, State |
| 20 | `Policy\PluginRules` (v0.2) | the owner's per-plugin choices (F14) and their place in the order of precedence: built-in lists, then the owner's host list, then "Never block its calls", then "Pause its calls", then mode; asks `Caller\Resolver` only for a call to a host that is not Closed | Settings, Resolver |
| 21 | `Admin\PluginRulesPanel` (v0.2) | the "Plugin rules" panel and the F13 setting on the Circuit Breaker screen; empty, error and permission states; saved through `POST /settings` | PluginRules, C3 |

**Defaults** (proposed, not measured; every one is a setting or filter, and §12 tests them with a failing and a flaky test host):

| Value | Default | Reason |
| --- | --- | --- |
| Failures to trip | 5 in 60 seconds | One or two failures are normal on a busy host; five in a minute is a pattern. Marked a default; no data yet |
| What counts as failure | transport error (timeout, connect, DNS, TLS), HTTP 502/503/504, or answer slower than the call's own timeout | Excludes 4xx and other 5xx, which show the host is alive |
| First pause | 5 minutes | Long enough to spare pages, short enough that a recovery is noticed the same hour |
| Pause after a failed trial | doubles, up to 60 minutes | Stops hammering a host that stays down |
| Trial timeout | 3 seconds | One trial cannot hang a page |
| Log | 30 days, 1,000 rows | STANDARDS N8 |
| Shortened timeout, v0.2 (F13) | off; 2 seconds once a host has 2 failures in the window; allowed 1 to 10 seconds | 2 s is the figure the closest competitor uses (§4); "2 failures" is half way to a trip. Proposed, not measured; `perfbreaker_thresholds` gains `lowered_timeout` and `lower_after` |
| Plugin rules, v0.2 (F14) | none: every plugin "No rule" | A fresh install changes nothing (§6 rule 1) |

**Payment hosts never blocked by default.** The shipped list (`NeverBlock::PAYMENT_HOSTS`) covers the gateways below, read from each gateway's own documentation on the date shown. Matching includes subdomains, so each host is listed as written.

| Gateway | Hosts (live and sandbox) | Where documented | Read on |
| --- | --- | --- | --- |
| WooPayments | none | woocommerce.com/document/woopayments/ | not read: the documentation names no server API host |
| Stripe | `api.stripe.com` (live and sandbox; the key decides) | docs.stripe.com/api, "Base URL" | 2026-12-27 |
| PayPal | `api-m.paypal.com`; sandbox `api-m.sandbox.paypal.com` | developer.paypal.com/api/rest/ | 2026-12-27 |
| Square | `connect.squareup.com`; sandbox `connect.squareupsandbox.com` | developer.squareup.com/docs | 2026-12-27 |
| Authorize.net | `api.authorize.net`; sandbox `apitest.authorize.net` | developer.authorize.net/api/reference/ | 2026-12-27 |
| Amazon Pay | `pay-api.amazon.com` (US), `pay-api.amazon.eu` (EU/UK), `pay-api.amazon.jp` (JP); sandbox shares the host | developer.amazon.com/docs/amazon-pay/ | 2026-12-27 |
| Klarna | `api.klarna.com`, `api-na.klarna.com`, `api-oc.klarna.com`; playground `api.playground.klarna.com`, `api-na.playground.klarna.com`, `api-oc.playground.klarna.com` | docs.klarna.com/api-reference/api-urls | 2026-12-27 |
| Mollie | `api.mollie.com` (the key decides test or live) | docs.mollie.com | 2026-12-27 |
| Braintree | `api.braintreegateway.com`, `payments.braintree-api.com`; sandbox `api.sandbox.braintreegateway.com`, `payments.sandbox.braintree-api.com` | developer.paypal.com/braintree/docs | 2026-12-27 |

The list is a filter (`perfbreaker_protected_hosts`), so a gateway can be added.

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Mode (off, all, chosen) and chosen hosts | option, autoload off | off | yes |
| Owner's never-block list | option, autoload off | empty | yes |
| Per-host state (state, counts, last error text, next trial time, calling plugin) | one option holding all hosts, autoload **yes**, capped at 200 hosts (oldest idle dropped) | none | yes |
| Trial lock | `wp_cache_add` key `lock_<md5 of host>` in group `perfbreaker` with a persistent object cache, else option `perfbreaker_lock_<md5 of host>` (autoload off), taken with `add_option`; an expired one is taken over by a conditional update; expires in 30 seconds | none | yes |
| Trip log | custom table via C6, 1,000 rows, 30 days | none | yes, unless "keep data" |
| Request log (v0.2) | custom table `{prefix}perfbreaker_requests` via C6, same limits as the trip log (`perfbreaker_log_limits`); created at install, and by the schema upgrade to version 2 (§14) | none | yes, unless "keep data" (kept with the trip log) |
| Schema version (`perfbreaker_db_version`) | option, autoload yes | set at install | yes, unless "keep data" (kept with the log so a reinstall can migrate it) |
| "Keep data" (`perfbreaker_keep_data`, `'1'` or absent; the "Keep the trip log when the plugin is deleted" checkbox in the screen's Settings, saved through `POST /settings` `keep_data`) | option, autoload off | off | yes, unless "keep data" |
| Early-loader file | `mu-plugins/performant-circuit-breaker-loader.php` | not written | yes, if we wrote it |
| Shortened-timeout setting and plugin rules (v0.2) | new keys inside the existing mode-and-chosen-hosts option (no new option, so uninstall is unchanged); plugin folder names only | off, no rules | yes (with that option) |

State is an option, not a transient or object-cache entry, so it survives without a persistent object cache. The option is autoloaded so a page that makes an outside call reads state in the same query WordPress already runs (0 added queries). It is written once at shutdown, and only when something changed.

- **Hooks:** `pre_http_request` (priority 1), `http_api_debug`, `shutdown`; filters `perfbreaker_protected_hosts`, `perfbreaker_thresholds`, `perfbreaker_log_limits` (`days` 1–365, default 30; `rows` 100–10,000, default 1,000).
- **Hooks, v0.2:** `http_request_args` (late priority, F13 only); the plugin-rule check runs inside the existing `pre_http_request` Gate, no new hook. A filter `perfbreaker_plugin_rules` lets code set or read the rules.
- **REST:** `POST /performant-circuit-breaker/v1/hosts/<host>/try` and `/reset`, `POST /settings`; capability `manage_options`, nonce, schema-validated; host sanitised by Normaliser.
- **Admin UI:** one submenu under Tools; native list table; empty, loading and error states; a plain notice "Calls made with raw cURL, SDKs with their own client, or from the browser are not seen"; each row's cause and fix with a link to the matching guide on performantweb.com.

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Request/Gate` | F2, F3, F4, F6 | none (any request); tests as administrator |
| `src/Request/Observer`, `Classifier` | F1, F3 | any |
| `src/Host/Normaliser` | F1, F5 | any |
| `src/Policy/*` | F2, F6 | administrator |
| `src/State/*` | F3, F4, F8 | any |
| `src/Caller/Resolver` | F5 | administrator |
| `src/Admin/HostsScreen` | F2, F5, F6, F9 | administrator |
| `src/Cli/Command` | F10 | WP-CLI |
| `src/Rest/Routes` | F5, F10 | administrator |
| `src/Request/Probe` | F4, F5 | administrator |
| `src/Admin/HostRow` | F5, F10 | administrator |
| `src/Loader/MuInstaller` | F7 | administrator |
| `src/Log/Trips` | F4, F11 | administrator |
| `src/Log/Requests`, `src/Admin/RequestLogTab` (v0.2) | F12 | administrator |
| `src/Request/TimeoutLimiter` (v0.2) | F13 | any request; settings as administrator |
| `src/Policy/PluginRules`, `src/Admin/PluginRulesPanel` (v0.2) | F14 | administrator |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page that makes no outside call (active vs inactive) | +0 queries, 0 bytes of our code output (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| A request that makes an outside call | +0 queries to read state; at most 1 write at shutdown, and only if a count changed; gate adds under 1 ms of PHP per call (recorded nightly, not a PR gate) | a test counting queries on that request |
| A blocked call | returns without a network call: 0 network requests | a test with a request logger |
| Our admin screen | at most 6 queries on a fixture of 200 hosts | query count in a test |
| Request log, v0.2 (F12): a request with no outside call | +0 queries, 0 rows written | a test with a query counter |
| Request log, v0.2: a request that makes outside calls | at most one batched INSERT at shutdown, in addition to the state write above; no read of the log on the front end | a test counting queries on that request |
| Request log tab, v0.2 | at most 6 queries on a fixture of 1,000 rows (paged, 50 rows a page) | query count in a test |
| Shortened timeout, v0.2 (F13) | +0 queries on any call; no work on a page with no outside call; under 0.2 ms of PHP per call (recorded nightly, not a PR gate) | a test with a query counter |
| Plugin rules, v0.2 (F14) | +0 queries on any call; the stack walk runs only for a call to a host that is not Closed, never for a call to a healthy host or on a page with no outside call; the panel makes at most 6 queries on a fixture of 200 hosts | query count in a test |
| Background work | none; no cron events | leftover scan |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix.
- Runs alongside: HTTP Requests Manager, ReqLock, NetShield and BlackSwan also use `pre_http_request`; the screen warns when one is active, since two blockers can hide each other's results. Other plugins that return their own `pre_http_request` answer earlier win; we see only calls that reach our priority.
- Caching and security plugins: no page output, so no conflict expected.
- Multisite: per-site state and settings, each site's own screen; network-wide state is not in free (§7, decided 2026-12-30). Network activation creates the log table per site (STANDARDS §5.5).
- Block editor, shortcodes, widgets: none used.
- WooCommerce: no dependency; HPOS and block checkout declared compatible (no order data touched). The payment list in §9 protects checkout.

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F3 | PHPUnit, `GateTest` with stubbed `pre_http_request` returning timeouts | 5 failures open the host; 6th call returns `perfbreaker_open` with no network call |
| F3 | PHPUnit, `ClassifierTest` | 404, 401, 500 are ignored; 502, 503, 504 and transport errors count |
| P4, F4 | PHPUnit, `RecoveryTest` | one trial after the pause; success closes; failure doubles pause to the cap; two simultaneous requests give one trial |
| F1, §6.6 | PHPUnit, `NormaliserTest` and a store dump | the stored option and log contain no path, query or key |
| F2 | PHPUnit, `ModeTest` | off and non-chosen hosts are never blocked |
| F6 | PHPUnit, `NeverBlockTest` | WordPress.org, own site, the owner's list and each payment host pass with mode all |
| F5 | Playwright, `screen.spec` (main flow only before release, row 111) | rows show host, state, error, plugin; Try now updates a row |
| F7 | PHPUnit, `MuInstallerTest` | file written and removed; unwritable folder handled |
| F8 | PHPUnit with query counter; `frontend-zero` | 0 added queries on a page with no call and on a call to a healthy host |
| F9 | Playwright | notice present |
| F10 | PHPUnit via WP-CLI | list, try, reset, mode match the screen |
| F11 | integration, a local test host that fails then recovers | log order tripped, trial, closed |
| F12, v0.2 | PHPUnit, `RequestsTest` (batch at shutdown, prune by days and rows, no row for a call-free request, blocked call recorded with no network call, store dump has no path, query or key, non-admin refused); Playwright, `request-log.spec` (main flow: a call appears as a row) | rows show host, plugin, duration and result; the dump is clean; the counts in §10 hold |
| F13, v0.2 | PHPUnit, `TimeoutLimiterTest` (off and mode off change nothing; only lowers; exempt hosts, trial and streamed calls untouched; range validation; non-admin refused; 0 queries); Playwright, `timeout-setting.spec` (main flow: switch on, save, reload) | the cases in F13 hold with a stubbed `pre_http_request` that records the timeout it was given |
| F14, v0.2 | PHPUnit, `PluginRulesTest` (precedence order, "Never" and "Pause", mode off, unknown plugin, built-in lists win, validation, non-admin refused, 0 queries, no stack walk for a healthy host); Playwright, `plugin-rules.spec` (main flow: set a rule, see the effect) | the cases in F14 hold; the message names host, plugin and next trial |
| §14 | upgrade and leftover scan | nothing remains after uninstall |

Edge cases: a host with a port or upper-case letters; an IP-address host; an IDN host; a redirect to another host (the final host is not tracked, only the first); a call with an array URL error; two plugins' blockers active; a very long run of unique hosts (cap at 200); a clock change; a request that ends early (`exit`) before shutdown (counts for that request may be lost, never wrongly blocked); WP-Cron request failing; multisite switch_to_blog.

## 13. Privacy, security and outside connections

- **External requests: none.** The plugin makes no outside call of its own. "Try now" and the trial call go to a host the site already calls, started by the owner or by that site's own request. No telemetry. Readme "External services": none.
- **Personal data:** none by design. Host names, counts, the error text of a failure (scrubbed of any URL) and the calling plugin's folder name are stored; never full URLs, paths, queries, headers, bodies, IP addresses of visitors or user names. Error text has URLs removed before storing. Retention as §9. No exporter or eraser is needed because no person is identified; the privacy policy text says so. The privacy policy suggestion text is added through `wp_add_privacy_policy_content`.
- **Security:** `manage_options` on every screen, REST route and CLI-equivalent action; nonce on every form and route; all host input is normalised and validated; output escaped. Reasons the host is blocked are shown only to administrators.

## 14. Install, upgrade, deactivate, uninstall

- **Install:** creates the trip log and request log tables, `{prefix}perfbreaker_log` and `{prefix}perfbreaker_requests` (verified with `SHOW TABLES`; failure shows on our screen and leaves the schema version unchanged so the next admin page load tries again), sets mode "off". No notice and no cron event. Starts watching at once. On a network, network activation installs on each site and a new site gets it when created; a deleted site's table is dropped with it.
- **Upgrade:** versioned, idempotent migrations (`perfbreaker_db_version`), run at activation and on `admin_init` when the stored version is older, tested from every released version.
- **Deactivate:** stops watching and blocking at once; every blocked host is released (each fires `perfbreaker_transition` with `released`; trial locks are removed); the early-loader file is left in place but does nothing (it loads nothing when the plugin is inactive); data is kept.
- **Uninstall:** removes options, both log tables and transients, unless "keep data" is ticked (which keeps both tables, the schema version and the keep flag; see `docs/ROLLBACK.md`); removes the early-loader file when it carries our marker line (once on a network), whether or not "keep data" is ticked.
- **v0.2 upgrade:** the F13 setting and the F14 rules need no migration: a missing key means "off" and "no rules". Uninstall is unchanged because both live in an option that uninstall already removes. The request-log table is the only v0.2 migration (§9).

## 15. Open questions

1. Payment hosts. **Answered 2026-12-27 for eight of nine gateways** (the hosts are in §9). **Still open for WooPayments only:** its documentation names no server API host, so none is listed. Developer.
2. **Answered:** a test (`GateTest::test_cron_spawn_and_rest_loopback_reach_the_lab_when_the_home_host_is_open`, `RecoveryTest`) proves that, with the site's own host's record open in mode `all`, WP-Cron's spawn and the REST loopback each reach `pre_http_request` and pass as the site's own address, and that a filter on `http_request_args` at priority 999 cannot lengthen a trial: the Gate sets the timeout at `PHP_INT_MAX`. The site's own address is protected twice, by the Gate's early return and by `NeverBlock::reason()`; the test fails when both are removed.
3. Resolved in #22: `Caller\Resolver` runs only when a call fails or a host is seen for the first time, so a call to a known healthy host walks no stack and writes nothing. The §10 gate is met by that rule; the stack walk itself has not been timed. Developer.
4. **Answered:** `DefaultsTest` drills a dead host, a flaky host at 5 s and at 1 s intervals, a slow trickle and a 4xx storm with the defaults; only the dead host trips. The defaults stay "proposed, not measured" for real traffic.
5. **Answered:** a redirect is counted against the first host only; the host it led to is not recorded (`ObserverTest`, `GateTest`). If `a.example.test` redirects to `b.example.test` and `b` times out, `a` can trip. That is correct for the site: calls to `a` are what hang.
6. (v0.2) A slow but working host that is cut off by the shortened timeout is counted as a failure and can trip (F13). Is 2 failures before shortening, and 2 s, the right start? **Answered (drill), 2026-12-26:** `DefaultsTest` runs a host that answers in 2.5 s to a call with a 30 s timeout, setting on, mode `all`. Alone, it never trips and is never shortened: each success empties the failure count, so it never has the 2 failures F13 waits for. If it has already failed twice, the 2 s limit cuts it off, each cut-off counts as a failure, and it trips on the fifth failure (three calls later). The numbers stay "proposed, not measured"; no default changed.
7. (v0.2) A plugin that calls through a shared library may be reported as the library's host plugin, so a rule could apply to the wrong plugin. **Answered 2026-12-26:** `Caller\Resolver` returns the folder of the innermost stack frame that is not WordPress core, this plugin or the early loader. A call made through a library bundled inside plugin X is therefore reported as X, even when plugin Y called that library, and a rule on X applies to Y's calls through X's copy (`ResolverTest::test_a_call_through_a_library_bundled_in_another_plugin_names_that_plugin`). No change to the resolver.

## 16. Sources

All read 2026-12-24 unless stated. Details in factory `research/performant-circuit-breaker.md`.
- WordPress.org plugin pages and `api.wordpress.org` data for the five plugins in §4.
- Support thread: https://wordpress.org/support/topic/license-server-api-call-is-timing-out/
- https://www.kevinleary.net/blog/most-common-cause-slow-wordpress-admin
- https://deliciousbrains.com/api-bottlenecks-in-wordpress/
- Core tickets https://core.trac.wordpress.org/ticket/27776 and https://core.trac.wordpress.org/ticket/63547
- Core hooks `pre_http_request` and `http_api_debug`, and the constants `WP_HTTP_BLOCK_EXTERNAL`, `WP_ACCESSIBLE_HOSTS`: developer.wordpress.org (not re-read for this draft; open question 2).
- The payment gateway hosts (§9), read 2026-12-27: docs.stripe.com/api; developer.paypal.com/api/rest/requests/ and /api/make-api-requests; developer.squareup.com/docs/build-basics/using-rest-api and /docs/testing/sandbox; developer.authorize.net/api/reference/features/credit_card_tutorial.html; developer.amazon.com/docs/amazon-pay-checkout/v1-check-api-version.html and /amazon-pay-api-v2/introduction; docs.klarna.com/api-reference/api-urls; docs.mollie.com/reference/list-all-methods.md and /reference/postman-collection; developer.paypal.com/braintree/docs/reference/general/braintree-ip-addresses/. WooPayments: not read, no API host named.
