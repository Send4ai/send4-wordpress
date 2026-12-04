<?php
/**
 * Formidable Forms: the phone check, through frm_validate_entry.
 *
 * @package Send4
 */

require_once dirname( __DIR__ ) . '/Support/FormidableDouble.php';

/**
 * The filter is fired by hand with the arguments FrmEntryValidate::validate()
 * passes it: the errors so far, keyed `field<id>`; the posted values, which
 * is wp_unslash( $_POST ) with form_id and item_meta; and, since Formidable
 * 5.0.04, array( 'exclude', 'posted_fields' ) with the field objects it just
 * validated. Formidable then stops before FrmEntry::create() whenever an
 * error is left, so a refused submission never reaches frm_after_create_entry.
 */
class Send4_Formidable_Phone_Validation_Test extends Send4_Test_Case {

	const FORM_KEY = 'formidable:7';

	/**
	 * A national number: what Formidable's own default phone pattern accepts
	 * and Send4 cannot text.
	 */
	const BAD_PHONE = '060012345';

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
	 * The fixture form, the adapter in the registry, the binding registered.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		Send4_Formidable_Double::seed( $this->fixture( 'formidable/form.php' ) );

		add_filter( 'send4_form_adapters', array( $this, 'addAdapter' ) );

		remove_all_actions( 'frm_after_create_entry' );
		remove_all_filters( 'frm_validate_entry' );

