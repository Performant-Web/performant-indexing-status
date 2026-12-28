<?php
/**
 * WP-CLI: check, list, ping and cleanup (SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

use Performant\IndexingStatus\Admin\PagesTable;
use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\IndexNow\Log;
use Performant\IndexingStatus\IndexNow\Queue;
use Performant\IndexingStatus\Jobs\Checks;
use Performant\IndexingStatus\Jobs\Drain;
use Performant\IndexingStatus\Jobs\InspectJob;
use Performant\IndexingStatus\LocalCheck\Analyzer;
use WP_CLI;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- our own table; nothing to cache.

/**
 * Inspect and run the plugin from the shell. A person at the shell counts as the owner (Must never 4).
 * Exit codes: 0 finished, 1 an error or a failed row, 2 a wrong argument (WP_CLI::error() alone exits 1).
 */
final class Cli {

	/**
	 * The values `list --google` accepts: three of ours, then the F6 reason keys.
	 */
	const GOOGLE_FILTERS = array( 'indexed', 'not-checked', 'not-in-property', 'crawled', 'discovered', 'noindex', 'robots', 'redirect', 'not-found', 'alternate', 'duplicate', 'refused', 'unknown-url', 'other' );

	/**
	 * The columns of `list`, in order.
	 */
	const COLUMNS = array( 'url', 'type', 'local_status', 'local_detail', 'google_reason', 'google_last_crawl', 'indexnow_state', 'indexnow_sent' );

	/**
	 * Rows read from the table at a time.
	 */
	const CHUNK = 1000;

	/**
	 * Run the inventory and the local check to the end in this process; with --google, the Google check (SPEC F8).
	 *
	 * ## OPTIONS
	 *
	 * [--google]
	 * : Run the Google check instead: the first rows by rank, one request a second.
	 *
	 * [--limit=<n>]
	 * : With --google only: how many rows to check, 1 to 200. Default 200.
	 *
	 * @param string[]             $args  Positional arguments (none).
	 * @param array<string, mixed> $assoc google and limit.
	 */
	public function check( $args = array(), $assoc = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$google = isset( $assoc['google'] );
		if ( isset( $assoc['limit'] ) && ( ! $google || ! self::is_limit( $assoc['limit'] ) ) ) {
			$this->wrong( $google ? '--limit must be a whole number from 1 to 200.' : '--limit applies to --google only.' );
		}
		if ( $google ) {
			$this->check_google( (int) ( $assoc['limit'] ?? 200 ) );
			return;
		}
		$this->require_table();
		if ( ! Checks::start_local() ) {
			WP_CLI::error( 'A check is already running.' );
		}
		$started = gmdate( 'Y-m-d H:i:s' );
		WP_CLI::log( 'Listing pages…' );
		while ( Jobs::run_batch( 'inventory' ) ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			continue;
		}
		$bar  = null;
		$done = 0;
		do {
			$more     = Jobs::run_batch( 'local_check' );
			$progress = Jobs::status( 'local_check' )['progress'];
			if ( null === $bar && (int) $progress['total'] > 0 ) {
				$bar = \WP_CLI\Utils\make_progress_bar( 'Checking', (int) $progress['total'] );
			}
			if ( null !== $bar && (int) $progress['done'] > $done ) {
				$bar->tick( (int) $progress['done'] - $done );
				$done = (int) $progress['done'];
			}
		} while ( $more );
		if ( null !== $bar ) {
			$bar->finish();
		}
		$this->report_check( $started );
	}

	/**
	 * Run the Google check to the end in this process, with a progress bar, and say how it went.
	 *
	 * @param int $limit Rows to check, 1 to 200.
	 */
	private function check_google( int $limit ): void {
		$this->require_table();
		$result = Checks::start_google( null, $limit );
		if ( 'busy' === $result ) {
			WP_CLI::error( 'A check is already running.' );
		}
		if ( 'not_connected' === $result ) {
			WP_CLI::error( 'Google is not connected. Connect it on the Google tab: Tools → Indexing Status → Google.' );
		}
		$ids = (array) ( Jobs::state( InspectJob::NAME )['ids'] ?? array() );
		if ( 1 === count( $ids ) && empty( Status::state()['check_ran'] ) ) {
			WP_CLI::warning( 'Press Check now first: until then only the home page is listed, so Check with Google inspects only that.' );
		}
		$bar = \WP_CLI\Utils\make_progress_bar( 'Checking with Google', count( $ids ) );

		$ticked = 0;
		do {
			$more = Jobs::run_batch( InspectJob::NAME );
			$done = (int) Jobs::status( InspectJob::NAME )['progress']['done'];
			if ( $done > $ticked ) {
				$bar->tick( $done - $ticked );
				$ticked = $done;
			}
		} while ( $more );
		$bar->finish();
		$this->report_google();
	}

