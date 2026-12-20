<?php
/**
 * The run state behind the status header.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

/**
 * Reads and writes the run state: one JSON object in an option that isn't autoloaded (SPEC §9).
 * The status header (F8) and Site Health come with the screen.
 */
final class Status {

	const STATE_OPTION = 'perfindex_state';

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
}
