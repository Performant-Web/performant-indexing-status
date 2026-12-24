<?php
/**
 * The Google tab (SPEC F7, F8): the steps, the key box, key saved, connected and Disconnect.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Google\Property;

/**
 * Prints the tab from the stored state only: no request to Google on render, and never the key
 * (only the account's address and the property are read). screen.js makes the calls.
 */
final class GoogleTab {

	/**
	 * Print the tab for the state we are in.
	 */
	public function render(): void {
		echo '<div class="perfindex-google">';
		echo '<h2>' . esc_html__( 'Google', 'performant-indexing-status' ) . '</h2>';
		if ( ! Credentials::available() ) {
			echo '<p class="perfindex-google-openssl">' . esc_html__( "This server's PHP has no openssl extension, so the plugin can't sign in to Google. Everything else works. Ask your host to switch openssl on.", 'performant-indexing-status' ) . '</p>';
		} else {
			$state = Property::state();
			if ( 'none' === $state ) {
				$this->render_steps();
				$this->render_key_form();
			} elseif ( 'key_saved' === $state ) {
				$this->render_key_saved();
			} else {
				$this->render_connected();
			}
			echo '<p class="notice notice-error inline perfindex-google-error" role="alert" hidden></p>';
			echo '<noscript><p>' . esc_html__( 'These buttons need JavaScript.', 'performant-indexing-status' ) . '</p></noscript>';
		}
		echo '</div>';
	}

	/**
	 * The numbered steps, one line each, with the names of Google's screens.
	 */
	private function render_steps(): void {
		echo '<p>' . esc_html__( 'To read Google\'s view of your pages, the plugin signs in as a service account in your own Google Cloud project. Nothing is shared with us.', 'performant-indexing-status' ) . '</p>';
		$steps = array(
			__( 'Open console.cloud.google.com and create a project, or choose one.', 'performant-indexing-status' ),
			__( 'Go to APIs & Services → Library, find "Google Search Console API", open it and press Enable.', 'performant-indexing-status' ),
			__( 'Go to IAM & Admin → Service accounts and press Create service account. Enter a Service account name, press Create and continue, then Done. It needs no role.', 'performant-indexing-status' ),
			__( 'Click the service account\'s email address, open the Keys tab, press Add key → Create new key, choose JSON and press Create. The file downloads once and can\'t be downloaded again. If Create new key is refused, your Google organization blocks service-account keys. That is the default for organizations created on or after 3 May 2024. An administrator can allow it for this project (the policy is iam.disableServiceAccountKeyCreation).', 'performant-indexing-status' ),
			__( 'Open search.google.com/search-console and open your property, then Settings → Users and permissions → Add user. Only an owner sees that page. Enter the service account\'s email address and choose the permission Full.', 'performant-indexing-status' ),
			__( 'Paste the contents of the downloaded file below, or choose the file, and press Save key.', 'performant-indexing-status' ),
		);
		echo '<ol class="perfindex-google-steps">';
		foreach ( $steps as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol>';
	}

	/**
	 * The paste box, the file input and Save.
	 */
	private function render_key_form(): void {
		echo '<p><label for="perfindex-google-key">' . esc_html__( "Paste the key file's contents", 'performant-indexing-status' ) . '</label><br>';
		echo '<textarea id="perfindex-google-key" class="perfindex-google-text large-text code" rows="8" disabled autocomplete="off" spellcheck="false"></textarea></p>';
		echo '<p><label for="perfindex-google-file">' . esc_html__( 'Or choose the key file', 'performant-indexing-status' ) . '</label> ';
		echo '<input type="file" id="perfindex-google-file" class="perfindex-google-file" accept=".json,application/json" disabled></p>';
		echo '<p><button type="button" class="button button-primary perfindex-google-save" disabled data-max="' . esc_attr( (string) Credentials::MAX_BYTES ) . '">' . esc_html__( 'Save key', 'performant-indexing-status' ) . '</button></p>';
	}

	/**
	 * A key and no property: Retry (or the choices it brings back), and Disconnect.
	 */
	private function render_key_saved(): void {
		/* translators: %s: the service account's email address. */
		echo '<p>' . esc_html( sprintf( __( 'Key saved for %s.', 'performant-indexing-status' ), (string) Credentials::email() ) ) . '</p>';
		echo '<div class="perfindex-google-pick">';
		/* translators: 1: home address, 2: the service account's email address. */
		$message = __( 'No Search Console property is chosen yet. In Search Console → Settings → Users and permissions, add %2$s as a user of the property for %1$s, then press Retry.', 'performant-indexing-status' );
		echo '<p class="perfindex-google-message">' . esc_html( sprintf( $message, home_url( '/' ), (string) Credentials::email() ) ) . '</p>';
		echo '<p><button type="button" class="button button-primary perfindex-google-retry" disabled>' . esc_html__( 'Retry', 'performant-indexing-status' ) . '</button> ';
		$this->render_disconnect();
		echo '</p></div>';
	}

	/**
	 * Connected as the account to the property, and Disconnect.
	 */
	private function render_connected(): void {
		/* translators: 1: the service account's email address, 2: the Search Console property. */
		$line = __( 'Connected as %1$s to %2$s', 'performant-indexing-status' );
		echo '<p class="perfindex-google-connected">' . esc_html( sprintf( $line, (string) Credentials::email(), (string) Property::get() ) ) . '</p>';
		echo '<p>';
		$this->render_disconnect();
		echo '</p>';
	}

	/**
	 * The Disconnect button, with the wording its confirm shows.
	 */
	private function render_disconnect(): void {
		echo '<button type="button" class="button perfindex-google-disconnect" disabled data-confirm="' . esc_attr__( 'Disconnect Google? The results already shown stay; new Google checks stop until you add a key again.', 'performant-indexing-status' ) . '">' . esc_html__( 'Disconnect', 'performant-indexing-status' ) . '</button>';
	}
}
