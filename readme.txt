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

== Frequently Asked Questions ==

= Can I use WP-CLI? =

Yes. `wp circuit-breaker list [--format=<table|json|csv|yaml|count>]` prints the hosts and their states, as the screen does. `wp circuit-breaker try <host>` makes one trial call. `wp circuit-breaker reset <host>` closes a host's circuit. `wp circuit-breaker mode [<off|all|chosen>] [--hosts=<a,b>]` shows or sets the blocking mode. On multisite, use `--url` to pick the site.

== Changelog ==

= 0.1.0 =
* In development.
* Records the calling plugin's folder name for a host when a call to it fails or the host is first seen.
* Fixes a race where two requests could both take over the same expired trial lock.
* Pauses calls to a failing host when blocking is switched on, and tries it again after the pause.