	/**
	 * Say how the Google check went. Exit 1 when Google stopped it or a call failed; the Google line is the header's own words.
	 */
	private function report_google(): void {
		$job   = Jobs::status( InspectJob::NAME );
		$state = Jobs::state( InspectJob::NAME );
		if ( null !== $job['last_error'] ) {
			WP_CLI::error( 'The Google check stopped: ' . $job['last_error'] );
		}
		if ( ! empty( $state['stopped'] ) ) {
			WP_CLI::error( Status::google_text() ?? 'The Google check stopped; see the event log entries.' );
		}
		$failed = Events::failed_since( 'google', (string) $job['started'] );
		if ( $failed > 0 ) {
			WP_CLI::error( sprintf( '%d %s could not be checked with Google; see the event log entries.', $failed, 1 === $failed ? 'page' : 'pages' ) );
		}
		$counts  = (array) ( $state['counts'] ?? array() );
		$indexed = (int) ( $counts['indexed'] ?? 0 );
		$not     = (int) ( $counts['not_indexed'] ?? 0 );
		$missing = (int) ( $counts['missing'] ?? 0 );
		WP_CLI::success( sprintf( 'Checked %d pages with Google: %d indexed, %d not indexed, %d not in the property', $indexed + $not + $missing, $indexed, $not, $missing ) );
	}

