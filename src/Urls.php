<?php
/**
 * The URL rows and the hooks that keep them current between checks.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

use Performant\IndexingStatus\IndexNow\Queue;
use WP_Post;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own table; rows change on every save, so nothing is cached.

/**
 * Stores one row per public URL and updates it on saves and deletes. No HTTP request, nothing scheduled (SPEC F1, §10).
 */
final class Urls {

	const DEFAULT_MAX = 20000;

	/**
	 * Hook up the post and term hooks.
	 */
	public static function register(): void {
		add_action( 'transition_post_status', array( self::class, 'on_transition' ), 10, 3 );
		add_action( 'deleted_post', array( self::class, 'on_deleted_post' ), 10, 2 );
		add_action( 'edited_term', array( self::class, 'on_edited_term' ), 10, 3 );
		add_action( 'delete_term', array( self::class, 'on_delete_term' ), 10, 3 );
	}

	/**
	 * Post types we track: viewable ones, not attachments, through the filter.
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		$types = array_values( array_diff( array_filter( get_post_types(), 'is_post_type_viewable' ), array( 'attachment' ) ) );
		/**
		 * Filters the post types whose public URLs are tracked.
		 *
		 * @param string[] $types Post type names.
		 */
		return (array) apply_filters( 'perfindex_post_types', $types );
	}

	/**
	 * Taxonomies we track: the viewable ones, through the filter.
	 *
	 * @return string[]
	 */
	public static function taxonomies(): array {
		$taxonomies = array_values( array_filter( get_taxonomies(), 'is_taxonomy_viewable' ) );
		/**
		 * Filters the taxonomies whose term archives are tracked.
		 *
		 * @param string[] $taxonomies Taxonomy names.
		 */
		return (array) apply_filters( 'perfindex_taxonomies', $taxonomies );
	}

	/**
	 * The most rows we keep (SPEC F1).
	 */
	public static function max(): int {
		/**
		 * Filters the cap on tracked URLs.
		 *
		 * @param int $max The cap; never below 1.
		 */
		return max( 1, (int) apply_filters( 'perfindex_max_urls', self::DEFAULT_MAX ) );
	}

	/**
	 * The key of a URL: MD5 with scheme and host lower-cased and the fragment removed.
	 *
	 * @param string $url The URL as WordPress returns it.
	 */
	public static function hash( string $url ): string {
		$url = (string) preg_replace( '/#.*$/', '', $url );
		$url = (string) preg_replace_callback( '#^([a-z][a-z0-9+.-]*://[^/?]*)#i', static fn( $m ) => strtolower( $m[1] ), $url );
		return md5( $url );
	}

	/**
	 * Whether a post is published and of a tracked type, before any left-out rule.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function post_is_public( WP_Post $post ): bool {
		return 'publish' === $post->post_status && in_array( $post->post_type, self::post_types(), true );
	}

	/**
	 * Whether a URL is left out of tracking: by the owner's path patterns, then by the filter (SPEC F9).
	 *
	 * @param string $url The URL.
	 */
	public static function left_out( string $url ): bool {
		if ( SkipPatterns::matches( $url ) ) {
			return true;
		}
		/**
		 * Filters whether a URL is left out of tracking.
		 *
		 * @param bool   $skip Whether to skip it.
		 * @param string $url  The URL.
		 */
		return (bool) apply_filters( 'perfindex_skip_url', false, $url );
	}

	/**
	 * Whether a post has (or should have) a row.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function post_is_tracked( WP_Post $post ): bool {
		if ( ! self::post_is_public( $post ) ) {
			return false;
		}
		$url = (string) get_permalink( $post );
		return '' !== $url && ! self::left_out( $url );
	}

	/**
	 * Whether a public post is left out by a path pattern (not by the filter).
	 *
	 * @param WP_Post $post The post.
	 */
	public static function post_left_out_by_pattern( WP_Post $post ): bool {
		return self::post_is_public( $post ) && SkipPatterns::matches( (string) get_permalink( $post ) );
	}

	/**
	 * A row by id.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * A row by url hash.
	 *
	 * @param string $hash The hash.
	 * @return array<string, mixed>|null
	 */
	public static function find_by_hash( string $hash ): ?array {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE url_hash = %s", $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * A row by what it stands for.
	 *
	 * @param string $type Object type: post, term or home.
	 * @param int    $id   Object id.
	 * @return array<string, mixed>|null
	 */
	public static function find_by_object( string $type, int $id ): ?array {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE object_type = %s AND object_id = %d ORDER BY id LIMIT 1", $type, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Add a row; its id, or 0 on failure.
	 *
	 * @param array<string, mixed> $row Columns; defaults fill the rest.
	 */
	public static function insert( array $row ): int {
		global $wpdb;
		$defaults = array(
			'object_subtype'    => '',
			'object_id'         => 0,
			'modified'          => self::now(),
			'gone'              => 0,
			'local_status'      => 'new',
			'local_detail'      => '',
			'indexnow_state'    => 'none',
			'indexnow_attempts' => 0,
			'recheck'           => 0,
		);
		$data     = array_merge( $defaults, $row, array( 'url_hash' => self::hash( (string) $row['url'] ) ) );
		return false === $wpdb->insert( Lifecycle::table(), $data ) ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Change columns of a row.
	 *
	 * @param int                  $id     Row id.
	 * @param array<string, mixed> $fields Columns to set.
	 */
	public static function update( int $id, array $fields ): void {
		global $wpdb;
		$wpdb->update( Lifecycle::table(), $fields, array( 'id' => $id ) );
	}

	/**
	 * Mark a row gone: it is not checked any more. With IndexNow on, a row sent before is queued for its removal ping (SPEC F1, F4).
	 *
	 * @param int $id Row id.
	 */
	public static function mark_gone( int $id ): void {
		global $wpdb;
		if ( ! Queue::on() ) {
			self::update(
				$id,
				array(
					'gone'    => 1,
					'recheck' => 0,
				)
			);
			return;
		}
		$table = esc_sql( Lifecycle::table() );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET gone = 1, recheck = 0, indexnow_state = IF( indexnow_sent IS NULL, indexnow_state, 'queued' ), indexnow_queued = IF( indexnow_sent IS NULL, indexnow_queued, %s ), indexnow_attempts = IF( indexnow_sent IS NULL, indexnow_attempts, 0 ) WHERE id = %d", self::now(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Delete a row outright: no removal ping, nothing queued, its log entries stay (SPEC F9).
	 *
	 * @param int $id Row id.
	 */
	public static function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( Lifecycle::table(), array( 'id' => $id ) );
	}

	/**
	 * How many rows are not gone.
	 */
	public static function count_tracked(): int {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE gone = 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * The F1 rank: home, posts, terms, then month archives, newest first. One constant for the cap and the Google run.
	 */
	const RANK = "ORDER BY CASE object_type WHEN 'home' THEN 0 WHEN 'post' THEN 1 WHEN 'term' THEN 2 WHEN 'archive' THEN 3 ELSE 4 END, modified DESC, id DESC";

	/**
	 * The ids of the first tracked rows by the F1 rank (SPEC F6).
	 *
	 * @param int $limit How many.
	 * @return list<int>
	 */
	public static function ranked_ids( int $limit ): array {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE gone = 0 " . self::RANK . ' LIMIT %d', max( 0, $limit ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return array_values( array_map( 'intval', (array) $ids ) );
	}

	/**
	 * Delete the tracked rows beyond the cap, lowest rank first: home, then posts, then terms, newest first (SPEC F1).
	 *
	 * @return int Rows deleted.
	 */
	public static function trim_to_cap(): int {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		$rank  = self::RANK;
		// A derived table, because MySQL won't select from the table it deletes from.
		$sql = $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ( SELECT id FROM ( SELECT id FROM {$table} WHERE gone = 0 {$rank} LIMIT %d, 18446744073709551615 ) AS beyond )", self::max() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Add or update a month-archive row: a changed modified or URL is written; a missing row is added only within the cap (SPEC F11).
	 *
	 * @param array{id:int,url:string,modified:string} $month      The month.
	 * @param bool                                     $within_cap Whether its place in the walk is within the cap.
	 */
	public static function track_archive( array $month, bool $within_cap ): void {
		$row  = self::find_by_object( 'archive', $month['id'] );
		$hash = self::hash( $month['url'] );
		if ( $row ) {
			if ( $hash !== $row['url_hash'] || $month['modified'] !== $row['modified'] || (int) $row['gone'] ) {
				self::update(
					(int) $row['id'],
					array(
						'url'      => $month['url'],
						'url_hash' => $hash,
						'modified' => $month['modified'],
						'gone'     => 0,
					)
				);
			}
			return;
		}
		if ( $within_cap && ! self::find_by_hash( $hash ) ) {
			self::insert(
				array(
					'url'            => $month['url'],
					'object_type'    => 'archive',
					'object_subtype' => 'month',
					'object_id'      => $month['id'],
					'modified'       => $month['modified'],
				)
			);
		}
	}

	/**
	 * Delete gone rows nothing is waiting on: all of them, or with IndexNow on only those never pinged (SPEC F1).
	 *
	 * @return int Rows deleted.
	 */
	public static function delete_finished_gone(): int {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		$extra = get_option( 'perfindex_indexnow_on' ) ? ' AND indexnow_sent IS NULL' : '';
		return (int) $wpdb->query( "DELETE FROM {$table} WHERE gone = 1{$extra}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * The home row: created when missing, otherwise touched. Called on activation.
	 */
	public static function ensure_home_row(): void {
		self::guard(
			static function (): void {
				self::sync_home_row();
			}
		);
	}

	/**
	 * A post changed status or was saved.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       The post.
	 */
	public static function on_transition( $new_status, $old_status, $post ): void {
		if ( wp_is_post_revision( $post ) || ! Lifecycle::ensure_table() ) {
			return;
		}
		self::guard(
			static function () use ( $post, $new_status, $old_status ): void {
				if ( 'post' === $post->post_type && ( 'publish' === $new_status ) !== ( 'publish' === $old_status ) ) {
					Queue::home();
				}
				if ( self::is_front_page( $post->ID ) ) {
					if ( 'publish' === $post->post_status ) {
						self::sync_home_row( true );
					}
				} elseif ( self::post_is_tracked( $post ) ) {
					self::track_post( $post, false, true );
				} else {
					$row = self::find_by_object( 'post', $post->ID );
					if ( $row && self::post_left_out_by_pattern( $post ) ) {
						self::delete( (int) $row['id'] );
					} elseif ( $row && ! (int) $row['gone'] ) {
						self::mark_gone( (int) $row['id'] );
					}
				}
			}
		);
	}

	/**
	 * A post was deleted for good.
	 *
	 * @param int          $post_id Post id.
	 * @param WP_Post|null $post    The post, as it was.
	 */
	public static function on_deleted_post( $post_id, $post = null ): void {
		if ( ! Lifecycle::ensure_table() ) {
			return;
		}
		self::guard(
			static function () use ( $post_id, $post ): void {
				if ( $post instanceof WP_Post && 'post' === $post->post_type && 'publish' === $post->post_status ) {
					Queue::home();
				}
				$row = self::find_by_object( 'post', (int) $post_id );
				if ( $row ) {
					self::mark_gone( (int) $row['id'] );
				}
			}
		);
	}

	/**
	 * A term was edited: its row is marked changed. Rows for terms come from the inventory.
	 *
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Term taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function on_edited_term( $term_id, $tt_id, $taxonomy ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! in_array( $taxonomy, self::taxonomies(), true ) || ! Lifecycle::ensure_table() ) {
			return;
		}
		self::guard(
			static function () use ( $term_id, $taxonomy ): void {
				$row = self::find_by_object( 'term', (int) $term_id );
				$url = $row ? get_term_link( (int) $term_id, $taxonomy ) : '';
				if ( $row && is_string( $url ) && SkipPatterns::matches( $url ) ) {
					self::delete( (int) $row['id'] );
				} elseif ( $row ) {
					self::update( (int) $row['id'], array( 'modified' => self::now() ) + Queue::fields() + self::recheck_fields() );
				}
			}
		);
	}

	/**
	 * A term was deleted.
	 *
	 * @param mixed  $term     Term id.
	 * @param int    $tt_id    Term taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function on_delete_term( $term, $tt_id, $taxonomy ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! in_array( $taxonomy, self::taxonomies(), true ) || ! Lifecycle::ensure_table() ) {
			return;
		}
		self::guard(
			static function () use ( $term ): void {
				$row = self::find_by_object( 'term', (int) $term );
				if ( $row ) {
					self::mark_gone( (int) $row['id'] );
				}
			}
		);
	}

	/**
	 * Keep or create the row of a tracked post, following a permalink change.
	 *
	 * The hooks add a row only while the table is under the cap. The inventory passes $ignore_cap
	 * when the post's place in the rank is within the cap, and trims the rest at the end (SPEC F1).
	 *
	 * @param WP_Post $post       The tracked post.
	 * @param bool    $ignore_cap Insert even when the table is at the cap.
	 * @param bool    $queue      Queue the row for IndexNow when it is on: the save hooks do, the inventory never does (SPEC F4).
	 */
	public static function track_post( WP_Post $post, bool $ignore_cap = false, bool $queue = false ): void {
		$url  = (string) get_permalink( $post );
		$hash = self::hash( $url );
		$row  = self::find_by_object( 'post', $post->ID );
		if ( $row && $row['url_hash'] !== $hash ) {
			if ( ! (int) $row['gone'] ) {
				self::mark_gone( (int) $row['id'] );
			}
			$row = null;
		}
		$fields = array(
			'url'      => $url,
			'modified' => $post->post_modified_gmt && '0000-00-00 00:00:00' !== $post->post_modified_gmt ? $post->post_modified_gmt : self::now(),
		) + ( $queue ? Queue::fields() : array() ) + self::recheck_fields();

		if ( ! $row ) {
			$row = self::find_by_hash( $hash );
			if ( ! $row ) {
				if ( $ignore_cap || self::count_tracked() < self::max() ) {
					self::insert(
						array(
							'url'            => $url,
							'object_type'    => 'post',
							'object_subtype' => $post->post_type,
							'object_id'      => $post->ID,
							'modified'       => $fields['modified'],
							'local_status'   => '' !== $post->post_password ? 'password' : 'new',
						) + ( $queue ? Queue::fields() : array() ) + self::recheck_fields()
					);
				}
				return;
			}
			$fields += array(
				'gone'           => 0,
				'object_type'    => 'post',
				'object_subtype' => $post->post_type,
				'object_id'      => $post->ID,
			);
		}

		if ( '' !== $post->post_password ) {
			$fields['local_status'] = 'password';
		} elseif ( 'password' === $row['local_status'] ) {
			$fields['local_status'] = 'new';
		}
		if ( (int) $row['gone'] ) {
			$fields['gone'] = 0;
		}
		self::update( (int) $row['id'], $fields );
	}

	/**
	 * Create the home row or update it (the static front page counts as it).
	 *
	 * @param bool $queue Queue the row for IndexNow when it is on.
	 */
	private static function sync_home_row( bool $queue = false ): void {
		global $wpdb;
		$front = self::front_page_id();
		$table = esc_sql( Lifecycle::table() );
		$row   = $wpdb->get_row( "SELECT * FROM {$table} WHERE object_type = 'home' ORDER BY id LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $front ) {
			$front_row = self::find_by_object( 'post', $front );
			if ( $front_row && ! (int) $front_row['gone'] ) {
				self::mark_gone( (int) $front_row['id'] );
			}
		}
		if ( ! $row ) {
			self::insert(
				array(
					'url'         => home_url( '/' ),
					'object_type' => 'home',
					'object_id'   => $front,
				) + ( $queue ? Queue::fields() : array() )
			);
			return;
		}
		self::update(
			(int) $row['id'],
			array(
				'object_id' => $front,
				'modified'  => self::now(),
				'gone'      => 0,
			) + ( $queue ? Queue::fields() : array() ) + self::recheck_fields()
		);
	}

	/**
	 * The static front page's id, or 0 when the home page shows posts or the page is missing.
	 */
	private static function front_page_id(): int {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return 0;
		}
		$id = (int) get_option( 'page_on_front' );
		return $id && get_post( $id ) ? $id : 0;
	}

	/**
	 * Whether a post is the static front page.
	 *
	 * @param int $post_id Post id.
	 */
	private static function is_front_page( int $post_id ): bool {
		return 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post_id;
	}

	/**
	 * Columns that mark a row for another check, once a check has run or IndexNow is on (SPEC F2).
	 *
	 * @return array<string, int>
	 */
	private static function recheck_fields(): array {
		$on = ! empty( Status::state()['check_ran'] ) || get_option( 'perfindex_indexnow_on' );
		return $on ? array( 'recheck' => 1 ) : array();
	}

	/**
	 * Run a hook's work so that a database error never reaches the save.
	 *
	 * @param callable $work The work.
	 */
	private static function guard( callable $work ): void {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			$work();
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * Now, UTC, as stored.
	 */
	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}
}