		$this->registerAdapterHooks();
	}

	/**
	 * No request is a step back unless a test says so, and none carries
	 * answers of its own.
	 *
	 * @return void
	 */
	public function tear_down() {
		FrmProFormsHelper::$going_back = array();

		unset( $_POST['item_meta'] );

		parent::tear_down();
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
	 * Enable the fixture's form, phone check on.
	 *
	 * @param string $phone Field id mapped as the phone.
	 * @return void
	 */
	private function enableChecking( $phone = '22' ) {
		$this->enableForm( self::FORM_KEY, array( 'phone' => $phone ), 'Roof quote' );
		Send4_Settings::update_form( self::FORM_KEY, array( 'validate_phone' => true ) );
	}

	/**
	 * Fire frm_validate_entry as FrmEntryValidate::validate() does.
	 *
	 * @param array      $item_meta     Posted answers, by field id.
	 * @param array      $errors        Errors Formidable already found.
	 * @param array|null $posted_fields The validated fields; null for the fixture's.
	 * @param string     $form_id       Posted form id.
	 * @param array      $posted        Whatever else the request posted.
	 * @return array
	 */
	private function validate( array $item_meta, array $errors = array(), $posted_fields = null, $form_id = '7', array $posted = array() ) {
		$values = array(
			'frm_action' => 'create',
			'form_id'    => $form_id,
			'form_key'   => 'roofquote',
			'item_key'   => 'k3x9ab',
			'item_meta'  => array( 0 => '' ) + $item_meta,
		) + $posted;

		if ( null === $posted_fields ) {
			$posted_fields = Send4_Formidable_Double::posted_fields( $this->fixture( 'formidable/form.php' ), $form_id );
		}

		return apply_filters(
			'frm_validate_entry',
			$errors,
			$values,
			array(
				'exclude'       => false,
				'posted_fields' => $posted_fields,
			)
		);
	}

	/**
	 * A national number in the mapped field is refused under that field.
	 *
	 * @return void
	 */
	public function test_a_national_number_is_refused() {
		$this->enableChecking();

		$this->assertSame(
			array( 'field22' => Send4_Phone_Guard::message( Send4_Phone_Validator::NO_COUNTRY_CODE, self::FORM_KEY ) ),
			$this->validate(
				array(
					'22' => self::BAD_PHONE,
					'25' => 'Vilnius',
				)
			)
		);
	}

	/**
	 * A refusal is counted, and logged without the number.
	 *
	 * @return void
	 */
	public function test_a_refusal_is_counted_and_logged_without_the_number() {
		$this->enableChecking();
		Send4_Logger::clear();

		$this->validate( array( '22' => self::BAD_PHONE ) );

		$logged = wp_json_encode( Send4_Logger::entries() );

		$this->assertStringContainsString( 'no_country_code', (string) $logged );
		$this->assertStringNotContainsString( self::BAD_PHONE, (string) $logged );
	}

	/**
	 * "Save draft" runs the same validation, and Formidable stores the entry
	 * as a draft, which is not sent. Nobody is asked to fix anything, so the
	 * number is neither refused nor counted. Without the flag, or with it
	 * empty, the request is an ordinary submission.
	 *
	 * @return void
	 */
	public function test_saving_a_draft_is_neither_refused_nor_counted() {
		$this->enableChecking();
		Send4_Logger::clear();

		$this->assertSame( array(), $this->validate( array( '22' => self::BAD_PHONE ), array(), null, '7', array( 'frm_saving_draft' => '1' ) ) );
		$this->assertArrayNotHasKey( self::FORM_KEY, Send4_Stats::by_form( '30d' ), 'Nobody was refused, so nothing is counted.' );
		$this->assertStringNotContainsString( 'Phone check refused', (string) wp_json_encode( Send4_Logger::entries() ) );

		$this->assertArrayHasKey( 'field22', $this->validate( array( '22' => self::BAD_PHONE ), array(), null, '7', array( 'frm_saving_draft' => '' ) ) );
		$this->assertSame( array( 'refused' => 1 ), Send4_Stats::by_form( '30d' )[ self::FORM_KEY ] );
	}

	/**
	 * A step back on a multi-page form runs the validation too, and Pro then
	 * lets the visitor go back whatever it found. The same holds: neither
	 * refused nor counted, and the next step forward is checked as usual.
	 *
	 * @return void
	 */
	public function test_a_step_back_is_neither_refused_nor_counted() {
		$this->enableChecking();

		FrmProFormsHelper::$going_back[7] = true;

		$this->assertSame( array(), $this->validate( array( '22' => self::BAD_PHONE ) ) );
		$this->assertArrayNotHasKey( self::FORM_KEY, Send4_Stats::by_form( '30d' ), 'Nobody was refused, so nothing is counted.' );

		FrmProFormsHelper::$going_back = array();

		$this->assertArrayHasKey( 'field22', $this->validate( array( '22' => self::BAD_PHONE ) ) );
	}

	/**
	 * Formidable Pro empties the answer of a field conditional logic has
	 * hidden while it validates it, and writes that back to the request. The
	 * filter's own copy of the request was taken before, and still holds what
	 * was typed into the field before it went. What Formidable left is what
	 * counts: a hidden phone field is neither refused nor counted.
	 *
	 * @return void
	 */
	public function test_a_field_formidable_emptied_while_validating_is_not_refused() {
		$this->enableChecking();

		// As FrmEntriesHelper::set_posted_value() leaves a hidden field.
		$_POST['item_meta'] = array( '22' => '' );

		$this->assertSame( array(), $this->validate( array( '22' => self::BAD_PHONE ) ) );
		$this->assertArrayNotHasKey( self::FORM_KEY, Send4_Stats::by_form( '30d' ), 'Nobody was refused, so nothing is counted.' );

		// A field that is on the page keeps its answer there, and is checked.
		$_POST['item_meta'] = array( '22' => self::BAD_PHONE );

		$this->assertArrayHasKey( 'field22', $this->validate( array( '22' => self::BAD_PHONE ) ) );

		// A request that says nothing of the field leaves the copy to go by.
		$_POST['item_meta'] = array( '25' => 'Vilnius' );

		$this->assertArrayHasKey( 'field22', $this->validate( array( '22' => self::BAD_PHONE ) ) );
	}

	/**
	 * A field error is HTML to Formidable, on an AJAX submit and on a page
	 * render alike, so the message, which is plain text, is escaped.
	 *
	 * @return void
	 */
	public function test_the_message_is_escaped_for_formidable() {
		$this->enableChecking();

		add_filter(
			'send4_phone_error_message',
			static function () {
				return 'Enter <country code> first & try again';
			}
		);

		$this->assertSame(
			array( 'field22' => 'Enter &lt;country code&gt; first &amp; try again' ),
			$this->validate( array( '22' => self::BAD_PHONE ) )
		);
	}

	/**
	 * A good number, an empty optional field, and every other field pass.
	 *
	 * @return void
	 */
	public function test_a_good_number_an_empty_field_and_other_fields_pass() {
		$this->enableChecking();

		$this->assertSame( array(), $this->validate( array( '22' => '+370 600 12345' ) ) );
		$this->assertSame( array(), $this->validate( array( '22' => '+37060012345' ) ), 'What the picker posts.' );
		$this->assertSame( array(), $this->validate( array( '22' => '' ) ), 'Empty is the required rule\'s business.' );
		$this->assertSame( array(), $this->validate( array( '25' => self::BAD_PHONE ) ), 'City is not the mapped phone, and the phone was left out.' );
	}

	/**
	 * With the check off — or only the picker on — nothing is refused.
	 *
	 * @return void
	 */
	public function test_with_the_check_off_nothing_is_refused() {
		$this->enableForm( self::FORM_KEY, array( 'phone' => '22' ), 'Roof quote' );

		$this->assertSame( array(), $this->validate( array( '22' => self::BAD_PHONE ) ) );

		Send4_Settings::update_form( self::FORM_KEY, array( 'phone_field' => array( 'picker' => true ) ) );

		$this->assertTrue( Send4_Settings::form_uses_phone_picker( self::FORM_KEY ) );
		$this->assertSame( array(), $this->validate( array( '22' => self::BAD_PHONE ) ), 'The picker alone tidies the number and never refuses.' );
	}

	/**
	 * Another form's submission is not this form's business.
	 *
	 * @return void
	 */
	public function test_another_forms_submission_is_left_alone() {
		$this->enableChecking();

		$this->assertSame( array(), $this->validate( array( '22' => self::BAD_PHONE ), array(), array(), '11' ) );
	}

	/**
	 * A plain text field mapped as the phone is the one checked.
	 *
	 * @return void
	 */
	public function test_it_validates_whatever_field_is_mapped() {
		$this->enableChecking( '25' );

		$this->assertArrayHasKey( 'field25', $this->validate( array( '25' => self::BAD_PHONE ) ) );
		$this->assertSame( array(), $this->validate( array( '22' => self::BAD_PHONE ) ) );
	}

	/**
	 * Fail open: a mapping to a field the form no longer has, or one this
	 * submission did not validate (another page of a Pro multi-page form),
	 * refuses nothing.
	 *
	 * @return void
	 */
	public function test_a_mapped_field_that_is_not_there_does_not_block_the_form() {
		$this->enableChecking( '99' );

		$this->assertSame( array(), $this->validate( array( '99' => self::BAD_PHONE ) ) );

		$this->enableChecking();

		$others = array_values(
			array_filter(
				Send4_Formidable_Double::posted_fields( $this->fixture( 'formidable/form.php' ), '7' ),
				static function ( $field ) {
					return '22' !== (string) $field->id;
				}
			)
		);

		$this->assertSame( array(), $this->validate( array( '22' => self::BAD_PHONE ), array(), $others ) );
	}

	/**
	 * A field of another form posing under this one's id is not trusted.
	 *
	 * @return void
	 */
	public function test_a_posted_field_of_another_form_fails_open() {
		$this->enableChecking( '50' );

		$this->assertSame( array(), $this->validate( array( '50' => self::BAD_PHONE ) ) );
	}

	/**
	 * A release that passes no posted_fields: the field is read from the form.
	 *
	 * @return void
	 */
	public function test_without_posted_fields_the_form_itself_is_read() {
		$this->enableChecking();

		$values = array(
			'form_id'   => '7',
			'item_meta' => array( '22' => self::BAD_PHONE ),
		);

		$this->assertArrayHasKey( 'field22', apply_filters( 'frm_validate_entry', array(), $values, array( 'exclude' => false ) ) );

		$this->enableChecking( '99' );

		$this->assertSame( array(), apply_filters( 'frm_validate_entry', array(), $values, array( 'exclude' => false ) ) );
	}

	/**
	 * A field Formidable already refused keeps its own message, and the
	 * errors it found elsewhere are kept.
	 *
	 * @return void
	 */
	public function test_it_does_not_replace_formidables_own_messages() {
		$this->enableChecking();

		$already = array( 'field22' => 'Phone is invalid' );

		$this->assertSame( $already, $this->validate( array( '22' => 'abc' ), $already ) );

		$this->assertSame(
			array(
				'field23' => 'Email is invalid',
				'field22' => Send4_Phone_Guard::message( Send4_Phone_Validator::NO_COUNTRY_CODE, self::FORM_KEY ),
			),
			$this->validate( array( '22' => self::BAD_PHONE ), array( 'field23' => 'Email is invalid' ) )
		);
	}

	/**
	 * A phone format the owner set wins: Send4 stands aside, and says so once.
	 * Pro's International format already asks for the country.
	 *
	 * @return void
	 */
	public function test_a_field_with_its_own_format_is_left_to_formidable() {
		$this->enableChecking();
		Send4_Logger::clear();

		$fixture = $this->fixture( 'formidable/form.php' );
		$custom  = Send4_Formidable_Double::posted_fields( $fixture, '7', array( '22' => array( 'format' => '(999) 999-9999' ) ) );

		$this->assertSame( array(), $this->validate( array( '22' => '(415) 555-0132' ), array(), $custom ) );
		$this->assertSame( array(), $this->validate( array( '22' => '(415) 555-0133' ), array(), $custom ) );

		$international = Send4_Formidable_Double::posted_fields( $fixture, '7', array( '22' => array( 'format' => 'international' ) ) );

		$this->assertSame( array(), $this->validate( array( '22' => self::BAD_PHONE ), array(), $international ) );

		$entries = Send4_Logger::entries();
		$levels  = wp_list_pluck( $entries, 'level' );

		$this->assertSame( 1, count( array_keys( $levels, 'warning', true ) ), 'The custom format is reported once, not per submission.' );
		$this->assertSame( 1, count( array_keys( $levels, 'info', true ) ), 'The International format once, at info.' );

		foreach ( $entries as $entry ) {
			$this->assertSame( self::FORM_KEY, $entry['context']['form'] );
			$this->assertSame( '22', $entry['context']['field'] );
		}

		// Format None is still checked.
		$this->assertArrayHasKey( 'field22', $this->validate( array( '22' => self::BAD_PHONE ) ) );
	}

	/**
	 * The question the country picker asks of a form as it renders.
	 *
	 * @return void
	 */
	public function test_the_picker_can_ask_about_a_fields_format() {
		global $wpdb;

		$adapter = new Send4_Adapter_Formidable();

		$this->assertSame( '', $adapter->field_format_conflict( '7', '22' ) );
		$this->assertSame( '', $adapter->field_format_conflict( '7', '99' ), 'No such field: nothing in the way.' );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'frm_fields',
			array( 'field_options' => serialize( array( 'format' => '(999) 999-9999' ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			array( 'id' => 22 )
		);

		$this->assertSame( 'custom', $adapter->field_format_conflict( 7, '22' ) );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'frm_fields',
			array( 'field_options' => serialize( array( 'format' => 'international' ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			array( 'id' => 22 )
		);

		$this->assertSame( 'international', $adapter->field_format_conflict( '7', '22' ) );
	}

	/**
	 * Whatever the filter is handed, it hands back unharmed.
	 *
	 * @return void
	 */
	public function test_unexpected_arguments_pass_through() {
		$this->enableChecking();

		$this->assertSame( 'nonsense', apply_filters( 'frm_validate_entry', 'nonsense', array( 'form_id' => '7' ), array() ) );
		$this->assertSame( array(), apply_filters( 'frm_validate_entry', array(), 'nonsense', array() ) );
		$this->assertSame( array(), apply_filters( 'frm_validate_entry', array(), array( 'form_id' => array( 7 ) ), array() ) );
	}

	/**
	 * An admin editing an entry that was already submitted — or a visitor
	 * editing their own, with Pro — is not a new lead, and nothing is sent
	 * for it. Refused, a national number someone typed months ago blocked
	 * fixing a typo in the address, over a field that changes nothing.
	 *
	 * @return void
	 */
	public function test_editing_a_submitted_entry_is_not_refused() {
		$this->enableChecking();

		$entry_id = Send4_Formidable_Double::insert(
			'frm_items',
			array(
				'item_key' => 'edited1',
				'form_id'  => 7,
				'is_draft' => 0,
			)
		);

		$posted = array(
			'frm_action' => 'update',
			'id'         => (string) $entry_id,
		);

		$this->assertSame( array(), $this->validate( array( '22' => self::BAD_PHONE ), array(), null, '7', $posted ) );
		$this->assertArrayNotHasKey( self::FORM_KEY, Send4_Stats::by_form( '30d' ) );
	}

	/**
	 * Finishing a saved draft carries the draft's id too, and is the moment
	 * it becomes a lead: that is checked.
	 *
	 * @return void
	 */
	public function test_finishing_a_draft_is_still_checked() {
		$this->enableChecking();

		$entry_id = Send4_Formidable_Double::insert(
			'frm_items',
			array(
				'item_key' => 'draft1',
				'form_id'  => 7,
				'is_draft' => 1,
			)
		);

		$errors = $this->validate( array( '22' => self::BAD_PHONE ), array(), null, '7', array( 'id' => (string) $entry_id ) );

		$this->assertArrayHasKey( 'field22', $errors );
	}
}