	/**
	 * Whether a --limit value is a whole number from 1 to 200. A bare --limit (true) is not.
	 *
	 * @param mixed $value The flag's value.
	 */
	private static function is_limit( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) && (int) $value >= 1 && (int) $value <= 200;
	}

	/**
	 * List the tracked URLs with their local, Google and IndexNow state.
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args  Positional arguments (none).
	 * @param array<string, mixed> $assoc local, google and format.
	 */
	public function list_( $args = array(), $assoc = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$local  = isset( $assoc['local'] ) ? (string) $assoc['local'] : null;
		$google = isset( $assoc['google'] ) ? (string) $assoc['google'] : null;
		$format = (string) ( $assoc['format'] ?? 'table' );
		if ( null !== $local && ! in_array( $local, Analyzer::statuses(), true ) ) {
			$this->wrong( "Unknown --local value '{$local}'. Use one of: " . implode( ', ', Analyzer::statuses() ) . '.' );
		}
		if ( null !== $google && ! in_array( $google, self::GOOGLE_FILTERS, true ) ) {
			$this->wrong( "Unknown --google value '{$google}'. Use one of: " . implode( ', ', self::GOOGLE_FILTERS ) . '.' );
		}
		if ( ! in_array( $format, array( 'table', 'json', 'csv' ), true ) ) {
			$this->wrong( "Unknown --format value '{$format}'. Use table, json or csv." );
		}
		$this->require_table();
		\WP_CLI\Utils\format_items( $format, $this->rows( $local, $google ), self::COLUMNS );
	}

	/**
	 * Send URLs to IndexNow now.
	 *
	 * @param string[]             $args  The URLs.
	 * @param array<string, mixed> $assoc Flags (none).
	 */
	public function ping( $args = array(), $assoc = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$this->require_table();
		if ( ! Queue::on() ) {
			WP_CLI::error( 'IndexNow is off. Switch it on on the IndexNow tab.' );
		}
		$ids = array();
		foreach ( (array) $args as $url ) {
			$row = Urls::find_by_hash( Urls::hash( (string) $url ) );
			if ( null === $row || ! empty( $row['gone'] ) ) {
				$this->wrong( "Not a tracked URL: {$url}" );
			}
			$ids[] = (int) $row['id'];
		}
		Queue::rows( $ids );
		Drain::run();
		$this->report_ping( $ids );
	}

	/**
	 * Remove the plugin's data from every site of a network ahead of deleting the plugin (SPEC §14).
	 *
	 * ## OPTIONS
	 *
	 * [--network]
	 * : Required. Does for each site what uninstall does, honouring its Keep data.
	 *
	 * @param string[]             $args  Positional arguments (none).
	 * @param array<string, mixed> $assoc network.
	 */
	public function cleanup( $args = array(), $assoc = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! is_multisite() || empty( $assoc['network'] ) ) {
			$this->wrong( 'cleanup only runs across a network: use --network on a multisite install. On a single site, deleting the plugin removes its data.' );
		}
		$total  = (int) get_sites(
			array(
				'network_id' => get_current_network_id(),
				'count'      => true,
			)
		);
		$bar    = \WP_CLI\Utils\make_progress_bar( 'Cleaning sites', $total );
		$failed = Lifecycle::purge_sites( fn() => $bar->tick() );
		$bar->finish();
		if ( array() !== $failed ) {
			WP_CLI::error( 'The database refused to remove the data from sites: ' . implode( ', ', $failed ) . '. Run the command again.' );
		}
		update_site_option( Lifecycle::CLEANED_OPTION, time() );
		WP_CLI::success( sprintf( "Removed the plugin's data from %d sites. You can now delete the plugin.", $total ) );
	}

	/**
	 * Say how a check went and exit 1 when it stopped on an error or a row failed.
	 *
	 * @param string $started When the run began (UTC).
	 */
	private function report_check( string $started ): void {
		global $wpdb;
		Status::forget_counts();
		$counts = Status::counts();
		$total  = array_sum( $counts );
		$ok     = (int) ( $counts['indexable'] ?? 0 );
		$failed = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . esc_sql( Lifecycle::table() ) . " WHERE gone = 0 AND local_status = 'failed' AND local_checked >= %s", $started ) );
		$error  = Jobs::status( 'inventory' )['last_error'] ?? Jobs::status( 'local_check' )['last_error'];
		if ( null !== $error || $failed > 0 ) {
			$what = null !== $error ? (string) $error : "{$failed} pages could not be reached.";
			WP_CLI::error( "The check stopped: {$what}" );
		}
		WP_CLI::success( sprintf( 'Checked %d pages: %d can be indexed, %d can\'t.', $total, $ok, $total - $ok ) );
	}

	/**
	 * Name the rows still waiting or failed after the drain; otherwise say how many were sent.
	 *
	 * @param int[] $ids The rows given.
	 */
	private function report_ping( array $ids ): void {
		$waiting = array();
		$failed  = array();
		$sent    = array();
		foreach ( array_unique( $ids ) as $id ) {
			$row   = (array) Urls::find( $id );
			$state = (string) ( $row['indexnow_state'] ?? '' );
			if ( in_array( $state, array( 'queued', 'waiting' ), true ) ) {
				$waiting[] = (string) $row['url'];
			} elseif ( 'failed' === $state ) {
				$failed[] = $row['url'] . ': ' . Log::cell( $row )['text'];
			} elseif ( 'sent' === $state ) {
				$sent[] = Log::cell( $row )['text'];
			}
		}
		if ( array() !== $waiting ) {
			WP_CLI::warning( 'Still waiting (held 10 minutes after the last ping, or not checked yet): ' . implode( ', ', $waiting ) );
		}
		if ( array() !== $failed ) {
			WP_CLI::error( implode( "\n", $failed ) );
		}
		if ( array() !== $sent ) {
			WP_CLI::success( sprintf( 'Sent %d URLs to IndexNow. %s', count( $sent ), $sent[0] ) );
		}
	}

	/**
	 * The tracked rows in the F1 rank as `list` prints them, filtered.
	 *
	 * @param ?string $local  A local status, or null.
	 * @param ?string $google A GOOGLE_FILTERS value, or null.
	 * @return array<int, array<string, string>>
	 */
	private function rows( ?string $local, ?string $google ): array {
		global $wpdb;
		$where = array( 'gone = 0' );
		if ( null !== $local ) {
			$where[] = $wpdb->prepare( 'local_status = %s', $local );
		}
		if ( null !== $google ) {
			$where[] = PagesTable::google_where( $google );
		}
		$columns = 'url, object_type, object_subtype, local_status, local_detail, google_reason, google_last_crawl, indexnow_state, indexnow_sent';
		$sql     = 'SELECT ' . $columns . ' FROM ' . esc_sql( Lifecycle::table() ) . ' WHERE ' . implode( ' AND ', $where ) . ' ' . Urls::RANK;
		$items   = array();
		for ( $offset = 0;; $offset += self::CHUNK ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is built from a fixed column list, esc_sql()'d table and where() fragments that are prepare()d.
			$chunk = (array) $wpdb->get_results( $sql . $wpdb->prepare( ' LIMIT %d OFFSET %d', self::CHUNK, $offset ), ARRAY_A );
			foreach ( $chunk as $row ) {
				$items[] = array(
					'url'               => (string) $row['url'],
					'type'              => 'home' === $row['object_type'] ? 'home' : (string) $row['object_subtype'],
					'local_status'      => (string) $row['local_status'],
					'local_detail'      => (string) $row['local_detail'],
					'google_reason'     => (string) $row['google_reason'],
					'google_last_crawl' => (string) $row['google_last_crawl'],
					'indexnow_state'    => (string) $row['indexnow_state'],
					'indexnow_sent'     => (string) $row['indexnow_sent'],
				);
			}
			if ( count( $chunk ) < self::CHUNK ) {
				return $items;
			}
		}
	}

	/**
	 * Create the table on first use (SPEC §11); exit 1 with the database error when it still isn't there.
	 */
	private function require_table(): void {
		if ( ! Lifecycle::ensure_table() ) {
			global $wpdb;
			WP_CLI::error( 'The table could not be created: ' . $wpdb->last_error );
		}
	}

	/**
	 * A wrong argument: say so and exit 2.
	 *
	 * @param string $message What is wrong.
	 * @return never
	 * @throws \LogicException Only if WP_CLI::halt() returns, which it doesn't.
	 */
	private function wrong( string $message ): void {
		WP_CLI::error( $message, false );
		WP_CLI::halt( 2 );
		throw new \LogicException( 'WP_CLI::halt() returned.' ); // Never reached; tells static analysis this method doesn't return.
	}
}
