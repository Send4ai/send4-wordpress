<?php
/**
 * Forminator: detection, and from the plugin's own hook through to the POST.
 *
 * @package Send4
 */

require_once dirname( __DIR__ ) . '/Support/ForminatorDouble.php';

/**
 * Forminator is not a dev dependency. Its forms are posts and post meta, so
 * those are seeded exactly as Forminator stores them and detection runs against
 * the real storage. Submissions go in through do_action() on
 * forminator_custom_form_submit_before_set_fields, with the arguments
 * Forminator passes (tests/fixtures/forminator/), after Send4_Adapters has been
 * asked to register the hooks — which proves the wiring as well as the mapping.
 *
 * The adapter is not in the registry's built-in list yet, so each test adds it
 * through the send4_form_adapters filter. WP_UnitTestCase restores the hook
 * table afterwards.
 */
class Send4_Forminator_Submit_Test extends Send4_Test_Case {

	/**
	 * The fixture form's id, seeded fresh for each test.
	 *
	 * @var int
	 */
	private $form_id = 0;

	/**
	 * Register the adapter and seed the fixture form.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		add_filter(
			'send4_form_adapters',
			static function ( $adapters ) {
				$adapters[] = new Send4_Adapter_Forminator();

				return $adapters;
			}
		);

		Send4_Adapters::reset();

		$this->assertTrue(
			( new Send4_Adapter_Forminator() )->is_available(),
			'tests/Support/ForminatorDouble.php should make the adapter available.'
		);

		$form          = $this->fixture( 'forminator/form.php' );
		$this->form_id = $this->seedForm( $form['title'], 'publish', $form['meta'] );
	}

	/**
	 * Store a form the way Forminator_Base_Form_Model::save() does.
	 *
	 * @param string     $title  The form's name.
	 * @param string     $status Post status.
	 * @param array|null $meta   forminator_form_meta; a one-field form when null.
	 * @param string     $type   Post type.
	 * @return int The form id.
	 */
	private function seedForm( $title, $status = 'publish', $meta = null, $type = 'forminator_forms' ) {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => $type,
				'post_status' => $status,
				'post_title'  => $title,
			)
		);

		if ( null === $meta ) {
			$meta = array(
				'fields'   => array(
					array(
						'id'           => 'phone-1',
						'element_id'   => 'phone-1',
						'form_id'      => 'wrapper-1-1',
						'parent_group' => '',
						'type'         => 'phone',
						'field_label'  => 'Phone',
					),
				),
				'settings' => array( 'formName' => $title ),
			);
		}

		$meta['settings']['form_id'] = $post_id;

		update_post_meta( $post_id, 'forminator_form_meta', $meta );

		return $post_id;
	}

	/**
	 * The fixture form's key.
	 *
	 * @return string
	 */
	private function formKey() {
		return 'forminator:' . $this->form_id;
	}

	/**
	 * Enable the fixture's form with the mapping an operator would choose.
	 *
	 * @return void
	 */
	private function enableFixtureForm() {
		$this->enableForm(
			$this->formKey(),
			array(
				'phone' => 'phone-1',
				'name'  => 'name-1',
				'email' => 'email-1',
			),
			'Roof quote'
		);
	}

	/**
	 * Wire the hooks up, clearing any Forminator listener first so nothing is
	 * attached twice.
	 *
	 * @return void
	 */
	private function registerHooks() {
		remove_all_actions( 'forminator_custom_form_submit_before_set_fields' );
		remove_all_actions( 'forminator_form_after_save_entry' );
		remove_all_actions( 'forminator_form_after_handle_submit' );
		remove_all_filters( 'forminator_custom_form_submit_errors' );
		remove_all_actions( 'forminator_custom_form_mail_before_send_mail' );

		$this->registerAdapterHooks();
	}

	/**
	 * One submission, as far as the hooks the adapter listens to go: the hook
	 * Forminator_CForm_Front_Action::save_entry_fields() fires once the entry
	 * is stored, and then the hook that ends the request with the response the
	 * visitor is about to get.
	 *
	 * @param string     $status   The entry's status.
	 * @param int        $entry_id The entry id; 0 when the form stores no entries.
	 * @param array|null $fields   The processed fields, defaults to the fixture's.
	 * @param string     $ends     How the request ends: `ajax` (save_entry()),
	 *                             `page` (handle_submit()), either one followed
	 *                             by ` error` when Forminator reports a failure
	 *                             or ` challenge` when a login form asks for a
	 *                             two-factor passcode, or `unreported` for
	 *                             neither hook.
	 * @return void
	 */
	private function fireHook( $status = 'active', $entry_id = 913, $fields = null, $ends = 'ajax' ) {
		do_action(
			'forminator_custom_form_submit_before_set_fields',
			new Forminator_Form_Entry_Model( $entry_id, $this->form_id, $status ),
			// Forminator's form id is the posted `form_id`: a string.
			(string) $this->form_id,
			null === $fields ? $this->fixture( 'forminator/submission.php' ) : $fields
		);

		if ( 'unreported' === $ends ) {
			return;
		}

		// return_success() and return_error(), as handle_form() hands them back.
		$response = false === strpos( $ends, 'error' )
			? array(
				'message'  => 'Form entry saved',
				'success'  => true,
				'form_id'  => (string) $this->form_id,
				'entry_id' => $entry_id,
			)
			: array(
				'message' => 'There was an error saving the post data. Please try again',
				'success' => false,
				'notice'  => 'error',
				'form_id' => (string) $this->form_id,
			);

		// maybe_login() puts what Forminator_CForm_Front_User_Login answered
		// into the response: `show` asks for the passcode, `valid` passed it.
		if ( false !== strpos( $ends, 'challenge' ) ) {
			$response['authentication'] = 'show';
		} elseif ( false !== strpos( $ends, 'passed' ) ) {
			$response['authentication'] = 'valid';
		}

		if ( 0 === strpos( $ends, 'page' ) ) {
			do_action( 'forminator_form_after_handle_submit', (string) $this->form_id, $response );
		} else {
			do_action( 'forminator_form_after_save_entry', (string) $this->form_id, $response, $entry_id );
		}
	}

	/**
	 * Run what the adapter hooked to `shutdown`, and nothing else that is
	 * there: WordPress flushes every output buffer on it, PHPUnit's included.
	 *
	 * @return void
	 */
	private function endRequest() {
		global $wp_filter;

		foreach ( $wp_filter['shutdown']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];

				if ( $function instanceof Closure && ( new ReflectionFunction( $function ) )->getClosureThis() instanceof Send4_Adapter_Forminator ) {
					$function();
				}
			}
		}
	}

	/**
	 * The fixture form's detected fields, keyed by id.
	 *
	 * @return array<string,array>
	 */
	private function detectedFields() {
		$form = ( new Send4_Adapter_Forminator() )->find_form( (string) $this->form_id );

		$this->assertIsArray( $form );

		$fields = array();

		foreach ( $form['fields'] as $field ) {
			$fields[ $field['id'] ] = $field;
		}

		return $fields;
	}

	/**
	 * A stored form is listed with its title, and without the fields that are
	 * never sent.
	 *
	 * @return void
	 */
	public function test_a_stored_form_is_detected() {
		$forms = ( new Send4_Adapter_Forminator() )->detect_forms();
		$keys  = wp_list_pluck( $forms, 'key' );

		$this->assertContains( $this->formKey(), $keys );

		$found = $forms[ array_search( $this->formKey(), $keys, true ) ];

		$this->assertSame( (string) $this->form_id, $found['id'] );
		$this->assertSame( 'Roof quote', $found['title'] );
		$this->assertSame(
			array(
				'name-1',
				'email-1',
				'phone-1',
				'textarea-1',
				'address-1',
				'select-1',
				'radio-1',
				'checkbox-1',
				'calculation-1',
				'upload-1',
				'date-1',
				'time-1',
				'text-1',
				'consent-1',
				'hidden-1',
			),
			wp_list_pluck( $found['fields'], 'id' ),
			'html, page-break, section, group, password, stripe-ocs and captcha carry no answer Send4 may have.'
		);
		$this->assertSame( 'Window size', $this->detectedFields()['text-1']['label'] );
		$this->assertSame( 'phone', $this->detectedFields()['phone-1']['type'] );
	}

	/**
	 * The title is the name Forminator shows, not the post title: a form made
	 * through Forminator_API or an import has a slug there.
	 *
	 * @return void
	 */
	public function test_the_title_is_the_name_forminator_shows() {
		$form                               = $this->fixture( 'forminator/form.php' );
		$form['meta']['settings']['formName'] = 'Roof quote (Vilnius)';

		$id    = $this->seedForm( 'roof-quote-vilnius', 'publish', $form['meta'] );
		$found = ( new Send4_Adapter_Forminator() )->find_form( (string) $id );

		$this->assertSame( 'Roof quote (Vilnius)', $found['title'] );

		$form['meta']['settings']['formName'] = '';

		$id    = $this->seedForm( 'Untitled in settings', 'publish', $form['meta'] );
		$found = ( new Send4_Adapter_Forminator() )->find_form( (string) $id );

		$this->assertSame( 'Untitled in settings', $found['title'], 'With no name in its settings, the post title is all there is.' );
	}

	/**
	 * The same form through the registry, which is what the forms screen asks.
	 *
	 * @return void
	 */
	public function test_the_registry_lists_it_under_forminator() {
		$form = Send4_Adapters::find_form( $this->formKey() );

		$this->assertIsArray( $form );
		$this->assertSame( 'forminator', $form['adapter'] );
		$this->assertSame( 'Forminator', $form['adapter_name'] );
	}

	/**
	 * Polls, quizzes, a quiz's lead form, a PDF template and trashed forms
	 * share the storage, or the post type, and are not forms to set up.
	 *
	 * @return void
	 */
	public function test_only_custom_forms_a_visitor_fills_in_are_listed() {
		$draft   = $this->seedForm( 'Draft form', 'draft' );
		$trashed = $this->seedForm( 'Old form' );
		$leads   = $this->seedForm( 'Quiz leads', 'leads' );
		$pdf     = $this->seedForm( 'Invoice', 'pdf_form' );
		$poll    = $this->seedForm( 'Favourite colour', 'publish', null, 'forminator_polls' );
		$legacy  = $this->seedForm(
			'Unmigrated leads',
			'publish',
			array(
				'fields'   => array(),
				'settings' => array( 'form-type' => 'leads' ),
			)
		);

		wp_trash_post( $trashed );

		$adapter = new Send4_Adapter_Forminator();
		$ids     = wp_list_pluck( $adapter->detect_forms(), 'id' );

		$this->assertContains( (string) $draft, $ids, 'A draft form is one being built, and can be set up ahead.' );

		foreach ( array( $trashed, $leads, $pdf, $poll, $legacy ) as $id ) {
			$this->assertNotContains( (string) $id, $ids );
			$this->assertNull( $adapter->find_form( (string) $id ) );
		}

		$this->assertIsArray( $adapter->find_form( (string) $draft ) );
		$this->assertNull( $adapter->find_form( 'abc' ) );
		$this->assertNull( $adapter->find_form( '999999' ) );
	}

	/**
	 * Detection reads a page at a time: the 101st form is listed, and forms
	 * that share a title keep their places.
	 *
	 * @return void
	 */
	public function test_forms_past_the_first_page_are_detected() {
		$ids = array( (string) $this->form_id );

		for ( $i = 1; $i <= 101; $i++ ) {
			$ids[] = (string) $this->seedForm( 'Contact us' );
		}

		$detected = wp_list_pluck( ( new Send4_Adapter_Forminator() )->detect_forms(), 'id' );

		$this->assertCount( 102, $detected );
		$this->assertSame( count( $detected ), count( array_unique( $detected ) ), 'Every form once.' );

		sort( $ids );
		sort( $detected );

		$this->assertSame( $ids, $detected );
	}

	/**
	 * Past the ceiling a form is not listed, but one that is set up is still
	 * found, by id.
	 *
	 * @return void
	 */
	public function test_a_configured_form_past_the_ceiling_is_still_found() {
		add_filter(
			'send4_detection_limit',
			static function () {
				return 1;
			}
		);

		// "Zz" sorts after "Roof quote", so it is the one the ceiling leaves out.
		$late = $this->seedForm( 'Zz callback' );

		$this->assertSame( array( (string) $this->form_id ), wp_list_pluck( ( new Send4_Adapter_Forminator() )->detect_forms(), 'id' ) );

		$this->enableForm( 'forminator:' . $late, array( 'phone' => 'phone-1' ), 'Zz callback' );
		Send4_Adapters::forget_forms();

		$this->assertContains( 'forminator:' . $late, wp_list_pluck( Send4_Adapters::detect_forms(), 'key' ) );
	}

	/**
	 * An unmigrated lead form among the posts the ceiling lets through is read
	 * and dropped, so the list comes back shorter than the ceiling. It stopped
	 * there all the same, and a form set up beyond it is still found.
	 *
	 * @return void
	 */
	public function test_a_dropped_post_does_not_hide_that_the_listing_stopped() {
		$adapter = new Send4_Adapter_Forminator();

		$adapter->detect_forms();

		$this->assertFalse( $adapter->detection_truncated(), 'One form, far below the ceiling.' );

		add_filter(
			'send4_detection_limit',
			static function () {
				return 2;
			}
		);

		// By title: "Quiz leads", "Roof quote", then "Zz callback", which the
		// ceiling of two leaves out.
		$this->seedForm(
			'Quiz leads',
			'publish',
			array(
				'fields'   => array(),
				'settings' => array( 'form-type' => 'leads' ),
			)
		);

		$late = $this->seedForm( 'Zz callback' );

		$this->assertSame( array( (string) $this->form_id ), wp_list_pluck( $adapter->detect_forms(), 'id' ), 'One form listed, under a ceiling of two.' );
		$this->assertTrue( $adapter->detection_truncated() );

		$this->enableForm( 'forminator:' . $late, array( 'phone' => 'phone-1' ), 'Zz callback' );
		Send4_Adapters::forget_forms();

		$this->assertContains( 'forminator:' . $late, wp_list_pluck( Send4_Adapters::detect_forms(), 'key' ) );
	}

	/**
	 * Pick-lists report their choices as Forminator delivers them: the label.
	 *
	 * @return void
	 */
	public function test_pick_lists_report_the_labels_they_deliver() {
		$fields = $this->detectedFields();

		$this->assertSame( array( 'Installation', 'Repair', 'Free quote' ), $fields['select-1']['options'] );
		$this->assertSame( array( 'Phone', 'Email' ), $fields['radio-1']['options'], 'The "Other" choice arrives as "Other: …", never alone.' );
		$this->assertSame( array( 'Roof', 'Gutters' ), $fields['checkbox-1']['options'] );
		$this->assertSame( array(), $fields['textarea-1']['options'] );
	}

	/**
	 * A select option with no value posts an empty string, so it is not a
	 * choice a submission can carry; a radio option with none posts its label.
	 *
	 * @return void
	 */
	public function test_an_option_without_a_value_is_reported_as_it_posts() {
		$options = array(
			array(
				'label' => 'Choose…',
				'value' => '',
			),
			array(
				'label' => 'Yes',
				'value' => 'yes',
			),
			array(
				'label' => '0',
				'value' => '0',
			),
		);

		$form_id = $this->seedForm(
			'Choices',
			'publish',
			array(
				'fields'   => array(
					array(
						'element_id'  => 'select-1',
						'type'        => 'select',
						'field_label' => 'Pick',
						'options'     => $options,
					),
					array(
						'element_id'  => 'radio-1',
						'type'        => 'radio',
						'field_label' => 'Pick again',
						'options'     => $options,
					),
				),
				'settings' => array(),
			)
		);

		$form = ( new Send4_Adapter_Forminator() )->find_form( (string) $form_id );

		$this->assertSame( array( 'Yes', '0' ), $form['fields'][0]['options'] );
		$this->assertSame( array( 'Choose…', 'Yes', '0' ), $form['fields'][1]['options'] );
	}

	/**
	 * Fire forminator_custom_form_mail_before_send_mail as
	 * Forminator_CForm_Front_Mail::process_mail() does.
	 *
	 * @param Forminator_Form_Entry_Model $entry The entry.
	 * @return void
	 */
	private function fireMailHook( $entry ) {
		$data = array();

		foreach ( $this->fixture( 'forminator/submission.php' ) as $item ) {
			$data[ $item['name'] ] = $item['value'];
		}

		// ⚠️ What a paid entry's data lacks. recreate_prepared_data() spreads an
		// array answer over `<id>-<part>` keys beside it, and set_field_data()
		// then unsets an upload that already has its file_path.
		$data['upload-1-file'] = $data['upload-1']['file'];

		unset( $data['upload-1'] );

		$data['form_id'] = (string) $this->form_id;

		do_action( 'forminator_custom_form_mail_before_send_mail', new stdClass(), new stdClass(), $data, $entry );
	}

	/**
	 * Stripe Checkout: saved `pending` (not sent), then made active once paid,
	 * with only the mail step left to hear it. Sent then, exactly once, with
	 * the same lead and answers an ordinary submission carries.
	 *
	 * @return void
	 */
	public function test_a_stripe_checkout_entry_is_sent_once_it_is_paid() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		$this->fireHook( 'pending' );

		$this->assertSame( 0, $this->http->requestCount(), 'An unpaid Checkout entry is not a lead yet.' );

		$paid            = new Forminator_Form_Entry_Model( 913, $this->form_id, 'active' );
		$paid->meta_data = array(
			'_stripe_checkout_session_id' => array(
				'id'    => 1,
				'value' => 'cs_test_a1b2c3',
			),
			// The upload as save_entry_fields() stored it with the entry.
			'upload-1'                    => array(
				'id'    => 2,
				'value' => array(
					'file' => array(
						'success'   => true,
						'file_url'  => 'https://example.org/wp-content/uploads/forminator/12_3f1a/roof.jpg',
						'file_path' => '/var/www/html/wp-content/uploads/forminator/12_3f1a/roof.jpg',
					),
				),
			),
			// Not an upload field of this form: never read.
			'text-1'                      => array(
				'id'    => 3,
				'value' => array( 'file' => array( 'file_url' => 'https://example.org/not-this.jpg' ) ),
			),
		);

		$this->fireMailHook( $paid );

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );

		$this->assertCount( 1, $submissions );
		$this->assertStringStartsWith( $this->formKey() . ':913:', $submissions[0]['body']['submission_id'] );
		$this->assertSame( '+37060012345', $submissions[0]['body']['lead']['phone'] );
		$this->assertSame( 'Jonas Jonaitis', $submissions[0]['body']['lead']['name'] );
		$this->assertSame( 'Repair', $submissions[0]['body']['data']['service'], 'Choices still arrive as labels.' );
		$this->assertSame(
			'https://example.org/wp-content/uploads/forminator/12_3f1a/roof.jpg',
			$submissions[0]['body']['data']['photo_of_the_roof'],
			'Forminator drops an upload from a paid entry\'s data; the entry still has it.'
		);
		$this->assertSame( '120x80', $submissions[0]['body']['data']['window_size'] );
		$this->assertStringNotContainsString( '/var/www', (string) wp_json_encode( $submissions[0]['body'] ), 'Never the path on the server.' );
	}

	/**
	 * The hook the answers are read on fires before Forminator has finished:
	 * it still has a Post Data field's post to create and a registration
	 * form's user to register, and either can fail. The visitor is then shown
	 * an error and asked to try again, and must not be texted for it. The
	 * attempt that goes through is sent, once.
	 *
	 * @return void
	 */
	public function test_a_submission_forminator_reports_as_failed_is_not_sent() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		$this->fireHook( 'active', 913, null, 'ajax error' );
		$this->fireHook( 'active', 914, null, 'page error' );
		$this->endRequest();

		$this->assertSame( 0, $this->http->requestCount(), 'The visitor was told the submission failed.' );
		$this->assertSame( array(), $this->queueRows() );

		$this->fireHook( 'active', 915 );

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );

		$this->assertCount( 1, $submissions );
		$this->assertStringStartsWith( $this->formKey() . ':915:', $submissions[0]['body']['submission_id'] );
	}

	/**
	 * A login form with two-factor sign-in stores an active entry and answers
	 * `success`, with the passcode still to come. That request is not the
	 * submission: nothing is sent for a visitor who never enters the code,
	 * and the request that carries it is sent, once.
	 *
	 * @return void
	 */
	public function test_a_login_waiting_for_its_passcode_is_not_sent() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		$this->fireHook( 'active', 913, null, 'ajax challenge' );
		$this->fireHook( 'active', 914, null, 'page challenge' );
		$this->endRequest();

		$this->assertSame( 0, $this->http->requestCount(), 'The visitor has not signed in yet.' );

		$this->fireHook( 'active', 915, null, 'ajax passed' );

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );

		$this->assertCount( 1, $submissions );
		$this->assertStringStartsWith( $this->formKey() . ':915:', $submissions[0]['body']['submission_id'] );
	}

	/**
	 * Nothing is sent until Forminator has answered, and a form that submits
	 * to the page rather than over AJAX answers on a hook of its own.
	 *
	 * @return void
	 */
	public function test_a_submission_is_sent_once_forminator_has_answered() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		do_action(
			'forminator_custom_form_submit_before_set_fields',
			new Forminator_Form_Entry_Model( 913, $this->form_id ),
			(string) $this->form_id,
			$this->fixture( 'forminator/submission.php' )
		);

		$this->assertSame( 0, $this->http->requestCount(), 'Forminator has not finished with the submission yet.' );

		do_action( 'forminator_form_after_handle_submit', (string) $this->form_id, array( 'success' => true ) );

		$this->assertCount( 1, $this->http->requestsTo( '/api/integrations/wordpress/submissions' ) );

		// The other hook, or the end of the request, sends nothing twice.
		do_action( 'forminator_form_after_save_entry', (string) $this->form_id, array( 'success' => true ), 913 );
		$this->endRequest();

		$this->assertCount( 1, $this->http->requestsTo( '/api/integrations/wordpress/submissions' ) );
	}

	/**
	 * A request that ends without either hook is one this adapter does not
	 * know. The entry is an active one Forminator stored, and the lead is
	 * sent as the request ends rather than lost.
	 *
	 * @return void
	 */
	public function test_a_submission_forminator_never_answers_for_is_sent_as_the_request_ends() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		$this->fireHook( 'active', 913, null, 'unreported' );

		$this->assertSame( 0, $this->http->requestCount() );

		$this->endRequest();
		$this->endRequest();

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );

		$this->assertCount( 1, $submissions );
		$this->assertStringStartsWith( $this->formKey() . ':913:', $submissions[0]['body']['submission_id'] );
	}

	/**
	 * The mail step runs for every submission, and again when an admin
	 * resends a notification. Without a Checkout session on the entry it is
	 * not a payment completing, and nothing is sent twice.
	 *
	 * @return void
	 */
	public function test_the_mail_step_alone_sends_nothing() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		$this->fireHook();
		$this->fireMailHook( new Forminator_Form_Entry_Model( 913, $this->form_id, 'active' ) );

		$this->assertCount( 1, $this->http->requestsTo( '/api/integrations/wordpress/submissions' ) );
	}

	/**
	 * Forminator before entry statuses (1.45.1): no `status` at all, spam in
	 * is_spam and a draft by its draft_id. A submission is sent; those are not.
	 *
	 * @return void
	 */
	public function test_an_entry_without_a_status_is_judged_the_old_way() {
		$adapter = new Send4_Adapter_Forminator();
		$fields  = $this->fixture( 'forminator/submission.php' );

		$legacy = static function ( array $set = array() ) {
			$entry = new Forminator_Form_Entry_Model( 913, 0 );

			unset( $entry->status );

			foreach ( $set as $property => $value ) {
				$entry->$property = $value;
			}

			return $entry;
		};

		$this->assertInstanceOf( 'Send4_Submission', $adapter->capture( $legacy(), (string) $this->form_id, $fields ) );
		$this->assertNull( $adapter->capture( $legacy( array( 'is_spam' => 1 ) ), (string) $this->form_id, $fields ) );
		$this->assertNull( $adapter->capture( $legacy( array( 'draft_id' => 'a1b2c3d4' ) ), (string) $this->form_id, $fields ) );
	}

	/**
	 * One submission, one POST, carrying the golden envelope.
	 *
	 * @return void
	 */
	public function test_a_submission_posts_the_golden_envelope_exactly_once() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202( true, 4242 );

		$this->fireHook();

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );

		$this->assertCount( 1, $submissions, 'forminator_custom_form_submit_before_set_fields must reach Send4 exactly once.' );
		$this->assertSame( 'POST', $submissions[0]['method'] );

		$envelope = $submissions[0]['body'];

		// The entry row is stored before the hook fires, so the id is stable.
		$this->assertStringStartsWith( $this->formKey() . ':913:', $envelope['submission_id'] );

		unset( $envelope['submission_id'] );

		$this->assertSame(
			array(
				'site_url' => 'http://example.org/',
				'form'     => array(
					'key'  => $this->formKey(),
					'name' => 'Roof quote',
				),
				'lead'     => array(
					// The multiple name field, put back together.
					'name'  => 'Jonas Jonaitis',
					'email' => 'j@x.lt',
					'phone' => '+37060012345',
				),
				'data'     => array(
					'what_do_you_need'  => 'I want a quote for a new roof',
					'address'           => 'Gedimino pr. 1, Vilnius, 01103, Lithuania',
					// Labels, as Forminator stores them, not the posted values.
					'service'           => 'Repair',
					'contact_by'        => 'Other: WhatsApp',
					'topics'            => 'Roof, Gutters',
					// Appended first by Forminator, sent in its place in the form.
					'estimate'          => '1250.5',
					// The URL, never the path on the server beside it.
					'photo_of_the_roof' => 'https://example.org/wp-content/uploads/forminator/12_3f1a/roof.jpg',
					// Arrives as year, day, month.
					'start_date'        => '2026-12-05',
					'best_time_to_call' => '09:30 am',
					'window_size'       => '120x80',
					'consent'           => 'checked',
					'traffic_source'    => 'google',
					// The repeater's second row, after every declared field.
					'window_size_2'     => '60x40',
				),
			),
			$envelope
		);

		$this->assertSame( array(), $this->queueRows() );
		$this->assertSame( 'delivered', Send4_Settings::form( $this->formKey() )['last_status'] );
	}

	/**
	 * An older Forminator hands a calculation over as an array, the number
	 * beside the same number formatted for display. The field is declared a
	 * number, so the number is what is sent; the formatted text only when it
	 * is all there is.
	 *
	 * @return void
	 */
	public function test_a_calculation_is_sent_as_its_number() {
		$estimate = function ( $value ) {
			$fields = $this->fixture( 'forminator/submission.php' );

			foreach ( $fields as $index => $field ) {
				if ( 'calculation-1' === $field['name'] ) {
					$fields[ $index ]['value'] = $value;
				}
			}

			$submission = ( new Send4_Adapter_Forminator() )->capture(
				new Forminator_Form_Entry_Model( 913, $this->form_id ),
				(string) $this->form_id,
				$fields
			);

			$this->assertInstanceOf( Send4_Submission::class, $submission );

			return wp_list_pluck( $submission->fields, 'value', 'id' )['calculation-1'];
		};

		$this->assertSame(
			'1234.5',
			$estimate(
				array(
					'result'            => 1234.5,
					'formatting_result' => '1,234.50 USD',
				)
			)
		);
		$this->assertSame( '1,234.50 USD', $estimate( array( 'formatting_result' => '1,234.50 USD' ) ) );
		$this->assertSame( '', $estimate( array( 'error' => 'Division by zero' ) ) );
	}

	/**
	 * The keys the form's descriptor declares are the keys the payload carries.
	 *
	 * @return void
	 */
	public function test_the_declared_keys_are_the_delivered_keys() {
		$this->enableFixtureForm();

		$declared = array();

		foreach ( Send4_Form_Descriptors::build() as $descriptor ) {
			if ( $this->formKey() === $descriptor['form_key'] ) {
				$declared = wp_list_pluck( $descriptor['fields'], 'type', 'key' );
			}
		}

		$submission = ( new Send4_Adapter_Forminator() )->capture(
			new Forminator_Form_Entry_Model( 913, $this->form_id ),
			(string) $this->form_id,
			$this->fixture( 'forminator/submission.php' )
		);

		$this->assertInstanceOf( Send4_Submission::class, $submission );

		$envelope = Send4_Normalizer::build( $submission, Send4_Settings::form( $this->formKey() )['mapping'], 'x' );
		$data     = $envelope['data'];

		unset( $data['window_size_2'] );

		$this->assertSame( array_keys( $declared ), array_keys( $data ) );
		$this->assertSame( 'option', $declared['service'] );
		$this->assertSame( 'option', $declared['topics'] );
		$this->assertSame( 'boolean', $declared['consent'] );
	}

	/**
	 * A secret, a payment and Forminator's own bookkeeping never reach Send4,
	 * even when they are in the list the hook is handed.
	 *
	 * @return void
	 */
	public function test_secrets_payments_and_internal_values_are_never_sent() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202( true, 4242 );

		$fields   = $this->fixture( 'forminator/submission.php' );
		$fields[] = array(
			'name'       => 'password-1',
			'value'      => 'hunter2-correct-horse',
			'field_type' => 'password',
		);
		$fields[] = array(
			'name'  => '_user_id',
			'value' => 7,
		);

		$this->fireHook( 'active', 913, $fields );

		$body = (string) wp_json_encode( $this->http->requestsTo( '/api/integrations/wordpress/submissions' )[0]['body'] );

		foreach ( array( 'hunter2', 'pi_3Q0example', '50.00', '203.0.113.7', '/var/www/html', 'custom_option', 'repair' ) as $leak ) {
			$this->assertStringNotContainsString( $leak, $body );
		}
	}

	/**
	 * The hook fires for every entry Forminator writes. Only a visitor who sent
	 * the form may be texted.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function statusProvider() {
		return array(
			'caught as spam'        => array( 'spam' ),
			'saved as a draft'      => array( 'draft' ),
			'abandoned half filled' => array( 'abandoned' ),
			'payment not confirmed' => array( 'pending' ),
		);
	}

	/**
	 * Spam, drafts, abandoned and unpaid entries send nothing.
	 *
	 * @dataProvider statusProvider
	 *
	 * @param string $status The entry's status.
	 * @return void
	 */
	public function test_an_entry_that_is_not_a_submission_sends_nothing( $status ) {
		$this->enableFixtureForm();
		$this->registerHooks();

		// Scripted, so that a lost guard shows up as a delivered submission
		// rather than as an unrelated "no response left" error.
		$this->http->queueToken();
		$this->http->queue202();

		$this->fireHook( $status );

		$this->assertSame( 0, $this->http->requestCount() );
		$this->assertSame( array(), $this->queueRows() );
	}

	/**
	 * The form builder's preview runs the same code with an entry it never
	 * stored, and Forminator skips its own integrations for it.
	 *
	 * @return void
	 */
	public function test_the_builder_preview_sends_nothing() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		add_action(
			'wp_ajax_forminator_submit_preview_form_custom-forms',
			function () {
				$this->fireHook( 'active', 0 );
			}
		);

		do_action( 'wp_ajax_forminator_submit_preview_form_custom-forms' );

		$this->assertSame( 0, $this->http->requestCount() );
	}

	/**
	 * With "store submissions" off Forminator saves no entry, and the lead is
	 * still sent.
	 *
	 * @return void
	 */
	public function test_a_form_that_stores_no_entries_still_delivers() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202( true, 4242 );

		$this->fireHook( 'active', 0 );

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );

		$this->assertCount( 1, $submissions );
		$this->assertStringNotContainsString( ':0:', $submissions[0]['body']['submission_id'] );
	}

	/**
	 * A form nobody enabled costs the site nothing.
	 *
	 * @return void
	 */
	public function test_a_submission_on_a_form_nobody_enabled_sends_nothing() {
		$this->registerHooks();

		$this->fireHook();

		$this->assertSame( 0, $this->http->requestCount() );
		$this->assertSame( array(), $this->queueRows() );
	}
}
