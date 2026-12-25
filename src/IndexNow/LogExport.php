<?php
/**
 * The IndexNow log as a CSV download (SPEC F10).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\IndexNow;

use Performant\IndexingStatus\Core\Rest;
use Performant\IndexingStatus\Core\Screen;

/**
 * An admin-post.php action, not a REST route, so that the browser saves a file. Reads 100 entries at a time and
 * writes each page before reading the next, so memory stays flat (Must never 6).
 */
final class LogExport {

	public const ACTION = 'perfindex_download_log';
	public const ERROR  = 'perfindex_log_error';
	public const PAGE   = 100;
	public const HEADER = array( 'time_utc', 'code', 'result', 'milliseconds', 'url', 'detail' );

	/**
	 * Hook the action: logged-in users get the file, logged-out requests a 403 (core would say 400).
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'refuse' ) );
	}

	/**
	 * The link for the button, with its nonce.
	 */
	public static function url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );
	}

	/**
	 * Answer 403 and write nothing.
	 */
	public static function refuse(): void {
		wp_die( esc_html__( 'You are not allowed to download the log.', 'performant-indexing-status' ), '', array( 'response' => 403 ) );
	}

	/**
	 * Check the request, read the first page, then send the file.
	 */
	public static function handle(): void {
		if ( ! current_user_can( Rest::capability() ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ?? '' ) ), self::ACTION ) ) {
			self::refuse();
			return;
		}
		$newest = Log::newest_id();
		$first  = self::read( $newest, 0 );
		if ( null === $first ) {
			self::fail();
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::filename() . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a download.
		if ( false !== $out ) {
			self::write( $out, $newest, $first );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		exit;
	}

	/**
	 * Write the whole log to a stream: the header, then a line per URL, newest entry first.
	 *
	 * @param resource                         $out    Where the lines go.
	 * @param int                              $newest The newest id when the download began.
	 * @param array<int, array<string, mixed>> $page   The first page, already read.
	 * @return bool False when a later page could not be read.
	 */
	public static function write( $out, int $newest, array $page ): bool {
		fputcsv( $out, self::HEADER, ',', '"', '' );
		while ( array() !== $page ) {
			$before = 0;
			foreach ( $page as $entry ) {
				self::lines( $out, $entry );
				$before = (int) $entry['id'];
			}
			$page = count( $page ) < self::PAGE ? array() : self::read( $newest, $before );
			if ( null === $page ) {
				self::set_error();
				return false;
			}
		}
		return true;
	}

	/**
	 * One page, or null on a database error.
	 *
	 * @param int $newest The newest id when the download began.
	 * @param int $before The oldest id of the previous page, or 0.
	 * @return array<int, array<string, mixed>>|null
	 */
	private static function read( int $newest, int $before ): ?array {
		$page = Log::walk( $newest, $before, self::PAGE );
		return '' === self::db_error() ? $page : null;
	}

	/**
	 * The last database error, or ''.
	 */
	private static function db_error(): string {
		global $wpdb;
		return (string) $wpdb->last_error;
	}

	/**
	 * One line per URL of an entry.
	 *
	 * @param resource             $out   Where the lines go.
	 * @param array<string, mixed> $entry From Log::walk().
	 */
	private static function lines( $out, array $entry ): void {
		$failed = 'success' !== $entry['result'] && 'ok' !== $entry['result'];
		$detail = '';
		if ( $failed ) {
			$detail = $entry['text'] . ( '' === $entry['fix'] ? '' : '. ' . $entry['fix'] );
		}
		foreach ( (array) $entry['urls'] as $url ) {
			$cells = array(
				$entry['time'],
				null === $entry['code'] ? '' : $entry['code'],
				$entry['result'],
				null === $entry['ms'] ? '' : $entry['ms'],
				(string) $url,
				$detail,
			);
			fputcsv( $out, array_map( array( self::class, 'guard' ), $cells ), ',', '"', '' );
		}
	}

	/**
	 * Keep a spreadsheet from running a cell as a formula.
	 *
	 * @param mixed $cell A value.
	 */
	private static function guard( $cell ): string {
		$cell = (string) $cell;
		return '' !== $cell && false !== strpos( '=+-@', $cell[0] ) ? "'" . $cell : $cell;
	}

	/**
	 * The file name: the site's host and today's date in UTC.
	 */
	private static function filename(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return sanitize_file_name( 'performant-indexing-log-' . $host . '-' . gmdate( 'Y-m-d' ) . '.csv' );
	}

	/**
	 * No file: say why on the IndexNow tab.
	 */
	private static function fail(): void {
		self::set_error();
		wp_safe_redirect( add_query_arg( array( 'page' => Screen::SLUG, 'tab' => 'indexnow' ), admin_url( 'tools.php' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- short.
		exit;
	}

	/**
	 * Keep the database's words for 60 seconds, for the tab.
	 */
	private static function set_error(): void {
		set_transient( self::ERROR, 'The log could not be read: ' . self::db_error(), 60 );
	}
}
