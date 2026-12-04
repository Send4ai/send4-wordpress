<?php
/**
 * Whether a form's mapped fields can serve the flow it starts.
 *
 * @package Send4
 */

require_once dirname( __DIR__ ) . '/Support/WpCliDouble.php';

/**
 * Each flow's WordPress trigger in Send4 reaches the lead one way: it texts,
 * or it emails, and the handshake says which (`reach_by`). Send4 accepts the
 * submission either way, WordPress calls it delivered, and a flow that texts a
 * lead with no number fails in Send4 where nobody on the site looks. So the
 * plugin says so wherever the mapping is decided: the mapping screen, the
 * save, the forms list and `wp send4 enable`, naming the flow. It judges only
 * the flow Send4 would start, and says nothing it cannot know.
 */
class Send4_Flow_Reach_Test extends Send4_Test_Case {

	/**
	 * A real Contact Form 7 form, so find_form() recognises the key.
	 *
	 * @var WPCF7_ContactForm
	 */
	private $cf7;

	/**
	 * Its form key.
	 *
	 * @var string
	 */
	private $form_key;

	/**
	 * An administrator, a real form, and a network that accepts the forms sync
	 * every save triggers.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->cf7      = Send4_Cf7_Factory::create();
		$this->form_key = 'contact-form-7:' . $this->cf7->id();

		WP_CLI::$output = array();

		$this->http->fallback(
			Send4_Http_Recorder::response(
				200,
				array(
					'access_token' => 't',
					'expires_in'   => 3600,
				)
			)
		);
	}

	/**
	 * Leave no posted data behind.
	 *
	 * @return void
	 */
	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();

		unset( $_GET['form'], $_GET['send4_notice'] );

