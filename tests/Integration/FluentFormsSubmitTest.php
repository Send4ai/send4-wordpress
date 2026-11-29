<?php
/**
 * Fluent Forms: from the plugin's own table and hook through to the POST.
 *
 * @package Send4
 */

require_once dirname( __DIR__ ) . '/Support/FluentFormsDouble.php';

/**
 * Fluent Forms is not installed in the suite, so the forms live in its real
 * table shape (tests/Support/FluentFormsDouble.php) and submissions go in
 * through do_action( 'fluentform/submission_inserted' ) with the three
 * arguments SubmissionHandlerService::processSubmissionData() passes: the
 * entry id, the submitted data keyed by input name, and the form model.
 *
 * What the envelope tests cannot see and these pin down: that the adapter is
 * hooked to the right action at all, that the captcha token, the password and
 * the payment amount sitting in the submitted data never leave the site, and
 * that an entry Fluent Forms stored as spam produces no request.
 */
class Send4_FluentForms_Submit_Test extends Send4_Test_Case {

	const FORM_KEY = 'fluentforms:5';

	/**
	 * Register the adapter the way a third party would, and check the double
	 * makes it look installed.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		add_filter( 'send4_form_adapters', array( $this, 'withFluentForms' ) );
		Send4_Adapters::reset();

		$this->assertTrue(
			( new Send4_Adapter_Fluentforms() )->is_available(),
			'tests/Support/FluentFormsDouble.php should make the adapter available.'
		);
	}

	/**
	 * The send4_form_adapters filter callback.
	 *
	 * @param array $adapters Adapters.
	 * @return array
	 */
	public function withFluentForms( $adapters ) {
		$adapters[] = new Send4_Adapter_Fluentforms();

		return $adapters;
	}

	/**
	 * Hook the adapters up fresh. Fluent Forms' hook is not in the list
	 * Send4_Test_Case clears, so it is cleared here.
	 *
	 * @return void
	 */
	private function hookUp() {
		remove_all_actions( 'fluentform/submission_inserted' );
		remove_all_filters( 'fluentform/validation_errors' );

		$this->registerAdapterHooks();
	}

	/**
	 * Store the fixture form and enable it with the mapping an operator would choose.
	 *
	 * @return void
	 */
	private function enableFixtureForm() {
		Send4_Fluent_Forms_Double::insert_fixture_form( $this->fixture( 'fluentforms/form.php' ) );

		$this->enableForm(
			self::FORM_KEY,
			array(
				'phone' => 'phone',
				'name'  => 'names',
				'email' => 'email',
			),
			'Roof quote'
		);
	}

	/**
	 * Fire fluentform/submission_inserted exactly as Fluent Forms does, for an
	 * entry it has just stored.
	 *
	 * @param array  $overrides Submitted values to change, by input name.
	 * @param string $status    The stored entry's status.
	 * @return void
	 */
	private function fireHook( array $overrides = array(), $status = 'unread' ) {
		$fixture   = $this->fixture( 'fluentforms/submission.php' );
		$form_data = array_merge( $fixture['form_data'], $overrides );
		$entry_id  = Send4_Fluent_Forms_Double::insert_entry( 5, $form_data, $status, $fixture['insert_id'] );

		do_action(
			'fluentform/submission_inserted',
			$entry_id,
			$form_data,
			Send4_Fluent_Forms_Double::model( $this->fixture( 'fluentforms/form.php' ) )
		);
	}

	/**
	 * One detected form, by key.
	 *
	 * @param string $form_key Form key.
	 * @return array
	 */
	private function detected( $form_key ) {
		foreach ( ( new Send4_Adapter_Fluentforms() )->detect_forms() as $form ) {
			if ( $form['key'] === $form_key ) {
				return $form;
			}
		}

		$this->fail( $form_key . ' was not detected.' );
	}

	/**
	 * The hooks the adapter binds arrived in Fluent Forms 5.0. On anything
	 * older its forms would be offered and never deliver, so it is not offered.
	 *
	 * @return void
	 */
	public function test_a_fluent_forms_older_than_5_is_not_supported() {
		$this->assertFalse( Send4_Adapter_Fluentforms::runs_on( '4.3.25' ) );
		$this->assertFalse( Send4_Adapter_Fluentforms::runs_on( '4.9.9' ) );
		$this->assertTrue( Send4_Adapter_Fluentforms::runs_on( '5.0.0' ) );
		$this->assertTrue( Send4_Adapter_Fluentforms::runs_on( '5.0' ) );
		$this->assertTrue( Send4_Adapter_Fluentforms::runs_on( FLUENTFORM_VERSION ) );
	}

