<?php
/**
 * Ninja Forms: the phone check, through ninja_forms_submit_data.
 *
 * @package Send4
 */

require_once dirname( __DIR__ ) . '/Support/NinjaFormsDouble.php';

/**
 * The filter is applied by hand with the payload Ninja Forms passes it
 * (tests/fixtures/ninjaforms/submit-data.php), against the fixture form stored
 * in Ninja Forms' real tables, because the binding reads the stored field to
 * know it still exists and whether a mask holds it.
 */
class Send4_NinjaForms_Phone_Validation_Test extends Send4_Test_Case {

	const FORM_KEY = 'ninja-forms:3';

	/**
	 * A national number: Ninja Forms' own phone field checks nothing at all.
	 */
	const BAD_PHONE = '060012345';

	/**
	 * The tables, created once and before any test's transaction starts.
	 *
	 * @return void
	 */
	public static function wpSetUpBeforeClass() {
		Send4_Ninja_Forms_Double::create_tables();
	}

	/**
	 * The adapter registered, the fixture form stored, the binding fresh.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->assertTrue( ( new Send4_Adapter_Ninjaforms() )->is_available() );

		add_filter(
			'send4_form_adapters',
			static function ( $adapters ) {
				$adapters[] = new Send4_Adapter_Ninjaforms();

				return $adapters;
			}
		);

		Send4_Ninja_Forms_Double::add_form( $this->fixture( 'ninjaforms/form.php' ) );

		remove_all_actions( 'ninja_forms_after_submission' );
		remove_all_filters( 'ninja_forms_submit_data' );

		$this->registerAdapterHooks();
	}

	/**
	 * Enable the fixture's form, phone check on.
	 *
	 * @param string $phone Field id mapped as the phone.
	 * @return void
	 */
	private function enableChecking( $phone = '13' ) {
		$this->enableForm( self::FORM_KEY, array( 'phone' => $phone ), 'Roof quote' );
		Send4_Settings::update_form( self::FORM_KEY, array( 'validate_phone' => true ) );
	}

	/**
	 * Apply ninja_forms_submit_data with one field's value changed.
	 *
	 * @param int    $field_id Field id.
	 * @param string $value    Submitted value.
	 * @param array  $override Top-level keys to replace.
	 * @return array
	 */
	private function submit( $field_id, $value, array $override = array() ) {
		$form_data = $this->fixture( 'ninjaforms/submit-data.php' );

		$form_data['fields'][ $field_id ]['value'] = $value;

		foreach ( $override as $key => $replacement ) {
			$form_data[ $key ] = $replacement;
		}

		return apply_filters( 'ninja_forms_submit_data', $form_data );
	}

	/**
	 * A national number in the mapped field is refused, in the shape Ninja
	 * Forms' browser code clears again on the next keystroke.
	 *
	 * @return void
	 */
	public function test_a_national_number_is_refused() {
		$this->enableChecking();

		$form_data = $this->submit( 13, self::BAD_PHONE );

		$this->assertSame(
			array(
				'fields' => array(
					'13' => array(
						// Any other slug is never removed in the browser, and
						// the form could not be sent again without a reload.
						'slug'    => 'unique_field',
						'message' => esc_html( Send4_Phone_Guard::message( Send4_Phone_Validator::NO_COUNTRY_CODE, self::FORM_KEY ) ),
					),
				),
			),
			$form_data['errors']
		);
		$this->assertSame( array( 'refused' => 1 ), Send4_Stats::by_form( '30d' )[ self::FORM_KEY ], 'The refusal is counted.' );
	}

	/**
	 * Ninja Forms prints a field error as raw HTML, so the message is escaped.
	 *
	 * @return void
	 */
	public function test_the_message_is_escaped_for_ninja_forms() {
		$this->enableChecking();

		add_filter(
			'send4_phone_error_message',
			static function () {
				return 'Add your country code <script>alert(1)</script> & try again';
			}
		);

		$form_data = $this->submit( 13, self::BAD_PHONE );

		$this->assertSame( 'Add your country code &lt;script&gt;alert(1)&lt;/script&gt; &amp; try again', $form_data['errors']['fields']['13']['message'] );
	}

	/**
	 * A good number passes untouched.
	 *
	 * @return void
	 */
	public function test_a_good_number_passes() {
		$this->enableChecking();

		$this->assertArrayNotHasKey( 'errors', $this->submit( 13, '+370 (600) 12-345' ) );
	}

