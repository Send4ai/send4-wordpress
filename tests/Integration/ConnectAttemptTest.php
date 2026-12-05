<?php
/**
 * The Connect button's return answers only to the browser and the user that
 * started it.
 *
 * @package Send4
 */

/**
 * A pending connect_id is in the approval link, so it can leak through a
 * browser's history or a proxy's log. Whoever has it can approve it under
 * their own Send4 account; these tests pin that the return link they then
 * send an administrator connects nothing.
 */
class Send4_Connect_Attempt_Test extends Send4_Test_Case {

	/**
	 * The administrator who clicked Connect.
	 *
	 * @var int
	 */
	private $admin;

	/**
	 * A site that is connected, with a Connect attempt under way.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );

		Send4_Connect_Attempt::start( 'wpconnect_abc123', 'registration-secret' );
	}

	/**
	 * Come back from Send4 with a code, as the browser does.
	 *
	 * @param string $connect_id The id on the return link.
	 * @return string|null Where the administrator was sent.
	 */
	private function comeBack( $connect_id = 'wpconnect_abc123' ) {
		global $pagenow;

		$pagenow                  = 'admin.php';
		$_GET['page']             = Send4_Admin::CONNECTION_SLUG;
		$_GET['send4_code']       = 'code-abc';
		$_GET['send4_connect_id'] = $connect_id;

		$spy = static function ( $location ) {
			throw new Send4_Redirected( $location );
		};

		add_filter( 'wp_redirect', $spy );

		try {
			( new Send4_Admin() )->maybe_complete_connect();

			return null;
		} catch ( Send4_Redirected $redirect ) {
			return $redirect->location;
		} finally {
			remove_filter( 'wp_redirect', $spy );
			unset( $_GET['page'], $_GET['send4_code'], $_GET['send4_connect_id'] );
		}
	}

	/**
	 * The code Send4 hands back, redeemed: a minted credential and a handshake.
	 *
	 * @return void
	 */
	private function queueRedemption() {
		$this->http->queue(
			Send4_Http_Recorder::response(
				200,
				array(
					'client_id'     => 'minted-id',
					'client_secret' => 'minted-secret',
				)
			)
		);
		$this->http->queueToken();
		$this->http->queueHandshake();
	}

	/**
	 * The browser that started it, as the same user, finishes it.
	 *
	 * @return void
	 */
	public function test_the_browser_that_started_it_finishes_it() {
		$this->queueRedemption();

		$destination = $this->comeBack();

		$this->assertStringContainsString( 'send4_notice=success', (string) $destination );
		$this->assertSame( 'minted-id', Send4_Settings::connection()['client_id'] );
		$this->assertFalse( get_option( Send4_Connect_Attempt::OPTION ) );
		$this->assertArrayNotHasKey( Send4_Connect_Attempt::COOKIE, $_COOKIE );
	}

	/**
	 * A return link opened in a browser that never clicked Connect, the
	 * administrator an attacker sent it to, redeems nothing and asks Send4
	 * nothing.
	 *
	 * @return void
	 */
	public function test_a_browser_without_the_cookie_connects_nothing() {
		unset( $_COOKIE[ Send4_Connect_Attempt::COOKIE ] );

		$destination = $this->comeBack();

		$this->assertStringContainsString( 'send4_notice=error', (string) $destination );
		$this->assertSame( 0, $this->http->requestCount(), 'The code is not even offered to Send4.' );
		$this->assertSame( 'test-client-id', Send4_Settings::connection()['client_id'], 'The site stays on its own account.' );
	}

	/**
	 * Nor does a cookie that is not the one this attempt gave out.
	 *
	 * @return void
	 */
	public function test_a_cookie_from_another_attempt_connects_nothing() {
		$_COOKIE[ Send4_Connect_Attempt::COOKIE ] = 'not-the-token';

		$this->assertStringContainsString( 'send4_notice=error', (string) $this->comeBack() );
		$this->assertSame( 0, $this->http->requestCount() );
	}

