<?php
/**
 * WP-CLI is only present under `wp`; these declarations let PHPStan read src/Cli/Command.php.
 *
 * @package Performant\CircuitBreaker
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, Universal.Namespaces.OneDeclarationPerFile, Universal.Files.SeparateFunctionsFromOO, Universal.Namespaces.EnforceCurlyBraceSyntax

namespace {
	// phpcs:ignore
	class WP_CLI {
		public static function add_command( string $name, string $callable ): void {}
		public static function log( string $message ): void {}
		public static function success( string $message ): void {}
		public static function error( string $message ): void {}
	}
}

namespace WP_CLI\Utils {
	/**
	 * Stub.
	 *
	 * @param string                           $format Format.
	 * @param array<int, array<string, mixed>> $items  Rows.
	 * @param string[]                         $fields Fields.
	 */
	function format_items( string $format, array $items, array $fields ): void {}
}