	/**
	 * With the flag off, nothing is refused.
	 *
	 * @return void
	 */
	public function test_with_the_check_off_nothing_is_refused() {
		$this->enableForm( self::FORM_KEY, array( 'phone' => '13' ), 'Roof quote' );

		$this->assertSame( $this->fixture( 'ninjaforms/submit-data.php' ), $this->submit( 13, '+370 600 12345' ) );
		$this->assertArrayNotHasKey( 'errors', $this->submit( 13, self::BAD_PHONE ) );
	}

	/**
	 * A plain text field mapped as the phone is the one checked.
	 *
	 * @return void
	 */
	public function test_it_validates_whatever_field_is_mapped() {
		$this->enableChecking( '25' );

		$this->assertArrayHasKey( '25', $this->submit( 25, self::BAD_PHONE )['errors']['fields'] );
		$this->assertArrayNotHasKey( 'errors', $this->submit( 13, self::BAD_PHONE ) );
	}

	/**
	 * The second copy of a form on one page submits as `3_1`.
	 *
	 * @return void
	 */
	public function test_a_second_copy_of_the_form_on_the_page_is_checked_too() {
		$this->enableChecking();

		$form_data = $this->submit( 13, self::BAD_PHONE, array( 'id' => '3_1' ) );

		$this->assertSame( 'unique_field', $form_data['errors']['fields']['13']['slug'] );
	}

	/**
	 * A phone field conditional logic has hidden still posts what was typed
	 * into it before it went. Refusing it would leave the visitor with a form
	 * that will not send and an error on a field that is not drawn, so it is
	 * neither refused nor counted. Shown again, it is checked like any other.
	 *
	 * First as the Conditional Logic add-on hands a hidden field over
	 * (NF_ConditionalLogic_Triggers_HideField, 3.0.17 to 3.1.5): marked not
	 * visible, its value moved aside. Then marked the same with the value
	 * still on it, which the flag alone has to cover.
	 *
	 * @return void
	 */
	public function test_a_field_hidden_by_conditional_logic_is_not_refused() {
		$this->enableChecking();

		$fields = $this->fixture( 'ninjaforms/submit-data.php' )['fields'];

		$fields[13]['value']           = false;
		$fields[13]['submitted_value'] = self::BAD_PHONE;
		$fields[13]['visible']         = false;

		$this->assertArrayNotHasKey( 'errors', apply_filters( 'ninja_forms_submit_data', array( 'fields' => $fields ) + $this->fixture( 'ninjaforms/submit-data.php' ) ) );

		unset( $fields[13]['submitted_value'] );

		$fields[13]['value'] = self::BAD_PHONE;

		$this->assertArrayNotHasKey( 'errors', $this->submit( 13, self::BAD_PHONE, array( 'fields' => $fields ) ) );
		$this->assertArrayNotHasKey( self::FORM_KEY, Send4_Stats::by_form( '30d' ), 'Nobody was refused, so nothing is counted.' );

		$fields[13]['visible'] = true;

		$this->assertArrayHasKey( '13', $this->submit( 13, self::BAD_PHONE, array( 'fields' => $fields ) )['errors']['fields'] );
	}

	/**
	 * Fail open: a mapping to a field the form does not have refuses nothing.
	 *
	 * @return void
	 */
	public function test_a_mapped_field_the_form_does_not_have_does_not_block_the_form() {
		$this->enableChecking( '99' );

		$this->assertArrayNotHasKey( 'errors', $this->submit( 13, self::BAD_PHONE ) );
	}

	/**
	 * Fail open: a page loaded before the field was deleted still sends it,
	 * and Ninja Forms would never look at an error on it.
	 *
	 * @return void
	 */
	public function test_a_field_deleted_since_the_page_loaded_does_not_block_the_form() {
		global $wpdb;

		$this->enableChecking();

		$form = $this->fixture( 'ninjaforms/form.php' );

		$form['fields'] = array_values(
			array_filter(
				$form['fields'],
				static function ( $field ) {
					return 13 !== $field['id'];
				}
			)
		);

		$wpdb->update( $wpdb->prefix . 'nf3_upgrades', array( 'cache' => serialize( $form ) ), array( 'id' => 3 ) ); // phpcs:ignore

		$this->assertArrayNotHasKey( 'errors', $this->submit( 13, self::BAD_PHONE ) );
		$this->assertArrayNotHasKey( self::FORM_KEY, Send4_Stats::by_form( '30d' ), 'Nothing was counted as refused.' );
	}