	/**
	 * Another administrator of the same site cannot finish it.
	 *
	 * @return void
	 */
	public function test_another_administrator_connects_nothing() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertStringContainsString( 'send4_notice=error', (string) $this->comeBack() );
		$this->assertSame( 0, $this->http->requestCount() );
	}

	/**
	 * An attempt older than an hour has lapsed.
	 *
	 * @return void
	 */
	public function test_a_lapsed_attempt_connects_nothing() {
		$attempt            = get_option( Send4_Connect_Attempt::OPTION );
		$attempt['expires'] = time() - 1;
		update_option( Send4_Connect_Attempt::OPTION, $attempt, false );

		$this->assertStringContainsString( 'send4_notice=error', (string) $this->comeBack() );
		$this->assertSame( 0, $this->http->requestCount() );
	}

	/**
	 * A return naming another attempt is refused, as before.
	 *
	 * @return void
	 */
	public function test_a_return_for_another_attempt_connects_nothing() {
		$this->assertStringContainsString( 'send4_notice=error', (string) $this->comeBack( 'wpconnect_other' ) );
		$this->assertSame( 0, $this->http->requestCount() );
	}

	/**
	 * Send4 refusing the code spends the attempt; Send4 not answering does
	 * not, so reloading the page can try again.
	 *
	 * @return void
	 */
	public function test_a_refused_code_spends_the_attempt_and_a_timeout_does_not() {
		$this->http->queueTimeout();

		$this->assertStringContainsString( 'send4_notice=error', (string) $this->comeBack() );
		$this->assertNotFalse( get_option( Send4_Connect_Attempt::OPTION ), 'Unanswered: kept for a reload.' );

		$this->http->queue500();

		$this->assertStringContainsString( 'send4_notice=error', (string) $this->comeBack() );
		$this->assertNotFalse( get_option( Send4_Connect_Attempt::OPTION ), 'A server error: kept for a reload.' );

		$this->http->queue( Send4_Http_Recorder::response( 422, array( 'message' => 'The code has expired.' ) ) );

		$this->assertStringContainsString( 'send4_notice=error', (string) $this->comeBack() );
		$this->assertFalse( get_option( Send4_Connect_Attempt::OPTION ), 'Refused: nothing left to redeem.' );
	}

	/**
	 * Connecting another way, a pasted key or `wp send4 connect`, forgets the
	 * attempt, so its pair does not wait in the database to replace the
	 * connection later.
	 *
	 * @return void
	 */
	public function test_connecting_another_way_forgets_the_attempt() {
		$this->http->queueToken();
		$this->http->queueHandshake();

		$result = Send4_Connection::establish_connection( 'pasted-id', 'secret_' . str_repeat( 'a', 48 ) );

		$this->assertIsArray( $result );
		$this->assertFalse( get_option( Send4_Connect_Attempt::OPTION ) );
		$this->assertNull( Send4_Connect_Attempt::claim( 'wpconnect_abc123' ) );
	}

	/**
	 * And so does Disconnect.
	 *
	 * @return void
	 */
	public function test_disconnecting_forgets_the_attempt() {
		Send4_Settings::disconnect();

		$this->assertFalse( get_option( Send4_Connect_Attempt::OPTION ) );
	}

	/**
	 * The token itself is never stored, only its digest.
	 *
	 * @return void
	 */
	public function test_only_a_digest_of_the_token_is_stored() {
		$token   = $_COOKIE[ Send4_Connect_Attempt::COOKIE ];
		$attempt = get_option( Send4_Connect_Attempt::OPTION );

		$this->assertNotSame( '', $token );
		$this->assertSame( hash( 'sha256', $token ), $attempt['state'] );
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( $attempt ) );
		$this->assertSame( $this->admin, $attempt['user_id'] );
	}
}
