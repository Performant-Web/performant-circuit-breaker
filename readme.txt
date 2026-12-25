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

== Changelog ==

= 0.1.0 =
* In development.
* Records the calling plugin's folder name for a host when a call to it fails or the host is first seen.
* Fixes a race where two requests could both take over the same expired trial lock.
