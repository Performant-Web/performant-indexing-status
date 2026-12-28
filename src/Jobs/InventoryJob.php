<?php
/**
 * The inventory: reconcile the table with the site's public URLs, then trim to the cap (SPEC F1).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Jobs;

use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\SkipPatterns;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use Performant\IndexingStatus\Urls\DateArchives;
use WP_Post;
use WP_Term;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the posts table read by keyset; nothing to cache.

/**
 * Phases: home, posts (newest first), terms, archives, sweep, finish. At most 500 items a batch, or 20 seconds (SPEC §10).
 */
final class InventoryJob {

	const BATCH = 500;
	const NAME  = 'inventory';

	/**
	 * One batch of the job.
	 *
	 * @param array<string, mixed> $state The job's state.
	 * @return array<string, mixed> state, done, progress.
	 */
	public static function batch( array $state ): array {
		$state += array(
			'phase'  => 'home',
			'cursor' => array(),
			'total'  => 0,
			'done'   => 0,
			'left'   => 0,
			'live'   => array(),
		);
		if ( ! isset( $state['months'] ) ) {
			$state['months'] = DateArchives::enabled() ? DateArchives::months() : array();
		}
		if ( ! isset( $state['expected'] ) ) {
			$state['expected'] = self::expected() + count( $state['months'] );
		}
		/**
		 * The items this batch may still handle; the steps lower it by reference.
		 *
		 * @var int $left
		 */
		$left     = self::BATCH;
		$finished = false;
		while ( Jobs::time_left( self::NAME ) > 0.0 ) {
			if ( $left <= 0 ) { // phpcs:ignore Squiz.ControlStructures.ControlSignature -- the steps lower $left by reference.
				break;
			}
			if ( 'finish' === $state['phase'] ) {
				self::finish( $state );
				$finished = true;
				break;
			}
			$step = 'step_' . $state['phase'];
			if ( self::$step( $state, $left ) ) {
				$state['phase']  = array(
					'home'     => 'posts',
					'posts'    => 'terms',
					'terms'    => 'archives',
					'archives' => 'sweep',
					'sweep'    => 'finish',
				)[ $state['phase'] ];
				$state['cursor'] = array();
			}
		}
		return array(
			'state'    => $state,
			'done'     => $finished,
			'progress' => array(
				'done'  => $state['done'],
				'total' => max( $state['expected'], $state['done'] ),
			),
		);
	}

	/**
	 * Items to handle, for the progress bar: tracked posts plus non-empty terms.
	 */
	private static function expected(): int {
		$n = 0;
		foreach ( Urls::post_types() as $type ) {
			$n += (int) ( wp_count_posts( $type )->publish ?? 0 );
		}
		$terms = get_terms(
			array(
				'taxonomy'   => Urls::taxonomies(),
				'hide_empty' => true,
				'fields'     => 'count',
			)
		);
		return $n + ( is_numeric( $terms ) ? (int) $terms : 0 );
	}

	/**
	 * The home row.
	 *
	 * @param array<string, mixed> $state The state.
	 * @param int                  $left  Items left in this batch.
	 */
	private static function step_home( array &$state, int &$left ): bool {
		Urls::ensure_home_row();
		++$state['total'];
		--$left;
		return true;
	}

