<?php
/**
 * Generates the idempotency key Send4 dedupes on for 24 hours.
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * {form_key}:{entry}:{suffix}, at most 191 characters.
 */
class Send4_Submission_Id {

	const MAX_LENGTH    = 191;
	const SECRET_OPTION = 'send4_id_secret';
	const SUFFIX_LENGTH = 12;

	/**
	 * Build the id for a submission.
	 *
	 * When the form plugin gives us a real entry id the suffix is derived from
	 * it, so a plugin that fires its hook twice for one entry produces the same
	 * id and Send4 dedupes it. Without one — Contact Form 7 stores no entries,
	 * and WPForms Lite always reports entry id 0 — the suffix is random. That
	 * asymmetry is deliberate: a constant id on the Lite path would make Send4's
	 * 24 hour dedupe window swallow every lead after the first while the plugin
	 * cheerfully logged 202s.
	 *
	 * @param Send4_Submission $submission Captured submission.
	 * @param int|null         $timestamp  Override for tests.
	 * @return string
	 */
	public static function generate( Send4_Submission $submission, $timestamp = null ): string {
		$timestamp = null === $timestamp ? time() : (int) $timestamp;
		$entry_id  = null === $submission->entry_id ? 0 : (int) $submission->entry_id;

		if ( $entry_id > 0 ) {
			$entry  = (string) $entry_id;
			$suffix = substr(
				hash_hmac( 'sha256', $submission->form_key . '|' . $entry, self::secret() ),
				0,
				self::SUFFIX_LENGTH
			);
		} else {
			$entry  = (string) $timestamp;
			$suffix = self::random_suffix();
		}

		$tail   = ':' . $entry . ':' . $suffix;
		$budget = self::MAX_LENGTH - strlen( $tail );
		$key    = strlen( $submission->form_key ) > $budget ? substr( $submission->form_key, 0, $budget ) : $submission->form_key;

		return $key . $tail;
	}

	/**
	 * A secret owned by this plugin, created on first use.
	 *
	 * Deliberately not wp_salt(): the suffix is transmitted to and stored by a
	 * third party, and a WordPress authentication salt must never be an input to
	 * anything that leaves the site.
	 *
	 * @return string
	 */
	public static function secret(): string {
		$secret = get_option( self::SECRET_OPTION, '' );

		if ( is_string( $secret ) && 32 <= strlen( $secret ) ) {
			return $secret;
		}

		// Two first submissions at once each made a secret, and the one written
		// last replaced the other: the entry the first was made for would get
		// a different id if it were ever sent again, and Send4 would take it
		// for a new lead. add_option() does not help, as WordPress writes it
		// as an upsert. INSERT IGNORE lets only the first writer in, and
		// everyone reads back what it wrote.
		global $wpdb;

		$secret = self::random_hex( 32 );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a write only the first request may make, then the value it made; the caches are dropped below.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::SECRET_OPTION,
				$secret
			)
		);
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::SECRET_OPTION ) );
		// phpcs:enable

		wp_cache_delete( self::SECRET_OPTION, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $notoptions ) && isset( $notoptions[ self::SECRET_OPTION ] ) ) {
			unset( $notoptions[ self::SECRET_OPTION ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}

		if ( is_string( $stored ) && 32 <= strlen( $stored ) ) {
			return $stored;
		}

		// Something not a secret is stored there: replaced, as before.
		update_option( self::SECRET_OPTION, $secret, false );

		return $secret;
	}

	/**
	 * Random hex for the no-entry-id path.
	 *
	 * @return string
	 */
	private static function random_suffix(): string {
		return substr( self::random_hex( self::SUFFIX_LENGTH ), 0, self::SUFFIX_LENGTH );
	}

	/**
	 * N hex characters from the best source available.
	 *
	 * @param int $length Characters wanted.
	 * @return string
	 */
	private static function random_hex( $length ): string {
		$bytes = max( 1, (int) ceil( $length / 2 ) );

		if ( function_exists( 'random_bytes' ) ) {
			try {
				return substr( bin2hex( random_bytes( $bytes ) ), 0, $length );
			} catch ( Exception $e ) {
				unset( $e );
			}
		}

		$fallback = '';

		while ( strlen( $fallback ) < $length ) {
			$fallback .= str_pad( dechex( wp_rand( 0, 65535 ) ), 4, '0', STR_PAD_LEFT );
		}

		return substr( $fallback, 0, $length );
	}
}
