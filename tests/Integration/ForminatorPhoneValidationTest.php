<?php
/**
 * Forminator: the phone check, through forminator_custom_form_submit_errors.
 *
 * @package Send4
 */

require_once dirname( __DIR__ ) . '/Support/ForminatorDouble.php';

/**
 * Forminator applies the filter from check_errors() with the errors so far
 * (a list of array( element id => message )), the form id, and the processed
 * fields. The filter is applied here by hand with exactly those, against a form
 * seeded the way Forminator stores it.
 */
class Send4_Forminator_Phone_Validation_Test extends Send4_Test_Case {

	/**
	 * A national number. Forminator's phone field with no validation, the
	 * default, takes it as typed.
	 */
	const BAD_PHONE = '060012345';

	/**
	 * The fixture form's id.
	 *
	 * @var int
	 */
	private $form_id = 0;

	/**
	 * Register the adapter, seed the fixture form, wire the binding up fresh.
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

		$this->assertTrue( ( new Send4_Adapter_Forminator() )->is_available() );

		$this->form_id = $this->seedForm();

		remove_all_actions( 'forminator_custom_form_submit_before_set_fields' );
		remove_all_actions( 'forminator_form_draft_before_save_entry' );
		remove_all_actions( 'forminator_form_abandoned_before_save_entry' );
		remove_all_filters( 'forminator_custom_form_submit_errors' );

		$this->registerAdapterHooks();
	}

	/**
	 * Store the fixture form, with the phone field's own settings changed.
	 *
	 * @param array $phone Settings to put on phone-1; null removes one.
	 * @return int The form id.
	 */
	private function seedForm( array $phone = array() ) {
		$form = $this->fixture( 'forminator/form.php' );

		foreach ( $form['meta']['fields'] as $index => $field ) {
			if ( 'phone-1' === $field['element_id'] ) {
				$form['meta']['fields'][ $index ] = array_filter(
					array_merge( $field, $phone ),
					static function ( $value ) {
						return null !== $value;
					}
				);
			}
		}

		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'forminator_forms',
				'post_status' => 'publish',
				'post_title'  => $form['title'],
			)
		);

		update_post_meta( $post_id, 'forminator_form_meta', $form['meta'] );

		return $post_id;
	}

	/**
	 * The form key.
	 *
	 * @return string
	 */
	private function formKey() {
		return 'forminator:' . $this->form_id;
	}

	/**
	 * Enable the form, phone check on.
	 *
	 * @param string $phone Field mapped as the phone.
	 * @return void
	 */
	private function enableChecking( $phone = 'phone-1' ) {
		$this->enableForm( $this->formKey(), array( 'phone' => $phone ), 'Roof quote' );
		Send4_Settings::update_form( $this->formKey(), array( 'validate_phone' => true ) );
	}

	/**
	 * The fixture's processed fields, with some answers replaced.
	 *
	 * @param array<string,mixed> $answers Element id => value; null drops the field.
	 * @return array
	 */
	private function fields( array $answers ) {
		$fields = array();

		foreach ( $this->fixture( 'forminator/submission.php' ) as $item ) {
			if ( array_key_exists( $item['name'], $answers ) ) {
				if ( null === $answers[ $item['name'] ] ) {
					continue;
				}

				$item['value'] = $answers[ $item['name'] ];
			}

			$fields[] = $item;
		}

		return $fields;
	}

	/**
	 * Apply the filter as check_errors() does.
	 *
	 * @param array $fields The processed fields.
	 * @param array $errors The errors so far.
	 * @return mixed
	 */
	private function submitErrors( array $fields, array $errors = array() ) {
		return apply_filters( 'forminator_custom_form_submit_errors', $errors, (string) $this->form_id, $fields );
	}

	/**
	 * The warnings logged so far.
	 *
	 * @return array<int,array>
	 */
	private function warnings() {
		return array_values(
			array_filter(
				Send4_Logger::entries(),
				static function ( $entry ) {
					return 'warning' === $entry['level'];
				}
			)
		);
	}

	/**
	 * A national number in the mapped field is refused, on that field.
	 *
	 * @return void
	 */
	public function test_a_national_number_is_refused() {
		$this->enableChecking();

		$this->assertSame(
			array(
				array( 'phone-1' => Send4_Phone_Guard::message( Send4_Phone_Validator::NO_COUNTRY_CODE, $this->formKey() ) ),
			),
			$this->submitErrors( $this->fields( array( 'phone-1' => self::BAD_PHONE ) ) )
		);
	}

	/**
	 * Forminator's script puts a field error into the page as HTML, so the
	 * message, which is plain text, is escaped on the way in.
	 *
	 * @return void
	 */
	public function test_the_message_is_escaped_for_forminator() {
		$this->enableChecking();

		add_filter(
			'send4_phone_error_message',
			static function () {
				return 'Enter <country code> first & try again';
			}
		);

		$this->assertSame(
			array(
				array( 'phone-1' => 'Enter &lt;country code&gt; first &amp; try again' ),
			),
			$this->submitErrors( $this->fields( array( 'phone-1' => self::BAD_PHONE ) ) )
		);
	}

	/**
	 * A good number passes untouched, however it is typed.
	 *
	 * @return void
	 */
	public function test_a_number_with_its_country_code_passes() {
		$this->enableChecking();

		$this->assertSame( array(), $this->submitErrors( $this->fields( array( 'phone-1' => '+370 (600) 12-345' ) ) ) );
		// What Forminator's "International" setting submits: the code, a space, the rest.
		$this->assertSame( array(), $this->submitErrors( $this->fields( array( 'phone-1' => '+370 600 12345' ) ) ) );
	}

	/**
	 * With the check off, nothing is refused.
	 *
	 * @return void
	 */
	public function test_with_the_check_off_nothing_is_refused() {
		$this->enableForm( $this->formKey(), array( 'phone' => 'phone-1' ), 'Roof quote' );

		$this->assertSame( array(), $this->submitErrors( $this->fields( array( 'phone-1' => self::BAD_PHONE ) ) ) );
	}

	/**
	 * A form that is not enabled is never checked, even with the flag set.
	 *
	 * @return void
	 */
	public function test_a_form_that_is_off_is_not_checked() {
		$this->enableChecking();
		Send4_Settings::update_form( $this->formKey(), array( 'enabled' => false ) );

		$this->assertSame( array(), $this->submitErrors( $this->fields( array( 'phone-1' => self::BAD_PHONE ) ) ) );
	}

	/**
	 * A plain text field mapped as the phone is the one checked.
	 *
	 * @return void
	 */
	public function test_it_validates_whatever_field_is_mapped() {
		$this->enableChecking( 'textarea-1' );

		$errors = $this->submitErrors(
			$this->fields(
				array(
					'textarea-1' => self::BAD_PHONE,
					'phone-1'    => self::BAD_PHONE,
				)
			)
		);

		$this->assertCount( 1, $errors );
		$this->assertArrayHasKey( 'textarea-1', $errors[0] );
	}

	/**
	 * Fail open: a mapping to a field the form no longer has, or to one that is
	 * never sent, refuses nothing.
	 *
	 * @return void
	 */
	public function test_a_mapped_field_that_no_longer_exists_does_not_block_the_form() {
		foreach ( array( 'phone-9', 'password-1', 'html-1' ) as $mapped ) {
			$this->enableChecking( $mapped );

			$fields   = $this->fields( array( 'phone-1' => self::BAD_PHONE ) );
			$fields[] = array(
				'name'  => $mapped,
				'value' => self::BAD_PHONE,
			);

			$this->assertSame( array(), $this->submitErrors( $fields ), $mapped );
		}
	}

	/**
	 * A phone field hidden by conditional logic is not in the list, and an
	 * empty answer is not this check's business.
	 *
	 * @return void
	 */
	public function test_a_hidden_or_empty_phone_field_is_accepted() {
		$this->enableChecking();

		$this->assertSame( array(), $this->submitErrors( $this->fields( array( 'phone-1' => null ) ) ) );
		$this->assertSame( array(), $this->submitErrors( $this->fields( array( 'phone-1' => '' ) ) ) );
	}

	/**
	 * Releases that applied the filter with two arguments hand over no fields,
	 * which must read as "nothing to refuse".
	 *
	 * @return void
	 */
	public function test_without_the_fields_argument_it_fails_open() {
		$this->enableChecking();

		$this->assertSame( array(), apply_filters( 'forminator_custom_form_submit_errors', array(), (string) $this->form_id ) );
	}

	/**
	 * A field Forminator already refused keeps its own message, and an error on
	 * another field does not stop the phone being checked.
	 *
	 * @return void
	 */
	public function test_it_keeps_forminators_own_messages() {
		$this->enableChecking();

		$required = array( array( 'phone-1' => 'This field is required. Please input a phone number.' ) );

		$this->assertSame( $required, $this->submitErrors( $this->fields( array( 'phone-1' => self::BAD_PHONE ) ), $required ) );

		$errors = $this->submitErrors(
			$this->fields( array( 'phone-1' => self::BAD_PHONE ) ),
			array( array( 'email-1' => 'This is not a valid email.' ) )
		);

		$this->assertCount( 2, $errors );
		$this->assertSame( array( 'email-1' => 'This is not a valid email.' ), $errors[0] );
		$this->assertArrayHasKey( 'phone-1', $errors[1] );
	}

	/**
	 * Saving a draft and the abandonment ping go through the same filter, and
	 * Forminator validates neither. Refusing them would block "save and
	 * continue" and count a refusal for every visitor who left.
	 *
	 * @return void
	 */
	public function test_a_draft_or_an_abandoned_form_is_not_refused() {
		foreach ( array( 'forminator_form_draft_before_save_entry', 'forminator_form_abandoned_before_save_entry' ) as $hook ) {
			$this->registerAdapterHooks();
			$this->enableChecking();
			Send4_Stats::clear();

			do_action( $hook, (string) $this->form_id );

			$this->assertSame( array(), $this->submitErrors( $this->fields( array( 'phone-1' => self::BAD_PHONE ) ) ), $hook );
			$this->assertArrayNotHasKey( $this->formKey(), Send4_Stats::by_form( '30d' ), $hook );
		}
	}

	/**
	 * Forminator's "National" validation only accepts a number without its
	 * country code. With Send4's check on as well no number could pass, so
	 * the field's own setting wins and the log says once why.
	 *
	 * @return void
	 */
	public function test_a_national_phone_field_is_left_to_forminator() {
		$this->form_id = $this->seedForm(
			array(
				'validation'             => 'standard',
				'phone_national_country' => 'LT',
			)
		);
		$this->enableChecking();
		Send4_Logger::clear();

		$this->assertSame( array(), $this->submitErrors( $this->fields( array( 'phone-1' => self::BAD_PHONE ) ) ) );
		$this->assertSame( array(), $this->submitErrors( $this->fields( array( 'phone-1' => '8 600 12346' ) ) ) );

		$warnings = $this->warnings();

		$this->assertCount( 1, $warnings, 'The warning is logged once, not per submission.' );
		$this->assertSame( $this->formKey(), $warnings[0]['context']['form'] );
		$this->assertSame( 'phone-1', $warnings[0]['context']['field'] );
		$this->assertStringContainsString( '"National"', $warnings[0]['message'] );
	}

	/**
	 * A character limit shorter than a full number is the same conflict; one
	 * long enough is not.
	 *
	 * @return void
	 */
	public function test_a_character_limit_too_short_for_a_full_number_is_left_to_forminator() {
		$this->form_id = $this->seedForm( array( 'validation' => 'character_limit' ) );
		$this->enableChecking();
		Send4_Logger::clear();

		$this->assertSame( array(), $this->submitErrors( $this->fields( array( 'phone-1' => self::BAD_PHONE ) ) ), 'The default limit is 10.' );
		$this->assertCount( 1, $this->warnings() );

		$this->form_id = $this->seedForm(
			array(
				'validation' => 'character_limit',
				'limit'      => '16',
			)
		);
		$this->enableChecking();

		$this->assertCount( 1, $this->submitErrors( $this->fields( array( 'phone-1' => self::BAD_PHONE ) ) ) );
	}

	/**
	 * "International" sends the number with its code, so Send4's check runs.
	 *
	 * @return void
	 */
	public function test_an_international_phone_field_is_still_checked() {
		$this->form_id = $this->seedForm( array( 'validation' => 'international' ) );
		$this->enableChecking();

		$this->assertCount( 1, $this->submitErrors( $this->fields( array( 'phone-1' => self::BAD_PHONE ) ) ) );
	}

	/**
	 * The country picker stays off a field that has one already
	 * ("International" draws intl-tel-input itself) and off one whose own
	 * validation would refuse what the picker sends, saying why for the latter.
	 *
	 * @return void
	 */
	public function test_the_picker_stays_off_fields_it_would_clash_with() {
		$adapter = new Send4_Adapter_Forminator();
		$cases   = array(
			'none'          => array( array( 'validation' => 'none' ), false, 0 ),
			// Saved before the setting existed: a flag Forminator reads as "no check".
			'legacy flag'   => array(
				array(
					'validation'       => null,
					'phone_validation' => true,
				),
				false,
				0,
			),
			'international' => array( array( 'validation' => 'international' ), true, 0 ),
			'national'      => array( array( 'validation' => 'standard' ), true, 1 ),
			'limit of 10'   => array( array( 'validation' => 'character_limit' ), true, 1 ),
			'limit of 20'   => array(
				array(
					'validation' => 'character_limit',
					'limit'      => '20',
				),
				false,
				0,
			),
		);

		foreach ( $cases as $name => $case ) {
			list( $settings, $blocked, $warnings ) = $case;

			$form_id = $this->seedForm( $settings );
			Send4_Logger::clear();

			$this->assertSame( $blocked, $adapter->field_blocks_picker( (string) $form_id, 'phone-1' ), $name );
			$this->assertSame( $blocked, $adapter->field_blocks_picker( (string) $form_id, 'phone-1' ), $name . ', asked again' );
			$this->assertCount( $warnings, $this->warnings(), $name );
		}

		$this->assertFalse( $adapter->field_blocks_picker( (string) $this->form_id, 'textarea-1' ), 'A text field mapped as the phone takes the picker.' );
		$this->assertFalse( $adapter->field_blocks_picker( (string) $this->form_id, 'phone-9' ) );
	}
}
