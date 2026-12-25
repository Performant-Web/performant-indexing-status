<?php
/**
 * Activation, migrations, per-site tables, deactivation, uninstall and the privacy-policy text.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

use WP_Site;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- schema work on our own table; nothing here is cached.

/**
 * Keeps the URL table and the stored data in step with the plugin's life (SPEC §9, §11, §14).
 */
final class Lifecycle {

	const DB_VERSION     = 1;
	const VERSION_OPTION = 'perfindex_db_version';
	const KEEP_OPTION    = 'perfindex_keep_data';
	const TABLE          = 'perfindex_urls';
	const LOG_TABLE      = 'perfindex_log';
	const CLEANED_OPTION = 'perfindex_cleaned';
	const SITES_PAGE     = 100;

	/**
	 * Everything uninstall deletes, by kind. Later components add theirs here (SPEC §9's storage table).
	 */
	const STORED = array(
		'options'         => array(
			'perfindex_indexnow_on',
			'perfindex_indexnow_key',
			'perfindex_db_version',
			'perfindex_google_key',
			'perfindex_google_property',
			'perfindex_state',
			'perfindex_keep_data',
			'perfindex_skip_patterns',
		),
		'network_options' => array( 'perfindex_cleaned' ),
		'option_prefix'   => 'perfindex_job_',
		'transients'      => array( 'perfindex_google_token', 'perfindex_google_done', 'perfindex_robots', 'perfindex_log_error' ),
		'hook_prefix'     => 'perfindex_',
		'as_group'        => 'perfindex',
	);

	/**
	 * Hook up migrations, per-site tables and the privacy-policy text.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		add_action( 'admin_init', array( self::class, 'add_privacy_policy_content' ) );
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ), 20 );
		// Before core drops the site's own tables at 10, while its options can still be read.
		add_action( 'wp_uninitialize_site', array( self::class, 'uninitialize_site' ), 5 );
	}

	/**
	 * Activation: the table for the current site only, network-wide or not (SPEC §11). No request, no event.
	 */
	public static function activate(): void {
		// Starting over after `cleanup --network`: tables may be made again (SPEC §14).
		delete_site_option( self::CLEANED_OPTION );
		if ( self::create_tables() ) {
			Urls::ensure_home_row();
		}
		// Reactivation brings the drain back when it was on (SPEC §14); a first activation schedules nothing.
		Jobs\Drain::ensure_scheduled();
	}

	/**
	 * Deactivation keeps every table and option (SPEC §14). Pending batches and the drain stop; job state stays.
	 */
	public static function deactivate(): void {
		Core\Jobs::stop_all();
	}

	/**
	 * Re-run the schema when the stored version is older than this code's, or missing.
	 */
	public static function maybe_upgrade(): void {
		self::ensure_table();
	}

