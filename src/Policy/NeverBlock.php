<?php
/**
 * Answers "may this host ever be blocked?", and why not.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Policy;

use Performant\CircuitBreaker\Host\Normaliser;
use WP_Error;

/**
 * Own site, WordPress.org, payment hosts and the owner's list. Never-block errs towards not blocking.
 */
final class NeverBlock {

	const OPTION    = 'perfbreaker_never_block';
	const MAX_HOSTS = 100;

	/**
	 * Payment gateway hosts protected by default, live and sandbox, read from each gateway's own
	 * documentation (SPEC §9). WooPayments names no API host, so it has no entry.
	 *
	 * @var string[]
	 */
	const PAYMENT_HOSTS = array(
		'api.stripe.com',                   // Stripe (live and sandbox).
		'api-m.paypal.com',                 // PayPal, live.
		'api-m.sandbox.paypal.com',         // PayPal, sandbox.
		'connect.squareup.com',             // Square, production.
		'connect.squareupsandbox.com',      // Square, sandbox.
		'api.authorize.net',                // Authorize.net, production.
		'apitest.authorize.net',            // Authorize.net, sandbox.
		'pay-api.amazon.com',               // Amazon Pay, US.
		'pay-api.amazon.eu',                // Amazon Pay, EU and UK.
		'pay-api.amazon.jp',                // Amazon Pay, JP.
		'api.klarna.com',                   // Klarna, Europe.
		'api-na.klarna.com',                // Klarna, North America.
		'api-oc.klarna.com',                // Klarna, Oceania.
		'api.playground.klarna.com',        // Klarna playground, Europe.
		'api-na.playground.klarna.com',     // Klarna playground, North America.
		'api-oc.playground.klarna.com',     // Klarna playground, Oceania.
		'api.mollie.com',                   // Mollie (the key decides test or live).
		'api.braintreegateway.com',         // Braintree, production.
		'payments.braintree-api.com',       // Braintree, production.
		'api.sandbox.braintreegateway.com', // Braintree, sandbox.
		'payments.sandbox.braintree-api.com', // Braintree, sandbox.
	);

	/**
	 * The owner's data for this request, read on first need.
	 *
	 * @var array{hosts: string[], unprotected: string[]}|null
	 */
	private $owner = null;

	/**
	 * Is the host this site's own address? Reads autoloaded options only.
	 *
	 * @param string $host Normalised host.
	 * @return bool
	 */
	public function is_own_site( string $host ): bool {
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
			return true;
		}
		$urls = array( home_url(), site_url() );
		if ( is_multisite() ) {
			$urls[] = network_home_url();
		}
		foreach ( $urls as $url ) {
			if ( Normaliser::from_url( $url ) === $host ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Why the host may not be blocked: own_site, wordpress_org, payment or owner. Null when it may be.
	 *
	 * @param string $host Normalised host.
	 * @return string|null
	 */
	public function reason( string $host ): ?string {
		if ( $this->is_own_site( $host ) ) {
			return 'own_site';
		}
		if ( self::covers( array( 'wordpress.org' ), $host ) ) {
			return 'wordpress_org';
		}
		$owner = $this->owner();
		$pay   = array_diff( $this->payment_hosts(), $owner['unprotected'] );
		if ( self::covers( $pay, $host ) ) {
			return 'payment';
		}

		return self::covers( $owner['hosts'], $host ) ? 'owner' : null;
	}

	/**
	 * Is the host protected for any reason?
	 *
	 * @param string $host Normalised host.
	 * @return bool
	 */
	public function is_protected( string $host ): bool {
		return null !== $this->reason( $host );
	}

	/**
	 * Validates owner input for saving.
	 *
	 * @param array<string, mixed> $input Array with optional `hosts` and `unprotected` lists of typed hosts or URLs.
	 * @return array{hosts: string[], unprotected: string[]}|WP_Error
	 */
	public function sanitise( array $input ) {
		$hosts = $this->clean_list( $input['hosts'] ?? array() );
		if ( is_wp_error( $hosts ) ) {
			return $hosts;
		}
		$unprotected = $this->clean_list( $input['unprotected'] ?? array() );
		if ( is_wp_error( $unprotected ) ) {
			return $unprotected;
		}

		return array(
			'hosts'       => array_slice( $hosts, 0, self::MAX_HOSTS ),
			'unprotected' => array_values( array_intersect( $unprotected, $this->payment_hosts() ) ),
		);
	}

	/**
	 * Saves the owner's lists after validating them. Nothing is saved when one host is invalid.
	 *
	 * @param array<string, mixed> $input Same shape as sanitise().
	 * @return true|WP_Error
	 */
	public function save( array $input ) {
		$clean = $this->sanitise( $input );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		update_option( self::OPTION, $clean, false );
		$this->owner = null;

		return true;
	}

	/**
	 * The saved lists.
	 *
	 * @return array{hosts: string[], unprotected: string[]}
	 */
	public function lists(): array {
		return $this->owner();
	}

	/**
	 * Payment hosts after the filter.
	 *
	 * @return string[]
	 */
	public function payment_hosts(): array {
		$hosts = apply_filters( 'perfbreaker_protected_hosts', self::PAYMENT_HOSTS );

		return is_array( $hosts ) ? array_values( array_filter( $hosts, 'is_string' ) ) : array();
	}

	/**
	 * Normalises and de-duplicates typed hosts.
	 *
	 * @param mixed $items Typed hosts.
	 * @return string[]|WP_Error
	 */
	private function clean_list( $items ) {
		$clean = array();
		foreach ( (array) $items as $entry ) {
			$host = is_string( $entry ) ? Normaliser::from_input( $entry ) : null;
			if ( null === $host ) {
				return new WP_Error(
					'perfbreaker_invalid_host',
					sprintf(
						/* translators: %s: what the owner typed. */
						__( '"%s" is not a valid host name.', 'performant-circuit-breaker' ),
						is_string( $entry ) ? Normaliser::scrub( $entry, 100 ) : ''
					),
					array(
						'status' => 400,
						'host'   => $entry,
					)
				);
			}
			$clean[ $host ] = $host;
		}

		return array_values( $clean );
	}

	/**
	 * Does any entry match the host or a parent of it?
	 *
	 * @param string[] $entries Hosts.
	 * @param string   $host    Host to test.
	 * @return bool
	 */
	private static function covers( array $entries, string $host ): bool {
		foreach ( $entries as $entry ) {
			if ( $host === $entry || str_ends_with( $host, '.' . $entry ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The owner's option, read once and tolerant of corrupt data.
	 *
	 * @return array{hosts: string[], unprotected: string[]}
	 */
	private function owner(): array {
		if ( null === $this->owner ) {
			$raw         = get_option( self::OPTION, array() );
			$raw         = is_array( $raw ) ? $raw : array();
			$this->owner = array(
				'hosts'       => $this->strings( $raw['hosts'] ?? array() ),
				'unprotected' => $this->strings( $raw['unprotected'] ?? array() ),
			);
		}

		return $this->owner;
	}

	/**
	 * Keeps only the strings of a list.
	 *
	 * @param mixed $items Stored list.
	 * @return string[]
	 */
	private function strings( $items ): array {
		return is_array( $items ) ? array_values( array_filter( $items, 'is_string' ) ) : array();
	}
}
