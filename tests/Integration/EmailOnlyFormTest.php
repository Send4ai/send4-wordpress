<?php
/**
 * A form that asks for an email address and no phone number.
 *
 * @package Send4
 */

require_once dirname( __DIR__ ) . '/Support/WpCliDouble.php';

/**
 * Send4 texts a number and emails an address, so either mapping is enough to
 * switch a form on. What a phone mapping alone used to guarantee has to hold
 * without it: the phone checks never run on a form with no phone field, and the
 * owner is told wherever the mapping shows that these leads cannot be texted.
 */
class Send4_Email_Only_Form_Test extends Send4_Test_Case {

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
	 * An email mapping alone makes a form send, and neither mapping does not.
	 *
	 * @return void
	 */
	public function test_an_email_mapping_alone_makes_a_form_active() {
		$this->enableForm( $this->form_key, array( 'email' => 'your-email' ) );

		$this->assertTrue( Send4_Settings::form_is_active( $this->form_key ) );
		$this->assertTrue( Send4_Settings::form_is_email_only( $this->form_key ) );

		$this->enableForm(
			$this->form_key,
			array(
				'phone' => 'your-phone',
				'email' => 'your-email',
			)
		);

		$this->assertTrue( Send4_Settings::form_is_active( $this->form_key ) );
		$this->assertFalse( Send4_Settings::form_is_email_only( $this->form_key ) );

		$this->enableForm(
			$this->form_key,
			array(
				'phone' => '',
				'email' => '',
				'name'  => 'your-name',
			)
		);

		$this->assertFalse( Send4_Settings::form_is_active( $this->form_key ), 'A name alone is nobody to reach.' );
		$this->assertFalse( Send4_Settings::form_is_email_only( $this->form_key ) );
	}

	/**
	 * A form that is sending with no phone field has no number to check. The
	 * bindings ask these two predicates and then read mapping.phone, so a yes
	 * here would have them looking for a field with an empty id.
	 *
	 * @return void
	 */
	public function test_the_phone_checks_never_run_without_a_phone_field() {
		Send4_Settings::update_form(
			$this->form_key,
			array(
				'enabled'        => true,
				'mapping'        => array( 'email' => 'your-email' ),
				'validate_phone' => true,
				'phone_field'    => array( 'picker' => true ),
			)
		);

		$this->assertTrue( Send4_Settings::form_is_active( $this->form_key ) );
		$this->assertFalse( Send4_Settings::form_validates_phone( $this->form_key ) );
		$this->assertFalse( Send4_Settings::form_uses_phone_picker( $this->form_key ) );
		$this->assertSame( '', ( new Send4_Phone_Guard() )->field_id( $this->form_key ) );
	}

	/**
	 * The mapping screen enables a form on its email field, and says at that
	 * moment what it means for the flow.
	 *
	 * @return void
	 */
	public function test_the_mapping_screen_enables_a_form_on_its_email_field() {
		$location = $this->save(
			array(
				'map_email' => 'your-email',
				'enabled'   => '1',
			)
		);

		$this->assertStringContainsString( 'send4_notice=warn', $location );
		$this->assertTrue( Send4_Settings::form_is_active( $this->form_key ) );

		$_GET['send4_notice'] = 'warn';
		$notice               = ( new Send4_Admin() )->current_notice();

		$this->assertIsArray( $notice );
		$this->assertSame( 'warn', $notice['type'] );
		$this->assertStringContainsString( 'can only email these leads', $notice['message'] );
		$this->assertStringContainsString( 'from a mailbox you connect in Send4', $notice['message'] );
	}

	/**
	 * With a phone field mapped the save says nothing about email: a note that
	 * is always there is one nobody reads.
	 *
	 * @return void
	 */
	public function test_a_form_with_a_phone_field_is_saved_without_the_email_note() {
		$this->save(
			array(
				'map_phone' => 'your-phone',
				'map_email' => 'your-email',
				'enabled'   => '1',
			)
		);

		$_GET['send4_notice'] = 'success';
		$notice               = ( new Send4_Admin() )->current_notice();

		$this->assertIsArray( $notice );
		$this->assertSame( 'Form saved and enabled.', $notice['message'] );
	}

	/**
	 * Neither field mapped is still refused, and the refusal names both ways
	 * out rather than asking for a phone field the form may not have.
	 *
	 * @return void
	 */
	public function test_enabling_with_neither_field_is_refused() {
		$location = $this->save(
			array(
				'map_name' => 'your-name',
				'enabled'  => '1',
			)
		);

		$this->assertStringContainsString( 'send4_notice=error', $location );
		$this->assertFalse( Send4_Settings::form_is_active( $this->form_key ) );

		$_GET['send4_notice'] = 'error';
		$notice               = ( new Send4_Admin() )->current_notice();

		$this->assertIsArray( $notice );
		$this->assertStringContainsString( 'the phone number or the email address', $notice['message'] );
		$this->assertSame( 'your-name', Send4_Settings::form( $this->form_key )['mapping']['name'], 'A form that was not sending keeps what was picked, to carry on from.' );
	}

	/**
	 * A refused save changes nothing about a form that is sending. It used to
	 * store the empty mapping under its error, which stopped a working form
	 * while the screen still showed its switch on: leaving the page then left
	 * the form off, with nothing to say so.
	 *
	 * @return void
	 */
	public function test_a_refused_save_leaves_a_working_form_working() {
		$this->enableForm(
			$this->form_key,
			array(
				'phone' => 'your-phone',
				'name'  => 'your-name',
			)
		);

		$location = $this->save(
			array(
				'map_name'       => 'your-name',
				'enabled'        => '1',
				'validate_phone' => '1',
			)
		);

		$this->assertStringContainsString( 'send4_notice=error', $location );

		$form = Send4_Settings::form( $this->form_key );

		$this->assertSame( 'your-phone', $form['mapping']['phone'] );
		$this->assertTrue( Send4_Settings::form_is_active( $this->form_key ) );
		$this->assertTrue( $form['validate_phone'], 'The phone checks ticked on that screen are still kept.' );
	}

