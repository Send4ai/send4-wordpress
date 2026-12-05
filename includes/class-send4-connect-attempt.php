<?php
/**
 * A "Connect with Send4" that has started and not yet come back.
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * The registration pair the Connect button's return redeems, and who may
 * redeem it.
 *
 * Send4 sends the browser back with a one-time code on a plain GET. The code
 * is redeemed with the registration secret, which never leaves this site, so
 * a forged return cannot mint a credential on its own. What it could do,
 * before this class, is finish somebody else's approval: anybody who learned
 * a pending connect_id (it is in the approval link, and so in a browser's
 * history or a proxy's log) could approve it under their own Send4 account
 * and send any administrator of this site the return link. One click and the
 * site was connected to their workspace, with every lead after it.
 *
 * So the attempt is tied to the browser and the user that started it, the
 * way an OAuth client ties its `state`: a random token in an HttpOnly cookie,
 * stored here only as a digest, and the id of the user who clicked Connect.
 * It lapses after TTL, and it is forgotten when it is redeemed, when the site
 * connects any other way, and on Disconnect.
 *
 * Its own option rather than a transient: a persistent object cache may evict
 * a transient while the administrator is still signing up at Send4, and the
 * expiry is checked here anyway.
 */
class Send4_Connect_Attempt {

	/**
	 * Where the attempt is kept. Not autoloaded: it is read on one request.
	 */
	const OPTION = 'send4_connect_attempt';

	/**
	 * The cookie that ties the attempt to the browser that started it.
	 */
	const COOKIE = 'send4_connect_state';

	/**
	 * How long an attempt may take, in seconds. Long enough to create a Send4
	 * account and confirm its email address on the way.
	 */
	const TTL = HOUR_IN_SECONDS;

	/**
	 * Remember an attempt that has just been registered with Send4, and give
	 * this browser the token that may finish it.
	 *
	 * @param string $connect_id     The id returned by register_site().
	 * @param string $connect_secret The secret returned by register_site().
	 * @return void
	 */
	public static function start( $connect_id, $connect_secret ): void {
		$state   = wp_generate_password( 40, false, false );
		$expires = time() + self::TTL;

		update_option(
			self::OPTION,
			array(
				'connect_id'     => (string) $connect_id,
				'connect_secret' => (string) $connect_secret,
				'user_id'        => get_current_user_id(),
				'state'          => hash( 'sha256', $state ),
				'expires'        => $expires,
			),
			false
		);

		self::set_cookie( $state, $expires );
	}

	/**
	 * The registration pair, if this browser and this user started the
	 * attempt the return names and it has not lapsed; null otherwise.
	 *
	 * @param string $connect_id The connect_id Send4 sent the browser back with.
	 * @return array{connect_id:string,connect_secret:string}|null
	 */
	public static function claim( $connect_id ): ?array {
		$attempt = get_option( self::OPTION, array() );

		if ( ! is_array( $attempt ) ) {
			return null;
		}

		foreach ( array( 'connect_id', 'connect_secret', 'state' ) as $key ) {
			if ( ! isset( $attempt[ $key ] ) || ! is_string( $attempt[ $key ] ) || '' === $attempt[ $key ] ) {
				return null;
			}
		}

		if ( ! isset( $attempt['expires'] ) || (int) $attempt['expires'] < time() ) {
			return null;
		}

		if ( ! isset( $attempt['user_id'] ) || get_current_user_id() !== (int) $attempt['user_id'] ) {
			return null;
		}

		if ( ! hash_equals( $attempt['connect_id'], (string) $connect_id ) ) {
			return null;
		}

		$cookie = isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';

		if ( '' === $cookie || ! hash_equals( $attempt['state'], hash( 'sha256', $cookie ) ) ) {
			return null;
		}

		return array(
			'connect_id'     => $attempt['connect_id'],
			'connect_secret' => $attempt['connect_secret'],
		);
	}

	/**
	 * Forget the attempt: redeemed, refused, replaced by another way of
	 * connecting, or the site disconnected.
	 *
	 * @return void
	 */
	public static function forget(): void {
		delete_option( self::OPTION );

		if ( isset( $_COOKIE[ self::COOKIE ] ) ) {
			self::set_cookie( '', time() - YEAR_IN_SECONDS );
		}
	}

	/**
	 * Set or clear the cookie, and what this request sees of it.
	 *
	 * Lax, so it rides along on the top-level GET Send4 redirects the browser
	 * with; HttpOnly, because no script has any business reading it; scoped
	 * to wp-admin, where the return lands.
	 *
	 * @param string $value   The token, '' to clear it.
	 * @param int    $expires Unix time it expires.
	 * @return void
	 */
	private static function set_cookie( $value, $expires ): void {
		if ( '' === $value ) {
			unset( $_COOKIE[ self::COOKIE ] );
		} else {
			$_COOKIE[ self::COOKIE ] = $value;
		}

		// A WP-CLI run or a test has already printed; there is no browser to
		// give a cookie to.
		if ( headers_sent() ) {
			return;
		}

		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => defined( 'ADMIN_COOKIE_PATH' ) ? ADMIN_COOKIE_PATH : '/',
				'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}
}
