=== Performant Circuit Breaker ===
Contributors: performantweb
Tags: circuit breaker, http requests, timeout, external requests, performance
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

When a service your site calls is slow or down, stop calling it for a while, fail fast, then retry. Watches first; blocks only when you say so.

== Description ==

Performant Circuit Breaker is in development and not yet released.

Tools → Circuit Breaker lists every outside host your site calls through the WordPress HTTP API: its status (Watching, Would be paused, Paused until a time, or Never blocked), the last error and when it happened, and the plugin that made the call. Each row has "Try now", which makes one trial call to the host, and paused rows have "Reset".

The same screen has:

* Blocking mode: off by default, so the plugin only watches. Or block failing hosts: all, or chosen hosts only.
* A never-block list, and the payment gateway hosts that stay protected.
* "Shorten the timeout for a host that is starting to fail", off by default.
* Plugin rules: for each plugin seen making outside calls, never block its calls, or pause them to a failing host.
* A Request log tab listing each outside call, newest first.
* An early loader, so calls made while other plugins load are seen.
* Copy diagnostics, for support requests.
* Whether the trip log and request log are kept when the plugin is deleted.

WP-CLI commands are listed in the FAQ.

== Frequently Asked Questions ==

= My site shows "cURL error 28". What does that mean? =

"cURL error 28" means a call to an outside service timed out: the service took longer to answer than WordPress waits. Open Tools → Circuit Breaker to see which host it was, which plugin called it and how often it failed. Press "Try now" to check whether the host answers again, or switch blocking on so calls to a failing host are paused instead of slowing your pages.

= Which calls does it not see? =

Calls made with raw cURL, SDKs with their own client, or from the browser are not seen. The screen says so at the top.

= Can I treat one plugin's calls differently? =

Yes. The "Plugin rules" panel on Tools → Circuit Breaker lists the plugins seen making outside calls. For each you can choose "No rule" (the default), "Never block its calls", or "Pause its calls to a failing host". The rules apply only when blocking is on. WordPress.org, your own site, payment hosts and your never-block list are never blocked, whatever the rule.

= What does "Shorten the timeout" do? =

It is off by default. When it is on and blocking is on, a call to a host that has failed twice in the last minute gets a shorter timeout (2 seconds unless you change it, from 1 to 10) instead of the timeout the call asked for. It never lengthens a timeout. WordPress.org, your own site, payment hosts and your never-block list are never touched. A slow host that still answers is not affected until it has failed twice; if it then answers slower than the shortened timeout, those calls count as failures and can pause it. The hosts table marks such a host "Timeout shortened".

= What is the Request log? =

Tools → Circuit Breaker → Request log lists each outside call made through the WordPress HTTP API, newest first, 50 a page: the host, the calling plugin, the time, how long the call took and its result. It never shows a full address, path, query string or body. Calls blocked by a paused host are listed with "Blocked, no network call".

= Can I use WP-CLI? =

Yes. `wp circuit-breaker list [--format=<table|json|csv|yaml|count>]` prints the hosts and their states, as the screen does. `wp circuit-breaker try <host>` makes one trial call. `wp circuit-breaker reset <host>` closes a host's circuit. `wp circuit-breaker mode [<off|all|chosen>] [--hosts=<a,b>]` shows or sets the blocking mode. On multisite, use `--url` to pick the site.

= What is the early loader? =

Circuit Breaker starts with your other plugins, so calls they make while loading are not seen. "Install early loader" under Tools → Circuit Breaker writes one small file, `wp-content/mu-plugins/performant-circuit-breaker-loader.php`, which starts Circuit Breaker first. It does nothing while the plugin is inactive, and it is removed when you delete the plugin. When the mu-plugins folder is not writable, the screen shows the file's contents so you can place it by hand. On a network, only a network administrator can install or remove it, because it runs on every site.

= How do I remove the early loader by hand? =

Press "Remove" in the Early loader section, or delete `wp-content/mu-plugins/performant-circuit-breaker-loader.php` with your file manager or FTP. Nothing else depends on it.

= Which hosts are never blocked? =

Four groups are never blocked: your own site's address, WordPress.org (and its subdomains), the hosts on your own never-block list, and the API hosts (live and sandbox) of the payment gateways Stripe, PayPal, Square, Authorize.net, Amazon Pay, Klarna, Mollie and Braintree. Each name is listed as its documentation gives it, and subdomains are included. WooPayments publishes no API host, so it has no entry. A developer can add hosts with the `perfbreaker_protected_hosts` filter.

= How do I ask for help? =

Open Tools → Circuit Breaker, press Copy diagnostics and paste the text into your support topic.

== External services ==

This plugin makes no outside calls of its own. "Try now" and the trial call go only to a host your site already calls.

== Privacy ==

This site uses Performant Circuit Breaker to watch the calls it makes to outside services. For each call it stores the host name, the name of the plugin that made the call, when it was made, how long it took and its result. For a failure it also stores the error text, with any web address removed. It stores nothing about visitors or users and sends nothing off this site. It keeps these records for 30 days and no more than 1,000 rows of each kind, unless a developer changes those limits.

The same text is offered in Settings → Privacy → Policy Guide. No personal data is stored, so there is nothing to export or erase.

== Changelog ==

= 0.1.0 =
* First release. Watches every outside call made through the WordPress HTTP API, and blocks nothing until you switch blocking on.
* Tools → Circuit Breaker: a table of outside hosts with status, last error, when it happened and the calling plugin. "Try now" makes one trial call. "Reset" closes a paused host's circuit.
* Blocking mode: off (the default), block failing hosts (all), or chosen hosts only. With blocking on, a host that fails 5 times within a minute is paused for 5 minutes, then gets one trial call. A failed trial doubles the pause, up to 60 minutes.
* Never-block list, and the payment gateway hosts that stay protected. You can unprotect a payment host on purpose.
* "Shorten the timeout for a host that is starting to fail" (off by default), and "Timeout shortened" in the hosts table.
* Request log tab: each outside call, newest first, 50 a page.
* Plugin rules: for each plugin seen making outside calls, never block its calls, or pause them to a failing host.
* Early loader: one file in mu-plugins, installed and removed from the screen, so calls made while other plugins load are seen. Uninstalling the plugin removes it.
* WP-CLI: `wp circuit-breaker list`, `try`, `reset` and `mode`.
* Copy diagnostics, on the screen and in Site Health → Info: a text block with no personal data, for support requests.
* Privacy policy suggestion text.
* Checked with Plugin Check (all categories) and the WordPress.org readiness check on the release zip; table names in database queries are escaped with %i.
* "Keep the trip log when the plugin is deleted" (off by default). It also keeps the request log.
* Reset is refused while a trial call to that host is running, and changes nothing.
