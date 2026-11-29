<?php
/**
 * Fluent Forms: the phone check, through fluentform/validation_errors.
 *
 * @package Send4
 */

require_once dirname( __DIR__ ) . '/Support/FluentFormsDouble.php';

/**
 * The filter is applied by hand with the four arguments
 * FormValidationService::validateSubmission() passes: the errors so far keyed
 * by input name, the submitted data, the form model, and the inputs being
 * validated (only those conditional logic shows). Returning any error there is
 * what makes Fluent Forms refuse the submission before it stores an entry.
 */
class Send4_FluentForms_Phone_Validation_Test extends Send4_Test_Case {

	const FORM_KEY = 'fluentforms:5';

	/**
	 * A national number. Fluent Forms' free plugin has no phone field at all,
	 * and Pro's checks the number only when "Validate Phone Number" is on.
	 */
	const BAD_PHONE = '060012345';

	/**
	 * Register the adapter and its binding fresh.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		add_filter( 'send4_form_adapters', array( $this, 'withFluentForms' ) );
		Send4_Adapters::reset();

		$this->assertTrue( ( new Send4_Adapter_Fluentforms() )->is_available() );

		remove_all_actions( 'fluentform/submission_inserted' );
		remove_all_filters( 'fluentform/validation_errors' );

		$this->registerAdapterHooks();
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
	 * Enable the fixture's form, phone check on.
	 *
	 * @param string $phone Input name mapped as the phone.
	 * @return void
	 */
	private function enableChecking( $phone = 'phone' ) {
		$this->enableForm( self::FORM_KEY, array( 'phone' => $phone ), 'Roof quote' );
		Send4_Settings::update_form( self::FORM_KEY, array( 'validate_phone' => true ) );
	}

	/**
	 * Run the filter the way Fluent Forms does and return the errors it would
	 * act on.
	 *
	 * @param array      $overrides Submitted values to change, by input name.
	 * @param array      $errors    Errors Fluent Forms' own rules produced.
	 * @param array|null $fields    The inputs being validated, keyed by name;
	 *                              every input of the form by default.
	 * @param array|null $form      Form fixture, defaults to the committed one.
	 * @return mixed
	 */
	private function validate( array $overrides = array(), array $errors = array(), $fields = null, $form = null ) {
		$fixture   = $this->fixture( 'fluentforms/submission.php' );
		$form_data = array_merge( $fixture['form_data'], $overrides );
		$form      = null === $form ? $this->fixture( 'fluentforms/form.php' ) : $form;

		if ( null === $fields ) {
			$fields = array();

			foreach ( ( new Send4_Adapter_Fluentforms() )->capture( 0, $form_data, Send4_Fluent_Forms_Double::model( $form ) )->fields as $field ) {
				$fields[ $field['id'] ] = array( 'element' => 'input_text' );
			}
		}

		return apply_filters( 'fluentform/validation_errors', $errors, $form_data, Send4_Fluent_Forms_Double::model( $form ), $fields );
	}

	/**
	 * The fixture form with one field's definition replaced.
	 *
	 * @param string $name    Input name of the field to replace.
	 * @param array  $element The new definition.
	 * @return array
	 */
	private function formWith( $name, array $element ) {
		$form = $this->fixture( 'fluentforms/form.php' );
		$tree = json_decode( $form['form_fields'], true );

		foreach ( $tree['fields'] as $index => $field ) {
			if ( isset( $field['attributes']['name'] ) && $name === $field['attributes']['name'] ) {
				$tree['fields'][ $index ] = $element;
			}
		}

		$form['form_fields'] = (string) wp_json_encode( $tree );

		return $form;
	}

	/**
	 * The phone check's warnings in the log.
	 *
	 * @return array<int,array>
	 */
	private function loggedNotices() {
		return array_values(
			array_filter(
				Send4_Logger::entries(),
				static function ( $entry ) {
					return in_array( $entry['level'], array( 'warning', 'info' ), true ) && isset( $entry['context']['field'] );
				}
			)
		);
	}