	/**
	 * Published posts, newest first.
	 *
	 * @param array<string, mixed> $state The state.
	 * @param int                  $left  Items left in this batch.
	 */
	private static function step_posts( array &$state, int &$left ): bool {
		global $wpdb;
		$types = Urls::post_types();
		if ( ! $types ) {
			return true;
		}
		$front  = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		$in     = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$args   = $types;
		$where  = '';
		$cursor = $state['cursor'];
		if ( $cursor ) {
			$where = ' AND ( post_modified_gmt < %s OR ( post_modified_gmt = %s AND ID < %d ) )';
			array_push( $args, $cursor['m'], $cursor['m'], $cursor['id'] );
		}
		$limit  = $left;
		$args[] = $front;
		$args[] = $limit;
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is one fixed fragment with %s/%d placeholders filled by prepare() below.
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list is built from the types.
				"SELECT ID, post_modified_gmt FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( {$in} ){$where} AND ID <> %d ORDER BY post_modified_gmt DESC, ID DESC LIMIT %d",
				$args
			)
		);
		_prime_post_caches( wp_list_pluck( (array) $rows, 'ID' ) );
		foreach ( (array) $rows as $r ) {
			if ( Jobs::time_left( self::NAME ) <= 0 ) {
				return false;
			}
			$state['cursor'] = array(
				'm'  => $r->post_modified_gmt,
				'id' => (int) $r->ID,
			);
			--$left;
			++$state['done'];
			$post = get_post( (int) $r->ID );
			if ( $post && Urls::post_left_out_by_pattern( $post ) ) {
				++$state['left'];
			} elseif ( $post && Urls::post_is_tracked( $post ) ) {
				++$state['total'];
				self::reconcile_post( $post, $state['total'] <= Urls::max() );
			}
		}
		return count( (array) $rows ) < $limit;
	}

	/**
	 * Terms with posts, by term id.
	 *
	 * @param array<string, mixed> $state The state.
	 * @param int                  $left  Items left in this batch.
	 */
	private static function step_terms( array &$state, int &$left ): bool {
		$taxonomies = Urls::taxonomies();
		if ( ! $taxonomies ) {
			return true;
		}
		$limit = $left;
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'hide_empty' => true,
				'orderby'    => 'term_id',
				'order'      => 'ASC',
				'number'     => $limit,
				'offset'     => (int) ( $state['cursor']['offset'] ?? 0 ),
			)
		);
		$terms = is_array( $terms ) ? $terms : array();
		foreach ( $terms as $term ) {
			if ( Jobs::time_left( self::NAME ) <= 0 ) {
				return false;
			}
			$state['cursor']['offset'] = (int) ( $state['cursor']['offset'] ?? 0 ) + 1;
			--$left;
			++$state['done'];
			$link = self::term_link( $term );
			if ( '' !== $link && SkipPatterns::matches( $link ) ) {
				++$state['left'];
				continue;
			}
			$url = self::term_url( $term );
			if ( '' !== $url ) {
				++$state['total'];
				self::reconcile_term( $term, $url, $state['total'] <= Urls::max() );
			}
		}
		return count( $terms ) < $limit;
	}

	/**
	 * Month archives of posts, newest first; the list was read once when the job began.
	 *
	 * @param array<string, mixed> $state The state.
	 * @param int                  $left  Items left in this batch.
	 */
	private static function step_archives( array &$state, int &$left ): bool {
		$offset = (int) ( $state['cursor']['offset'] ?? 0 );
		$slice  = array_slice( $state['months'], $offset, $left );
		foreach ( $slice as $month ) {
			if ( Jobs::time_left( self::NAME ) <= 0 ) {
				return false;
			}
			$state['cursor']['offset'] = ++$offset;
			--$left;
			++$state['done'];
			if ( SkipPatterns::matches( $month['url'] ) ) {
				++$state['left'];
			} elseif ( ! Urls::left_out( $month['url'] ) ) {
				++$state['total'];
				$state['live'][ $month['id'] ] = true;
				Urls::track_archive( $month, $state['total'] <= Urls::max() );
			}
		}
		return $offset >= count( $state['months'] );
	}

	/**
	 * Rows not gone, by id: mark gone what no longer is public, follow permalink changes.
	 *
	 * @param array<string, mixed> $state The state.
	 * @param int                  $left  Items left in this batch.
	 */
	private static function step_sweep( array &$state, int &$left ): bool {
		global $wpdb;
		$table = esc_sql( \Performant\IndexingStatus\Lifecycle::table() );
		$limit = $left;
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE gone = 0 AND id > %d ORDER BY id LIMIT %d", (int) ( $state['cursor']['id'] ?? 0 ), $limit ), ARRAY_A );
		foreach ( $rows as $row ) {
			if ( Jobs::time_left( self::NAME ) <= 0 ) {
				return false;
			}
			$state['cursor']['id'] = (int) $row['id'];
			--$left;
			if ( 'post' === $row['object_type'] ) {
				self::sweep_post( $row );
			} elseif ( 'term' === $row['object_type'] ) {
				self::sweep_term( $row );
			} elseif ( 'archive' === $row['object_type'] && empty( $state['live'][ (int) $row['object_id'] ] ) ) {
				Urls::delete( (int) $row['id'] ); // Never a removal ping for a month (SPEC F11).
			}
		}
		return count( $rows ) < $limit;
	}

	/**
	 * Trim, delete the finished gone rows, store the real total, start the next job.
	 *
	 * @param array<string, mixed> $state The state.
	 */
	private static function finish( array $state ): void {
		Urls::trim_to_cap();
		Urls::delete_finished_gone();
		Status::update_state(
			array(
				'total_urls'           => (int) $state['total'],
				'left_out_by_patterns' => (int) ( $state['left'] ?? 0 ),
			)
		);
		if ( ! empty( $state['then'] ) ) {
			Jobs::start( (string) $state['then'] );
		}
	}

	/**
	 * Bring a post's row up to date when it is missing or differs.
	 *
	 * @param WP_Post $post       A tracked post.
	 * @param bool    $within_cap Whether its place in the walk is within the cap; a missing row is added only then.
	 */
	private static function reconcile_post( WP_Post $post, bool $within_cap ): void {
		$row = Urls::find_by_object( 'post', $post->ID );
		if ( $row && ! (int) $row['gone']
			&& Urls::hash( (string) get_permalink( $post ) ) === $row['url_hash']
			&& $post->post_modified_gmt === $row['modified']
			&& ( '' !== $post->post_password ) === ( 'password' === $row['local_status'] )
		) {
			return;
		}
		Urls::track_post( $post, $within_cap );
	}

	/**
	 * A row whose post is gone, untracked or moved.
	 *
	 * @param array<string, mixed> $row The row.
	 */
	private static function sweep_post( array $row ): void {
		$post  = get_post( (int) $row['object_id'] );
		$front = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $row['object_id'];
		if ( $post && ! $front && Urls::post_left_out_by_pattern( $post ) ) {
			Urls::delete( (int) $row['id'] ); // Still public, only left out: no removal ping (SPEC F9).
			return;
		}
		if ( ! $post || $front || ! Urls::post_is_tracked( $post ) ) {
			Urls::mark_gone( (int) $row['id'] );
			return;
		}
		if ( Urls::hash( (string) get_permalink( $post ) ) !== $row['url_hash'] ) {
			// The row already exists and only moved, so it is reconciled whatever the table holds; trim_to_cap settles the count.
			Urls::track_post( $post, true );
		}
	}

	/**
	 * A row whose term is gone, empty, untracked or moved.
	 *
	 * @param array<string, mixed> $row The row.
	 */
	private static function sweep_term( array $row ): void {
		$term = get_term( (int) $row['object_id'], (string) $row['object_subtype'] );
		$live = $term instanceof WP_Term && $term->count > 0 && in_array( $term->taxonomy, Urls::taxonomies(), true );
		$link = $live ? self::term_link( $term ) : '';
		if ( '' !== $link && SkipPatterns::matches( $link ) ) {
			Urls::delete( (int) $row['id'] );
			return;
		}
		$url = $live ? self::term_url( $term ) : '';
		if ( '' === $url ) {
			Urls::mark_gone( (int) $row['id'] );
		} elseif ( Urls::hash( $url ) !== $row['url_hash'] ) {
			self::reconcile_term( $term, $url, true );
		}
	}

	/**
	 * A term's link, or '' when it has none.
	 *
	 * @param mixed $term A term.
	 */
	private static function term_link( $term ): string {
		if ( ! $term instanceof WP_Term ) {
			return '';
		}
		$url = get_term_link( $term );
		return is_wp_error( $url ) ? '' : (string) $url;
	}

	/**
	 * A term's public URL, or '' when it has none or it is left out.
	 *
	 * @param mixed $term A term.
	 */
	private static function term_url( $term ): string {
		$url = self::term_link( $term );
		return '' === $url || Urls::left_out( $url ) ? '' : $url;
	}

	/**
	 * Add or update a term's row: a moved URL retires the old row, a gone row with the URL is reused.
	 *
	 * @param WP_Term $term       The term.
	 * @param string  $url        Its URL.
	 * @param bool    $within_cap Whether its place in the walk is within the cap; a missing row is added only then.
	 */
	private static function reconcile_term( WP_Term $term, string $url, bool $within_cap ): void {
		$hash = Urls::hash( $url );
		$row  = Urls::find_by_object( 'term', $term->term_id );
		if ( $row && $hash === $row['url_hash'] && ! (int) $row['gone'] ) {
			return;
		}
		if ( $row && $hash !== $row['url_hash'] ) {
			if ( ! (int) $row['gone'] ) {
				Urls::mark_gone( (int) $row['id'] );
			}
			$row = null;
		}
		$row = $row ? $row : Urls::find_by_hash( $hash );
		if ( $row ) {
			Urls::update(
				(int) $row['id'],
				array(
					'gone'           => 0,
					'url'            => $url,
					'object_type'    => 'term',
					'object_subtype' => $term->taxonomy,
					'object_id'      => $term->term_id,
				)
			);
		} elseif ( $within_cap ) {
			Urls::insert(
				array(
					'url'            => $url,
					'object_type'    => 'term',
					'object_subtype' => $term->taxonomy,
					'object_id'      => $term->term_id,
				)
			);
		}
	}
}