	/**
	 * Fail open: a mapped field the page did not send refuses nothing.
	 *
	 * @return void
	 */
	public function test_a_mapped_field_missing_from_the_submission_does_not_block_the_form() {
		$this->enableChecking();

		$form_data = $this->fixture( 'ninjaforms/submit-data.php' );

		unset( $form_data['fields'][13] );

		$this->assertArrayNotHasKey( 'errors', apply_filters( 'ninja_forms_submit_data', $form_data ) );
	}

	/**
	 * A field Ninja Forms or an add-on already refused keeps its own message.
	 *
	 * @return void
	 */
	public function test_it_does_not_replace_an_existing_error() {
		$this->enableChecking();

		$already = array(
			'fields' => array(
				13 => array(
					'slug'    => 'conditional',
					'message' => 'Something else is wrong.',
				),
			),
		);

		$this->assertSame( $already, $this->submit( 13, self::BAD_PHONE, array( 'errors' => $already ) )['errors'] );
	}

	/**
	 * An input mask can never hold a country code: with both on, no number
	 * would pass and the form would refuse every visitor. The mask wins, and
	 * the log says once why Send4 is not checking. A custom mask that starts
	 * with + is still checked, but takes no picker: its country code is part
	 * of the mask, and the picker would offer the visitor every other one.
	 *
	 * @return void
	 */
	public function test_a_masked_phone_field_is_left_to_ninja_forms() {
		global $wpdb;

		$this->enableChecking();
		Send4_Logger::clear();

		$form = $this->fixture( 'ninjaforms/form.php' );

		foreach ( $form['fields'] as $index => $field ) {
			if ( 13 === $field['id'] ) {
				$form['fields'][ $index ]['settings']['mask'] = '(999) 999-9999';
			}
		}

		$wpdb->update( $wpdb->prefix . 'nf3_upgrades', array( 'cache' => serialize( $form ) ), array( 'id' => 3 ) ); // phpcs:ignore

		$this->assertArrayNotHasKey( 'errors', $this->submit( 13, '(415) 555-0132' ) );
		$this->assertArrayNotHasKey( 'errors', $this->submit( 13, '(415) 555-0133' ) );

		$warnings = array_values(
			array_filter(
				Send4_Logger::entries(),
				static function ( $entry ) {
					return 'warning' === $entry['level'];
				}
			)
		);

		$this->assertCount( 1, $warnings, 'The warning is logged once, not per submission.' );
		$this->assertSame( self::FORM_KEY, $warnings[0]['context']['form'] );
		$this->assertSame( '13', $warnings[0]['context']['field'] );

		$adapter = new Send4_Adapter_Ninjaforms();

		$this->assertTrue( $adapter->field_is_masked( '3', '13' ) );
		$this->assertTrue( $adapter->find_form( '3' )['fields'][2]['masked'] );
		$this->assertFalse( $adapter->field_is_masked( '3', '25' ) );

		foreach ( $form['fields'] as $index => $field ) {
			if ( 13 === $field['id'] ) {
				$form['fields'][ $index ]['settings']['mask']        = 'custom';
				$form['fields'][ $index ]['settings']['custom_mask'] = '+370 999 99999';
			}
		}

		$wpdb->update( $wpdb->prefix . 'nf3_upgrades', array( 'cache' => serialize( $form ) ), array( 'id' => 3 ) ); // phpcs:ignore

		$this->assertTrue( $adapter->field_is_masked( '3', '13' ), 'The picker stays off any masked field.' );
		$this->assertArrayNotHasKey( 'masked', $adapter->find_form( '3' )['fields'][2], 'The check is on for this one.' );
		$this->assertArrayHasKey( 'errors', $this->submit( 13, self::BAD_PHONE ) );
		$this->assertArrayNotHasKey( 'errors', $this->submit( 13, '+370 600 12345' ) );

		// "custom" with no pattern typed is no mask at all.
		foreach ( $form['fields'] as $index => $field ) {
			if ( 13 === $field['id'] ) {
				$form['fields'][ $index ]['settings']['custom_mask'] = '';
			}
		}

		$wpdb->update( $wpdb->prefix . 'nf3_upgrades', array( 'cache' => serialize( $form ) ), array( 'id' => 3 ) ); // phpcs:ignore

		$this->assertFalse( $adapter->field_is_masked( '3', '13' ) );
	}

	/**
	 * Whatever else reaches the filter passes through untouched.
	 *
	 * @return void
	 */
	public function test_a_malformed_payload_passes_through() {
		$this->enableChecking();

		$this->assertNull( apply_filters( 'ninja_forms_submit_data', null ) );
		$this->assertSame( array( 'id' => 'tmp-1' ), apply_filters( 'ninja_forms_submit_data', array( 'id' => 'tmp-1' ) ) );
	}
}