	/**
	 * A national number gets our message on the phone input, keyed the way
	 * Fluent Forms keys its own errors, which is what stops the submission.
	 *
	 * @return void
	 */
	public function test_a_national_number_gets_an_error_on_the_phone_field() {
		$this->enableChecking();

		$this->assertSame(
			array(
				'phone' => array(
					'send4_phone' => esc_html( Send4_Phone_Guard::message( Send4_Phone_Validator::NO_COUNTRY_CODE, self::FORM_KEY ) ),
				),
			),
			$this->validate( array( 'phone' => self::BAD_PHONE ) )
		);
	}

	/**
	 * A good number leaves the errors exactly as Fluent Forms had them.
	 *
	 * @return void
	 */
	public function test_a_number_with_a_country_code_adds_no_error() {
		$this->enableChecking();

		$this->assertSame( array(), $this->validate() );
		$this->assertSame( array(), $this->validate( array( 'phone' => '+37060012345' ) ) );
	}

	/**
	 * With the form's check off, nothing is refused.
	 *
	 * @return void
	 */
	public function test_with_the_check_off_nothing_is_added() {
		$this->enableForm( self::FORM_KEY, array( 'phone' => 'phone' ), 'Roof quote' );

		$this->assertSame( array(), $this->validate( array( 'phone' => self::BAD_PHONE ) ) );
	}

	/**
	 * A form that is not set up at all is not checked either.
	 *
	 * @return void
	 */
	public function test_a_form_nobody_enabled_is_not_checked() {
		$this->assertSame( array(), $this->validate( array( 'phone' => self::BAD_PHONE ) ) );
	}

	/**
	 * The mapping decides, not the type: on a free site the phone number is a
	 * Simple Text field.
	 *
	 * @return void
	 */
	public function test_it_validates_whatever_field_is_mapped() {
		$this->enableChecking( 'city' );

		$errors = $this->validate( array( 'city' => self::BAD_PHONE ) );

		$this->assertSame( array( 'city' ), array_keys( $errors ) );
		$this->assertSame( array(), $this->validate( array( 'phone' => self::BAD_PHONE ) ), 'The Phone field is not the mapped one.' );
	}

	/**
	 * Fail open: a mapping to an input the form no longer has refuses nothing.
	 *
	 * @return void
	 */
	public function test_a_mapped_field_that_no_longer_exists_does_not_block_the_form() {
		$this->enableChecking( 'mobile' );

		$this->assertSame( array(), $this->validate( array( 'phone' => self::BAD_PHONE, 'mobile' => self::BAD_PHONE ) ) );
	}

	/**
	 * A phone field conditional logic hid is not in the inputs being
	 * validated, and gets no error the visitor could never see.
	 *
	 * @return void
	 */
	public function test_a_phone_field_hidden_by_conditional_logic_is_not_checked() {
		$this->enableChecking();

		$shown = array(
			'names' => array( 'element' => 'input_name' ),
			'email' => array( 'element' => 'input_email' ),
		);

		$this->assertSame( array(), $this->validate( array( 'phone' => self::BAD_PHONE ), array(), $shown ) );
	}

	/**
	 * An input Fluent Forms already refused keeps its own message.
	 *
	 * @return void
	 */
	public function test_it_does_not_replace_fluent_forms_own_message() {
		$this->enableChecking();

		$already = array( 'phone' => array( 'required' => 'This field is required' ) );

		$this->assertSame( $already, $this->validate( array( 'phone' => '' ), $already ) );
	}

	/**
	 * Errors on other inputs are kept, and ours is added beside them.
	 *
	 * @return void
	 */
	public function test_other_errors_are_kept() {
		$this->enableChecking();

		$errors = $this->validate( array( 'phone' => self::BAD_PHONE ), array( 'email' => array( 'email' => 'This field must contain a valid email' ) ) );

		$this->assertSame( array( 'email', 'phone' ), array_keys( $errors ) );
	}

