<?php
/**
 * Formidable Forms: its tables in, from the plugin's own hook through to the POST.
 *
 * @package Send4
 */

require_once dirname( __DIR__ ) . '/Support/FormidableDouble.php';

/**
 * The adapter reads Formidable's own tables, so the suite creates them with
 * Formidable's DDL and stores the fixture's rows the way Formidable writes
 * them — serialized, slashed — then goes in through frm_after_create_entry
 * with the arguments FrmEntry::after_entry_created_actions() passes.
 *
 * The cases that matter most are the entries that must send nothing. Since
 * Formidable 7 a submission its spam checks flag is saved, not refused, and
 * the same hook fires for it; Pro fires it again for every repeater row.
 */
class Send4_Formidable_Submit_Test extends Send4_Test_Case {

	const FORM_KEY = 'formidable:7';

	/**
	 * Formidable's tables, created once and outside any test's transaction.
	 *
	 * @return void
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		Send4_Formidable_Double::create_tables();
	}

	/**
	 * The fixture's forms and entry, and the adapter in the registry.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->assertTrue( Send4_Formidable_Double::tables_exist(), 'Formidable\'s tables should exist before the first test.' );

		Send4_Formidable_Double::seed( $this->fixture( 'formidable/form.php' ) );
		Send4_Formidable_Double::seed( $this->fixture( 'formidable/entry.php' ) );

		add_filter( 'send4_form_adapters', array( $this, 'addAdapter' ) );
		Send4_Adapters::reset();

		$this->assertTrue( ( new Send4_Adapter_Formidable() )->is_available(), 'tests/Support/FormidableDouble.php should make the adapter available.' );
	}

	/**
	 * The send4_form_adapters filter, until the registry lists the adapter.
	 *
	 * @param array $adapters Adapters.
	 * @return array
	 */
	public function addAdapter( $adapters ) {
		$adapters[] = new Send4_Adapter_Formidable();

		return $adapters;
	}

