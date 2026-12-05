<?php
/**
 * The site's connection to Send4, as every part of the plugin sees it.
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the site is connected, what the last handshake said, and the one
 * way a pair of credentials is put in place.
 *
 * All of it lived in Send4_Admin, the wp-admin screens' controller, which the
 * plugin only builds inside wp-admin. WP-CLI, the Site Health tests and the
 * dashboard's data needed it as well, and reached into that class for it. It
 * is state, not a screen, so it has a class of its own and the controller is
 * left with pages and form handlers.
 */
class Send4_Connection {

	/**
	 * The transient the last handshake result is cached in, and for how long
	 * when it succeeded.
	 */
	const HANDSHAKE_CACHE   = 'send4_handshake';
	const HANDSHAKE_CACHE_S = 300;

	/**
	 * How long a failed handshake is remembered.
	 *
	 * Much shorter than a success, so a recovered API shows up within a minute,
	 * but long enough that clicking between screens during an outage does not
	 * wait on the network once per click.
	 */
	const HANDSHAKE_FAILURE_S = 60;

	/**
	 * The key a remembered failure is stored under inside the handshake cache.
	 * No handshake answer carries it, so the two cannot be mistaken for each
	 * other.
	 */
	const HANDSHAKE_FAILURE_KEY = 'send4_failure';

	/**
	 * How a flow reaches its leads, as the handshake's `reach_by` names it.
	 */
	const REACH_SMS   = 'sms';
	const REACH_EMAIL = 'email';

	/**
	 * Handshake result, cached briefly so opening a screen is cheap.
	 *
	 * Failures are cached too, for less time. Without that, every screen asked
	 * again during an outage and waited out the timeout before it could draw —
	 * and a page drawn from the cache is only fast if the cache ever holds
	 * something.
	 *
	 * An unforced call is a screen being drawn, so it waits less than an
	 * explicit Test connection does.
	 *
	 * @param bool $force Bypass the cache.
	 * @return array|WP_Error
	 */
	public static function handshake( $force = false ) {
		if ( ! $force ) {
			$cached = self::cached_handshake();

			if ( null !== $cached ) {
				return $cached;
			}
		}

		$client = new Send4_Api_Client( $force ? Send4_Api_Client::TIMEOUT_INTERACTIVE : Send4_Api_Client::TIMEOUT_SCREEN );
		$result = $client->handshake();

		self::remember_handshake( $result );

		return $result;
	}

	/**
	 * The last handshake result, if one is still fresh, without asking again.
	 *
	 * @return array|WP_Error|null Null when nothing is cached.
	 */
	public static function cached_handshake() {
		$cached = get_transient( self::HANDSHAKE_CACHE );

		if ( ! is_array( $cached ) ) {
			return null;
		}

		if ( ! isset( $cached[ self::HANDSHAKE_FAILURE_KEY ] ) ) {
			return $cached;
		}

		$failure = $cached[ self::HANDSHAKE_FAILURE_KEY ];

		if ( ! is_array( $failure ) || empty( $failure['code'] ) ) {
			return null;
		}

		return new WP_Error(
			(string) $failure['code'],
			isset( $failure['message'] ) ? (string) $failure['message'] : '',
			isset( $failure['data'] ) ? $failure['data'] : ''
		);
	}

