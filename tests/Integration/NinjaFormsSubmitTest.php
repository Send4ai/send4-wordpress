<?php
/**
 * Ninja Forms: its tables through detection, and its own hook through to the POST.
 *
 * @package Send4
 */

require_once dirname( __DIR__ ) . '/Support/NinjaFormsDouble.php';

/**
 * Ninja Forms is not a dev dependency, so the suite reaches it through the
 * marker symbols in tests/Support/NinjaFormsDouble.php, through its real
 * tables, and through ninja_forms_after_submission with the payload
 * tests/fixtures/ninjaforms/submission.php builds the way Ninja Forms does.
 *
 * The adapter is added through send4_form_adapters, as a third-party adapter
 * would be, so these tests do not depend on the registry listing it.
 */
class Send4_NinjaForms_Submit_Test extends Send4_Test_Case {

	const FORM_KEY = 'ninja-forms:3';

	/**
	 * The tables, created once and before any test's transaction starts.
	 *
	 * @return void
	 */
	public static function wpSetUpBeforeClass() {
		Send4_Ninja_Forms_Double::create_tables();
	}

	/**
	 * Make the adapter available and registered.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->assertTrue(
			( new Send4_Adapter_Ninjaforms() )->is_available(),
			'tests/Support/NinjaFormsDouble.php should make the adapter available.'
		);

		add_filter(
			'send4_form_adapters',
			static function ( $adapters ) {
				$adapters[] = new Send4_Adapter_Ninjaforms();

				return $adapters;
			}
		);

		Send4_Adapters::reset();
	}

	/**
	 * Store the fixture form.
	 *
	 * @param bool $with_cache Store its cached copy too.
	 * @return int Form id.
	 */
	private function seedFixtureForm( $with_cache = true ) {
		return Send4_Ninja_Forms_Double::add_form( $this->fixture( 'ninjaforms/form.php' ), $with_cache );
	}

	/**
	 * Enable the fixture's form with the mapping an operator would choose.
	 *
	 * @return void
	 */
	private function enableFixtureForm() {
		$this->enableForm(
			self::FORM_KEY,
			array(
				'phone' => '13',
				'name'  => '11',
				'email' => '14',
			),
			'Roof quote'
		);
	}

	/**
	 * Wire the adapter's hooks, and only once.
	 *
	 * @return void
	 */
	private function registerHooks() {
		remove_all_actions( 'ninja_forms_after_submission' );
		remove_all_filters( 'ninja_forms_submit_data' );

		$this->registerAdapterHooks();
	}

	/**
	 * Fire ninja_forms_after_submission exactly as Ninja Forms does.
	 *
	 * @param array|null $data The processed submission, defaults to the fixture's.
	 * @return void
	 */
	private function fireHook( $data = null ) {
		do_action( 'ninja_forms_after_submission', null === $data ? $this->fixture( 'ninjaforms/submission.php' ) : $data );
	}

	/**
	 * The fixture's form, as the adapter detects it.
	 *
	 * @return array
	 */
	private function detectedFixtureForm() {
		foreach ( ( new Send4_Adapter_Ninjaforms() )->detect_forms() as $form ) {
			if ( self::FORM_KEY === $form['key'] ) {
				return $form;
			}
		}

		$this->fail( 'The fixture form was not detected.' );
	}

	/**
	 * Every mappable field, in the order the form shows it, and nothing that
	 * carries no answer or carries a secret.
	 *
	 * @return void
	 */
	public function test_a_published_form_is_detected_with_its_fields_in_order() {
		$this->seedFixtureForm();

		$form = $this->detectedFixtureForm();

		$this->assertSame( '3', $form['id'] );
		$this->assertSame( 'Roof quote', $form['title'] );
		$this->assertSame(
			array( '11', '12', '13', '14', '15', '16', '17', '25', '18', '19' ),
			wp_list_pluck( $form['fields'], 'id' ),
			'By `order`, not by the order the builder listed them in; html, password, card, captcha and submit left out.'
		);
		$this->assertSame(
			array( 'First Name', 'Last Name', 'Phone', 'Email', 'Service', 'Roof type', 'What do you need?', 'City', 'Send me offers', 'Source' ),
			wp_list_pluck( $form['fields'], 'label' ),
			'A label\'s formatting is not part of it.'
		);
		$this->assertSame( 'listselect', $form['fields'][4]['type'] );
	}