	/**
	 * An older Fluent Forms is not listed, and Site Health shows it as not
	 * installed. The log says why, once a day and not on every request.
	 *
	 * @return void
	 */
	public function test_an_outdated_fluent_forms_is_reported_once_a_day() {
		Send4_Logger::clear();

		$adapter = new Send4_Adapter_Fluentforms();

		$adapter->report_outdated( '4.3.25' );
		$adapter->report_outdated( '4.3.25' );
		( new Send4_Adapter_Fluentforms() )->report_outdated( '4.3.25' );

		$entries = Send4_Logger::entries();

		$this->assertCount( 1, $entries );
		$this->assertSame( 'warning', $entries[0]['level'] );
		$this->assertStringContainsString( 'Fluent Forms 4.3.25 is installed', $entries[0]['message'] );
		$this->assertStringContainsString( 'Fluent Forms 5.0 or later', $entries[0]['message'] );

		// The installed double is new enough, and says nothing.
		Send4_Logger::clear();
		delete_transient( Send4_Adapter_Fluentforms::OUTDATED_NOTICE );

		$this->assertTrue( ( new Send4_Adapter_Fluentforms() )->is_available() );
		$this->assertSame( array(), Send4_Logger::entries() );
	}

	/**
	 * A form stored in Fluent Forms' table is listed with its answer-carrying
	 * inputs, by input name, in form order — container children included.
	 *
	 * @return void
	 */
	public function test_a_stored_form_is_detected_with_its_inputs() {
		Send4_Fluent_Forms_Double::insert_fixture_form( $this->fixture( 'fluentforms/form.php' ) );

		$form = $this->detected( self::FORM_KEY );

		$this->assertSame( '5', $form['id'] );
		$this->assertSame( 'Roof quote', $form['title'] );
		$this->assertSame(
			array( 'names', 'email', 'phone', 'city', 'service', 'topics', 'contact_by', 'description', 'address_1', 'terms-n-condition' ),
			wp_list_pluck( $form['fields'], 'id' ),
			'Layout, captcha, password and payment fields carry no answer Send4 may have.'
		);
		$this->assertSame(
			array( 'Name', 'Email', 'Phone', 'City', 'Service', 'What needs doing?', 'Contact me by', 'What do you need?', 'Address', 'Terms and Conditions' ),
			wp_list_pluck( $form['fields'], 'label' )
		);
		$this->assertSame(
			array( 'input_name', 'input_email', 'phone', 'input_text', 'select', 'input_checkbox', 'input_radio', 'textarea', 'address', 'terms_and_condition' ),
			wp_list_pluck( $form['fields'], 'type' )
		);
	}

	/**
	 * Fluent Forms posts and stores a choice's VALUE, so that is what is
	 * reported — "install", not "Installation" — and what a submission carries.
	 *
	 * @return void
	 */
	public function test_pick_lists_report_the_values_a_submission_delivers() {
		Send4_Fluent_Forms_Double::insert_fixture_form( $this->fixture( 'fluentforms/form.php' ) );

		$options = array();

		foreach ( $this->detected( self::FORM_KEY )['fields'] as $field ) {
			$options[ $field['id'] ] = $field['options'];
		}

		$this->assertSame( array( 'install', 'repair', '0' ), $options['service'], 'A "0" choice is a real choice.' );
		$this->assertSame( array( 'roof', 'gutters' ), $options['topics'] );
		$this->assertSame( array( 'sms', 'email' ), $options['contact_by'] );
		$this->assertSame( array(), $options['city'] );

		$fixture    = $this->fixture( 'fluentforms/submission.php' );
		$submission = ( new Send4_Adapter_Fluentforms() )->capture(
			0,
			$fixture['form_data'],
			Send4_Fluent_Forms_Double::model( $this->fixture( 'fluentforms/form.php' ) )
		);
		$values     = wp_list_pluck( $submission->fields, 'value', 'id' );

		$this->assertContains( $values['service'], $options['service'] );
		$this->assertSame( array( 'roof', 'gutters' ), $values['topics'] );
		$this->assertContains( $values['contact_by'], $options['contact_by'] );
	}

