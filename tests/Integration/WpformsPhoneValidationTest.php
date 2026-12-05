<?php
/**
 * WPForms: the phone check, through the two hooks WPForms really fires.
 *
 * @package Send4
 */

/**
 * WPForms Lite is loaded for real by the bootstrap, so these go in through
 * do_action( 'wpforms_process_before' ) and apply_filters(
 * 'wpforms_process_initial_errors' ) with the arguments WPForms_Process passes,
 * in the order it passes them.
 */
class Send4_Wpforms_Phone_Validation_Test extends Send4_Test_Case {

	const FORM_KEY = 'wpforms:31';

	/**
	 * A national number. WPForms Lite has no phone field at all, so a Lite
	 * site collects this in a plain text field with no validation whatsoever.
	 */
	const BAD_PHONE = '060012345';

	/**
	 * WPForms is real, and the binding is registered fresh.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->assertTrue( ( new Send4_Adapter_Wpforms() )->is_available() );

		$this->registerAdapterHooks();
	}

	/**
	 * Enable the fixture's form, phone check on.
	 *
	 * @param string $phone Field id mapped as the phone.
	 * @return void
	 */
	private function enableChecking( $phone = '2' ) {
		$this->enableForm( self::FORM_KEY, array( 'phone' => $phone ), 'Roof quote' );
		Send4_Settings::update_form( self::FORM_KEY, array( 'validate_phone' => true ) );
	}

	/**
	 * Run the two hooks the way WPForms_Process::process() does and return the
	 * errors it would act on.
	 *
	 * @param array $overrides Raw field values to change, by field id.
	 * @param array $form_data Form definition, defaults to the fixture's.
	 * @return array
	 */
	private function process( array $overrides = array(), $form_data = null ) {
		$fixture   = $this->fixture( 'wpforms/submission.php' );
		$form_data = null === $form_data ? $fixture['form_data'] : $form_data;
		$raw       = wp_list_pluck( $fixture['fields'], 'value' );

		foreach ( $overrides as $id => $value ) {
			$raw[ $id ] = $value;
		}

		$entry = array(
			'id'     => $form_data['id'],
			'fields' => $raw,
		);

		do_action( 'wpforms_process_before', $entry, $form_data );

		return apply_filters( 'wpforms_process_initial_errors', array(), $form_data );
	}

	/**
	 * A national number stops processing with our message on the phone field.
	 *
	 * @return void
	 */
	public function test_a_national_number_gets_an_error_on_the_phone_field() {
		$this->enableChecking();

		$errors = $this->process( array( 2 => self::BAD_PHONE ) );

		$this->assertSame(
			array(
				31 => array(
					2 => Send4_Phone_Guard::message( Send4_Phone_Validator::NO_COUNTRY_CODE, self::FORM_KEY ),
				),
			),
			$errors
		);
	}

	/**
	 * A good number leaves the errors exactly as WPForms had them.
	 *
	 * @return void
	 */
	public function test_a_number_with_a_country_code_adds_no_error() {
		$this->enableChecking();

		$this->assertSame( array(), $this->process() );
	}

	/**
	 * With the flag off, nothing is checked.
	 *
	 * @return void
	 */
	public function test_with_the_check_off_nothing_is_added() {
		$this->enableForm( self::FORM_KEY, array( 'phone' => '2' ), 'Roof quote' );

		$this->assertSame( array(), $this->process( array( 2 => self::BAD_PHONE ) ) );
	}

	/**
	 * The mapping decides, not the type: a Lite site's phone is a text field.
	 *
	 * @return void
	 */
	public function test_it_validates_a_plain_text_field_mapped_as_the_phone() {
		$this->enableChecking( '4' );

		$errors = $this->process( array( 4 => self::BAD_PHONE ) );

		$this->assertArrayHasKey( 4, $errors[31] );
		$this->assertArrayNotHasKey( 2, $errors[31] );
	}

	/**
	 * Fail open: a mapped field the form no longer defines never gets an error,
	 * because it would render nowhere and the form could never be sent.
	 *
	 * @return void
	 */
	public function test_a_mapped_field_that_no_longer_exists_does_not_block_the_form() {
		$this->enableChecking( '9' );

		$this->assertSame( array(), $this->process( array( 9 => self::BAD_PHONE ) ) );
	}

	/**
	 * Two forms processed in one request keep their own answers.
	 *
	 * @return void
	 */
	public function test_two_forms_on_one_page_do_not_share_answers() {
		$this->enableChecking();

		$fixture         = $this->fixture( 'wpforms/submission.php' );
		$other_form      = $fixture['form_data'];
		$other_form['id'] = '32';

		// Form 32 is stashed first with a bad number and never checked; form
		// 31 then processes with a good one and must not inherit it.
		do_action( 'wpforms_process_before', array( 'fields' => array( 2 => self::BAD_PHONE ) ), $other_form );

		$this->assertSame( array(), $this->process() );
	}