	/**
	 * A form whose cached copy is gone is read from the tables, the way
	 * Ninja Forms itself falls back. Edits through its Abilities API leave
	 * exactly that.
	 *
	 * @return void
	 */
	public function test_a_form_without_a_cached_copy_is_read_from_the_tables() {
		$this->seedFixtureForm( false );

		$from_tables = $this->detectedFixtureForm();

		$this->assertSame(
			array( '11', '12', '13', '14', '15', '16', '17', '25', '18', '19' ),
			wp_list_pluck( $from_tables['fields'], 'id' )
		);
		$this->assertSame( array( 'install', 'repair', 'free-quote' ), $from_tables['fields'][4]['options'], 'Options are serialized in nf3_field_meta.' );
	}

	/**
	 * A form last published before Ninja Forms had its upgrades table keeps
	 * its copy in the `nf_form_<id>` option and nowhere else. Ninja Forms
	 * renders and submits it from there, so that is where its fields are read,
	 * for the list and for the phone check alike.
	 *
	 * @return void
	 */
	public function test_a_form_kept_in_the_legacy_option_is_read_from_it() {
		global $wpdb;

		$form_id = Send4_Ninja_Forms_Double::add_legacy_form( $this->fixture( 'ninjaforms/form.php' ) );

		$this->assertSame( 3, $form_id );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE parent_id = %d', $wpdb->prefix . 'nf3_fields', $form_id ) ), 'Nothing of it is in the field tables.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$adapter  = new Send4_Adapter_Ninjaforms();
		$expected = array( '11', '12', '13', '14', '15', '16', '17', '25', '18', '19' );

		$this->assertSame( $expected, wp_list_pluck( $this->detectedFixtureForm()['fields'], 'id' ) );
		$this->assertSame( $expected, wp_list_pluck( $adapter->find_form( '3' )['fields'], 'id' ) );
		$this->assertSame( 'phone', $this->detectedFixtureForm()['fields'][2]['type'] );

		// The phone check and the picker ask about one stored field.
		$this->assertFalse( $adapter->field_is_masked( '3', '13' ) );

		// A row in nf3_upgrades ends the option's say, readable or not: Ninja
		// Forms goes on to the tables then, and they hold nothing here.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'nf3_upgrades',
			array(
				'id'    => $form_id,
				'cache' => 'not a copy',
				'stage' => 4,
			)
		);

