<?php
/**
 * Test-only fixture for tests/e2e/org-admin-visual.spec.ts. tests/ never ships (.distignore).
 *
 * Right-to-left without a language pack: while the option perfindex_e2e_rtl is 1, WordPress's locale
 * and its styles say rtl, so `<html dir="rtl">` and core's -rtl.css stylesheets load. The spec copies
 * this file into the tests site's wp-content/mu-plugins, and removes it and the option afterwards.
 *
 * @package Performant\IndexingStatus
 */

add_action(
	'init',
	static function () {
		if ( '1' !== (string) get_option( 'perfindex_e2e_rtl', '' ) ) {
			return;
		}
		$GLOBALS['wp_locale']->text_direction = 'rtl';
		wp_styles()->text_direction           = 'rtl';
	}
);
