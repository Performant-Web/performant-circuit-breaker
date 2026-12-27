=== Performant Circuit Breaker ===
Tags: circuit breaker, http requests, timeout, external requests, performance
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

When a service your site calls is slow or down, stop calling it for a while, fail fast, and try again by itself. Watches first; blocks only when you say so.

== Description ==

Performant Circuit Breaker is in development and not yet released.

Tools → Circuit Breaker lists every outside host your site calls through the WordPress HTTP API: its status (Watching, Would be paused, Paused until a time, or Never blocked), the last error and when it happened, and the plugin that made the call. Each row has "Try now", which makes one trial call to the host, and paused rows have "Reset". Below the table you choose the blocking mode (off by default, so it only watches), the hosts that are never blocked, and which payment hosts stay protected, and whether the trip log is kept when the plugin is deleted.

== Frequently Asked Questions ==

= My site shows "cURL error 28". What does that mean? =

"cURL error 28" means a call to an outside service timed out: the service took longer to answer than WordPress waits. Open Tools → Circuit Breaker to see which host it was, which plugin called it and how often it failed. Press "Try now" to check whether the host answers again, or switch blocking on so calls to a failing host are paused instead of slowing your pages.

= Which calls does it not see? =

Calls made with raw cURL, SDKs with their own client, or from the browser are not seen. The screen says so at the top.

= Can I treat one plugin's calls differently? =

Yes. The "Plugin rules" panel on Tools → Circuit Breaker lists the plugins seen making outside calls. For each you can choose "No rule" (the default), "Never block its calls", or "Pause its calls to a failing host". WordPress.org, your own site, payment hosts and your never-block list are never blocked, whatever the rule.

= What does "Shorten the timeout" do? =

It is off by default. When it is on and blocking is on, a call to a host that has failed twice in the last minute gets a shorter timeout (2 seconds unless you change it, from 1 to 10) instead of waiting the usual 30 seconds. It never lengthens a timeout. WordPress.org, your own site, payment hosts and your never-block list are never touched. A slow host that still answers is not affected until it has failed twice; if it then answers slower than the shortened timeout, those calls count as failures and can pause it. The hosts table marks such a host "Timeout shortened".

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

== Privacy ==

This site uses Performant Circuit Breaker to watch the calls it makes to outside services. It stores the names of those services, how often calls to them failed, the error text with any web address removed, and the name of the plugin that made the call. It stores nothing about visitors or users, sends nothing off this site, and keeps its log of failures for 30 days at most.

The same text is offered in Settings → Privacy → Policy Guide. No personal data is stored, so there is nothing to export or erase.

== Changelog ==

= 0.1.0 =
* In development.
* Adds the "Shorten the timeout for a host that is starting to fail" setting (off by default) and "Timeout shortened" on the hosts table.
* Reset and `wp circuit-breaker reset` answer 409 while a trial call to the host is running, and change nothing. Try now on an open host is logged as a trial, then closed or reopened. Saving settings reports a failed host-list save.
* A "Request log" tab on Tools → Circuit Breaker lists each outside call, newest first, 50 a page. Read-only route `GET /requests`.
* Adds the privacy policy suggestion text, and a "Keep the trip log when the plugin is deleted" setting (off by default).
* Adds Copy diagnostics: a plain-text block with no personal data, on Tools → Circuit Breaker and in Site Health → Info.
* Adds a "Plugin rules" panel on Tools → Circuit Breaker: never block a plugin's calls, or pause them.
* Adds the early loader: one file in mu-plugins, installed and removed from Tools → Circuit Breaker, so calls made while other plugins load are seen. Uninstall removes it.
* Adds Tools → Circuit Breaker: the hosts table with Try now and Reset, the blocking mode, the never-block list and the protected payment hosts.
* Records the calling plugin's folder name for a host when a call to it fails or the host is first seen.
* Fixes a race where two requests could both take over the same expired trial lock.
* Pauses calls to a failing host when blocking is switched on, and tries it again after the pause.