	/**
	 * Hook the adapters up, Formidable's hook cleared first so it is ours alone.
	 *
	 * @return void
	 */
	private function registerHooks() {
		remove_all_actions( 'frm_after_create_entry' );
		remove_all_filters( 'frm_validate_entry' );
		remove_all_filters( 'frm_update_entry' );
		remove_all_actions( 'frm_after_update_entry' );

		$this->registerAdapterHooks();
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
				'phone' => '22',
				'name'  => '21',
				'email' => '23',
			),
			'Roof quote'
		);
	}

	/**
	 * Fire frm_after_create_entry exactly as FrmEntry does.
	 *
	 * @param int  $entry_id Entry id.
	 * @param int  $form_id  Form id.
	 * @param bool $is_child What Formidable worked out from the parent nonce.
	 * @return void
	 */
	private function fireHook( $entry_id = 512, $form_id = 7, $is_child = false ) {
		do_action( 'frm_after_create_entry', $entry_id, $form_id, compact( 'is_child' ) );
	}

	/**
	 * Update the fixture entry the way FrmEntry::update() does: the
	 * frm_update_entry filter while the row still holds the old values, the
	 * write, then frm_after_update_entry.
	 *
	 * @param int $is_draft The is_draft the update writes.
	 * @return void
	 */
	private function updateThroughFormidable( $is_draft ) {
		$new_values = apply_filters(
			'frm_update_entry',
			array(
				'form_id'  => 7,
				'is_draft' => $is_draft,
			),
			512
		);

		$this->updateEntry( array( 'is_draft' => $new_values['is_draft'] ) );

		do_action( 'frm_after_update_entry', 512, 7 );
	}

	/**
	 * Change one column of the fixture entry.
	 *
	 * @param array $columns Columns.
	 * @return void
	 */
	private function updateEntry( array $columns ) {
		global $wpdb;

		$wpdb->update( $wpdb->prefix . 'frm_items', $columns, array( 'id' => 512 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * One detected form by key.
	 *
	 * @param array  $forms Detected forms.
	 * @param string $key   Form key.
	 * @return array|null
	 */
	private function formByKey( array $forms, $key ) {
		foreach ( $forms as $form ) {
			if ( $form['key'] === $key ) {
				return $form;
			}
		}

		return null;
	}

	/**
	 * The form, its fields in the builder's order, and none that carries no
	 * answer or a secret.
	 *
	 * @return void
	 */
	public function test_a_stored_form_is_detected_with_its_answer_fields() {
		$form = $this->formByKey( ( new Send4_Adapter_Formidable() )->detect_forms(), self::FORM_KEY );

		$this->assertNotNull( $form );
		$this->assertSame( '7', $form['id'] );
		$this->assertSame( 'Roof quote', $form['title'] );
		$this->assertSame(
			array( '21', '22', '23', '25', '24', '26', '27', '28', '29', '34', '35' ),
			wp_list_pluck( $form['fields'], 'id' ),
			'In field_order, without html, captcha, password, payment, repeater, user id or submit.'
		);
		$this->assertSame(
			array( 'name', 'phone', 'email', 'text', 'textarea', 'select', 'radio', 'checkbox', 'address', 'hidden', 'gdpr' ),
			wp_list_pluck( $form['fields'], 'type' )
		);
		$this->assertSame( 'What\'s the job?', $form['fields'][4]['label'], 'Labels are stored slashed and must be read unslashed.' );
	}

	/**
	 * Templates, trashed forms and a repeater's child form are not forms; a
	 * draft is.
	 *
	 * @return void
	 */
	public function test_templates_child_forms_and_trashed_forms_are_not_listed() {
		$keys = wp_list_pluck( ( new Send4_Adapter_Formidable() )->detect_forms(), 'key' );

		$this->assertContains( 'formidable:7', $keys );
		$this->assertContains( 'formidable:11', $keys, 'A draft form is still a form.' );
		$this->assertNotContains( 'formidable:8', $keys, 'Form 8 is the child form of form 7\'s repeater.' );
		$this->assertNotContains( 'formidable:9', $keys, 'Form 9 is a template.' );
		$this->assertNotContains( 'formidable:10', $keys, 'Form 10 is in the trash.' );
	}

	/**
	 * Activated from WP-CLI, Formidable has its classes but no tables until
	 * wp-admin is opened. Nothing is listed, and nothing is queried.
	 *
	 * @return void
	 */
	public function test_nothing_is_queried_before_formidable_has_installed_its_tables() {
		global $wpdb;

		delete_option( 'frm_db_version' );

		// Asked once before counting. An older WordPress (6.2 does) does not
		// remember that an option it just deleted is missing, so the adapter's
		// first look for it is a query too: of the options table, which is
		// there, and not of Formidable's.
		get_option( 'frm_db_version' );

		$queries = $wpdb->num_queries;
		$adapter = new Send4_Adapter_Formidable();

		$this->assertSame( array(), $adapter->detect_forms() );
		$this->assertNull( $adapter->find_form( '7' ) );
		$this->assertSame( $queries, $wpdb->num_queries, 'No query may reach the tables before they exist.' );
	}

	/**
	 * find_form() answers by the same rules as the list.
	 *
	 * @return void
	 */
	public function test_one_form_is_found_by_id_under_the_same_rules() {
		$adapter = new Send4_Adapter_Formidable();

		$this->assertSame( $this->formByKey( $adapter->detect_forms(), self::FORM_KEY ), $adapter->find_form( '7' ) );
		$this->assertSame( 'formidable:11', $adapter->find_form( '11' )['key'] );

		foreach ( array( '8', '9', '10', '999', 'abc', '7 OR 1=1', '' ) as $missing ) {
			$this->assertNull( $adapter->find_form( $missing ), 'find_form( ' . var_export( $missing, true ) . ' )' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		}
	}

	/**
	 * Detection pages through more than one page, in name then id order, and
	 * stops at the ceiling; a form past it is still found by key.
	 *
	 * @return void
	 */
	public function test_detection_pages_and_stops_at_the_limit() {
		$ids = array();

		for ( $i = 0; $i < Send4_Adapters::DETECTION_PAGE + 30; $i++ ) {
			$ids[] = Send4_Formidable_Double::insert(
				'frm_forms',
				array(
					'form_key'       => 'contact' . $i,
					// Every one named the same: only the id can order them.
					'name'           => 'Contact Us',
					'parent_form_id' => 0,
					'is_template'    => 0,
					'status'         => 'published',
				)
			);
		}

		$forms = ( new Send4_Adapter_Formidable() )->detect_forms();
		$keys  = wp_list_pluck( $forms, 'key' );

		$this->assertCount( Send4_Adapters::DETECTION_PAGE + 30 + 2, $forms, 'Every form on both pages, plus forms 7 and 11.' );
		$this->assertSame( count( $keys ), count( array_unique( $keys ) ), 'No form listed twice across a page boundary.' );

		$contact = array_values(
			array_intersect(
				$keys,
				array_map(
					static function ( $id ) {
						return 'formidable:' . $id;
					},
					$ids
				)
			)
		);

		$this->assertSame( 'formidable:' . $ids[0], $contact[0] );
		$this->assertSame( 'formidable:' . end( $ids ), end( $contact ), 'Same names, then by id.' );

		// At a ceiling of 120 the list stops, and a set-up form past it is
		// looked up rather than called deleted.
		$past = 'formidable:' . end( $ids );

		$this->enableForm( $past, array( 'phone' => '1' ), 'Contact Us' );

		add_filter(
			'send4_detection_limit',
			static function () {
				return 120;
			}
		);

		$this->assertCount( 120, ( new Send4_Adapter_Formidable() )->detect_forms() );

		Send4_Adapters::reset();

		$this->assertContains( $past, wp_list_pluck( Send4_Adapters::detect_forms(), 'key' ) );
		$this->assertSame( $past, Send4_Adapters::find_form( $past )['key'] );
	}

	/**
	 * A pick-list reports exactly what its submissions will carry: the value
	 * with "Use separate values" on, the label with it off.
	 *
	 * @return void
	 */
	public function test_pick_list_options_are_what_the_entry_stores() {
		$adapter = new Send4_Adapter_Formidable();
		$form    = $this->formByKey( $adapter->detect_forms(), self::FORM_KEY );
		$options = array();

		foreach ( $form['fields'] as $field ) {
			$options[ $field['id'] ] = $field['options'];
		}

		$this->assertSame( array( 'install', 'repair' ), $options['26'], 'Separate values on: the value.' );
		$this->assertSame( array( 'Flat', 'Pitched' ), $options['27'], 'Separate values off: the label, even with stale values stored.' );
		$this->assertSame( array( 'Gutters', 'Skylight' ), $options['28'] );
		$this->assertSame( array(), $options['22'], 'A phone field has no choices.' );

		$captured = array();

		foreach ( $adapter->capture( 512, 7 )->fields as $field ) {
			$captured[ $field['id'] ] = $field['value'];
		}

		$this->assertContains( $captured['26'], $options['26'] );
		$this->assertContains( $captured['27'], $options['27'] );

		foreach ( $captured['28'] as $ticked ) {
			$this->assertContains( $ticked, $options['28'] );
		}
	}

	/**
	 * What capture() builds: labels, the entry id, stitched composite fields,
	 * and nothing from a field that carries no answer or a secret.
	 *
	 * @return void
	 */
	public function test_capture_reads_the_entry_and_leaves_secrets_behind() {
		$submission = ( new Send4_Adapter_Formidable() )->capture( '512', '7', array( 'is_child' => false ) );

		$this->assertInstanceOf( Send4_Submission::class, $submission );
		$this->assertSame( self::FORM_KEY, $submission->form_key );
		$this->assertSame( 'Roof quote', $submission->form_name );
		$this->assertSame( '512', $submission->entry_id );

		$this->assertSame(
			array(
				array(
					'id'    => '21',
					'label' => 'Name',
					'value' => 'Jonas Jonaitis',
				),
				array(
					'id'    => '22',
					'label' => 'Phone',
					'value' => '+370 600 12345',
				),
				array(
					'id'    => '23',
					'label' => 'Email',
					'value' => 'j@x.lt',
				),
				array(
					'id'    => '25',
					'label' => 'City',
					'value' => 'Vilnius',
				),
				array(
					'id'    => '24',
					'label' => 'What\'s the job?',
					'value' => 'I\'d like a quote for a new roof',
				),
				array(
					'id'    => '26',
					'label' => 'Service',
					'value' => 'install',
				),
				array(
					'id'    => '27',
					'label' => 'Roof type',
					'value' => 'Pitched',
				),
				array(
					'id'    => '28',
					'label' => 'Extras',
					'value' => array( 'Gutters', 'Skylight' ),
				),
				array(
					'id'    => '29',
					'label' => 'Address',
					'value' => 'Gedimino pr. 1, Vilnius, 01103, Lithuania',
				),
				array(
					'id'    => '34',
					'label' => 'UTM source',
					'value' => 'google',
				),
				array(
					'id'    => '35',
					'label' => 'I agree to be contacted',
					'value' => '1',
				),
			),
			$submission->fields
		);
	}

	/**
	 * The name joins its parts in the field's own layout.
	 *
	 * @return void
	 */
	public function test_a_name_follows_its_layout() {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'frm_fields',
			array( 'field_options' => serialize( array( 'name_layout' => 'last_first' ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			array( 'id' => 21 )
		);

		$this->assertSame( 'Jonaitis Jonas', ( new Send4_Adapter_Formidable() )->capture( 512, 7 )->fields[0]['value'] );
	}

	/**
	 * Pro's File Upload field stores attachment ids, and its Dynamic field the
	 * id of another form's entry. An upload is sent as a link, a list of them
	 * when the field takes several files, and never as the bare number; a
	 * Dynamic field is neither listed nor sent.
	 *
	 * @return void
	 */
	public function test_an_upload_is_sent_as_its_link_and_a_dynamic_field_not_at_all() {
		$photo   = self::factory()->attachment->create_object( 'roof.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$plan    = self::factory()->attachment->create_object( 'plan.pdf', 0, array( 'post_mime_type' => 'application/pdf' ) );
		$deleted = self::factory()->attachment->create_object( 'old.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );

		wp_delete_attachment( $deleted, true );

		$field = static function ( $id, $order, $type, $name ) {
			return array(
				'id'            => $id,
				'field_key'     => 'fld' . $id,
				'name'          => $name,
				'type'          => $type,
				'options'       => '',
				'field_order'   => $order,
				'field_options' => serialize( array() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				'form_id'       => 7,
			);
		};

		Send4_Formidable_Double::seed(
			array(
				'fields' => array(
					$field( 60, 20, 'file', 'Photo of the roof' ),
					$field( 61, 21, 'file', 'Documents' ),
					$field( 62, 22, 'file', 'Nothing attached' ),
					$field( 63, 23, 'data', 'Nearest office' ),
				),
				'metas'  => array(
					array(
						'item_id'    => 512,
						'field_id'   => 60,
						'meta_value' => (string) $photo,
					),
					array(
						'item_id'    => 512,
						'field_id'   => 61,
						'meta_value' => serialize( array( (string) $photo, (string) $deleted, (string) $plan, '../wp-config.php' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
					),
					array(
						'item_id'    => 512,
						'field_id'   => 63,
						'meta_value' => '17',
					),
				),
			)
		);

		$adapter = new Send4_Adapter_Formidable();
		$listed  = wp_list_pluck( $this->formByKey( $adapter->detect_forms(), self::FORM_KEY )['fields'], 'type', 'id' );

		$this->assertSame( 'file', $listed['60'] );
		$this->assertArrayNotHasKey( '63', $listed, 'A Dynamic field holds an entry id, which is nothing a flow can use.' );

		$sent = wp_list_pluck( $adapter->capture( 512, 7 )->fields, 'value', 'id' );

		$this->assertSame( wp_get_attachment_url( $photo ), $sent['60'] );
		$this->assertStringEndsWith( '/roof.jpg', $sent['60'] );
		$this->assertSame( wp_get_attachment_url( $photo ) . ', ' . wp_get_attachment_url( $plan ), $sent['61'], 'A deleted file and anything that is not an id are left out.' );
		$this->assertSame( '', $sent['62'] );
		$this->assertArrayNotHasKey( '63', $sent );
	}

	/**
	 * A stored string that holds an object is not decoded into one.
	 *
	 * @return void
	 */
	public function test_a_serialized_object_in_an_answer_is_never_built() {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'frm_item_metas',
			array( 'meta_value' => 'a:1:{i:0;O:8:"stdClass":0:{}}' ),
			array(
				'item_id'  => 512,
				'field_id' => 28,
			)
		);

		$fields = ( new Send4_Adapter_Formidable() )->capture( 512, 7 )->fields;

		$this->assertSame( 'a:1:{i:0;O:8:"stdClass":0:{}}', $fields[7]['value'], 'Passed on as stored rather than decoded.' );
	}

	/**
	 * What a visitor types into a text field is stored as typed, and sent as
	 * typed: text that reads as a serialized array is still their text.
	 *
	 * @return void
	 */
	public function test_typed_text_that_looks_serialized_is_sent_as_typed() {
		global $wpdb;

		$typed = 'a:1:{i:0;s:5:"hello";}';

		foreach ( array( 25, 24 ) as $field_id ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'frm_item_metas',
				array( 'meta_value' => $typed ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				array(
					'item_id'  => 512,
					'field_id' => $field_id,
				)
			);
		}

		$sent = wp_list_pluck( ( new Send4_Adapter_Formidable() )->capture( 512, 7 )->fields, 'value', 'id' );

		$this->assertSame( $typed, $sent['25'], 'A text field.' );
		$this->assertSame( $typed, $sent['24'], 'A paragraph field.' );
	}

	/**
	 * unserialize() builds references even with classes refused, and an array
	 * can be made to hold itself. Walking that never ends; it is not walked,
	 * and the answer is passed on as stored. So is one whose elements only
	 * point at each other: nothing Formidable serialized has a reference.
	 *
	 * @return void
	 */
	public function test_a_serialized_array_that_refers_to_itself_is_not_walked() {
		global $wpdb;

		foreach ( array( 'a:1:{i:0;R:1;}', 'a:1:{i:0;a:1:{i:0;R:2;}}', 'a:2:{i:0;s:1:"a";i:1;R:2;}' ) as $stored ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'frm_item_metas',
				array( 'meta_value' => $stored ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				array(
					'item_id'  => 512,
					'field_id' => 28,
				)
			);

			$sent = wp_list_pluck( ( new Send4_Adapter_Formidable() )->capture( 512, 7 )->fields, 'value', 'id' );

			$this->assertSame( $stored, $sent['28'], 'Passed on as stored rather than decoded.' );
		}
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

		$this->assertCount( 1, $submissions, 'frm_after_create_entry must reach Send4 exactly once.' );
		$this->assertSame( 'POST', $submissions[0]['method'] );

		$envelope = $submissions[0]['body'];

		// The hook runs after the entry is stored, so the id is stable.
		$this->assertStringStartsWith( self::FORM_KEY . ':512:', $envelope['submission_id'] );

		unset( $envelope['submission_id'] );

		$this->assertSame(
			array(
				'site_url' => 'http://example.org/',
				'form'     => array(
					'key'  => self::FORM_KEY,
					'name' => 'Roof quote',
				),
				'lead'     => array(
					'name'  => 'Jonas Jonaitis',
					'phone' => '+37060012345',
					'email' => 'j@x.lt',
				),
				'data'     => array(
					'city'                    => 'Vilnius',
					'whats_the_job'           => 'I\'d like a quote for a new roof',
					'service'                 => 'install',
					'roof_type'               => 'Pitched',
					'extras'                  => 'Gutters, Skylight',
					'address'                 => 'Gedimino pr. 1, Vilnius, 01103, Lithuania',
					'utm_source'              => 'google',
					'i_agree_to_be_contacted' => '1',
				),
			),
			$envelope
		);

		$body = wp_json_encode( $submissions[0]['body'] );

		foreach ( array( 'hunter2-secret', '4242424242424242', 'a1b2c3d4e5', '120 m2' ) as $never ) {
			$this->assertStringNotContainsString( $never, (string) $body );
		}

		$this->assertSame( array(), $this->queueRows() );
		$this->assertSame( 'delivered', Send4_Settings::form( self::FORM_KEY )['last_status'] );
	}

	/**
	 * Spam is saved by Formidable 7 and fires the hook; it must send nothing.
	 * Nor must a Pro draft, or an entry the Abandonment add-on saved while the
	 * visitor was still typing.
	 *
	 * @return void
	 */
	public function test_a_spam_or_draft_entry_sends_nothing() {
		$this->enableFixtureForm();
		$this->registerHooks();

		// Scripted, so that a lost guard shows up as a delivered submission
		// rather than as an unrelated "no response left" error.
		$this->http->queueToken();
		$this->http->queue202();

		foreach ( array(
			4 => 'spam',
			1 => 'draft',
			2 => 'in progress',
			3 => 'abandoned',
		) as $status => $what ) {
			$this->updateEntry( array( 'is_draft' => $status ) );
			$this->fireHook();

			$this->assertSame( 0, $this->http->requestCount(), 'A ' . $what . ' entry reached Send4.' );
		}

		$this->assertSame( array(), $this->queueRows() );
		$this->assertSame( '', Send4_Settings::form( self::FORM_KEY )['last_status'] );
	}

	/**
	 * "Save and Continue": the draft is saved (create hook, is_draft 1, not
	 * sent) and the visitor finishing it later updates the same entry to 0.
	 * That update is the submission, and it is sent exactly once.
	 *
	 * @return void
	 */
	public function test_a_finished_draft_is_sent_once_when_it_is_completed() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		$this->updateEntry( array( 'is_draft' => 1 ) );
		$this->fireHook();
		$this->updateThroughFormidable( 1 );

		$this->assertSame( 0, $this->http->requestCount(), 'Saving a draft, or saving it again, is not a submission.' );

		$this->updateThroughFormidable( 0 );

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );

		$this->assertCount( 1, $submissions );
		$this->assertStringStartsWith( self::FORM_KEY . ':512:', $submissions[0]['body']['submission_id'] );
		$this->assertSame( '+37060012345', $submissions[0]['body']['lead']['phone'] );

		// Editing it afterwards is not a second lead.
		$this->updateThroughFormidable( 0 );

		$this->assertCount( 1, $this->http->requestsTo( '/api/integrations/wordpress/submissions' ) );
	}

	/**
	 * The statuses Formidable keeps for its Abandonment add-on: 2 while the
	 * visitor is typing, 3 once they have left.
	 *
	 * @return array<string,array{int}>
	 */
	public function unfinishedStatuses() {
		return array(
			'in progress' => array( 2 ),
			'abandoned'   => array( 3 ),
		);
	}

	/**
	 * The Abandonment add-on saves an entry before the visitor has sent the
	 * form. Like a draft, it is not sent when it is saved, and finishing it
	 * updates the same entry to 0: that update is the submission, sent once.
	 *
	 * @dataProvider unfinishedStatuses
	 *
	 * @param int $status The is_draft the entry is saved with.
	 * @return void
	 */
	public function test_an_entry_saved_while_typing_is_sent_once_when_it_is_finished( $status ) {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		$this->updateEntry( array( 'is_draft' => $status ) );
		$this->fireHook();
		$this->updateThroughFormidable( $status );
		$this->updateThroughFormidable( 3 );

		$this->assertSame( 0, $this->http->requestCount(), 'An entry the visitor has not sent is not a submission.' );

		$this->updateThroughFormidable( 0 );

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );

		$this->assertCount( 1, $submissions );
		$this->assertStringStartsWith( self::FORM_KEY . ':512:', $submissions[0]['body']['submission_id'] );
		$this->assertSame( '+37060012345', $submissions[0]['body']['lead']['phone'] );

		// Editing it afterwards is not a second lead.
		$this->updateThroughFormidable( 0 );

		$this->assertCount( 1, $this->http->requestsTo( '/api/integrations/wordpress/submissions' ) );
	}

	/**
	 * Updating an entry that was already sent, a draft Formidable's spam check
	 * catches when it is finished, or a spam entry an admin edits back to
	 * submitted, sends nothing.
	 *
	 * @return void
	 */
	public function test_other_updates_send_nothing() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		$this->updateThroughFormidable( 0 );

		$this->updateEntry( array( 'is_draft' => 1 ) );
		$this->updateThroughFormidable( 4 );
		$this->updateThroughFormidable( 0 );

		$this->assertSame( 0, $this->http->requestCount() );
	}

	/**
	 * A repeater row is an entry of the child form, and the hook fires for it
	 * too. Neither way of telling — the is_child argument, or the entry's
	 * parent — may let it through.
	 *
	 * @return void
	 */
	public function test_a_child_entry_sends_nothing() {
		$this->enableFixtureForm();
		$this->enableForm( 'formidable:8', array( 'phone' => '40' ), 'Roof sections' );
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queue202();

		$this->fireHook( 513, 8, true );
		$this->fireHook( 513, 8, false );
		$this->fireHook( 512, 7, true );

		$this->assertSame( 0, $this->http->requestCount() );
		$this->assertNull( ( new Send4_Adapter_Formidable() )->capture( 513, 8 ) );
	}

	/**
	 * An entry the hook names for another form, or one that is not there,
	 * is nothing to send.
	 *
	 * @return void
	 */
	public function test_an_entry_that_does_not_match_its_form_sends_nothing() {
		$adapter = new Send4_Adapter_Formidable();

		$this->assertNull( $adapter->capture( 512, 11 ) );
		$this->assertNull( $adapter->capture( 9999, 7 ) );
		$this->assertNull( $adapter->capture( 0, 7 ) );
		$this->assertNull( $adapter->capture( 'abc', 7 ) );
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
	 * A Send4 outage queues the lead rather than losing it, and — because this
	 * hook runs inside the visitor's submit — must not raise anything.
	 *
	 * @return void
	 */
	public function test_an_outage_queues_the_lead() {
		$this->enableFixtureForm();
		$this->registerHooks();

		$this->http->queueToken();
		$this->http->queueTimeout();

		$this->fireHook();

		$row = $this->onlyQueueRow();

		$this->assertSame( Send4_Queue::STATUS_PENDING, $row->status );
		$this->assertSame( self::FORM_KEY, $row->form_key );
		$this->assertSame( '+37060012345', Send4_Queue::envelope( $row )['lead']['phone'] );
	}

	/**
	 * What Send4 is told about the form: declared keys that match the payload,
	 * and pick-list options it can build conditions on.
	 *
	 * @return void
	 */
	public function test_the_form_descriptor_matches_the_payload() {
		$this->enableFixtureForm();

		$descriptor = null;

		foreach ( Send4_Form_Descriptors::build() as $candidate ) {
			if ( self::FORM_KEY === $candidate['form_key'] ) {
				$descriptor = $candidate;
			}
		}

		$this->assertNotNull( $descriptor );
		$this->assertSame( 'formidable', $descriptor['adapter'] );
		$this->assertSame( 'Formidable Forms', $descriptor['adapter_name'] );
		$this->assertSame(
			array( 'city', 'whats_the_job', 'service', 'roof_type', 'extras', 'address', 'utm_source', 'i_agree_to_be_contacted' ),
			wp_list_pluck( $descriptor['fields'], 'key' )
		);
		$this->assertSame( array( 'install', 'repair' ), $descriptor['fields'][2]['options'] );
	}
}