	/**
	 * The mapping screen warns while only an email field is mapped, and stops
	 * once a phone field is.
	 *
	 * @return void
	 */
	public function test_the_mapping_screen_warns_while_only_an_email_field_is_mapped() {
		$_GET['form'] = $this->form_key;

		$this->enableForm( $this->form_key, array( 'email' => 'your-email' ) );

		$html = $this->render();

		$this->assertStringContainsString( 'can only email these leads', $html );
		$this->assertStringContainsString( 'these checks have nothing to run on', $html );
		$this->assertStringNotContainsString( 'Required', $html, 'Neither field is required on its own any more.' );

		$this->enableForm(
			$this->form_key,
			array(
				'phone' => 'your-phone',
				'email' => 'your-email',
			)
		);

		$html = $this->render();

		$this->assertStringNotContainsString( 'can only email these leads', $html );
		$this->assertStringNotContainsString( 'these checks have nothing to run on', $html );
	}

	/**
	 * The forms list marks the form too, where every form is seen side by side.
	 *
	 * @return void
	 */
	public function test_the_forms_list_marks_an_email_only_form() {
		$this->enableForm( $this->form_key, array( 'phone' => 'your-phone' ) );

		$this->assertStringNotContainsString( 'Email only', $this->render() );

		$this->enableForm(
			$this->form_key,
			array(
				'phone' => '',
				'email' => 'your-email',
			)
		);

		$this->assertStringContainsString( 'Email only', $this->render() );
	}

	/**
	 * What it is all for: the lead reaches Send4 with its address and without
	 * a phone key, and the form's phone answer is not left behind in `data`.
	 *
	 * @return void
	 */
	public function test_an_email_only_submission_is_sent() {
		$this->enableForm(
			'gravityforms:7',
			array(
				'name'  => '1',
				'email' => '3',
			)
		);

		$this->http->queueToken();
		$this->http->queue202( true, 4242 );

		$result = Send4_Delivery::capture(
			( new Send4_Adapter_Gravityforms() )->capture(
				$this->fixture( 'gravityforms/entry.php' ),
				$this->fixture( 'gravityforms/form.php' )
			)
		);

		$this->assertInstanceOf( Send4_Api_Result::class, $result );
		$this->assertSame( Send4_Api_Result::DELIVERED, $result->outcome );

		$body = $this->http->lastBody();

		$this->assertSame( 'j@x.lt', $body['lead']['email'] );
		$this->assertArrayNotHasKey( 'phone', $body['lead'] );
		$this->assertSame( 'delivered', Send4_Settings::form( 'gravityforms:7' )['last_status'] );
	}

	/**
	 * `wp send4 enable` takes an email field alone, and says what that means.
	 *
	 * @return void
	 */
	public function test_the_cli_enables_a_form_on_its_email_field() {
		( new Send4_Cli() )->enable( array( $this->form_key ), array( 'email' => 'your-email' ) );

		$this->assertTrue( Send4_Settings::form_is_active( $this->form_key ) );
		$this->assertSame( 'your-email', Send4_Settings::form( $this->form_key )['mapping']['email'] );
		$this->assertSame( '', Send4_Settings::form( $this->form_key )['mapping']['phone'] );
		$this->assertStringContainsString( 'can only email these leads', implode( ' ', WP_CLI::printed( 'warning' ) ) );
	}

	/**
	 * A phone field alone works as it always did, with no warning.
	 *
	 * @return void
	 */
	public function test_the_cli_still_enables_a_form_on_its_phone_field() {
		( new Send4_Cli() )->enable( array( $this->form_key ), array( 'phone' => 'your-phone' ) );

		$this->assertTrue( Send4_Settings::form_is_active( $this->form_key ) );
		$this->assertSame( array(), WP_CLI::printed( 'warning' ) );
	}

	/**
	 * Neither flag is an error, and nothing is stored.
	 *
	 * @return void
	 */
	public function test_the_cli_refuses_a_form_with_neither_field() {
		try {
			( new Send4_Cli() )->enable( array( $this->form_key ), array( 'name' => 'your-name' ) );
			$this->fail( 'enable should have stopped with an error.' );
		} catch ( Send4_Cli_Halted $halted ) {
			$this->assertStringContainsString( '--phone or an --email', $halted->getMessage() );
		}

		$this->assertFalse( Send4_Settings::has_form( $this->form_key ) );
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
			throw new Send4_Email_Only_Redirected( $location );
		};

		add_filter( 'wp_redirect', $spy );

		try {
			( new Send4_Admin() )->handle_save_mapping();
		} catch ( Send4_Email_Only_Redirected $redirect ) {
			return $redirect->location;
		} finally {
			remove_filter( 'wp_redirect', $spy );
		}

		$this->fail( 'handle_save_mapping() always redirects.' );
	}

	/**
	 * A mapped phone field since deleted from the form maps nothing, so the
	 * list says what the mapping screen says: the form is email only.
	 *
	 * @return void
	 */
	public function test_the_forms_list_reads_a_deleted_phone_field_as_unmapped() {
		$this->enableForm(
			$this->form_key,
			array(
				'phone' => 'a-field-deleted-since',
				'email' => 'your-email',
			)
		);

		$this->assertStringContainsString( 'Email only', $this->render() );
	}
}

/**
 * Thrown in place of the exit that follows the handler's redirect.
 */
class Send4_Email_Only_Redirected extends Exception {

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