	/**
	 * A Numeric field renders as <input type="number">, which cannot hold a
	 * "+": with Send4's check on, nothing a visitor could type would pass. The
	 * field wins, and the log says once why Send4 is not checking.
	 *
	 * @return void
	 */
	public function test_a_numeric_phone_field_is_left_to_fluent_forms() {
		$this->enableChecking();
		Send4_Logger::clear();

		$form = $this->formWith(
			'phone',
			array(
				'element'    => 'input_number',
				'attributes' => array(
					'type' => 'number',
					'name' => 'phone',
				),
				'settings'   => array( 'label' => 'Phone' ),
			)
		);

		$this->assertSame( array(), $this->validate( array( 'phone' => '37060012345' ), array(), null, $form ) );
		$this->assertSame( array(), $this->validate( array( 'phone' => '860012345' ), array(), null, $form ) );

		$notices = $this->loggedNotices();

		$this->assertCount( 1, $notices, 'The warning is logged once, not per submission.' );
		$this->assertSame( 'warning', $notices[0]['level'] );
		$this->assertSame( self::FORM_KEY, $notices[0]['context']['form'] );
		$this->assertSame( 'phone', $notices[0]['context']['field'] );
	}

	/**
	 * The picker is held back from a Numeric field, and from a Pro Phone field
	 * that draws its own; a plain phone or text field takes it.
	 *
	 * @return void
	 */
	public function test_the_picker_only_goes_where_it_fits() {
		Send4_Logger::clear();

		$adapter = new Send4_Adapter_Fluentforms();
		$plain   = Send4_Fluent_Forms_Double::model( $this->fixture( 'fluentforms/form.php' ) );

		$this->assertTrue( $adapter->picker_fits( $plain, 'phone' ) );
		$this->assertTrue( $adapter->picker_fits( $plain, 'city' ) );
		$this->assertTrue( $adapter->picker_fits( $plain, 'gone' ), 'An unknown field is left to the selector, which matches nothing.' );

		$numeric = $this->formWith(
			'phone',
			array(
				'element'    => 'input_number',
				'attributes' => array( 'name' => 'phone' ),
			)
		);

		$this->assertFalse( $adapter->picker_fits( Send4_Fluent_Forms_Double::model( $numeric ), 'phone' ) );

		foreach ( array( 'rule' => array( 'validation_rules' => array( 'valid_phone_number' => array( 'value' => true ) ) ), 'legacy' => array( 'int_tel_number' => 'with_extended_validation' ) ) as $shape => $settings ) {
			$own = $this->formWith(
				'phone',
				array(
					'element'    => 'phone',
					'attributes' => array( 'name' => 'phone' ),
					'settings'   => $settings,
				)
			);

			$this->assertFalse( $adapter->picker_fits( Send4_Fluent_Forms_Double::model( $own ), 'phone' ), $shape );
		}

		$levels = wp_list_pluck( $this->loggedNotices(), 'level' );

		sort( $levels );

		$this->assertSame( array( 'info', 'warning' ), $levels, 'One line per field and reason, not per render.' );
	}

	/**
	 * A Pro Phone field with its own validation is still checked server side:
	 * only the picker stands aside, because two pickers fight over one input.
	 *
	 * @return void
	 */
	public function test_a_pro_phone_field_with_its_own_picker_is_still_validated() {
		$this->enableChecking();

		$form = $this->formWith(
			'phone',
			array(
				'element'    => 'phone',
				'attributes' => array( 'name' => 'phone' ),
				'settings'   => array( 'validation_rules' => array( 'valid_phone_number' => array( 'value' => true ) ) ),
			)
		);

		$this->assertSame( array( 'phone' ), array_keys( $this->validate( array( 'phone' => self::BAD_PHONE ), array(), null, $form ) ) );
	}

	/**
	 * Malformed arguments from another plugin's filter go through untouched.
	 *
	 * @return void
	 */
	public function test_unexpected_arguments_are_passed_through() {
		$this->enableChecking();

		$form = Send4_Fluent_Forms_Double::model( $this->fixture( 'fluentforms/form.php' ) );

		$this->assertSame( 'not-an-array', apply_filters( 'fluentform/validation_errors', 'not-an-array', array( 'phone' => self::BAD_PHONE ), $form, array() ) );
		$this->assertSame( array(), apply_filters( 'fluentform/validation_errors', array(), null, $form, array() ) );
		$this->assertSame( array(), apply_filters( 'fluentform/validation_errors', array(), array( 'phone' => self::BAD_PHONE ), null, array() ) );
	}
}