	/**
	 * Cache a handshake result for the screens.
	 *
	 * One key for both outcomes, so a failed Test connection replaces a cached
	 * success rather than leaving the screens contradicting the notice.
	 *
	 * @param array|WP_Error $result Handshake result.
	 * @return void
	 */
	private static function remember_handshake( $result ): void {
		if ( ! is_wp_error( $result ) ) {
			set_transient( self::HANDSHAKE_CACHE, $result, self::HANDSHAKE_CACHE_S );
			Send4_Minimum_Version::remember( $result );
			self::fill_client_name( $result );

			return;
		}

		// Stored as plain values rather than the object, which a transient
		// would have to unserialize back into a class.
		set_transient(
			self::HANDSHAKE_CACHE,
			array(
				self::HANDSHAKE_FAILURE_KEY => array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
					'data'    => $result->get_error_data(),
				),
			),
			self::HANDSHAKE_FAILURE_S
		);
	}

	/**
	 * Name the account from a handshake, when the connection was saved
	 * without one.
	 *
	 * A credential the Connect button minted is saved even when the handshake
	 * after it fails (adopt_minted_credentials()), and then has no name until
	 * one answers.
	 *
	 * @param array $result A successful handshake.
	 * @return void
	 */
	private static function fill_client_name( array $result ): void {
		$name       = isset( $result['client']['name'] ) && is_scalar( $result['client']['name'] ) ? (string) $result['client']['name'] : '';
		$connection = Send4_Settings::connection();

		if ( '' === $name || '' !== $connection['client_name'] || ! Send4_Settings::has_credentials() ) {
			return;
		}

		Send4_Settings::update_connection( array( 'client_name' => $name ) );
	}

	/**
	 * Which of the connection states a screen should describe.
	 *
	 * - disconnected: no credentials; nothing is sent.
	 * - unreachable:  credentials, but Send4 did not answer (or answered with
	 *                 a server error); submissions are queued and retried.
	 * - rejected:     Send4 answered and refused the credentials; submissions
	 *                 are refused too, not queued, so the copy has to differ.
	 * - unchecked:    credentials, and no handshake result to hand.
	 * - connected:    the handshake answered.
	 *
	 * "Rejected" mirrors what Send4_Api_Client treats as a permanent failure
	 * for a submission, so this screen and the delivery path agree about
	 * whether a lead is waiting or lost.
	 *
	 * @param array|WP_Error|null $handshake Handshake result.
	 * @return string
	 */
	public static function connection_state( $handshake ): string {
		if ( ! Send4_Settings::has_credentials() ) {
			return 'disconnected';
		}

		if ( is_array( $handshake ) ) {
			return 'connected';
		}

		if ( ! is_wp_error( $handshake ) ) {
			return 'unchecked';
		}

		$code = $handshake->get_error_code();
		$data = $handshake->get_error_data();

		if ( in_array( $code, array( 'send4_missing_ability', 'send4_bad_destination', 'send4_not_connected' ), true ) ) {
			return 'rejected';
		}

		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( 'send4_token_rejected' === $code && in_array( $status, array( 400, 401 ), true ) ) {
			return 'rejected';
		}

		return 'unreachable';
	}

	/**
	 * What a failing connection means for the site's submissions, in words.
	 *
	 * @param string $state A connection_state() value.
	 * @return string Empty for states that are not failures.
	 */
	public static function outage_message( $state ) {
		if ( 'unreachable' === $state ) {
			return __( 'Send4 could not be reached just now. Form submissions are being queued and will be sent automatically once it answers again.', 'send4' );
		}

		if ( 'rejected' === $state ) {
			return __( 'Send4 refused this site\'s connection. Form submissions are not being delivered until it is fixed: test the connection again, or reconnect.', 'send4' );
		}

		return '';
	}

	/**
	 * Drop the cached handshake, whatever it says.
	 *
	 * @return void
	 */
	public static function forget_handshake(): void {
		delete_transient( self::HANDSHAKE_CACHE );
	}

	/**
	 * Which flows are bound to a form key, from the cached handshake.
	 *
	 * @param array|WP_Error|null $handshake Handshake result.
	 * @param string              $form_key  Form key.
	 * @return array<int,array>
	 */
	public static function flows_for( $handshake, $form_key ): array {
		if ( ! is_array( $handshake ) || empty( $handshake['flows'] ) ) {
			return array();
		}

		$exact    = array();
		$catchall = array();

		foreach ( $handshake['flows'] as $flow ) {
			$bound = isset( $flow['form_key'] ) ? $flow['form_key'] : null;

			if ( null === $bound || '' === $bound ) {
				$catchall[] = $flow;
				continue;
			}

			if ( $bound === $form_key ) {
				$exact[] = $flow;
			}
		}

		return empty( $exact ) ? $catchall : $exact;
	}

	/**
	 * Would this row's flow start for a submission today?
	 *
	 * Its WordPress trigger is on and the flow itself is active. A Send4 that
	 * does not say what state the flow is in is taken at its trigger's word.
	 *
	 * @param mixed $flow One row of the handshake's list.
	 * @return bool
	 */
	public static function is_live( $flow ): bool {
		if ( ! is_array( $flow ) || empty( $flow['is_active'] ) ) {
			return false;
		}

		return ! isset( $flow['flow_status'] ) || 'active' === $flow['flow_status'];
	}

	/**
	 * How many flows are in a list of handshake rows.
	 *
	 * Not how many rows. Send4 sends a row for every form a flow's trigger
	 * names, so a flow that takes three forms is three rows, and counting rows
	 * told its owner that three flows were listening.
	 *
	 * @param mixed $rows Handshake rows.
	 * @return int
	 */
	public static function flow_count( $rows ): int {
		if ( ! is_array( $rows ) ) {
			return 0;
		}

		$flows   = array();
		$unnamed = 0;

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			if ( isset( $row['flow_id'] ) && is_scalar( $row['flow_id'] ) && '' !== (string) $row['flow_id'] ) {
				$flows[ (string) $row['flow_id'] ] = true;
				continue;
			}

			// A row that does not say which flow it is counts as one of its own.
			++$unnamed;
		}

		return count( $flows ) + $unnamed;
	}

	/**
	 * The flow a submission from this form starts today, or null for none.
	 *
	 * Send4's choice when the submission arrives: the live flow bound to the
	 * form by key or, when there is none, the live catch-all, and of several
	 * the one with the lowest id. A warning drawn from this is about the flow
	 * that will run, not a paused one, or a second one, bound to the same form.
	 *
	 * @param array|WP_Error|null $handshake Handshake result.
	 * @param string              $form_key  Form key.
	 * @return array<string,mixed>|null
	 */
	public static function starting_flow( $handshake, $form_key ): ?array {
		if ( ! is_array( $handshake ) || empty( $handshake['flows'] ) || ! is_array( $handshake['flows'] ) ) {
			return null;
		}

		$live = array_filter( $handshake['flows'], array( __CLASS__, 'is_live' ) );

		$bound = self::flows_for( array( 'flows' => $live ), $form_key );

		if ( empty( $bound ) ) {
			return null;
		}

		usort(
			$bound,
			static function ( $a, $b ) {
				$a_id = isset( $a['flow_id'] ) && is_numeric( $a['flow_id'] ) ? (int) $a['flow_id'] : PHP_INT_MAX;
				$b_id = isset( $b['flow_id'] ) && is_numeric( $b['flow_id'] ) ? (int) $b['flow_id'] : PHP_INT_MAX;

				return $a_id <=> $b_id;
			}
		);

		return $bound[0];
	}

	/**
	 * Whether the flow this form starts can reach the lead through the fields
	 * the form maps.
	 *
	 * Send4 takes a lead with only a phone number or only an email address,
	 * and each flow's WordPress trigger reaches the lead one way: it texts, or
	 * it emails (`reach_by` in the handshake). A flow that texts, sent a lead
	 * with no number, or one that emails, sent a lead with no address, fails
	 * in Send4 after WordPress has already called the submission delivered.
	 * This is the one place the plugin can see that coming.
	 *
	 * - mismatch: the flow reaches leads through a field this form does not
	 *             map. reach_by and flow_name say which flow and how.
	 * - served:   the flow reaches leads through a field the form maps.
	 * - unknown:  nothing to judge: no field mapped, no handshake to hand, no
	 *             live flow, a flow that starts no conversation, or a Send4
	 *             that does not say how its flows reach leads (it says so from
	 *             the release that added email reach).
	 *
	 * @param array|WP_Error|null $handshake Handshake result.
	 * @param string              $form_key  Form key.
	 * @param array               $mapping   phone/name/email field ids.
	 * @return array{status:string,reach_by:string,flow_name:string}
	 */
	public static function reach_check( $handshake, $form_key, array $mapping ): array {
		$unknown = array(
			'status'    => 'unknown',
			'reach_by'  => '',
			'flow_name' => '',
		);

		$flow = Send4_Settings::mapping_reaches_lead( $mapping ) ? self::starting_flow( $handshake, $form_key ) : null;

		if ( null === $flow ) {
			return $unknown;
		}

		$mapped = array(
			self::REACH_SMS   => isset( $mapping['phone'] ) && '' !== (string) $mapping['phone'],
			self::REACH_EMAIL => isset( $mapping['email'] ) && '' !== (string) $mapping['email'],
		);

		$reach_by = isset( $flow['reach_by'] ) && is_string( $flow['reach_by'] ) ? $flow['reach_by'] : '';

		// Null is a flow that starts no conversation; absent, a Send4 from
		// before the key. Neither can be judged.
		if ( ! isset( $mapped[ $reach_by ] ) ) {
			return $unknown;
		}

		return array(
			'status'    => $mapped[ $reach_by ] ? 'served' : 'mismatch',
			'reach_by'  => $reach_by,
			'flow_name' => isset( $flow['flow_name'] ) && is_scalar( $flow['flow_name'] ) ? (string) $flow['flow_name'] : '',
		);
	}

	/**
	 * What a form's mapping means for its flow, in words for wp-admin, or ''
	 * when there is nothing to say.
	 *
	 * A mismatch names the flow and both ways out. A form with only an email
	 * field, whose flow could not be judged, is told what emailing these leads
	 * needs, because a flow texts unless its trigger is set to email.
	 *
	 * @param array{status:string,reach_by:string,flow_name:string} $check   A reach_check() result.
	 * @param array                                                 $mapping The mapping it was run on.
	 * @return string
	 */
	public static function reach_warning( array $check, array $mapping ): string {
		$flow = '' !== $check['flow_name'] ? $check['flow_name'] : __( '(untitled)', 'send4' );

		if ( 'mismatch' === $check['status'] && self::REACH_SMS === $check['reach_by'] ) {
			return sprintf(
				/* translators: %s: name of the flow in Send4. */
				__( 'The flow “%s” texts its leads, and this form has no phone field mapped, so nobody who sends it hears back. Map the phone field, or set the flow\'s WordPress trigger in Send4 to reach the lead by email.', 'send4' ),
				$flow
			);
		}

		if ( 'mismatch' === $check['status'] && self::REACH_EMAIL === $check['reach_by'] ) {
			return sprintf(
				/* translators: %s: name of the flow in Send4. */
				__( 'The flow “%s” emails its leads, and this form has no email field mapped, so nobody who sends it hears back. Map the email field, or set the flow\'s WordPress trigger in Send4 to reach the lead by text.', 'send4' ),
				$flow
			);
		}

		$email_only = ( ! isset( $mapping['phone'] ) || '' === (string) $mapping['phone'] )
			&& isset( $mapping['email'] ) && '' !== (string) $mapping['email'];

		if ( 'unknown' === $check['status'] && $email_only ) {
			return __( 'No phone field is mapped, so Send4 can only email these leads: this form\'s flow has to reach the lead by email, from a mailbox you connect in Send4.', 'send4' );
		}

		return '';
	}

	/**
	 * Prove a credential works, and only then make it this site's.
	 *
	 * The one routine behind every way in — pasting a key, coming back from
	 * the Connect button, and `wp send4 connect` — because "connected" has to
	 * mean the same thing each way: the handshake answered, so the credential
	 * is real AND carries the ability.
	 *
	 * The candidate is tried in memory first. Saving it before the handshake,
	 * as this used to, meant a mistyped secret replaced a working one, and
	 * every submission after that was refused and dead-lettered until somebody
	 * noticed. On failure nothing is written at all.
	 *
	 * That includes where the API is. `wp send4 connect --url-base` used to
	 * save the new destination before trying the pair, so a refused pair left
	 * the site's working credentials pointed at the wrong environment. The
	 * destination is now tried and saved with the pair it belongs to.
	 *
	 * @param string $client_id     Candidate client ID.
	 * @param string $client_secret Candidate client secret.
	 * @param string $base_url      Candidate API root, '' to keep the configured one.
	 *                              The caller has checked it is an allowed address
	 *                              and that no constant pins the destination.
	 * @return array|WP_Error The handshake on success.
	 */
	public static function establish_connection( $client_id, $client_secret, $base_url = '' ) {
		$base_url = (string) $base_url;
		$result   = Send4_Api_Client::with_credentials( $client_id, $client_secret, Send4_Api_Client::TIMEOUT_INTERACTIVE, $base_url )->handshake();

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::store_credentials( $client_id, $client_secret, $base_url, $result );

		return $result;
	}

	/**
	 * Put in place a credential Send4 has just minted for this site, whether
	 * or not the handshake after it answers.
	 *
	 * The Connect button's return is not a candidate to be tried. Redeeming
	 * the one-time code is what creates the credential, and on a reconnect to
	 * the same workspace it is also what revokes the one the site had. A
	 * handshake that then timed out or met a 5xx used to discard the new
	 * credential and keep the revoked one, with a notice saying the site was
	 * "still using the ones it had": from then on every lead was refused,
	 * and connecting again was the only way out. So the new one is saved
	 * either way, and a failed handshake is reported as something to check
	 * rather than as a connection that did not happen.
	 *
	 * @param string $client_id     The minted client ID.
	 * @param string $client_secret The minted client secret.
	 * @return array|WP_Error The handshake, or why it failed. The credential is saved in both cases.
	 */
	public static function adopt_minted_credentials( $client_id, $client_secret ) {
		$result = Send4_Api_Client::with_credentials( $client_id, $client_secret, Send4_Api_Client::TIMEOUT_INTERACTIVE )->handshake();

		self::store_credentials( $client_id, $client_secret, '', is_wp_error( $result ) ? null : $result );

		if ( is_wp_error( $result ) ) {
			// So the screens say what the handshake said rather than asking
			// again straight away, and the account name is filled in by the
			// first handshake that does answer (see remember_handshake()).
			self::remember_handshake( $result );
		}

		return $result;
	}

	/**
	 * Save a credential and everything that goes with replacing one.
	 *
	 * @param string     $client_id     Client ID.
	 * @param string     $client_secret Client secret.
	 * @param string     $base_url      API root to save with it, '' to keep the configured one.
	 * @param array|null $result        The handshake it passed, or null when it has not passed one yet.
	 * @return void
	 */
	private static function store_credentials( $client_id, $client_secret, $base_url, $result ): void {
		// Before the credentials go, exactly as on Disconnect: a row queued
		// before rows carried a client id belongs to the connection this one
		// replaces. Every way of connecting comes through here, and all of them
		// can be used while the site is still connected to another account —
		// left unowned, that row would be delivered to the new one.
		if ( Send4_Queue::table_exists() ) {
			Send4_Queue::adopt_unowned( Send4_Queue::current_client_id() );
		}

		if ( '' !== $base_url ) {
			update_option( Send4_Settings::BASE_URL_OPTION, untrailingslashit( $base_url ), false );
		}

		// Whichever way the site connected, a Connect attempt still waiting
		// for its return is now only a way to replace this connection.
		Send4_Connect_Attempt::forget();

		Send4_Settings::update_connection(
			array(
				'client_id'     => (string) $client_id,
				'client_secret' => (string) $client_secret,
				'client_name'   => isset( $result['client']['name'] ) ? (string) $result['client']['name'] : '',
				'connected_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		// The cached token belongs to whatever credential was stored before;
		// sending it on behalf of this one would be wrong either way.
		Send4_Api_Client::forget_token();

		// Tell the workspace what forms this site has, so its flow builder can
		// offer them straight away rather than after the first submission.
		// Forgotten and forced, because a reconnect may be a different
		// workspace that has never been told anything about this site. A
		// failure here does not undo the connection — the daily sweep retries.
		// Not pushed when Send4 has just failed to answer: that would only
		// make the administrator wait out a second timeout.
		Send4_Forms_Sync::forget();

		if ( null === $result ) {
			return;
		}

		self::remember_handshake( $result );
		Send4_Forms_Sync::maybe_push( true );
	}
}