		parent::tear_down();
	}

	/**
	 * Send4 starts the live flow bound to the form by key, else the live
	 * catch-all, and of two the one with the lower id. A paused flow or a
	 * switched-off trigger starts nothing, so it is not the one to judge, even
	 * when it names the form.
	 *
	 * @return void
	 */
	public function test_the_flow_judged_is_the_one_send4_would_start() {
		$handshake = $this->handshakeWith(
			array(
				$this->flow( 'Switched off', $this->form_key, 'sms', array( 'is_active' => false ) ),
				$this->flow( 'Paused', $this->form_key, 'sms', array( 'flow_status' => 'paused' ) ),
				$this->flow( 'Every form', null, 'email' ),
			)
		);

		$this->assertSame( 'Every form', Send4_Connection::starting_flow( $handshake, $this->form_key )['flow_name'] );

		$handshake['flows'][] = $this->flow( 'Newer', $this->form_key, 'sms', array( 'flow_id' => 30 ) );
		$handshake['flows'][] = $this->flow( 'Older', $this->form_key, 'email', array( 'flow_id' => 12 ) );

		$this->assertSame( 'Older', Send4_Connection::starting_flow( $handshake, $this->form_key )['flow_name'] );
		$this->assertSame( 'Every form', Send4_Connection::starting_flow( $handshake, 'contact-form-7:999' )['flow_name'] );
		$this->assertSame( 'served', Send4_Connection::reach_check( $handshake, $this->form_key, array( 'email' => 'your-email' ) )['status'], 'The newer flow that texts never runs.' );

		$this->assertNull( Send4_Connection::starting_flow( $this->handshakeWith( array( $this->flow( 'Paused', null, 'sms', array( 'flow_status' => 'paused' ) ) ) ), $this->form_key ) );
		$this->assertNull( Send4_Connection::starting_flow( new WP_Error( 'send4_handshake_failed', 'x' ), $this->form_key ) );
	}

	/**
	 * Both directions are caught, and a form that maps the field its flow
	 * uses is served.
	 *
	 * @return void
	 */
	public function test_a_flow_is_judged_against_the_field_it_needs() {
		$texts  = $this->handshakeWith( array( $this->flow( 'Roof leads', $this->form_key, 'sms' ) ) );
		$emails = $this->handshakeWith( array( $this->flow( 'Roof leads', $this->form_key, 'email' ) ) );

		$email_only = array( 'email' => 'your-email' );
		$phone_only = array( 'phone' => 'your-phone' );
		$both       = array(
			'phone' => 'your-phone',
			'email' => 'your-email',
		);

		$this->assertSame(
			array(
				'status'    => 'mismatch',
				'reach_by'  => 'sms',
				'flow_name' => 'Roof leads',
			),
			Send4_Connection::reach_check( $texts, $this->form_key, $email_only )
		);
		$this->assertSame(
			array(
				'status'    => 'mismatch',
				'reach_by'  => 'email',
				'flow_name' => 'Roof leads',
			),
			Send4_Connection::reach_check( $emails, $this->form_key, $phone_only )
		);

		$this->assertSame( 'served', Send4_Connection::reach_check( $texts, $this->form_key, $phone_only )['status'] );
		$this->assertSame( 'served', Send4_Connection::reach_check( $emails, $this->form_key, $email_only )['status'] );
		$this->assertSame( 'served', Send4_Connection::reach_check( $texts, $this->form_key, $both )['status'] );
		$this->assertSame( 'served', Send4_Connection::reach_check( $emails, $this->form_key, $both )['status'] );
	}

	/**
	 * No guessing: a flow that starts no conversation, a Send4 from before
	 * `reach_by`, a failed or missing handshake, and a form with neither field
	 * mapped all leave the question open.
	 *
	 * @return void
	 */
	public function test_nothing_is_judged_that_the_handshake_does_not_say() {
		$email_only = array( 'email' => 'your-email' );

		$no_conversation = $this->handshakeWith( array( $this->flow( 'Alert only', $this->form_key, null ) ) );
		$older_send4     = $this->handshakeWith( array( $this->flow( 'Roof leads', $this->form_key, 'sms' ) ) );

		unset( $older_send4['flows'][0]['reach_by'] );

		foreach ( array( $no_conversation, $older_send4, null, new WP_Error( 'send4_handshake_failed', 'x' ) ) as $handshake ) {
			$this->assertSame( 'unknown', Send4_Connection::reach_check( $handshake, $this->form_key, $email_only )['status'] );
		}

		$texts = $this->handshakeWith( array( $this->flow( 'Roof leads', $this->form_key, 'sms' ) ) );

		$this->assertSame( 'unknown', Send4_Connection::reach_check( $texts, $this->form_key, array( 'name' => 'your-name' ) )['status'] );
	}

	/**
	 * The mapping screen names the flow that texts a form with no phone
	 * field, and says nothing once the flow emails.
	 *
	 * @return void
	 */
	public function test_the_mapping_screen_names_a_flow_that_texts_an_email_only_form() {
		$_GET['form'] = $this->form_key;

		$this->enableForm( $this->form_key, array( 'email' => 'your-email' ) );
		$this->cache( array( $this->flow( 'Roof leads', $this->form_key, 'sms' ) ) );

		$html = $this->render();

		$this->assertStringContainsString( 'The flow “Roof leads” texts its leads, and this form has no phone field mapped', $html );
		$this->assertStringNotContainsString( 'can only email these leads', $html, 'The named warning replaces the general one.' );

		$this->cache( array( $this->flow( 'Roof leads', $this->form_key, 'email' ) ) );

		$html = $this->render();

		$this->assertStringNotContainsString( 'texts its leads', $html );
		$this->assertStringNotContainsString( 'can only email these leads', $html, 'A flow that emails needs no warning.' );
	}

	/**
	 * The other direction: a flow that emails, and a form with only a phone
	 * field, which said nothing at all before.
	 *
	 * @return void
	 */
	public function test_the_mapping_screen_names_a_flow_that_emails_a_phone_only_form() {
		$_GET['form'] = $this->form_key;

		$this->enableForm( $this->form_key, array( 'phone' => 'your-phone' ) );
		$this->cache( array( $this->flow( 'Roof leads', $this->form_key, 'email' ) ) );

		$this->assertStringContainsString( 'The flow “Roof leads” emails its leads, and this form has no email field mapped', $this->render() );

		$this->cache( array( $this->flow( 'Roof leads', $this->form_key, 'sms' ) ) );

		$this->assertStringNotContainsString( 'its leads, and this form has no', $this->render() );
	}

	/**
	 * Saving says it at the moment the form is switched on, as a warning, and
	 * a save the flow can serve is plain good news.
	 *
	 * @return void
	 */
	public function test_saving_a_mapping_the_flow_cannot_serve_warns() {
		$this->cache( array( $this->flow( 'Roof leads', $this->form_key, 'email' ) ) );

		$location = $this->save(
			array(
				'map_phone' => 'your-phone',
				'enabled'   => '1',
			)
		);

		$this->assertStringContainsString( 'send4_notice=warn', $location );
		$this->assertTrue( Send4_Settings::form_is_active( $this->form_key ), 'A warning, not a refusal: the form is saved and on.' );

		$_GET['send4_notice'] = 'warn';
		$notice               = ( new Send4_Admin() )->current_notice();

		$this->assertIsArray( $notice );
		$this->assertSame( 'warn', $notice['type'] );
		$this->assertStringStartsWith( 'Form saved and enabled. The flow “Roof leads” emails its leads', $notice['message'] );

		$location = $this->save(
			array(
				'map_email' => 'your-email',
				'enabled'   => '1',
			)
		);

		$this->assertStringContainsString( 'send4_notice=success', $location );

		$_GET['send4_notice'] = 'success';

		$this->assertSame( 'Form saved and enabled.', ( new Send4_Admin() )->current_notice()['message'] );
	}

	/**
	 * The forms list marks the row, with the flow's name escaped; an
	 * email-only form whose flow emails carries only its badge.
	 *
	 * @return void
	 */
	public function test_the_forms_list_marks_a_form_its_flow_cannot_reach() {
		$this->enableForm( $this->form_key, array( 'email' => 'your-email' ) );
		$this->cache( array( $this->flow( 'Roof <b>leads</b>', $this->form_key, 'sms' ) ) );

		$html = $this->render();

		$this->assertStringContainsString( '“Roof &lt;b&gt;leads&lt;/b&gt;” texts its leads, and no phone field is mapped.', $html );
		$this->assertStringNotContainsString( '<b>leads</b>', $html );

		$this->cache( array( $this->flow( 'Roof leads', $this->form_key, 'email' ) ) );

		$html = $this->render();

		$this->assertStringContainsString( 'Email only', $html );
		$this->assertStringNotContainsString( 'texts its leads', $html );
		$this->assertStringNotContainsString( 'its flow has to reach the lead by email', $html );
	}

	/**
	 * `wp send4 enable` names the flow and the flag that fixes it.
	 *
	 * @return void
	 */
	public function test_the_cli_names_a_flow_that_cannot_reach_the_form() {
		$this->cache( array( $this->flow( 'Roof leads', $this->form_key, 'sms' ) ) );

		( new Send4_Cli() )->enable( array( $this->form_key ), array( 'email' => 'your-email' ) );

		$warnings = implode( ' ', WP_CLI::printed( 'warning' ) );

		$this->assertStringContainsString( 'The flow "Roof leads" texts its leads, and this form has no phone field mapped', $warnings );
		$this->assertStringContainsString( '--phone', $warnings );
		$this->assertTrue( Send4_Settings::form_is_active( $this->form_key ) );
	}

	/**
	 * A shell has no forms list that just filled the cache, so `enable` asks
	 * Send4 itself when nothing is cached.
	 *
	 * @return void
	 */
	public function test_the_cli_asks_send4_when_nothing_is_cached() {
		$this->http->fallback(
			Send4_Http_Recorder::response(
				200,
				array(
					'access_token' => 't',
					'expires_in'   => 3600,
					'data'         => array(
						'client' => array( 'name' => 'Stogas UAB' ),
						'flows'  => array( $this->flow( 'Roof leads', $this->form_key, 'email' ) ),
					),
				)
			)
		);

		( new Send4_Cli() )->enable( array( $this->form_key ), array( 'phone' => 'your-phone' ) );

		$this->assertStringContainsString( 'The flow "Roof leads" emails its leads, and this form has no email field mapped', implode( ' ', WP_CLI::printed( 'warning' ) ) );
	}

	/**
	 * A mapped field the form no longer has carries nothing, so it is not
	 * counted: an email field deleted after setup leaves a flow that emails
	 * with nobody to email.
	 *
	 * @return void
	 */
	public function test_a_mapped_field_the_form_no_longer_has_does_not_count() {
		$this->enableForm(
			$this->form_key,
			array(
				'phone' => 'your-phone',
				'email' => 'a-deleted-field',
			)
		);
		$this->cache( array( $this->flow( 'Roof leads', $this->form_key, 'email' ) ) );

		$this->assertStringContainsString( '“Roof leads” emails its leads, and no email field is mapped.', $this->render() );

		$_GET['form'] = $this->form_key;

		$this->assertStringContainsString( 'The flow “Roof leads” emails its leads, and this form has no email field mapped', $this->render() );
	}

	/**
	 * The connection screen's flow table says how each flow reaches the lead,
	 * and tells "starts no conversation" apart from "Send4 did not say".
	 *
	 * @return void
	 */
	public function test_the_connection_screen_says_how_each_flow_reaches_the_lead() {
		$unsaid = $this->flow( 'Older Send4 flow', null, 'sms' );

		unset( $unsaid['reach_by'] );

		$this->cache(
			array(
				$this->flow( 'Texting flow', null, 'sms' ),
				$this->flow( 'Emailing flow', $this->form_key, 'email' ),
				$this->flow( 'Alert only', $this->form_key, null ),
				$unsaid,
			)
		);

		ob_start();

		try {
			( new Send4_Admin() )->render_connection();
		} finally {
			$html = (string) ob_get_clean();
		}

		$this->assertStringContainsString( 'Reaches the lead by', $html );
		$this->assertMatchesRegularExpression( '#Texting flow.*?<td>\s*Text\s*</td>#s', $html );
		$this->assertMatchesRegularExpression( '#Emailing flow.*?<td>\s*Email\s*</td>#s', $html );
		$this->assertMatchesRegularExpression( '#Alert only.*?Neither: this flow starts no conversation#s', $html );
		$this->assertMatchesRegularExpression( '#Older Send4 flow.*?Not known#s', $html );
	}

	/**
	 * A flow nobody named yet is a row with a name to read, as on the forms
	 * list, not a row that starts with an empty cell.
	 *
	 * @return void
	 */
	public function test_the_connection_screen_names_a_flow_that_has_no_name() {
		$this->cache( array( $this->flow( '', null, 'sms' ) ) );

		ob_start();

		try {
			( new Send4_Admin() )->render_connection();
		} finally {
			$html = (string) ob_get_clean();
		}

		$this->assertStringContainsString( '<td class="send4-strong">(untitled)</td>', $html );
	}

	/**
	 * Every reader of the flow list indexes into its rows, so a row that is
	 * not a map never leaves the API client: on the connection screen one
	 * stray string in the list was a fatal error.
	 *
	 * @return void
	 */
	public function test_a_flow_row_that_is_not_a_map_is_dropped() {
		$this->http->queueToken();
		$this->http->queueHandshake( array( 'not a flow', $this->flow( 'Texting flow', null, 'sms' ), null, 7 ) );

		$handshake = ( new Send4_Api_Client() )->handshake();

		$this->assertIsArray( $handshake );
		$this->assertSame( array( 'Texting flow' ), wp_list_pluck( $handshake['flows'], 'flow_name' ) );
		$this->assertSame( array( 0 ), array_keys( $handshake['flows'] ) );
	}

	/**
	 * Send4 sends a row for every form a flow's trigger names. A flow that
	 * takes three forms is one flow, and a draft whose trigger is on is not an
	 * active one: the dashboard said "3 flows, 4 active" of two flows, one live.
	 *
	 * @return void
	 */
	public function test_flows_are_counted_once_however_many_forms_they_take() {
		$rows = array(
			$this->flow( 'Roof leads', 'contact-form-7:1', 'sms' ),
			$this->flow( 'Roof leads', 'contact-form-7:2', 'sms' ),
			$this->flow( 'Roof leads', 'contact-form-7:3', 'sms' ),
			$this->flow(
				'Everything else',
				null,
				'email',
				array(
					'flow_id'     => 12,
					'flow_status' => 'draft',
				)
			),
		);

		$this->assertSame( 2, Send4_Connection::flow_count( $rows ) );
		$this->assertSame( 0, Send4_Connection::flow_count( null ) );

		$this->cache( $rows );

		$flows = Send4_Admin_Dashboard::build( new Send4_Admin(), '30d' )['flows'];

		$this->assertSame( 2, $flows['total'] );
		$this->assertSame( 1, $flows['active'], 'The draft starts nothing, whatever its trigger says.' );
		$this->assertSame( 1, $flows['catchall'] );
	}

	/**
	 * A form whose only flow is paused or still a draft has no flow listening
	 * for it: every submission would be delivered and start nothing. The list
	 * said so only when no flow was bound at all.
	 *
	 * @return void
	 */
	public function test_a_form_bound_only_to_a_flow_that_is_not_live_is_told_so() {
		$this->enableForm( $this->form_key, array( 'phone' => 'your-phone' ) );

		$this->cache( array( $this->flow( 'Roof leads', $this->form_key, 'sms', array( 'flow_status' => 'paused' ) ) ) );

		$this->assertStringContainsString( 'No flow is listening for this form.', $this->render() );

		$this->cache( array( $this->flow( 'Roof leads', $this->form_key, 'sms' ) ) );

		$this->assertStringNotContainsString( 'No flow is listening for this form.', $this->render() );
	}

	/**
	 * The mapping screen's note about the phone checks goes by the fields the
	 * form has now. A mapped phone field that was since deleted from the form
	 * left the checks with nothing to run on and the note unsaid.
	 *
	 * @return void
	 */
	public function test_the_mapping_screen_says_when_the_mapped_phone_field_is_gone() {
		$this->enableForm(
			$this->form_key,
			array(
				'phone' => 'a-deleted-field',
				'email' => 'your-email',
			)
		);
		$this->cache( array() );

		$_GET['form'] = $this->form_key;

		$this->assertStringContainsString( 'No phone field is mapped, so these checks have nothing to run on.', $this->render() );
	}

	/**
	 * One handshake row, as Send4 sends it.
	 *
	 * @param string      $name     Flow name.
	 * @param string|null $form_key Bound form, null for every form.
	 * @param string|null $reach_by sms, email or null.
	 * @param array       $override Keys to change.
	 * @return array<string,mixed>
	 */
	private function flow( $name, $form_key, $reach_by, array $override = array() ) {
		return array_merge(
			array(
				'flow_id'     => 9,
				'flow_name'   => $name,
				'flow_status' => 'active',
				'trigger_id'  => 10,
				'form_key'    => $form_key,
				'form_keys'   => null === $form_key ? array() : array( $form_key ),
				'is_active'   => true,
				'reach_by'    => $reach_by,
			),
			$override
		);
	}

	/**
	 * A handshake answer with these flows.
	 *
	 * @param array<int,array> $flows Rows.
	 * @return array<string,mixed>
	 */
	private function handshakeWith( array $flows ) {
		return array(
			'client'    => array( 'name' => 'Stogas UAB' ),
			'flows'     => $flows,
			'plugin'    => null,
			'readiness' => null,
		);
	}

	/**
	 * Cache that answer for the screens and the CLI to read.
	 *
	 * @param array<int,array> $flows Rows.
	 * @return void
	 */
	private function cache( array $flows ) {
		set_transient( Send4_Connection::HANDSHAKE_CACHE, $this->handshakeWith( $flows ), 300 );
	}

	/**
	 * Send4 → Forms & Triggers: the list, or one form's mapping when
	 * $_GET['form'] names it.
	 *
	 * @return string
	 */
	private function render() {
		Send4_Adapters::forget_forms();

		ob_start();

		try {
			( new Send4_Admin() )->render_forms();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Post the mapping form and return where it redirected to.
	 *
	 * @param array $fields Posted fields.
	 * @return string
	 */
	private function save( array $fields ) {
		$_POST = array_merge(
			array(
				'action'   => 'send4_save_mapping',
				'form_key' => $this->form_key,
				'_wpnonce' => wp_create_nonce( 'send4_save_mapping' ),
			),
			$fields
		);

		$_REQUEST = $_POST;

		$spy = static function ( $location ) {
			throw new Send4_Flow_Reach_Redirected( $location );
		};

		add_filter( 'wp_redirect', $spy );

		try {
			( new Send4_Admin() )->handle_save_mapping();
		} catch ( Send4_Flow_Reach_Redirected $redirect ) {
			return $redirect->location;
		} finally {
			remove_filter( 'wp_redirect', $spy );
		}

		$this->fail( 'handle_save_mapping() always redirects.' );
	}
}

/**
 * Thrown in place of the exit that follows the handler's redirect.
 */
class Send4_Flow_Reach_Redirected extends Exception {

	/**
	 * Where the redirect was headed.
	 *
	 * @var string
	 */
	public $location;

	/**
	 * Carry the location.
	 *
	 * @param string $location Redirect target.
	 */
	public function __construct( $location ) {
		parent::__construct( 'redirected' );

		$this->location = (string) $location;
	}
}