	/**
	 * Option groups are opened up, and the older value => label map — which is
	 * also how Ratings keep their choices — reports its keys.
	 *
	 * @return void
	 */
	public function test_grouped_and_legacy_choices_report_their_values() {
		$form_id = Send4_Fluent_Forms_Double::insert_form(
			'Survey',
			array(
				array(
					'element'    => 'select',
					'attributes' => array( 'name' => 'region' ),
					'settings'   => array(
						'label'            => 'Region',
						'advanced_options' => array(
							array(
								'type'    => 'group',
								'label'   => 'Baltics',
								'options' => array(
									array(
										'label' => 'Lithuania',
										'value' => 'lt',
									),
									array(
										'label' => 'Latvia',
										'value' => 'lv',
									),
								),
							),
							array(
								'label' => 'Elsewhere',
								'value' => 'other',
							),
							// A placeholder choice submits nothing.
							array(
								'label' => 'Choose…',
								'value' => '',
							),
						),
					),
				),
				array(
					'element'    => 'ratings',
					'attributes' => array( 'name' => 'ratings' ),
					'settings'   => array( 'label' => 'How did we do?' ),
					'options'    => array(
						'1' => 'Nice',
						'2' => 'Good',
						'3' => 'Very Good',
					),
				),
			)
		);

		$options = wp_list_pluck( $this->detected( 'fluentforms:' . $form_id )['fields'], 'options', 'id' );

		$this->assertSame( array( 'lt', 'lv', 'other' ), $options['region'] );
		$this->assertSame( array( '1', '2', '3' ), $options['ratings'] );
	}

	/**
	 * Listing is paged and stops at the ceiling, in title order with the id
	 * breaking ties, and a form past the ceiling can still be looked up.
	 *
	 * @return void
	 */
	public function test_detection_pages_through_the_table_up_to_the_limit() {
		add_filter(
			'send4_detection_limit',
			static function () {
				return 110;
			}
		);

		$ids = array();

		for ( $i = 1; $i <= 120; $i++ ) {
			$ids[ $i ] = Send4_Fluent_Forms_Double::insert_form( sprintf( 'Form %03d', $i ), array() );
		}

		// Two forms with one title keep the order of their ids.
		$twin = Send4_Fluent_Forms_Double::insert_form( 'Form 001', array() );

		$forms  = ( new Send4_Adapter_Fluentforms() )->detect_forms();
		$titles = wp_list_pluck( $forms, 'title' );
		$keys   = wp_list_pluck( $forms, 'key' );

		$this->assertCount( 110, $forms, 'One page of 100 and ten from the next.' );
		$this->assertSame( count( $keys ), count( array_unique( $keys ) ), 'No form is listed twice across pages.' );
		$this->assertSame( array( 'fluentforms:' . $ids[1], 'fluentforms:' . $twin ), array_slice( $keys, 0, 2 ) );
		$this->assertSame( 'Form 109', end( $titles ) );

		$late = ( new Send4_Adapter_Fluentforms() )->find_form( (string) $ids[115] );

		$this->assertIsArray( $late );
		$this->assertSame( 'Form 115', $late['title'] );
		$this->assertSame( $late['key'], Send4_Adapters::find_form( 'fluentforms:' . $ids[115] )['key'] );
	}

	/**
	 * Fluent Forms has no trash: a deleted form's row is gone, so it is
	 * neither listed nor found. An unpublished form still exists, and is both.
	 *
	 * @return void
	 */
	public function test_a_deleted_form_is_gone_and_an_unpublished_one_is_not() {
		$deleted     = Send4_Fluent_Forms_Double::insert_form( 'Old quote', array() );
		$unpublished = Send4_Fluent_Forms_Double::insert_form( 'Set aside', array(), 'unpublished' );

		Send4_Fluent_Forms_Double::delete_form( $deleted );

		$adapter = new Send4_Adapter_Fluentforms();
		$keys    = wp_list_pluck( $adapter->detect_forms(), 'key' );

		$this->assertNotContains( 'fluentforms:' . $deleted, $keys );
		$this->assertNull( $adapter->find_form( (string) $deleted ) );

		$this->assertContains( 'fluentforms:' . $unpublished, $keys );
		$this->assertSame( 'Set aside', $adapter->find_form( (string) $unpublished )['title'] );

		$this->assertNull( $adapter->find_form( '99999' ) );
		$this->assertNull( $adapter->find_form( '5 OR 1=1' ), 'Only a plain id is looked up.' );
	}

	/**
	 * One submission, one POST, carrying the golden envelope.
	 *
	 * @return void
	 */
	public function test_a_submission_posts_the_golden_envelope_exactly_once() {
		$this->enableFixtureForm();
		$this->hookUp();

		$this->http->queueToken();
		$this->http->queue202( true, 4242 );

		$this->fireHook();

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );

		$this->assertCount( 1, $submissions, 'fluentform/submission_inserted must reach Send4 exactly once.' );
		$this->assertSame( 'POST', $submissions[0]['method'] );

		$envelope = $submissions[0]['body'];

		// The hook runs after the entry is stored, so the id is stable.
		$this->assertStringStartsWith( self::FORM_KEY . ':8171:', $envelope['submission_id'] );

		unset( $envelope['submission_id'] );

