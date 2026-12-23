<?php
/**
 * A stand-in for WP-CLI's logger and helpers, for PHPUnit and PHPStan, where WP-CLI isn't loaded (SPEC F8).
 * It records what the commands print and turns exits into exceptions.
 *
 * @package Performant\IndexingStatus
 */
// phpcs:disable

namespace {
	if ( ! class_exists( 'WP_CLI' ) ) {
		class Perfindex_Cli_Halt extends \RuntimeException {}

		class WP_CLI {
			/** @var string[] */
			public static $lines = array();

			public static function reset(): void {
				self::$lines = array();
			}

			public static function log( $message ) {
				self::$lines[] = (string) $message;
			}

			public static function success( $message ) {
				self::$lines[] = 'Success: ' . $message;
			}

			public static function warning( $message ) {
				self::$lines[] = 'Warning: ' . $message;
			}

			public static function error( $message, $exit = true ) {
				self::$lines[] = 'Error: ' . $message;
				if ( $exit ) {
					throw new Perfindex_Cli_Halt( (string) $message, 1 );
				}
			}

			public static function halt( $code ) {
				throw new Perfindex_Cli_Halt( 'halt', (int) $code );
			}

			public static function add_command( $name, $callable, $args = array() ) {
				return true;
			}
		}
	}
}

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			$fields = is_array( $fields ) ? $fields : explode( ',', $fields );
			if ( 'json' === $format ) {
				\WP_CLI::log( (string) json_encode( array_values( (array) $items ) ) );
				return;
			}
			$out = fopen( 'php://memory', 'w+' );
			fputcsv( $out, $fields, ',', '"', '' );
			foreach ( (array) $items as $item ) {
				fputcsv( $out, array_map( fn( $f ) => $item[ $f ], $fields ), ',', '"', '' );
			}
			rewind( $out );
			\WP_CLI::log( (string) stream_get_contents( $out ) );
		}

		function make_progress_bar( $message, $count ) {
			return new class() {
				public function tick( $n = 1, $text = null ) {}
				public function finish() {}
			};
		}
	}
}
