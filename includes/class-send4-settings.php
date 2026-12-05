<?php
/**
 * Option storage. Every read/write of plugin state goes through here.
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Typed accessors over the two options the plugin owns.
 */
class Send4_Settings {

	const CONNECTION_OPTION = 'send4_connection';
	const FORMS_OPTION      = 'send4_forms';
	const STATUS_OPTION     = 'send4_form_status';
	const BASE_URL_OPTION   = 'send4_api_base_url';
	const DEFAULT_BASE_URL  = 'https://app.send4.ai';

	/**
	 * The per-form keys that describe the last delivery rather than configure
	 * the form. They live in STATUS_OPTION, never in FORMS_OPTION.
	 */
	const STATUS_KEYS = array( 'last_status', 'last_at', 'last_error' );

	/**
	 * Connection settings: client id, secret, and what the last handshake said.
	 *
	 * @return array{client_id:string,client_secret:string,client_name:string,connected_at:string}
	 */
	public static function connection() {
		$stored = get_option( self::CONNECTION_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$connection = array(
			'client_id'     => '',
			'client_secret' => '',
			'client_name'   => '',
			'connected_at'  => '',
		);

		// This plugin only ever stores strings here. Anything else, in an option
		// edited by hand or restored from somewhere, reads as not set instead of
		// reaching substr() as an array.
		foreach ( array_keys( $connection ) as $key ) {
			if ( isset( $stored[ $key ] ) && is_scalar( $stored[ $key ] ) ) {
				$connection[ $key ] = (string) $stored[ $key ];
			}
		}

		return $connection;
	}

	/**
	 * Persist connection settings, merging over what is stored.
	 *
	 * @param array $values Partial connection settings.
	 * @return void
	 */
	public static function update_connection( array $values ): void {
		update_option( self::CONNECTION_OPTION, array_merge( self::connection(), $values ), false );
	}

	/**
	 * Forget the credentials and everything derived from them.
	 *
	 * @return void
	 */
	public static function disconnect(): void {
		delete_option( self::CONNECTION_OPTION );
		Send4_Connect_Attempt::forget();
		Send4_Api_Client::forget_token();
		Send4_Minimum_Version::forget();
	}

	/**
	 * Could this be a Send4 API client secret?
	 *
	 * Send4 issues `secret_` and 48 letters and digits. The check is a little
	 * wider than that, letters, digits, "_" and "-", 16 to 255 of them, so a
	 * future Send4 key never locks out a site still running this version.
	 * What it never admits is whitespace, markup or anything else
	 * sanitize_text_field() would change.
	 *
	 * @param mixed $secret Candidate secret.
	 * @return bool
	 */
	public static function is_client_secret( $secret ): bool {
		return is_string( $secret ) && 1 === preg_match( '/\A[A-Za-z0-9_-]{16,255}\z/', $secret );
	}

	/**
	 * True when both halves of the credential are present.
	 *
	 * @return bool
	 */
	public static function has_credentials(): bool {
		$connection = self::connection();

		return '' !== $connection['client_id'] && '' !== $connection['client_secret'];
	}

	/**
	 * The API root, without a trailing slash.
	 *
	 * Constant wins over option so a container can pin it without touching the
	 * database, and the settings screen shows (read-only) where it points.
	 *
	 * @return string
	 */
	public static function base_url() {
		if ( defined( 'SEND4_API_BASE_URL' ) && '' !== SEND4_API_BASE_URL ) {
			return untrailingslashit( SEND4_API_BASE_URL );
		}

		$option = get_option( self::BASE_URL_OPTION, '' );

		if ( is_string( $option ) && '' !== $option ) {
			return untrailingslashit( $option );
		}

		return self::DEFAULT_BASE_URL;
	}

	/**
	 * The API root as the screens and the CLI print it: without a username
	 * or password, which an address behind a proxy can carry, and which a
	 * screenshot or a support request has no business holding.
	 *
	 * @param string|null $url Address, defaults to the configured one.
	 * @return string
	 */
	public static function display_base_url( $url = null ): string {
		$url   = null === $url ? self::base_url() : (string) $url;
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ( ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) ) ) {
			return $url;
		}

