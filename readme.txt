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

Tools → Circuit Breaker lists every outside host your site calls through the WordPress HTTP API: its status (Watching, Would be paused, Paused until a time, or Never blocked), the last error and when it happened, and the plugin that made the call. Each row has "Try now", which makes one trial call to the host, and paused rows have "Reset". Below the table you choose the blocking mode (off by default, so it only watches), the hosts that are never blocked, and which payment hosts stay protected.

== Frequently Asked Questions ==

= My site shows "cURL error 28". What does that mean? =

"cURL error 28" means a call to an outside service timed out: the service took longer to answer than WordPress waits. Open Tools → Circuit Breaker to see which host it was, which plugin called it and how often it failed. Press "Try now" to check whether the host answers again, or switch blocking on so calls to a failing host are paused instead of slowing your pages.

= Which calls does it not see? =

Calls made with raw cURL, SDKs with their own client, or from the browser are not seen. The screen says so at the top.

= Can I use WP-CLI? =

Yes. `wp circuit-breaker list [--format=<table|json|csv|yaml|count>]` prints the hosts and their states, as the screen does. `wp circuit-breaker try <host>` makes one trial call. `wp circuit-breaker reset <host>` closes a host's circuit. `wp circuit-breaker mode [<off|all|chosen>] [--hosts=<a,b>]` shows or sets the blocking mode. On multisite, use `--url` to pick the site.

== Changelog ==

= 0.1.0 =
* In development.
* Adds Tools → Circuit Breaker: the hosts table with Try now and Reset, the blocking mode, the never-block list and the protected payment hosts.
* Records the calling plugin's folder name for a host when a call to it fails or the host is first seen.
* Fixes a race where two requests could both take over the same expired trial lock.
* Pauses calls to a failing host when blocking is switched on, and tries it again after the pause.