	/**
	 * A field WPForms has already flagged keeps its own message.
	 *
	 * @return void
	 */
	public function test_it_does_not_stack_on_an_existing_error() {
		$this->enableChecking();

		$fixture = $this->fixture( 'wpforms/submission.php' );

		do_action( 'wpforms_process_before', array( 'fields' => array( 2 => self::BAD_PHONE ) ), $fixture['form_data'] );

		$errors = apply_filters( 'wpforms_process_initial_errors', array( 31 => array( 2 => 'This field is required.' ) ), $fixture['form_data'] );

		$this->assertSame( 'This field is required.', $errors[31][2] );
	}

	/**
	 * A refusal stops WPForms before wpforms_process_complete, so nothing is
	 * sent; this pins that the check itself makes no request either.
	 *
	 * @return void
	 */
	public function test_a_refusal_makes_no_request() {
		$this->enableChecking();

		$this->process( array( 2 => self::BAD_PHONE ) );

		$this->assertSame( 0, $this->http->requestCount() );
		$this->assertSame( '', Send4_Settings::form( self::FORM_KEY )['last_status'] );
	}

	/**
	 * WPForms Lite has no Phone field, so a Lite site collects numbers in a
	 * Single Line Text field, which can carry an Input Mask. A mask such as
	 * (999) 999-9999 drops the + as it is typed, and Send4 accepts only
	 * numbers with a country code: with both on, no number passes and the
	 * form refuses every visitor over a field they cannot fix. The field's
	 * mask wins, and the log says once why Send4 is not checking.
	 *
	 * @return void
	 */
	public function test_a_field_whose_mask_cannot_hold_a_country_code_is_left_to_wpforms() {
		$this->enableChecking();
		Send4_Logger::clear();

		$form_data                            = $this->fixture( 'wpforms/submission.php' )['form_data'];
		$form_data['fields']['2']['type']       = 'text';
		$form_data['fields']['2']['input_mask'] = '(999) 999-9999';

		// What the mask produces, and Send4 would refuse.
		$this->assertSame( array(), $this->process( array( 2 => '(415) 555-0132' ), $form_data ) );
		$this->assertSame( array(), $this->process( array( 2 => '(415) 555-0133' ), $form_data ) );

		$warnings = array_values(
			array_filter(
				Send4_Logger::entries(),
				static function ( $entry ) {
					return 'warning' === $entry['level'];
				}
			)
		);

		$this->assertCount( 1, $warnings, 'The warning is logged once, not per submission.' );
		$this->assertStringContainsString( 'Input Mask', $warnings[0]['message'] );
		$this->assertSame( self::FORM_KEY, $warnings[0]['context']['form'] );
		$this->assertSame( '2', $warnings[0]['context']['field'] );
	}

	/**
	 * A mask that opens with + always yields a number with a country code, so
	 * that field is still checked.
	 *
	 * @return void
	 */
	public function test_a_field_whose_mask_opens_with_a_plus_is_still_checked() {
		$this->enableChecking();

		$form_data                              = $this->fixture( 'wpforms/submission.php' )['form_data'];
		$form_data['fields']['2']['type']       = 'text';
		$form_data['fields']['2']['input_mask'] = '+999 999 99999';

		$errors = $this->process( array( 2 => self::BAD_PHONE ), $form_data );

		$this->assertNotEmpty( $errors[31][2] );
		$this->assertSame( array(), $this->process( array( 2 => '+370 600 12345' ), $form_data ) );
	}

	/**
	 * Run WPForms Pro's visibility decision for the phone field, the way the
	 * processor holds it after formatting, then the hook Pro decides it in.
	 *
	 * @param array $form_data Form definition.
	 * @param bool  $visible   Did the visitor see the field.
	 * @return array The processor's errors afterwards.
	 */
	private function formatAfter( array $form_data, $visible ) {
		$process = wpforms()->obj( 'process' );

		$this->assertInstanceOf( 'WPForms_Process', $process );

		$saved_fields = $process->fields;
		$saved_errors = $process->errors;

		$process->fields = array(
			2 => array(
				'value'   => self::BAD_PHONE,
				'visible' => $visible,
			),
		);
		$process->errors = array();

		do_action( 'wpforms_process_format_after', $form_data );

		$errors = $process->errors;

		$process->fields = $saved_fields;
		$process->errors = $saved_errors;

		return $errors;
	}

