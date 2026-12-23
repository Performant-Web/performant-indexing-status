<?php
/**
 * The run state behind the status header, and the header's lines (SPEC F8, CORE C3).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

use Performant\IndexingStatus\Google\Credentials;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own table, named by us and escaped; nothing from users.

/**
 * Reads and writes the run state: one JSON object in an option that isn't autoloaded (SPEC §9).
 * Builds the status header's first matching line. Rendering it is the screen's job.
 */
final class Status {

	const STATE_OPTION = 'perfindex_state';
	const KEEP_OPTION  = 'perfindex_keep_data';

	/**
	 * The header's lines in SPEC F8's order, key => method. The first whose condition holds wins;
	 * milestones 2 and 3 insert theirs at their slots without reordering the rest.
	 */
	const LINES = array(
		'cleaned'        => 'cleaned_line',
		'table_error'    => 'table_error_line',
		'blog_public'    => 'blog_public_line',
		'google_denied'  => 'google_denied_line',
		'indexnow_key'   => 'indexnow_key_line',
		'unreachable'    => 'unreachable_line',
		'google_limited' => 'google_limited_line',
		'cap'            => 'cap_line',
		'checked'        => 'checked_line',
	);

	/**
	 * Row counts by local status, for the tracked rows; null until first asked this request.
	 *
	 * @var array<string, int>|null
	 */
	private static ?array $counts = null;

	/**
	 * The stored run state; an unreadable or missing value reads as empty.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$stored = get_option( self::STATE_OPTION, '' );
		$state  = is_string( $stored ) ? json_decode( $stored, true ) : null;
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Merge keys into the run state, keeping the others.
	 *
	 * @param array<string, mixed> $changes Keys to set; a null value is stored as null.
	 */
	public static function update_state( array $changes ): void {
		$state = array_merge( self::state(), $changes );
		update_option( self::STATE_OPTION, (string) wp_json_encode( $state ), false );
	}

	/**
	 * The status header: the first line whose condition holds, or the grey empty state.
	 *
	 * @return array{colour: string, text: string, fix: string, key: string}
	 */
	public static function header(): array {
		$state = self::state();
		foreach ( self::LINES as $key => $method ) {
			$line = self::{$method}( $state );
			if ( null !== $line ) {
				return $line + array( 'key' => $key );
			}
		}
		return array(
			'colour' => 'grey',
			'text'   => __( 'Nothing checked yet. Check now reads each public page the way a search engine would. It contacts only this site.', 'performant-indexing-status' ),
			'fix'    => '',
			'key'    => 'empty',
		);
	}

