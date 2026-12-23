<?php
/**
 * Copy diagnostics and the Site Health info section (CORE C8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Core;

use Performant\IndexingStatus\Jobs\Drain;
use Performant\IndexingStatus\Status;

/**
 * Builds one plain-text block: environment, the plugin's fields and the last log lines.
 * Nothing leaves the site; no URL but the home URL's scheme and host, no secret, no log message (SPEC F8).
 */
final class Diagnostics {

	const SECTION   = 'performant-indexing-status';
	const LOG_LINES = 20;

	/**
	 * Hook the Site Health → Info section.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'site_health' ) );
	}

	/**
	 * Add our section: the plugin's fields (Site Health shows the environment itself).
	 *
	 * @param mixed $info Site Health's sections.
	 * @return mixed
	 */
	public static function site_health( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}
		$fields = array();
		foreach ( Status::diagnostics() as $label => $value ) {
			$fields[ sanitize_title( $label ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$info[ self::SECTION ] = array(
			'label'  => __( 'Performant Indexing Status', 'performant-indexing-status' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The whole block as text.
	 */
	public static function text(): string {
		$lines = array( '== Environment ==' );
		foreach ( self::environment() as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		$lines[] = '';
		$lines[] = '== Plugin ==';
		foreach ( Status::diagnostics() as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		$lines[] = '';
		$lines[] = '== Log ==';
		return implode( "\n", array_merge( $lines, self::log_lines() ) );
	}

	/**
	 * The environment fields, label => value.
	 *
	 * @return array<string, string>
	 */
	private static function environment(): array {
		global $wpdb, $wp_version;
		$home   = (array) wp_parse_url( home_url() );
		$theme  = wp_get_theme();
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) && is_string( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown';
		$next   = self::next_drain();
		$fields = array(
			'WordPress'          => (string) $wp_version,
			'PHP'                => PHP_VERSION,
			'Database'           => sanitize_text_field( (string) $wpdb->db_server_info() ),
			'Web server'         => '' === $server ? 'unknown' : $server,
			'Multisite'          => is_multisite() ? 'yes' : 'no',
			'Home'               => ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ),
			'Theme'              => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			'DISABLE_WP_CRON'    => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'yes' : 'no',
			'Action Scheduler'   => function_exists( 'as_schedule_recurring_action' ) ? 'yes' : 'no',
			'Drain next run UTC' => $next > 0 ? gmdate( 'Y-m-d H:i:s', $next ) : 'not scheduled',
		);
		foreach ( self::active_plugins() as $i => $plugin ) {
			$fields[ 'Active plugin ' . ( $i + 1 ) ] = $plugin;
		}
		return $fields;
	}

	/**
	 * Active plugins as "Name version", from options already loaded.
	 *
	 * @return list<string>
	 */
	private static function active_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$known = get_plugins();
		$names = array();
		foreach ( $active as $file ) {
			$names[] = isset( $known[ $file ] ) ? $known[ $file ]['Name'] . ' ' . $known[ $file ]['Version'] : (string) $file;
		}
		sort( $names );
		return $names;
	}

	/**
	 * When the drain runs next, as a timestamp; 0 when it isn't scheduled.
	 */
	private static function next_drain(): int {
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$when = as_next_scheduled_action( Drain::HOOK, array(), Jobs::GROUP );
			return is_int( $when ) ? $when : 0;
		}
		return (int) wp_next_scheduled( Drain::HOOK );
	}

	/**
	 * The last entries as "time kind code result": never the message or data, which may hold URLs.
	 *
	 * @return list<string>
	 */
	private static function log_lines(): array {
		$lines = array();
		foreach ( Events::recent( null, self::LOG_LINES ) as $row ) {
			$lines[] = implode(
				' ',
				array(
					(string) $row['created'],
					preg_replace( '/[^a-z0-9_-]/i', '', (string) $row['kind'] ),
					null === $row['code'] ? '-' : (string) (int) $row['code'],
					preg_replace( '/[^a-z0-9_-]/i', '', (string) $row['result'] ),
				)
			);
		}
		return array() === $lines ? array( 'no entries' ) : $lines;
	}
}