	/**
	 * A phone field WPForms Pro shows or hides by conditional logic is not
	 * checked until Pro has decided whether it was shown. Checked earlier,
	 * the error stayed on a field the visitor had hidden: a form that
	 * refused to send with nothing on screen to fix.
	 *
	 * @return void
	 */
	public function test_a_phone_field_the_visitor_hid_is_not_checked() {
		$this->enableChecking();

		$form_data                       = $this->fixture( 'wpforms/submission.php' )['form_data'];
		$form_data['conditional_fields'] = array( 2 );

		$this->assertSame( array(), $this->process( array( 2 => self::BAD_PHONE ), $form_data ), 'Nothing before Pro decides.' );
		$this->assertSame( array(), $this->formatAfter( $form_data, false ) );
	}

	/**
	 * Shown, it is checked once Pro has decided, and the error lands where
	 * WPForms' final check reads it.
	 *
	 * @return void
	 */
	public function test_a_conditional_phone_field_the_visitor_saw_is_checked() {
		$this->enableChecking();

		$form_data                       = $this->fixture( 'wpforms/submission.php' )['form_data'];
		$form_data['conditional_fields'] = array( 2 );

		$this->process( array( 2 => self::BAD_PHONE ), $form_data );

		$errors = $this->formatAfter( $form_data, true );

		$this->assertNotEmpty( $errors[31][2] ?? '' );
	}

	/**
	 * A field without conditional logic is checked where it always was.
	 *
	 * @return void
	 */
	public function test_a_field_without_conditional_logic_is_checked_at_once() {
		$this->enableChecking();

		$errors = $this->process( array( 2 => self::BAD_PHONE ) );

		$this->assertNotEmpty( $errors[31][2] ?? '' );
		$this->assertSame( array(), $this->formatAfter( $this->fixture( 'wpforms/submission.php' )['form_data'], true ), 'And not a second time.' );
	}

	/**
	 * WPForms Pro's Phone field in its US format takes ten digits and no
	 * country code, so Send4's check stands aside, as for a mask, says so
	 * once, and the mapping screen is told why.
	 *
	 * @return void
	 */
	public function test_a_pro_phone_field_in_the_us_format_is_left_to_wpforms() {
		$this->enableChecking();
		Send4_Logger::clear();

		$form_data                          = $this->fixture( 'wpforms/submission.php' )['form_data'];
		$form_data['fields']['2']['type']   = 'phone';
		$form_data['fields']['2']['format'] = 'us';

		$this->assertSame( array(), $this->process( array( 2 => '(415) 555-0132' ), $form_data ) );
		$this->assertSame( array(), $this->process( array( 2 => '(415) 555-0133' ), $form_data ) );

		$warnings = array_values(
			array_filter(
				Send4_Logger::entries(),
				static function ( $entry ) {
					return 'warning' === $entry['level'];
				}
			)
		);

		$this->assertCount( 1, $warnings );
		$this->assertStringContainsString( '"US"', $warnings[0]['message'] );

		$adapter = new Send4_Adapter_Wpforms();

		$this->assertSame( 'us', $adapter->phone_format( $form_data, '2' ) );
		$this->assertSame( '', $adapter->phone_format( $form_data, '1' ), 'Only a Phone field has a format.' );

		// The Smart and International formats keep the check.
		$form_data['fields']['2']['format'] = 'smart';

		$this->assertArrayHasKey( '2', $this->process( array( 2 => self::BAD_PHONE ), $form_data )[31] );
	}

	/**
	 * Neither the US nor the Smart format gets our picker: the first would
	 * refuse what it writes, the second has a picker of its own.
	 *
	 * @return void
	 */
	public function test_a_pro_phone_field_in_the_us_or_smart_format_gets_no_picker() {
		$this->enableChecking();
		Send4_Settings::update_form( self::FORM_KEY, array( 'phone_field' => array( 'picker' => true ) ) );

		$form_data                        = $this->fixture( 'wpforms/submission.php' )['form_data'];
		$form_data['fields']['2']['type'] = 'phone';

		foreach ( array( 'us', 'smart' ) as $format ) {
			Send4_Phone_Field::reset();
			$form_data['fields']['2']['format'] = $format;

			Send4_Phone_Field::on_wpforms_render( $form_data );

			$this->assertNull( Send4_Phone_Field::config(), $format . ': no target.' );
		}

		Send4_Phone_Field::reset();
		$form_data['fields']['2']['format'] = 'international';

		Send4_Phone_Field::on_wpforms_render( $form_data );

		$this->assertSame( self::FORM_KEY, Send4_Phone_Field::config()['targets'][0]['key'] );
		Send4_Phone_Field::reset();
	}
}