		$this->assertSame( array(), $this->detectedFixtureForm()['fields'] );
	}

	/**
	 * The copy wins over the tables: right after an import the field rows
	 * hold nothing until a background process fills them in.
	 *
	 * @return void
	 */
	public function test_the_cached_copy_is_preferred_over_the_tables() {
		global $wpdb;

		$this->seedFixtureForm();

		// What an import leaves until its background process runs.
		$wpdb->query( "UPDATE {$wpdb->prefix}nf3_fields SET label = NULL, type = NULL WHERE parent_id = 3" ); // phpcs:ignore
		$wpdb->query( "DELETE m FROM {$wpdb->prefix}nf3_field_meta m INNER JOIN {$wpdb->prefix}nf3_fields f ON f.id = m.parent_id WHERE f.parent_id = 3" ); // phpcs:ignore

		$form = $this->detectedFixtureForm();

		$this->assertSame( 'Phone', $form['fields'][2]['label'] );
		$this->assertSame( 'phone', $form['fields'][2]['type'] );
	}

	/**
	 * A list field reports its options' VALUES, because those are posted —
	 * and the value a real submission carries is one of exactly those.
	 *
	 * @return void
	 */
	public function test_list_fields_report_the_values_they_deliver() {
		$this->seedFixtureForm();

		$form    = $this->detectedFixtureForm();
		$service = $form['fields'][4];
		$roof    = $form['fields'][5];

		$this->assertSame( array( 'install', 'repair', 'free-quote' ), $service['options'] );
		$this->assertSame( array( 'flat', 'pitched', 'metal' ), $roof['options'] );

		$captured = ( new Send4_Adapter_Ninjaforms() )->capture( $this->fixture( 'ninjaforms/submission.php' ) );
		$values   = array_column( $captured->fields, 'value', 'id' );

		$this->assertContains( $values['15'], $service['options'] );

		foreach ( $values['16'] as $ticked ) {
			$this->assertContains( $ticked, $roof['options'] );
		}
	}

	/**
	 * Forms past the first page are listed; forms that share a title keep
	 * their places between pages; the ceiling holds; and a form past it is
	 * still found by id.
	 *
	 * @return void
	 */
	public function test_detection_pages_through_every_form_up_to_the_ceiling() {
		$ids = array();

		for ( $i = 1; $i <= 101; $i++ ) {
			$ids[] = (string) Send4_Ninja_Forms_Double::add_simple_form( 'Contact us', 1000 + $i );
		}

		$detected = wp_list_pluck( ( new Send4_Adapter_Ninjaforms() )->detect_forms(), 'id' );

		$this->assertSame( $ids, $detected, 'Every form, once, by title and then id.' );

		add_filter(
			'send4_detection_limit',
			static function () {
				return 2;
			}
		);

		$this->assertSame( array_slice( $ids, 0, 2 ), wp_list_pluck( ( new Send4_Adapter_Ninjaforms() )->detect_forms(), 'id' ) );

		$past = ( new Send4_Adapter_Ninjaforms() )->find_form( $ids[100] );

		$this->assertSame( 'ninja-forms:' . $ids[100], $past['key'] );
		$this->assertSame( array( '1101' ), wp_list_pluck( $past['fields'], 'id' ) );
	}

	/**
	 * find_form() answers exactly what detect_forms() lists, and nothing for
	 * a form that does not exist or has been deleted.
	 *
	 * @return void
	 */
	public function test_find_form_matches_detection_and_forgets_a_deleted_form() {
		$this->seedFixtureForm();

		$adapter = new Send4_Adapter_Ninjaforms();

		$this->assertSame( $this->detectedFixtureForm(), $adapter->find_form( '3' ) );
		$this->assertNull( $adapter->find_form( '999' ) );
		$this->assertNull( $adapter->find_form( '3 OR 1=1' ) );
		$this->assertNull( $adapter->find_form( '' ) );

		Send4_Ninja_Forms_Double::delete_form( 3 );

		$this->assertNull( $adapter->find_form( '3' ) );
		$this->assertNull( Send4_Adapters::find_form( self::FORM_KEY ), 'A deleted Ninja Forms form is gone: there is no trash.' );
	}

	/**
	 * The keys Send4 is told about are the keys a submission carries.
	 *
	 * @return void
	 */
	public function test_declared_keys_are_the_keys_a_submission_carries() {
		$this->seedFixtureForm();
		$this->enableFixtureForm();

		$descriptor = null;

		foreach ( Send4_Form_Descriptors::build() as $candidate ) {
			if ( self::FORM_KEY === $candidate['form_key'] ) {
				$descriptor = $candidate;
			}
		}

		$this->assertNotNull( $descriptor );
		$this->assertSame( 'ninja-forms', $descriptor['adapter'] );
		$this->assertSame( 'Ninja Forms', $descriptor['adapter_name'] );

		$captured = ( new Send4_Adapter_Ninjaforms() )->capture( $this->fixture( 'ninjaforms/submission.php' ) );
		$keys     = Send4_Normalizer::data_keys_for( $captured->fields, Send4_Settings::form( self::FORM_KEY )['mapping'] );

		$this->assertSame( array_values( $keys ), wp_list_pluck( $descriptor['fields'], 'key' ) );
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

		$this->assertCount( 1, $submissions, 'ninja_forms_after_submission must reach Send4 exactly once.' );
		$this->assertSame( 'POST', $submissions[0]['method'] );

		$envelope = $submissions[0]['body'];

		// The Save action stored it, so the id is stable and Send4 can dedupe.
		$this->assertStringStartsWith( self::FORM_KEY . ':845:', $envelope['submission_id'] );

		unset( $envelope['submission_id'] );

		$this->assertSame(
			array(
				'site_url' => 'http://example.org/',
				'form'     => array(
					'key'  => self::FORM_KEY,
					'name' => 'Roof quote',
				),
				'lead'     => array(
					// First and last name are two fields in Ninja Forms; the
					// mapping takes one, and the other arrives in data.
					'name'  => 'Jonas',
					'phone' => '+37060012345',
					'email' => 'j@x.lt',
				),
				'data'     => array(
					'last_name'        => 'Jonaitis',
					'service'          => 'install',
					'roof_type'        => 'flat, metal',
					'what_do_you_need' => 'I want a quote for a new roof',
					'city'             => 'Vilnius',
					'send_me_offers'   => '1',
					// "source" is the envelope's own key.
					'field_source'     => 'google-ads',
				),
			),
			$envelope
		);

		$this->assertSame( array(), $this->queueRows() );
		$this->assertSame( 'delivered', Send4_Settings::form( self::FORM_KEY )['last_status'] );
	}

	/**
	 * A password, a card number and a captcha token never leave the site,
	 * under any key.
	 *
	 * @return void
	 */
	public function test_secrets_and_answerless_fields_are_never_sent() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		$this->fireHook();

		$body = wp_json_encode( $this->http->lastBody() );

		$this->assertStringNotContainsString( 'NEVER-SENT', $body );
		$this->assertStringNotContainsString( '4242424242424242', $body );
		$this->assertStringNotContainsString( 'account_password', $body );
		$this->assertStringNotContainsString( 'card_number', $body );
	}

	/**
	 * A type Ninja Forms or one of its add-ons keeps off a stored submission
	 * is kept out of Send4 too.
	 *
	 * @return void
	 */
	public function test_a_type_ninja_forms_hides_is_not_sent() {
		add_filter(
			'nf_sub_hidden_field_types',
			static function ( $types ) {
				$types[] = 'hidden';

				return $types;
			}
		);

		$captured = ( new Send4_Adapter_Ninjaforms() )->capture( $this->fixture( 'ninjaforms/submission.php' ) );

		$this->assertNotContains( '19', wp_list_pluck( $captured->fields, 'id' ) );
	}

	/**
	 * An unticked single checkbox posts 0, and arrives as nothing, like any
	 * other builder's.
	 *
	 * @return void
	 */
	public function test_an_unticked_checkbox_is_not_sent() {
		$data = $this->fixture( 'ninjaforms/submission.php' );

		$data['fields'][18]['value'] = 0;

		$captured = ( new Send4_Adapter_Ninjaforms() )->capture( $data );

		$this->assertSame( '', array_column( $captured->fields, 'value', 'id' )['18'] );
	}

	/**
	 * Without a Save action nothing is stored and there is no sub id: the
	 * submission still goes, with a submission id of its own.
	 *
	 * @return void
	 */
	public function test_a_form_that_stores_nothing_is_still_delivered() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		$data = $this->fixture( 'ninjaforms/submission.php' );

		unset( $data['actions']['save'] );

		$this->fireHook( $data );

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );

		$this->assertCount( 1, $submissions );
		$this->assertStringStartsWith( self::FORM_KEY . ':', $submissions[0]['body']['submission_id'] );
		$this->assertStringNotContainsString( ':845:', $submissions[0]['body']['submission_id'] );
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

	/**
	 * The builder's Preview is the owner trying the form, not a lead.
	 *
	 * @return void
	 */
	public function test_a_preview_submission_sends_nothing() {
		$this->seedFixtureForm();
		$this->enableFixtureForm();
		$this->registerHooks();

		$data                           = $this->fixture( 'ninjaforms/submission.php' );
		$data['settings']['is_preview'] = true;

		$this->fireHook( $data );

		$this->assertSame( 0, $this->http->requestCount() );
		$this->assertSame( array(), $this->queueRows() );
	}

	/**
	 * Whatever else reaches the hook is ignored rather than fatal.
	 *
	 * @return void
	 */
	public function test_a_malformed_payload_is_ignored() {
		$adapter = new Send4_Adapter_Ninjaforms();

		$this->assertNull( $adapter->capture( null ) );
		$this->assertNull( $adapter->capture( array( 'form_id' => 3 ) ) );
		$this->assertNull(
			$adapter->capture(
				array(
					'form_id' => 'tmp-1',
					'fields'  => array(),
				)
			)
		);
	}
}