		return ( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '' )
			. $parts['host']
			. ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' )
			. ( isset( $parts['path'] ) ? $parts['path'] : '' );
	}

	/**
	 * Where "Open web app" goes: the configured Send4, or app.send4.ai when
	 * the configured address is not one this plugin would send anything to.
	 *
	 * An option is not trusted with where the administrator's browser goes
	 * any more than with where the leads go: a tampered one would otherwise
	 * turn a button on every Send4 screen into a link to anywhere.
	 *
	 * @return string
	 */
	public static function web_app_url(): string {
		return self::base_url_is_allowed() ? self::display_base_url() : self::DEFAULT_BASE_URL;
	}

	/**
	 * True when the base URL is pinned by a constant and must not be edited.
	 *
	 * @return bool
	 */
	public static function base_url_is_locked(): bool {
		return defined( 'SEND4_API_BASE_URL' ) && '' !== SEND4_API_BASE_URL;
	}

	/**
	 * Is the configured base URL somewhere we are willing to send a bearer token?
	 *
	 * The submission POST is made by the server, on an anonymous visitor's
	 * request, carrying a credential. A writable destination would therefore be
	 * an exfiltration and SSRF primitive for any other plugin's option-write
	 * bug, so the destination is allow-listed rather than merely validated.
	 *
	 * @param string|null $url URL to check, defaults to the configured one.
	 * @return bool
	 */
	public static function base_url_is_allowed( $url = null ) {
		$url   = null === $url ? self::base_url() : (string) $url;
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		// Every path is appended to this address, so a query or a fragment in
		// it would carry them into the middle of every request. Userinfo is
		// allowed: a proxy in front of a development Send4 may ask for it, and
		// the screens show the address without it (display_base_url()).
		if ( isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );

		if ( ! self::is_hostname( $host ) ) {
			return false;
		}

		if ( 'https' === $scheme ) {
			return self::is_send4_host( $host );
		}

		// Plain HTTP is for development only, where there is no TLS to verify,
		// and only on a site that says it is one: see development_is_allowed().
		return 'http' === $scheme && self::is_development_host( $host );
	}

	/**
	 * Is this somewhere we are willing to send the administrator's browser?
	 *
	 * The Connect button ends in a redirect to whatever authorize_url the API
	 * answered with. No credential travels with the browser, so the concern is
	 * not exfiltration but where the administrator lands: a redirect to an
	 * arbitrary host is a phishing primitive, and the API is trusted with the
	 * submissions, not with the administrator's browser. So the destination
	 * is checked the way the API destination is, rather than taken on faith.
	 *
	 * Broader than base_url_is_allowed() on purpose. A development Laravel app
	 * is reached by the container over plain HTTP, but sends the browser to its
	 * own https://*.local address, and that has to keep working. Userinfo is
	 * refused outright: "https://app.send4.ai@evil.com" parses one way in PHP
	 * and another in a browser, and a check that reads it differently from
	 * the thing that follows it is not a check.
	 *
	 * @param string $url URL to check.
	 * @return bool
	 */
	public static function authorize_url_is_allowed( $url ) {
		$parts = wp_parse_url( (string) $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );

		if ( ! self::is_hostname( $host ) ) {
			return false;
		}

		if ( 'https' === $scheme ) {
			return self::is_send4_host( $host ) || self::is_development_host( $host );
		}

		return 'http' === $scheme && self::is_development_host( $host );
	}

	/**
	 * A host name a browser reads the way PHP does: letters, digits and
	 * hyphens in dot-separated labels, or the IPv6 loopback.
	 *
	 * WordPress's wp_parse_url() takes `https://evil.com\.send4.ai` to have the host
	 * `evil.com\.send4.ai`, which ends in .send4.ai. A browser turns the
	 * backslash into a slash and goes to evil.com. A host with anything in
	 * it that a host name cannot hold is refused before the suffix is read.
	 *
	 * @param string $host Lower-cased host, as wp_parse_url() gives it.
	 * @return bool
	 */
	private static function is_hostname( $host ): bool {
		return '[::1]' === $host || 1 === preg_match( '/\A[a-z0-9-]+(?:\.[a-z0-9-]+)*\z/', $host );
	}

	/**
	 * Either send4.ai itself or one of its subdomains. The match is on a label
	 * boundary, so notsend4.ai and send4.ai.evil.com both fail.
	 *
	 * @param string $host Lower-cased hostname.
	 * @return bool
	 */
	private static function is_send4_host( $host ): bool {
		return 'send4.ai' === $host || self::host_ends_with( $host, '.send4.ai' );
	}

	/**
	 * A developer's own machine, on a site that may be pointed at one.
	 *
	 * @param string $host Lower-cased hostname.
	 * @return bool
	 */
	private static function is_development_host( $host ): bool {
		return self::names_a_development_machine( $host ) && self::development_is_allowed();
	}

	/**
	 * A developer's own machine, as a browser or a container would name it.
	 *
	 * @param string $host Lower-cased hostname.
	 * @return bool
	 */
	private static function names_a_development_machine( $host ): bool {
		// The IPv6 loopback with its brackets: that is how wp_parse_url()
		// gives the host of http://[::1]:8000.
		$local = array( 'localhost', '127.0.0.1', '[::1]', 'host.docker.internal' );

		return in_array( $host, $local, true ) || self::host_ends_with( $host, '.local' );
	}

	/**
	 * May this site be pointed at a development machine?
	 *
	 * Not on an option's say-so. The allow-list exists so that another plugin's
	 * option-write bug cannot move the destination, and to a production server
	 * `http://localhost:9200` is not a developer's Send4 but a service of its
	 * own, which would be sent this site's credentials. So it takes somebody
	 * with the site's files: the site calls itself local or development
	 * (WP_ENVIRONMENT_TYPE), or wp-config.php pins the destination to a
	 * development address with SEND4_API_BASE_URL.
	 *
	 * @return bool
	 */
	public static function development_is_allowed(): bool {
		$allowed = in_array( wp_get_environment_type(), array( 'local', 'development' ), true );

		if ( ! $allowed && self::base_url_is_locked() ) {
			$pinned  = wp_parse_url( SEND4_API_BASE_URL, PHP_URL_HOST );
			$allowed = is_string( $pinned ) && self::names_a_development_machine( strtolower( $pinned ) );
		}

		/**
		 * Whether this site may send to, and be sent to approve on, a
		 * development machine: localhost, host.docker.internal, *.local.
		 *
		 * @param bool $allowed True on a local or development site, or when
		 *                      SEND4_API_BASE_URL names a development address.
		 */
		return (bool) apply_filters( 'send4_allow_development_hosts', $allowed );
	}

	/**
	 * Suffix match on a hostname.
	 *
	 * @param string $host   Hostname.
	 * @param string $suffix Suffix including the leading dot.
	 * @return bool
	 */
	private static function host_ends_with( $host, $suffix ): bool {
		$length = strlen( $suffix );

		return strlen( $host ) > $length && substr( $host, -$length ) === $suffix;
	}

	/**
	 * Per-form configuration, keyed by form key.
	 *
	 * Configuration only: the last delivery's outcome is in form_statuses().
	 * An entry written by an older version may still carry last_* keys until the next
	 * admin save moves them out; nothing should read them from here.
	 *
	 * @return array<string,array>
	 */
	public static function forms(): array {
		$stored = get_option( self::FORMS_OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * True when this form has configuration stored, detected or not.
	 *
	 * @param string $form_key Form key.
	 * @return bool
	 */
	public static function has_form( $form_key ): bool {
		$forms = self::forms();

		return isset( $forms[ $form_key ] );
	}

	/**
	 * One form's state, with defaults filled in.
	 *
	 * @param string $form_key Form key.
	 * @return array{enabled:bool,mapping:array,name:string,last_status:string,last_at:string,last_error:string,validate_phone:bool,phone_field:array{picker:bool,default_country:string}}
	 */
	public static function form( $form_key ) {
		$forms    = self::forms();
		$stored   = isset( $forms[ $form_key ] ) && is_array( $forms[ $form_key ] ) ? $forms[ $form_key ] : array();
		$statuses = self::form_statuses();

		// Merged in for the screens that show both side by side. update_form()
		// strips it out again, so reading a form and saving it back can never
		// carry a delivery status into the configuration option.
		$form = wp_parse_args(
			array_merge(
				self::without_status( $stored ),
				isset( $statuses[ $form_key ] ) ? $statuses[ $form_key ] : array()
			),
			array(
				'enabled'        => false,
				'mapping'        => array(),
				'name'           => '',
				'last_status'    => '',
				'last_at'        => '',
				'last_error'     => '',
				// Off by default, deliberately: a false rejection loses
				// a lead outright, which is worse than a badly typed number.
				'validate_phone' => false,
				'phone_field'    => array(),
			)
		);

		$form['mapping'] = wp_parse_args(
			is_array( $form['mapping'] ) ? $form['mapping'] : array(),
			array(
				'phone' => '',
				'name'  => '',
				'email' => '',
			)
		);

		// Field ids are strings everywhere they are compared. One stored as
		// an int, by an import or a filter, would otherwise fail every ===.
		foreach ( array( 'phone', 'name', 'email' ) as $slot ) {
			$form['mapping'][ $slot ] = is_scalar( $form['mapping'][ $slot ] ) ? (string) $form['mapping'][ $slot ] : '';
		}

		$form['validate_phone'] = ! empty( $form['validate_phone'] );

		// Nested the way mapping is, so the whole front-end half of a form's
		// settings travels together.
		$phone_field = wp_parse_args(
			is_array( $form['phone_field'] ) ? $form['phone_field'] : array(),
			array(
				'picker'          => false,
				'default_country' => '',
			)
		);

		$form['phone_field'] = array(
			'picker'          => ! empty( $phone_field['picker'] ),
			'default_country' => is_string( $phone_field['default_country'] ) ? $phone_field['default_country'] : '',
		);

		/**
		 * Every key is present because the defaults above name every key.
		 *
		 * @var array{enabled:bool,mapping:array,name:string,last_status:string,last_at:string,last_error:string,validate_phone:bool,phone_field:array{picker:bool,default_country:string}} $form
		 */
		return $form;
	}

	/**
	 * Merge values into one form's configuration.
	 *
	 * Only admin actions (the settings screens and the CLI) call this. The
	 * delivery path must not: it rewrites the whole option from whatever copy
	 * it read, and a delivery holds that copy across a blocking HTTP call — a
	 * queue drain across many — so writing from it would silently revert a form
	 * an admin disabled, or a mapping they saved, in the meantime.
	 *
	 * @param string $form_key Form key.
	 * @param array  $values   Partial form configuration. Status keys are ignored.
	 * @return void
	 */
	public static function update_form( $form_key, array $values ): void {
		$entry = self::without_status( array_merge( self::form( $form_key ), $values ) );
		$forms = self::move_legacy_statuses( self::forms() );

		$forms[ $form_key ] = $entry;

		update_option( self::FORMS_OPTION, $forms, false );

		// The forms report that follows a save is built from this request's
		// detected forms, which include a form past the listing ceiling only
		// once it is set up. It just was.
		Send4_Adapters::form_was_configured( $form_key );
	}

	/**
	 * The last delivery outcome per form, keyed by form key.
	 *
	 * Falls back to the last_* keys an older install kept inside each form's
	 * configuration, for as long as they are still there, so the screens do
	 * not go blank between upgrading and the next admin save.
	 *
	 * @return array<string,array{last_status:string,last_at:string,last_error:string}>
	 */
	public static function form_statuses() {
		$statuses = self::normalise_statuses( get_option( self::STATUS_OPTION, array() ) );

		foreach ( self::forms() as $form_key => $stored ) {
			$legacy = self::legacy_status( $stored );

			if ( null !== $legacy && ! isset( $statuses[ $form_key ] ) ) {
				$statuses[ $form_key ] = $legacy;
			}
		}

		return $statuses;
	}

	/**
	 * True when the form is enabled AND maps a way to reach the lead.
	 *
	 * @param string $form_key Form key.
	 * @return bool
	 */
	public static function form_is_active( $form_key ): bool {
		$form = self::form( $form_key );

		return ! empty( $form['enabled'] ) && self::mapping_reaches_lead( $form['mapping'] );
	}

	/**
	 * True when a mapping names a field Send4 can reach the lead through.
	 *
	 * Send4 texts a phone number and emails an address, so either one is
	 * enough. The one rule the settings screen, the CLI and delivery all ask,
	 * so "can this form be switched on" has a single answer.
	 *
	 * @param array $mapping phone/name/email field ids.
	 * @return bool
	 */
	public static function mapping_reaches_lead( array $mapping ): bool {
		foreach ( array( 'phone', 'email' ) as $slot ) {
			if ( isset( $mapping[ $slot ] ) && '' !== (string) $mapping[ $slot ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A mapping with every field id the form no longer has blanked out.
	 *
	 * A field deleted or renamed in the form plugin after it was mapped stays
	 * in the stored mapping, and the submission then carries no value for it.
	 * Whatever judges what a form's leads can be reached by asks this, so a
	 * mapped email field that is gone is not counted as an address.
	 *
	 * @param array $mapping phone/name/email field ids.
	 * @param array $fields  The form's fields as detected, each with an `id`.
	 * @return array
	 */
	public static function mapping_on_form( array $mapping, array $fields ): array {
		$ids = array_map( 'strval', wp_list_pluck( $fields, 'id' ) );

		foreach ( $mapping as $slot => $field_id ) {
			if ( '' !== (string) $field_id && ! in_array( (string) $field_id, $ids, true ) ) {
				$mapping[ $slot ] = '';
			}
		}

		return $mapping;
	}

	/**
	 * True when the form is sending with an email field mapped and no phone
	 * field: Send4 can email these leads and cannot text them.
	 *
	 * @param string $form_key Form key.
	 * @return bool
	 */
	public static function form_is_email_only( $form_key ): bool {
		return self::form_is_active( $form_key ) && '' === (string) self::form( $form_key )['mapping']['phone'];
	}

	/**
	 * True when this form's mapped phone field must hold a textable number
	 * before the form plugin accepts the submission.
	 *
	 * The one predicate every validation binding goes through, so "a form that
	 * is off never validates" and "a form with no phone mapping never
	 * validates" hold by construction rather than by each binding remembering.
	 * The phone mapping is asked for by name: a form can be sending with only
	 * an email field mapped, and it has no number to check.
	 *
	 * @param string $form_key Form key.
	 * @return bool
	 */
	public static function form_validates_phone( $form_key ): bool {
		return self::form_has_phone_field( $form_key ) && self::form( $form_key )['validate_phone'];
	}

	/**
	 * True when the country picker should be attached to this form's phone
	 * field on the front end.
	 *
	 * @param string $form_key Form key.
	 * @return bool
	 */
	public static function form_uses_phone_picker( $form_key ): bool {
		return self::form_has_phone_field( $form_key ) && self::form( $form_key )['phone_field']['picker'];
	}

	/**
	 * True when the form is sending AND a phone field is mapped AND the site
	 * is connected.
	 *
	 * Disconnecting keeps every form's settings, so a reconnect picks up where
	 * it left off. Without the last condition the picker stayed on those forms
	 * and the phone check went on refusing national numbers, for a Send4 that
	 * was no longer being sent anything.
	 *
	 * @param string $form_key Form key.
	 * @return bool
	 */
	private static function form_has_phone_field( $form_key ): bool {
		return self::form_is_active( $form_key ) && '' !== (string) self::form( $form_key )['mapping']['phone'] && self::has_credentials();
	}

	/**
	 * Record the outcome of the most recent delivery attempt for a form.
	 *
	 * @param string $form_key Form key.
	 * @param string $status   One of delivered|duplicate|unrouted|queued|failed.
	 * @param string $error    Human readable error, empty on success.
	 * @return void
	 */
	public static function record_delivery( $form_key, $status, $error = '' ): void {
		// Its own option, re-read from the database right here: the worst a
		// concurrent delivery can do is overwrite this status line, and it
		// never touches a form's configuration.
		$statuses = self::fresh_statuses();

		$statuses[ (string) $form_key ] = array(
			'last_status' => (string) $status,
			'last_at'     => gmdate( 'Y-m-d H:i:s' ),
			'last_error'  => (string) $error,
		);

		update_option( self::STATUS_OPTION, $statuses, false );

		// Every outcome in Send4_Delivery funnels through here, so this is the
		// one place the dashboard's counters need to be fed from.
		Send4_Stats::record( $status, (string) $form_key );
	}

	/**
	 * The status option as it is in the database now, not as this request
	 * first saw it.
	 *
	 * The option is not autoloaded, so it is cached under its own key — or,
	 * when it did not exist yet, as an entry in `notoptions`, which would make
	 * get_option() answer "missing" without asking the database. Both are
	 * dropped so a long-running request (a queue drain) merges into what other
	 * requests have written since, rather than its own stale copy.
	 *
	 * @return array<string,array{last_status:string,last_at:string,last_error:string}>
	 */
	private static function fresh_statuses() {
		wp_cache_delete( self::STATUS_OPTION, 'options' );

		$notoptions = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $notoptions ) && isset( $notoptions[ self::STATUS_OPTION ] ) ) {
			unset( $notoptions[ self::STATUS_OPTION ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}

		return self::normalise_statuses( get_option( self::STATUS_OPTION, array() ) );
	}

	/**
	 * Keep only well-formed status entries.
	 *
	 * @param mixed $stored Raw option value.
	 * @return array<string,array{last_status:string,last_at:string,last_error:string}>
	 */
	private static function normalise_statuses( $stored ) {
		$statuses = array();

		if ( ! is_array( $stored ) ) {
			return $statuses;
		}

		foreach ( $stored as $form_key => $status ) {
			if ( ! is_array( $status ) ) {
				continue;
			}

			$statuses[ (string) $form_key ] = array(
				'last_status' => isset( $status['last_status'] ) ? (string) $status['last_status'] : '',
				'last_at'     => isset( $status['last_at'] ) ? (string) $status['last_at'] : '',
				'last_error'  => isset( $status['last_error'] ) ? (string) $status['last_error'] : '',
			);
		}

		return $statuses;
	}

	/**
	 * A status an older version stored inside a form's configuration, if there is one.
	 *
	 * @param mixed $stored One form's stored configuration.
	 * @return array{last_status:string,last_at:string,last_error:string}|null
	 */
	private static function legacy_status( $stored ): ?array {
		if ( ! is_array( $stored ) || empty( $stored['last_status'] ) ) {
			return null;
		}

		return array(
			'last_status' => (string) $stored['last_status'],
			'last_at'     => isset( $stored['last_at'] ) ? (string) $stored['last_at'] : '',
			'last_error'  => isset( $stored['last_error'] ) ? (string) $stored['last_error'] : '',
		);
	}

	/**
	 * Move every status an older version left in the forms option into its own.
	 *
	 * Runs on an admin save, the one moment the forms option is rewritten
	 * anyway. A status already recorded in the new option is newer than the
	 * legacy one and wins; the legacy copy is dropped either way, so a stale
	 * outcome cannot resurface later.
	 *
	 * @param array<string,mixed> $forms The forms option.
	 * @return array<string,mixed> The forms option without any status keys.
	 */
	private static function move_legacy_statuses( array $forms ): array {
		$moved = array();

		foreach ( $forms as $form_key => $stored ) {
			if ( ! is_array( $stored ) ) {
				continue;
			}

			$legacy = self::legacy_status( $stored );

			if ( null !== $legacy ) {
				$moved[ (string) $form_key ] = $legacy;
			}

			$forms[ $form_key ] = self::without_status( $stored );
		}

		if ( array() !== $moved ) {
			$statuses = self::fresh_statuses();

			update_option( self::STATUS_OPTION, array_merge( $moved, $statuses ), false );
		}

		return $forms;
	}

	/**
	 * One form's state without the delivery status keys.
	 *
	 * @param array $form Form state.
	 * @return array
	 */
	private static function without_status( array $form ): array {
		return array_diff_key( $form, array_flip( self::STATUS_KEYS ) );
	}
}