	/**
	 * Row counts by local status over the tracked (not gone) rows. One query per request; [] when the table is missing.
	 *
	 * @return array<string, int>
	 */
	public static function counts(): array {
		if ( null !== self::$counts ) {
			return self::$counts;
		}
		global $wpdb;
		$table      = esc_sql( Lifecycle::table() );
		$suppressed = $wpdb->suppress_errors( true );
		$rows       = $wpdb->get_results( "SELECT local_status, COUNT(*) AS n FROM {$table} WHERE gone = 0 GROUP BY local_status", ARRAY_A );
		$wpdb->suppress_errors( $suppressed );

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['local_status'] ] = (int) $row['n'];
		}
		self::$counts = $counts;
		return $counts;
	}

	/**
	 * The plugin's own fields for Copy diagnostics and Site Health (SPEC §9, CORE C8). Label => value, plain text.
	 * Never the Google key, the account's address or the property (Must never 5), and no URLs.
	 *
	 * @return array<string, string>
	 */
	public static function diagnostics(): array {
		$state   = self::state();
		$yes_no  = static fn( bool $on ): string => $on ? 'yes' : 'no';
		$present = self::table_present();
		$google  = array(
			'connected' => 'connected',
			'key_saved' => 'key saved',
			'none'      => 'not connected',
		);
		$fields  = array(
			'Plugin version'   => defined( 'PERFINDEX_VERSION' ) ? (string) PERFINDEX_VERSION : '',
			'Database version' => (string) get_option( 'perfindex_db_version', '' ),
			'Table present'    => $yes_no( $present ),
		);
		if ( $present ) {
			$counts  = self::counts();
			$fields += array(
				'Tracked URLs'   => (string) array_sum( $counts ),
				'Total URLs'     => (string) (int) ( $state['total_urls'] ?? 0 ),
				'Local status'   => self::format_counts( $counts ),
				'Google reasons' => self::format_counts( self::google_counts() ),
			);
		} else {
			$fields['Table error'] = self::one_line( (string) ( $state['table_error'] ?? '' ) );
		}
		$header  = self::header();
		$fields += array(
			'IndexNow'           => IndexNow\Queue::on() ? 'on' : 'off',
			'IndexNow last code' => isset( $state['last_ping_code'] ) ? (string) (int) $state['last_ping_code'] : '-',
			'Google'             => $google[ Google\Property::state() ] ?? 'not connected',
			'Keep data'          => (bool) get_option( self::KEEP_OPTION ) ? 'on' : 'off',
			'Status header'      => $header['colour'] . ' ' . $header['key'],
		);
		return $fields;
	}

	/**
	 * Whether our table exists, asked of the database (it can be dropped behind the plugin's back).
	 */
	private static function table_present(): bool {
		global $wpdb;
		$table = Lifecycle::table();
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	/**
	 * Tracked rows with a Google answer by reason, with the passes as "indexed". [] when none or the table is missing.
	 *
	 * @return array<string, int>
	 */
	private static function google_counts(): array {
		global $wpdb;
		$table      = esc_sql( Lifecycle::table() );
		$suppressed = $wpdb->suppress_errors( true );
		$rows       = $wpdb->get_results( "SELECT google_verdict, google_reason, COUNT(*) AS n FROM {$table} WHERE gone = 0 AND google_checked IS NOT NULL GROUP BY google_verdict, google_reason", ARRAY_A );
		$wpdb->suppress_errors( $suppressed );
		$counts = array();
		foreach ( (array) $rows as $row ) {
			$key            = 'pass' === $row['google_verdict'] ? 'indexed' : (string) $row['google_reason'];
			$key            = '' === $key ? 'unknown' : $key;
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * "name 3, other 1" for counts, or "none".
	 *
	 * @param array<string, int> $counts Name => count.
	 */
	private static function format_counts( array $counts ): string {
		ksort( $counts );
		$parts = array();
		foreach ( $counts as $name => $n ) {
			$parts[] = $name . ' ' . $n;
		}
		return array() === $parts ? 'none' : implode( ', ', $parts );
	}

	/**
	 * A stored error as one short line, without addresses.
	 *
	 * @param string $text The text.
	 */
	private static function one_line( string $text ): string {
		$text = (string) preg_replace( '#https?://\S+#i', '[address]', $text );
		return substr( (string) preg_replace( '/\s+/', ' ', $text ), 0, 200 );
	}

	/**
	 * Drop the memoised counts: after rows change within one request, and in tests.
	 */
	public static function forget_counts(): void {
		self::$counts = null;
	}

	/**
	 * Red: `wp performant-indexing cleanup --network` removed the data; no table is made until reactivation.
	 *
	 * @param array<string, mixed> $state The run state.
	 * @return array{colour: string, text: string, fix: string}|null
	 */
	private static function cleaned_line( array $state ): ?array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! Lifecycle::cleaned() ) {
			return null;
		}
		return self::line(
			'red',
			__( "The plugin's data was removed with `wp performant-indexing cleanup --network`. Delete the plugin, or deactivate and activate it again to start over.", 'performant-indexing-status' ),
			''
		);
	}

	/**
	 * Red: the table could not be created; tried again on each visit (state written by Lifecycle).
	 *
	 * @param array<string, mixed> $state The run state.
	 * @return array{colour: string, text: string, fix: string}|null
	 */
	private static function table_error_line( array $state ): ?array {
		$error = (string) ( $state['table_error'] ?? '' );
		if ( '' === $error ) {
			return null;
		}
		return self::line(
			'red',
			/* translators: %s: the database error. */
			sprintf( __( "The plugin's table could not be created: %s", 'performant-indexing-status' ), $error ),
			__( 'Deactivate and activate the plugin again; if this message stays, ask your host whether the database user may create tables.', 'performant-indexing-status' )
		);
	}

	/**
	 * Red: WordPress asks search engines not to index the site (read live, not from the state).
	 *
	 * @param array<string, mixed> $state The run state.
	 * @return array{colour: string, text: string, fix: string}|null
	 */
	private static function blog_public_line( array $state ): ?array {
		unset( $state );
		if ( '0' !== (string) get_option( 'blog_public' ) ) {
			return null;
		}
		return self::line(
			'red',
			__( 'WordPress is asking search engines not to index this site', 'performant-indexing-status' ),
			__( "Settings → Reading → untick 'Discourage search engines'", 'performant-indexing-status' )
		);
	}

	/**
	 * Amber: IndexNow's last answer was 403, so the engines could not read the key file (state written by the sender).
	 *
	 * @param array<string, mixed> $state The run state.
	 * @return array{colour: string, text: string, fix: string}|null
	 */
	private static function indexnow_key_line( array $state ): ?array {
		$address = (string) ( $state['indexnow_403'] ?? '' );
		if ( '' === $address ) {
			return null;
		}
		return self::line(
			'amber',
			/* translators: %s: the key file's address. */
			sprintf( __( 'IndexNow could not read the key file at %s', 'performant-indexing-status' ), $address ),
			IndexNow\Log::describe( 403, '', $address )['fix']
		);
	}

	/**
	 * Amber: the site's own request to itself failed (state written by the local check job).
	 *
	 * @param array<string, mixed> $state The run state.
	 * @return array{colour: string, text: string, fix: string}|null
	 */
	private static function unreachable_line( array $state ): ?array {
		$error = (string) ( $state['self_unreachable'] ?? '' );
		if ( '' === $error ) {
			return null;
		}
		return self::line(
			'amber',
			/* translators: %s: the error from the request to the site itself. */
			sprintf( __( 'This site could not reach itself: %s', 'performant-indexing-status' ), $error ),
			__( 'Your host may block requests from the site to itself. See Site Health → Status → loopback requests.', 'performant-indexing-status' )
		);
	}

	/**
	 * Red: Google answered 403 for the stored key (state written by the inspect job). Shown only while a key is stored, so Disconnect clears it.
	 *
	 * @param array<string, mixed> $state The run state.
	 * @return array{colour: string, text: string, fix: string}|null
	 */
	private static function google_denied_line( array $state ): ?array {
		if ( empty( $state['google_denied'] ) || ! Credentials::has_key() ) {
			return null;
		}
		return self::line(
			'red',
			__( 'The key no longer has access to this property', 'performant-indexing-status' ),
			/* translators: %s: the service account's address, to add as a user in Search Console. */
			sprintf( __( 'In Search Console → Settings → Users and permissions, add %s.', 'performant-indexing-status' ), (string) Credentials::email() )
		);
	}

	/**
	 * The headline of a Google stop (red: key refused, amber: limit or unreachable), as the header words it; null when none holds.
	 * The service account's address is left out: the CLI prints this, and Must never 5 keeps it off screens and logs.
	 */
	public static function google_text(): ?string {
		$state = self::state();
		foreach ( array( 'google_denied_line', 'google_limited_line' ) as $method ) {
			$line = self::{$method}( $state );
			if ( null !== $line ) {
				return $line['text'];
			}
		}
		return null;
	}

	/**
	 * Amber: Google's limit for the last day, quota or unreachable (state written by the inspect job). Gone after 24 hours.
	 *
	 * @param array<string, mixed> $state The run state.
	 * @return array{colour: string, text: string, fix: string}|null
	 */
	private static function google_limited_line( array $state ): ?array {
		$limit = is_array( $state['google_limited'] ?? null ) ? $state['google_limited'] : array();
		$when  = strtotime( (string) ( $limit['time'] ?? '' ) . ' UTC' );
		if ( false === $when || time() - $when >= DAY_IN_SECONDS ) {
			return null;
		}
		$texts = array(
			'quota'       => __( "Google's daily limit for this property is used up (2,000 inspections a day, shared with every tool). Try again tomorrow.", 'performant-indexing-status' ),
			'unreachable' => __( "Google isn't answering. Try again later.", 'performant-indexing-status' ),
		);
		$kind  = (string) ( $limit['kind'] ?? '' );
		if ( ! isset( $texts[ $kind ] ) ) {
			return null;
		}
		return self::line( 'amber', $texts[ $kind ], '' );
	}

	/**
	 * Amber: more URLs exist than the cap tracks (total written by the inventory).
	 *
	 * @param array<string, mixed> $state The run state.
	 * @return array{colour: string, text: string, fix: string}|null
	 */
	private static function cap_line( array $state ): ?array {
		$total = (int) ( $state['total_urls'] ?? 0 );
		if ( $total <= Urls::max() ) {
			return null;
		}
		return self::line(
			'amber',
			sprintf(
				/* translators: 1: tracked URLs, 2: all URLs. */
				__( '%1$s of %2$s URLs are tracked', 'performant-indexing-status' ),
				number_format_i18n( array_sum( self::counts() ) ),
				number_format_i18n( $total )
			),
			__( 'Only the most recently changed pages are tracked. A developer can raise the limit with the `perfindex_max_urls` filter.', 'performant-indexing-status' )
		);
	}

	/**
	 * Green: a check has run; how many tracked URLs can and can't be indexed.
	 *
	 * @param array<string, mixed> $state The run state.
	 * @return array{colour: string, text: string, fix: string}|null
	 */
	private static function checked_line( array $state ): ?array {
		$last = (string) ( $state['last_check'] ?? '' );
		if ( '' === $last ) {
			return null;
		}
		$counts    = self::counts();
		$indexable = $counts['indexable'] ?? 0;
		// Neither indexable nor new: a URL the check has looked at and found it can't be indexed.
		$blocked = array_sum( $counts ) - $indexable - ( $counts['new'] ?? 0 );
		return self::line(
			'green',
			sprintf(
				/* translators: 1: date and time of the last check, 2: URLs that can be indexed, 3: URLs that can't. */
				__( 'Last check %1$s: %2$s can be indexed, %3$s can\'t', 'performant-indexing-status' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $last . ' UTC' ) ),
				number_format_i18n( $indexable ),
				number_format_i18n( $blocked )
			),
			''
		);
	}

	/**
	 * One line's colour, text and fix.
	 *
	 * @param string $colour red, amber, green or grey.
	 * @param string $text   The text, with values filled in; escaped at render.
	 * @param string $fix    What to do, or '' when there is nothing to do.
	 * @return array{colour: string, text: string, fix: string}
	 */
	private static function line( string $colour, string $text, string $fix ): array {
		return array(
			'colour' => $colour,
			'text'   => $text,
			'fix'    => $fix,
		);
	}
}