	/**
	 * Create the table if this site has none yet; whether the table is usable. Never on a front-end load.
	 */
	public static function ensure_table(): bool {
		if ( self::cleaned() ) {
			return false;
		}
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::DB_VERSION ) {
			return true;
		}
		return self::create_tables();
	}

	/**
	 * Create or update the table and verify it. A failure is stored for the status header, never thrown.
	 */
	public static function create_tables(): bool {
		global $wpdb;
		if ( self::cleaned() ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// The error goes to the status header, not to the screen or debug.log (STANDARDS N1).
		$suppressed = $wpdb->suppress_errors( true );
		dbDelta( self::schema() );
		$error = self::verify( self::table(), self::schema(), (string) $wpdb->last_error );
		if ( '' === $error ) {
			dbDelta( self::log_schema() );
			$error = self::verify( self::log_table(), self::log_schema(), (string) $wpdb->last_error );
		}
		$wpdb->suppress_errors( $suppressed );

		if ( '' !== $error ) {
			delete_option( self::VERSION_OPTION );
			Status::update_state( array( 'table_error' => $error ) );
			return false;
		}
		update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		if ( null !== ( Status::state()['table_error'] ?? null ) ) {
			Status::update_state( array( 'table_error' => null ) );
		}
		return true;
	}

	/**
	 * Whether `cleanup --network` has already removed the network's data (SPEC §14).
	 * That command only runs on a network, so a single site never reads the option: it is not stored, and
	 * reading it would cost a query on every admin load (SPEC §10).
	 */
	public static function cleaned(): bool {
		return is_multisite() && false !== get_site_option( self::CLEANED_OPTION, false );
	}

	/**
	 * Uninstall (SPEC §14). The table stays when "Keep data" is ticked, on each site; the Google key goes regardless.
	 * On a network every site is walked, 100 at a time, unless `cleanup --network` already did it. No time check:
	 * networks too large for one request run that command first.
	 */
	public static function uninstall(): void {
		if ( is_multisite() ) {
			if ( ! self::cleaned() ) {
				self::purge_sites();
			}
		} else {
			self::purge( (bool) get_option( self::KEEP_OPTION, false ) );
		}
		delete_site_option( self::CLEANED_OPTION );
	}

	/**
	 * Purge every site of the current network, honouring each site's "Keep data".
	 *
	 * @param callable|null $tick Called with no arguments after each site (a progress bar).
	 * @return int[] The ids of sites whose purge raised a database error.
	 */
	public static function purge_sites( ?callable $tick = null ): array {
		$failed = array();
		for ( $offset = 0;; $offset += self::SITES_PAGE ) {
			$ids = get_sites(
				array(
					'fields'     => 'ids',
					'number'     => self::SITES_PAGE,
					'offset'     => $offset,
					'network_id' => get_current_network_id(),
					'orderby'    => 'id',
					'order'      => 'ASC',
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				if ( ! self::purge( (bool) get_option( self::KEEP_OPTION, false ) ) ) {
					$failed[] = (int) $id;
				}
				restore_current_blog();
				if ( null !== $tick ) {
					$tick();
				}
			}
			if ( count( $ids ) < self::SITES_PAGE ) {
				return $failed;
			}
		}
	}

	/**
	 * A new site on the network gets its own table.
	 *
	 * @param WP_Site $site The site core has just created.
	 */
	public static function initialize_site( WP_Site $site ): void {
		if ( self::cleaned() ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::create_tables();
		restore_current_blog();
	}

	/**
	 * A deleted site keeps nothing of ours, "Keep data" or not.
	 *
	 * @param WP_Site $site The site being deleted.
	 */
	public static function uninitialize_site( WP_Site $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::purge( false );
		restore_current_blog();
	}

	/**
	 * Suggested text for the site's privacy policy (CORE C13, SPEC §13).
	 */
	public static function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Performant Indexing Status', 'performant-indexing-status' ),
			wp_kses_post( wpautop( __( 'This site may use Performant Indexing Status to tell search engines when its public pages change, through IndexNow (api.indexnow.org), and to ask Google Search Console whether its public pages are indexed. Only the addresses of the site\'s public pages are sent; no information about visitors is stored or sent.', 'performant-indexing-status' ) ) )
		);
	}

	/**
	 * The table's name on the current site.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * The event log's table name on the current site (CORE C6).
	 */
	public static function log_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::LOG_TABLE;
	}

	/**
	 * Delete this site's options, transients and scheduled events, and drop the table unless kept.
	 *
	 * @param bool $keep_table Whether the URL rows stay.
	 * @return bool False when dropping a table raised a database error.
	 */
	private static function purge( bool $keep_table ): bool {
		global $wpdb;
		$job_options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::STORED['option_prefix'] ) . '%' ) );
		foreach ( array_merge( self::STORED['options'], $job_options ) as $option ) {
			delete_option( $option );
		}
		foreach ( self::STORED['transients'] as $transient ) {
			delete_transient( $transient );
		}
		self::unschedule();
		$ok = true;
		if ( ! $keep_table ) {
			foreach ( array( self::table(), self::log_table() ) as $name ) {
				$table = esc_sql( $name );
				$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- our table's name.
				$ok = $ok && '' === (string) $wpdb->last_error;
			}
		}
		return $ok;
	}

	/**
	 * Remove every WP-Cron event and Action Scheduler action of ours.
	 */
	private static function unschedule(): void {
		Core\Jobs::stop_all();
		Core\Jobs::delete_group();
	}

	/**
	 * What is wrong with a table after dbDelta, or '' when it has every column.
	 *
	 * @param string $name     The table's name.
	 * @param string $schema   The CREATE TABLE statement it came from.
	 * @param string $db_error The database's last error from the create.
	 */
	private static function verify( string $name, string $schema, string $db_error ): string {
		global $wpdb;
		$table = esc_sql( $name );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return '' !== $db_error ? $db_error : 'missing table: ' . $table;
		}
		$columns = $wpdb->get_col( "DESCRIBE {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our table's name.
		preg_match_all( '/^\s+([a-z_]+) [a-z]/m', $schema, $expected );
		$missing = array_diff( $expected[1], $columns );
		return array() === $missing ? '' : 'missing columns: ' . implode( ', ', $missing );
	}

	/**
	 * The event log's table (CORE C6, SPEC §9).
	 */
	private static function log_schema(): string {
		global $wpdb;
		return 'CREATE TABLE ' . self::log_table() . " (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	created datetime NOT NULL,
	kind varchar(16) NOT NULL DEFAULT '',
	result varchar(8) NOT NULL DEFAULT '',
	code smallint(6) NULL,
	message varchar(255) NOT NULL DEFAULT '',
	data longtext NULL,
	PRIMARY KEY  (id),
	KEY kind (kind,id),
	KEY created (created)
) " . $wpdb->get_charset_collate() . ';';
	}

	/**
	 * The table, in dbDelta's format (two spaces after PRIMARY KEY). Columns and indexes: SPEC §9.
	 */
	private static function schema(): string {
		global $wpdb;
		return 'CREATE TABLE ' . self::table() . " (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	url_hash char(32) NOT NULL,
	url text NOT NULL,
	object_type varchar(8) NOT NULL DEFAULT '',
	object_subtype varchar(32) NOT NULL DEFAULT '',
	object_id bigint(20) unsigned NOT NULL DEFAULT 0,
	modified datetime NOT NULL,
	gone tinyint(1) NOT NULL DEFAULT 0,
	local_status varchar(12) NOT NULL DEFAULT 'new',
	local_detail varchar(255) NOT NULL DEFAULT '',
	local_checked datetime NULL,
	google_verdict varchar(12) NULL,
	google_reason varchar(16) NULL,
	google_coverage varchar(255) NULL,
	google_last_crawl datetime NULL,
	google_canonical text NULL,
	google_user_canonical text NULL,
	google_link text NULL,
	google_checked datetime NULL,
	indexnow_state varchar(8) NOT NULL DEFAULT 'none',
	indexnow_code smallint(6) NULL,
	indexnow_detail varchar(255) NULL,
	recheck tinyint(1) NOT NULL DEFAULT 0,
	indexnow_queued datetime NULL,
	indexnow_sent datetime NULL,
	indexnow_next_try datetime NULL,
	indexnow_attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	UNIQUE KEY url_hash (url_hash),
	KEY local_status (local_status),
	KEY google_reason (google_reason),
	KEY object (object_type,object_id),
	KEY object_subtype (object_subtype),
	KEY modified (modified),
	KEY local_checked (local_checked),
	KEY indexnow (indexnow_state,indexnow_next_try),
	KEY recheck (recheck),
	KEY gone (gone)
) " . $wpdb->get_charset_collate() . ';';
	}
}