		$this->assertSame(
			array(
				'site_url' => 'http://example.org/',
				'form'     => array(
					'key'  => self::FORM_KEY,
					'name' => 'Roof quote',
				),
				'lead'     => array(
					// The name composite, stitched with a space; the empty
					// middle name leaves no gap.
					'name'  => 'Jonas Jonaitis',
					'email' => 'j@x.lt',
					'phone' => '+37060012345',
				),
				'data'     => array(
					'city'                 => 'Vilnius',
					'service'              => 'install',
					'what_needs_doing'     => 'roof, gutters',
					'contact_me_by'        => 'sms',
					'what_do_you_need'     => 'I want a quote for a new roof',
					// Pro's hidden latitude is not part of the address.
					'address'              => 'Gedimino pr. 1, Vilnius, 01103, LT',
					'terms_and_conditions' => 'on',
				),
			),
			$envelope
		);

		$this->assertSame( array(), $this->queueRows() );
		$this->assertSame( 'delivered', Send4_Settings::form( self::FORM_KEY )['last_status'] );
	}

	/**
	 * The submitted data carries the nonce, the captcha token, the password
	 * and the payment amount. None of them may reach Send4 under any key.
	 *
	 * @return void
	 */
	public function test_secrets_and_tokens_in_the_submitted_data_are_never_sent() {
		$this->enableFixtureForm();
		$this->hookUp();

		$this->http->queueToken();
		$this->http->queue202( true, 4242 );

		$this->fireHook( array( 'payment_input' => '4977' ) );

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );
		$this->assertCount( 1, $submissions );

		$sent = (string) wp_json_encode( $submissions[0]['body'] );

		foreach ( array( 'hunter2', '03AFcWeA6-token', 'a1b2c3d4e5', '4977', '54.6872', '/roof-quote/' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $sent );
		}
	}

	/**
	 * Spam gets nothing: no token exchange, no POST, no queue row.
	 *
	 * @return void
	 */
	public function test_an_entry_stored_as_spam_sends_nothing() {
		$this->enableFixtureForm();
		$this->hookUp();

		// Scripted, so that a lost guard shows up as a delivered submission
		// rather than as an unrelated "no response left" error.
		$this->http->queueToken();
		$this->http->queue202();

		$this->fireHook( array(), 'spam' );

		$this->assertSame(
			0,
			$this->http->requestCount(),
			'Fluent Forms fires this hook for spam it did not skip; texting that person would be the worst possible outcome.'
		);
		$this->assertSame( array(), $this->queueRows() );
		$this->assertSame( '', Send4_Settings::form( self::FORM_KEY )['last_status'] );
	}

	/**
	 * On the payment path the data comes from the stored entry, as JSON.
	 *
	 * @return void
	 */
	public function test_data_handed_over_as_the_stored_json_is_read_the_same() {
		$fixture = $this->fixture( 'fluentforms/submission.php' );
		$form    = Send4_Fluent_Forms_Double::model( $this->fixture( 'fluentforms/form.php' ) );
		$adapter = new Send4_Adapter_Fluentforms();

		$from_array = $adapter->capture( 8171, $fixture['form_data'], $form );
		$from_json  = $adapter->capture( '8171', (string) wp_json_encode( $fixture['form_data'] ), $form );

		$this->assertInstanceOf( Send4_Submission::class, $from_json );
		$this->assertEquals( $from_array, $from_json );
		$this->assertSame( '8171', $from_json->entry_id );
	}

	/**
	 * A field the visitor left out, or conditional logic hid, arrives empty
	 * rather than missing, so the declared keys and the payload still agree.
	 *
	 * @return void
	 */
	public function test_an_absent_value_is_captured_as_empty() {
		$fixture = $this->fixture( 'fluentforms/submission.php' );
		$data    = $fixture['form_data'];

		unset( $data['city'], $data['names'] );

		$submission = ( new Send4_Adapter_Fluentforms() )->capture( 0, $data, Send4_Fluent_Forms_Double::model( $this->fixture( 'fluentforms/form.php' ) ) );
		$values     = wp_list_pluck( $submission->fields, 'value', 'id' );

		$this->assertSame( '', $values['city'] );
		$this->assertSame( '', $values['names'] );
		$this->assertNull( $submission->entry_id, 'No entry, no entry id.' );
	}

	/**
	 * A form nobody enabled costs the site nothing.
	 *
	 * @return void
	 */
	public function test_a_submission_on_a_form_nobody_enabled_sends_nothing() {
		Send4_Fluent_Forms_Double::insert_fixture_form( $this->fixture( 'fluentforms/form.php' ) );
		$this->hookUp();

		$this->fireHook();

		$this->assertSame( 0, $this->http->requestCount() );
		$this->assertSame( array(), $this->queueRows() );
	}
}
