<?php
/**
 * Fluent Forms (free, and Pro on top of it).
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hooks fluentform/submission_inserted, which runs after validation and after
 * the entry has been stored, so every submission carries an entry id.
 *
 * Fluent Forms keeps its forms in a table of its own, `{prefix}fluentform_forms`,
 * one row per form with the whole builder tree as JSON in `form_fields`. That
 * table is read directly rather than through the plugin's ORM
 * (FluentForm\App\Models\Form): the model is an internal of a framework the
 * plugin bundles and has renamed before, and the table is the thing every
 * version since 1.x has kept still.
 *
 * Field ids here are the input's `name` attribute — `names`, `email`, `phone`,
 * `input_text_1`. That is the key Fluent Forms submits under, stores the entry
 * under, keys its validation errors by, and refuses to save twice in one form,
 * so it is the one id that means the same thing on every path.
 */
class Send4_Adapter_Fluentforms implements Send4_Form_Adapter, Send4_Validating_Adapter, Send4_Findable_Adapter {

	/**
	 * Field types that are never sent, in either direction: detect_forms() and
	 * capture() both skip them, so the declared keys and the payload agree.
	 *
	 * Three kinds:
	 *
	 * - Carry no answer: layout, markup, navigation and bot checks. The three
	 *   captchas DO have a `name` (g-recaptcha-response, h-captcha-response,
	 *   cf-turnstile-response) and Fluent Forms whitelists their tokens into the
	 *   submitted data (Helper::getWhiteListedFields()), so a walk that kept
	 *   every named input would have offered a captcha token as a variable.
	 *   `container` and `accordion` hold other fields; their children are
	 *   walked, they are not fields themselves.
	 * - Secrets: `input_password` carries the visitor's cleartext password
	 *   (the user registration add-on uses it). It must never leave the site,
	 *   let alone reach a messaging flow.
	 * - Payment: the payment components of Fluent Forms and Pro. Card numbers
	 *   never reach WordPress (Stripe and Square tokenise them in the browser),
	 *   but what these do carry — the chosen product, amounts, coupon codes,
	 *   the payment method and the gateway's token — is order data with no
	 *   place in an SMS flow.
	 *
	 * @var string[]
	 */
	private static array $ignored_types = array(
		'custom_html',
		'section_break',
		'form_step',
		'shortcode',
		'action_hook',
		'recaptcha',
		'hcaptcha',
		'turnstile',
		'custom_submit_button',
		'save_progress_button',
		'container',
		'accordion',
		'input_password',
		'custom_payment_component',
		'multi_payment_component',
		'subscription_payment_component',
		'item_quantity_component',
		'payment_method',
		'payment_coupon',
		'payment_summary_component',
	);

	/**
	 * How deep containers are followed. Fluent Forms nests a container inside
	 * a container's column at most a few levels; the cap only exists so a
	 * hand-edited or corrupted tree cannot recurse without end.
	 */
	const MAX_DEPTH = 10;

	/**
	 * Transient prefix that keeps "a phone check is off for this field" to one
	 * log line a day per field and check.
	 */
	const FIELD_NOTICE = 'send4_ff_phone_';

	/**
	 * The first Fluent Forms with the hooks this class binds. See runs_on().
	 */
	const MINIMUM_VERSION = '5.0';

	/**
	 * Transient that keeps "this Fluent Forms is too old" to one log line a
	 * day. See report_outdated().
	 */
	const OUTDATED_NOTICE = 'send4_ff_outdated';

	/**
	 * Whether report_outdated() has already been asked on this request.
	 *
	 * @var bool
	 */
	private bool $outdated_asked = false;

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'fluentforms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'Fluent Forms';
	}

	/**
	 * {@inheritDoc}
	 *
	 * FLUENTFORM_VERSION is defined at the top of fluentform.php, when
	 * WordPress includes the plugin file and before plugins_loaded, whatever
	 * order the plugins load in. Pro defines its own FLUENTFORMPRO_VERSION and
	 * runs only on top of the free plugin, which is where the forms live.
	 *
	 * An older Fluent Forms than runs_on() accepts is not available at all,
	 * the way Ninja Forms 2.9 is not, and the log says so once a day.
	 */
	public function is_available(): bool {
		if ( ! defined( 'FLUENTFORM_VERSION' ) ) {
			return false;
		}

		$version = (string) FLUENTFORM_VERSION;

		if ( self::runs_on( $version ) ) {
			return true;
		}

		$this->report_outdated( $version );

		return false;
	}

	/**
	 * Does this class work on a Fluent Forms of this version?
	 *
	 * ⚠️ Every hook bound here has a slashed name (fluentform/submission_inserted,
	 * fluentform/validation_errors), and those arrived in Fluent Forms 5.0.0.
	 * The last 4.x, 4.3.25, defines FLUENTFORM_VERSION like any other and
	 * fires fluentform_submission_inserted and fluentform_validation_errors,
	 * with neither slashed name anywhere in it. On 4.x the forms would still
	 * be read from the table and offered, the owner could map a phone and
	 * switch one on, and then no submission would ever be sent and no number
	 * checked. A form plugin that is not listed is the honest answer: the
	 * README names 5.0.
	 *
	 * @param string $version A Fluent Forms version, as FLUENTFORM_VERSION holds it.
	 * @return bool
	 */
	public static function runs_on( $version ): bool {
		return version_compare( (string) $version, self::MINIMUM_VERSION, '>=' );
	}

	/**
	 * Say, once a day, that the Fluent Forms on this site is older than
	 * runs_on() accepts.
	 *
	 * Its forms are not listed, and Site Health shows the plugin as not
	 * installed, which reads as Send4 failing to see a plugin that is plainly
	 * there. The log is where the owner, or whoever supports the site, finds
	 * out why and what to do about it.
	 *
	 * is_available() is asked many times in one request, hence the flag kept
	 * for the request beside the transient kept for the day.
	 *
	 * @param string $version The version found.
	 * @return void
	 */
	public function report_outdated( $version ): void {
		if ( $this->outdated_asked ) {
			return;
		}

		$this->outdated_asked = true;

		if ( get_transient( self::OUTDATED_NOTICE ) ) {
			return;
		}

		set_transient( self::OUTDATED_NOTICE, 1, DAY_IN_SECONDS );

		Send4_Logger::log(
			'warning',
			sprintf(
				'Fluent Forms %1$s is installed, and Send4 works with Fluent Forms %2$s or later, so its forms are not listed. Update Fluent Forms to use them with Send4.',
				(string) $version,
				self::MINIMUM_VERSION
			),
			array(
				'plugin'  => $this->name(),
				'version' => (string) $version,
			)
		);
	}

	/**
	 * The forms table.
	 *
	 * @return string
	 */
	private static function forms_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'fluentform_forms';
	}

	/**
	 * The entries table.
	 *
	 * @return string
	 */
	private static function submissions_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'fluentform_submissions';
	}

	/**
	 * {@inheritDoc}
	 *
	 * Every row, whatever its status. Fluent Forms has no trash: deleting a
	 * form deletes the row and its entries outright (Form::remove()), so a
	 * row that exists is a form. `unpublished` is a form set aside — it does
	 * not render or accept submissions until it is published again — and is
	 * listed the way a WPForms draft is, so a mapping made for it is not
	 * reported as belonging to a deleted form in the meantime.
	 */
	public function detect_forms(): array {
		global $wpdb;

		if ( ! $this->is_available() ) {
			return array();
		}

		// A page at a time, up to Send4_Adapters::detection_limit(), ordered
		// by title and then id, so forms that share a title ("Contact form")
		// keep their places between two pages.
		$forms = array();
		$limit = Send4_Adapters::detection_limit();

		for ( $offset = 0; $offset < $limit; $offset += Send4_Adapters::DETECTION_PAGE ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, title, form_fields FROM %i ORDER BY title ASC, id ASC LIMIT %d OFFSET %d',
					self::forms_table(),
					min( Send4_Adapters::DETECTION_PAGE, $limit - $offset ),
					$offset
				)
			);

			$rows = is_array( $rows ) ? $rows : array();

			foreach ( $rows as $row ) {
				$forms[] = $this->describe( $row );
			}

			if ( count( $rows ) < Send4_Adapters::DETECTION_PAGE ) {
				break;
			}
		}

		return $forms;
	}

	/**
	 * {@inheritDoc}
	 *
	 * A form that was deleted has no row, so it is null here as it is absent
	 * from the list.
	 */
	public function find_form( $form_id ): ?array {
		global $wpdb;

		$form_id = (string) $form_id;

		if ( ! $this->is_available() || ! ctype_digit( $form_id ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, title, form_fields FROM %i WHERE id = %d',
				self::forms_table(),
				(int) $form_id
			)
		);

		return is_object( $row ) ? $this->describe( $row ) : null;
	}

	/**
	 * One form, as detect_forms() lists it.
	 *
	 * @param object $row A row of the forms table.
	 * @return array{key:string,id:string,title:string,fields:array}
	 */
	private function describe( $row ): array {
		$id = (string) $this->read( $row, 'id' );

		return array(
			'key'    => $this->slug() . ':' . $id,
			'id'     => $id,
			'title'  => (string) $this->read( $row, 'title' ),
			'fields' => $this->fields_for( $row ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Fluent Forms fires the hook under two names, fluentform_submission_inserted
	 * and fluentform/submission_inserted, one right after the other. Only the
	 * second is hooked: one listener on both would deliver every lead twice.
	 * The slashed names are Fluent Forms 5.0 and later, which is why
	 * is_available() answers false on anything older.
	 *
	 * For a payment form the hook fires once the payment is confirmed, which
	 * can be in the gateway's webhook request rather than the visitor's
	 * (BaseProcessor and PaymentHelper call processSubmissionData() there),
	 * and the data then comes from the stored entry, as JSON. Should it fire
	 * twice for one entry, the entry id is the same both times, so the
	 * submission id derived from it is too, and Send4 sees one submission
	 * arriving twice rather than two leads.
	 */
	public function register_hooks( callable $on_submit ): void {
		add_action(
			'fluentform/submission_inserted',
			function ( $insert_id, $form_data, $form ) use ( $on_submit ) {
				$captured = $this->capture( $insert_id, $form_data, $form );

				if ( $captured instanceof Send4_Submission ) {
					call_user_func( $on_submit, $captured );
				}
			},
			10,
			3
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * The fluentform/validation_errors filter is the one that sees every
	 * field's errors together, keyed by input name, after Fluent Forms' own rules ran
	 * (FormValidationService::validateSubmission()). Any error in what it
	 * returns makes Fluent Forms throw a ValidationException before the entry
	 * is stored, so fluentform/submission_inserted never fires and capture never
	 * runs. The per-element filter, fluentform/validate_input_item_{element},
	 * would need one hook per element type, and a phone kept in a plain text
	 * field is exactly the case this check exists for.
	 *
	 * Its arguments carry the values, so nothing here reads $_POST.
	 */
	public function register_validation( Send4_Phone_Guard $guard ): void {
		add_filter(
			'fluentform/validation_errors',
			function ( $errors, $form_data, $form, $fields = array() ) use ( $guard ) {
				return $this->validate( $guard, $errors, $form_data, $form, $fields );
			},
			20,
			4
		);
	}

	/**
	 * Add an error to the mapped phone field when it cannot be texted.
	 *
	 * @param Send4_Phone_Guard $guard     The phone guard.
	 * @param mixed             $errors    Errors so far, keyed by input name, each a list of messages.
	 * @param mixed             $form_data The submitted values, keyed by input name.
	 * @param mixed             $form      The form (a Fluent Forms model, or any object or array with id and form_fields).
	 * @param mixed             $fields    The inputs this submission is validated against, keyed by input name.
	 * @return mixed
	 */
	public function validate( Send4_Phone_Guard $guard, $errors, $form_data, $form, $fields = array() ) {
		if ( ! is_array( $errors ) || ! is_array( $form_data ) ) {
			return $errors;
		}

		$form_id = (string) $this->read( $form, 'id' );

		if ( '' === $form_id ) {
			return $errors;
		}

		$form_key = $this->slug() . ':' . $form_id;
		$field_id = $guard->field_id( $form_key );

		if ( '' === $field_id ) {
			return $errors;
		}

		// Fail open. An error on an input the form no longer has renders
		// nowhere, and the visitor would face a form that refuses to send with
		// nothing on screen to say why.
		$field = $this->find_field( $form, $field_id );

		if ( null === $field ) {
			return $errors;
		}

		// The inputs Fluent Forms is validating are only those its conditional
		// logic shows (getEssentialInputs()). A phone field hidden by a
		// condition is not part of this submission, and an error on it would
		// sit on a field the visitor cannot see.
		if ( is_array( $fields ) && ! empty( $fields ) && ! array_key_exists( $field_id, $fields ) ) {
			return $errors;
		}

		if ( $this->is_numeric_field( $field ) ) {
			$this->report_field( $form_key, $field_id, 'validation' );

			return $errors;
		}

		// A mask that cannot begin with + strips the country code as it is
		// typed, so with Send4's check on as well no number could ever pass.
		// The owner chose the mask on the field, so it wins, as it does for
		// Ninja Forms, and the log says why Send4 is not checking.
		if ( $this->mask_refuses_plus( $field ) ) {
			$this->report_field( $form_key, $field_id, 'mask' );

			return $errors;
		}

		// Already refused by Fluent Forms itself: one message per field.
		if ( ! empty( $errors[ $field_id ] ) ) {
			return $errors;
		}

		$message = $guard->reject( $form_key, isset( $form_data[ $field_id ] ) ? $form_data[ $field_id ] : '' );

		if ( '' !== $message ) {
			// Escaped here, unlike for the other form plugins: Fluent Forms'
			// script writes each error into the page as HTML, and only the
			// errors its own per-field filter returns go through its sanitiser.
			$errors[ $field_id ] = array( 'send4_phone' => esc_html( $message ) );
		}

		return $errors;
	}

	/**
	 * Can Send4's country picker go on this form's mapped phone field?
	 *
	 * Three fields it must not go on, each logged once a day:
	 *
	 * - A Mask Input, whatever its mask. jQuery Mask rewrites the input on
	 *   every keystroke to fit its pattern, and the picker writes numbers of
	 *   its own shape into the same input: a mask without a + refuses them,
	 *   and one with a literal country code ("+370 000 00000") holds every
	 *   visitor to that country, whichever one they pick. See mask_of().
	 * - A Numeric field (`input_number`). It renders as <input type="number">,
	 *   which cannot hold a "+", so a number with its country code can never be
	 *   typed into it. is_numeric_field() says why.
	 * - A Fluent Forms Pro Phone field with its own "Validate Phone Number"
	 *   on. Pro then draws an intl-tel-input picker of its own on the input, and
	 *   two pickers on one input fight over its value.
	 *
	 * Anything else — a plain Phone field, a text field the owner collects
	 * phone numbers in, a field this form no longer has — answers true, and
	 * Send4_Phone_Field's own selector decides whether it matches anything.
	 *
	 * @param mixed  $form     The form (as Fluent Forms passes it to its render hooks).
	 * @param string $field_id The mapped phone field id.
	 * @return bool
	 */
	public function picker_fits( $form, $field_id ): bool {
		$field = $this->find_field( $form, (string) $field_id );

		if ( null === $field ) {
			return true;
		}

		$form_key = $this->slug() . ':' . (string) $this->read( $form, 'id' );

		if ( $this->is_numeric_field( $field ) ) {
			$this->report_field( $form_key, (string) $field_id, 'picker' );

			return false;
		}

		if ( $this->has_own_picker( $field ) ) {
			$this->report_field( $form_key, (string) $field_id, 'own_picker' );

			return false;
		}

		if ( '' !== $this->mask_of( $field ) ) {
			$this->report_field( $form_key, (string) $field_id, 'mask_picker' );

			return false;
		}

		return true;
	}

	/**
	 * The mask Fluent Forms holds this input to, or '' when it has none.
	 *
	 * A Mask Input is a Simple Text input (`input_text`) with a `temp_mask`
	 * setting: one of the presets, "(000) 000-0000" for a US phone, or
	 * `custom`, with the pattern the owner typed kept in the `data-mask`
	 * attribute. Resolved the way Components\Text::compile() does before it
	 * prints data-mask and loads jQuery Mask: the preset unless it is
	 * `custom`, and the attribute otherwise.
	 *
	 * @param array $field Field definition, as stored in form_fields.
	 * @return string
	 */
	private function mask_of( array $field ): string {
		$settings   = isset( $field['settings'] ) && is_array( $field['settings'] ) ? $field['settings'] : array();
		$attributes = isset( $field['attributes'] ) && is_array( $field['attributes'] ) ? $field['attributes'] : array();

		if ( isset( $settings['temp_mask'] ) && is_scalar( $settings['temp_mask'] ) && 'custom' !== $settings['temp_mask'] ) {
			return trim( (string) $settings['temp_mask'] );
		}

		return isset( $attributes['data-mask'] ) && is_scalar( $attributes['data-mask'] ) ? trim( (string) $attributes['data-mask'] ) : '';
	}

	/**
	 * Does this field's mask keep a country code out of it?
	 *
	 * In a jQuery Mask pattern 0, 9, #, A and S stand for what may be typed,
	 * and every other character is a literal the plugin puts in itself. So a
	 * pattern that opens with + always yields a number that opens with one,
	 * and any other pattern never does: the + a visitor types is dropped.
	 *
	 * @param array $field Field definition, as stored in form_fields.
	 * @return bool
	 */
	private function mask_refuses_plus( array $field ): bool {
		$mask = $this->mask_of( $field );

		return '' !== $mask && '+' !== $mask[0];
	}

	/**
	 * Is this a Numeric field?
	 *
	 * Fluent Forms draws one as <input type="number">, and a browser keeps a
	 * number input's value empty unless it parses as a plain number — "+370…"
	 * does not. Send4 accepts only numbers with a country code, so with its
	 * check on, nothing a visitor could type would pass, and the form would
	 * refuse every one of them. The owner chose the field; it wins, the way a
	 * Gravity Forms "standard" phone format does, and the log says why the
	 * check is not running.
	 *
	 * @param array $field Field definition, as stored in form_fields.
	 * @return bool
	 */
	private function is_numeric_field( array $field ): bool {
		return 'input_number' === ( isset( $field['element'] ) ? (string) $field['element'] : '' );
	}

	/**
	 * Does Fluent Forms Pro draw its own country picker on this field?
	 *
	 * The Pro Phone field turns intl-tel-input on when "Validate Phone Number"
	 * is on; older forms say so with `int_tel_number: with_extended_validation`
	 * instead (both read by Converter::getPhoneFieldSettings() in the free
	 * plugin, which builds the same picker for conversational forms).
	 *
	 * @param array $field Field definition, as stored in form_fields.
	 * @return bool
	 */
	private function has_own_picker( array $field ): bool {
		if ( 'phone' !== ( isset( $field['element'] ) ? (string) $field['element'] : '' ) ) {
			return false;
		}

		$settings = isset( $field['settings'] ) && is_array( $field['settings'] ) ? $field['settings'] : array();

		if ( ! empty( $settings['validation_rules']['valid_phone_number']['value'] ) ) {
			return true;
		}

		return isset( $settings['int_tel_number'] ) && 'with_extended_validation' === $settings['int_tel_number'];
	}

	/**
	 * Say, once a day per field and check, that a phone check is off for it.
	 *
	 * @param string $form_key Form key.
	 * @param string $field_id Field id.
	 * @param string $check    `validation` or `picker` for a Numeric field,
	 *                         `own_picker` for a Pro phone field with its own,
	 *                         `mask` or `mask_picker` for a Mask Input.
	 * @return void
	 */
	private function report_field( $form_key, $field_id, $check ): void {
		$flag = self::FIELD_NOTICE . md5( $form_key . '|' . $field_id . '|' . $check );

		if ( get_transient( $flag ) ) {
			return;
		}

		set_transient( $flag, 1, DAY_IN_SECONDS );

		switch ( $check ) {
			case 'own_picker':
				$level   = 'info';
				$message = 'Send4\'s country picker is not added to this field: it is a Fluent Forms Phone field with "Validate Phone Number" on, which already shows a country picker of its own.';
				break;

			case 'picker':
				$level   = 'warning';
				$message = 'The country picker is off for this field: it is a Fluent Forms Numeric field, which cannot hold the + of a country code. Use a Phone or Simple Text field for the phone number.';
				break;

			case 'mask':
				$level   = 'warning';
				$message = 'Phone validation is off for this field: it is a Fluent Forms Mask Input whose mask does not begin with +, so it cannot hold a country code and every number would be refused. Set the field\'s Mask Input to None to let Send4 check numbers.';
				break;

			case 'mask_picker':
				$level   = 'warning';
				$message = 'The country picker is off for this field: it is a Fluent Forms Mask Input, whose mask would rewrite or refuse the number the picker sends. Set the field\'s Mask Input to None to use the picker.';
				break;

			default:
				$level   = 'warning';
				$message = 'Phone validation is off for this field: it is a Fluent Forms Numeric field, which cannot hold the + of a country code, so every number would be refused. Use a Phone or Simple Text field for the phone number.';
		}

		Send4_Logger::log(
			$level,
			$message,
			array(
				'form'  => $form_key,
				'field' => $field_id,
			)
		);
	}

	/**
	 * Build a submission from what fluentform/submission_inserted hands over.
	 *
	 * The fields come from the form's definition, not from the keys of the
	 * submitted data: that data also carries the nonce, the referrer, the
	 * embedding post id and the captcha tokens Fluent Forms whitelists in, and
	 * none of those is an answer.
	 *
	 * @param mixed $insert_id The stored entry's id.
	 * @param mixed $form_data Submitted values keyed by input name. An array,
	 *                         or the entry's stored JSON on the payment path.
	 * @param mixed $form      The form (a Fluent Forms model, or any object or
	 *                         array with id, title and form_fields).
	 * @return Send4_Submission|null
	 */
	public function capture( $insert_id, $form_data, $form ): ?Send4_Submission {
		if ( is_string( $form_data ) ) {
			$form_data = json_decode( $form_data, true );
		}

		$form_id = (string) $this->read( $form, 'id' );

		if ( ! is_array( $form_data ) || '' === $form_id ) {
			return null;
		}

		// Fluent Forms marks an entry spam when Akismet or CleanTalk flags it,
		// and unless the owner chose "mark as spam and skip processing" it
		// stores the entry as spam and still fires this hook
		// (SubmissionHandlerService::isSpamAndSkipProcessing()). Texting that
		// person would be the worst possible outcome, so the entry's own status
		// is checked here, where it is the one thing standing in the way.
		if ( $this->is_spam( $insert_id ) ) {
			return null;
		}

		$fields = array();

		foreach ( $this->inputs( $form ) as $field ) {
			$id = $this->input_name( $field );

			$fields[] = Send4_Submission::field(
				$id,
				$this->label_for( $field ),
				$this->value_for( $field, isset( $form_data[ $id ] ) ? $form_data[ $id ] : '' )
			);
		}

		return new Send4_Submission(
			$this->slug() . ':' . $form_id,
			(string) $this->read( $form, 'title' ),
			$fields,
			is_numeric( $insert_id ) && (int) $insert_id > 0 ? (string) (int) $insert_id : null
		);
	}

	/**
	 * Was this entry stored as spam?
	 *
	 * @param mixed $insert_id Entry id.
	 * @return bool False as well when the entry cannot be found: only a status
	 *              that says spam holds a lead back.
	 */
	private function is_spam( $insert_id ): bool {
		global $wpdb;

		if ( ! is_numeric( $insert_id ) || (int) $insert_id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$status = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT status FROM %i WHERE id = %d',
				self::submissions_table(),
				(int) $insert_id
			)
		);

		return 'spam' === $status;
	}

	/**
	 * One field's value, as the envelope should carry it.
	 *
	 * Two composite fields arrive as arrays keyed by their parts, and are
	 * stitched back in the order the form declares the parts:
	 *
	 * - Name (`input_name`, submitted as `names`): first, middle and last,
	 *   joined with a space, so `lead.name` reads "Jonas Jonaitis" rather than
	 *   the "Jonas, Jonaitis" the generic flattening would make of it.
	 * - Address: the lines, city, state, zip and country (an ISO code, as Fluent
	 *   Forms stores it), joined with ", ". The hidden latitude and longitude
	 *   parts Pro adds for its map lookup are left out: coordinates are not part
	 *   of an address anybody reads.
	 *
	 * Everything else is passed on as submitted. A checkbox group or a
	 * multi-select arrives as a list of the chosen VALUES, which
	 * Send4_Normalizer::flatten() joins with ", " like every other plugin's.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Submitted value.
	 * @return mixed
	 */
	private function value_for( array $field, $value ) {
		$element = isset( $field['element'] ) ? (string) $field['element'] : '';

		if ( ! is_array( $value ) || ! in_array( $element, array( 'input_name', 'address' ), true ) ) {
			return $value;
		}

		$parts = array();

		foreach ( $this->sub_fields( $field ) as $key => $sub_field ) {
			if ( isset( $sub_field['element'] ) && 'input_hidden' === $sub_field['element'] ) {
				continue;
			}

			$part = isset( $value[ $key ] ) && is_scalar( $value[ $key ] ) ? trim( (string) $value[ $key ] ) : '';

			if ( '' !== $part ) {
				$parts[] = $part;
			}
		}

		return implode( 'input_name' === $element ? ' ' : ', ', $parts );
	}

	/**
	 * The parts of a composite field, keyed by the name each submits under.
	 *
	 * @param array $field Field definition.
	 * @return array<string,array>
	 */
	private function sub_fields( array $field ): array {
		$parts = array();

		if ( empty( $field['fields'] ) || ! is_array( $field['fields'] ) ) {
			return $parts;
		}

		foreach ( $field['fields'] as $key => $sub_field ) {
			if ( ! is_array( $sub_field ) ) {
				continue;
			}

			$name = isset( $sub_field['attributes']['name'] ) && '' !== (string) $sub_field['attributes']['name'] ? (string) $sub_field['attributes']['name'] : (string) $key;

			$parts[ $name ] = $sub_field;
		}

		return $parts;
	}

	/**
	 * Mappable fields of a form.
	 *
	 * @param mixed $form A forms-table row, or the form object a hook passes.
	 * @return array<int,array{id:string,label:string,type:string,options:array<int,string>}>
	 */
	private function fields_for( $form ): array {
		$fields = array();

		foreach ( $this->inputs( $form ) as $field ) {
			$fields[] = array(
				'id'      => $this->input_name( $field ),
				'label'   => $this->label_for( $field ),
				'type'    => (string) $field['element'],
				'options' => $this->choices_for( $field ),
			);
		}

		return $fields;
	}

	/**
	 * The definition of one input, by name.
	 *
	 * @param mixed  $form     The form.
	 * @param string $field_id Input name.
	 * @return array|null
	 */
	private function find_field( $form, $field_id ): ?array {
		foreach ( $this->inputs( $form ) as $field ) {
			if ( $this->input_name( $field ) === (string) $field_id ) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * Every input of a form that can carry an answer, in form order.
	 *
	 * @param mixed $form The form.
	 * @return array<int,array>
	 */
	private function inputs( $form ): array {
		$found = array();

		$this->walk( $this->definition( $form ), $found, 0 );

		return $found;
	}

	/**
	 * Collect inputs from a list of builder elements, following containers.
	 *
	 * A container keeps its fields in `columns[].fields`, the way
	 * FluentForm\App\Services\Parser\Extractor::looper() reads them. Name and
	 * address also have `fields` — their parts — but they submit as one value
	 * under their own name, so they are one input and are not descended into.
	 * An element without a `name` attribute submits nothing.
	 *
	 * @param array $elements Builder elements.
	 * @param array $found    Inputs found so far, appended to.
	 * @param int   $depth    Container depth.
	 * @return void
	 */
	private function walk( array $elements, array &$found, $depth ): void {
		if ( $depth > self::MAX_DEPTH ) {
			return;
		}

		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			if ( isset( $element['columns'] ) && is_array( $element['columns'] ) ) {
				foreach ( $element['columns'] as $column ) {
					if ( is_array( $column ) && isset( $column['fields'] ) && is_array( $column['fields'] ) ) {
						$this->walk( $column['fields'], $found, $depth + 1 );
					}
				}

				continue;
			}

			$type = isset( $element['element'] ) ? (string) $element['element'] : '';

			if ( '' === $type || in_array( $type, self::$ignored_types, true ) || '' === $this->input_name( $element ) ) {
				continue;
			}

			$found[] = $element;
		}
	}

	/**
	 * The builder elements of a form, decoded.
	 *
	 * `form_fields` is the stored JSON, `{"fields":[…],"submitButton":{…}}`.
	 * On the render path Fluent Forms has already decoded it into `fields`,
	 * which is read when the JSON is not there.
	 *
	 * @param mixed $form The form.
	 * @return array
	 */
	private function definition( $form ): array {
		$stored = $this->read( $form, 'form_fields' );

		if ( is_string( $stored ) && '' !== $stored ) {
			$stored = json_decode( $stored, true );
		}

		if ( ! is_array( $stored ) ) {
			$stored = $this->read( $form, 'fields' );
		}

		if ( is_object( $stored ) ) {
			$stored = json_decode( (string) wp_json_encode( $stored ), true );
		}

		if ( is_array( $stored ) && isset( $stored['fields'] ) && is_array( $stored['fields'] ) ) {
			return $stored['fields'];
		}

		return array();
	}

	/**
	 * An input's name attribute: its id everywhere in Fluent Forms.
	 *
	 * @param array $field Field definition.
	 * @return string
	 */
	private function input_name( array $field ): string {
		return isset( $field['attributes']['name'] ) && is_scalar( $field['attributes']['name'] ) ? trim( (string) $field['attributes']['name'] ) : '';
	}

	/**
	 * The label an admin knows the field by.
	 *
	 * The order Fluent Forms itself uses for its entry screens
	 * (Extractor::setAdminLabel()): the admin label, then the visible label,
	 * then the element name. Name fields have only the first — the visible
	 * labels are on their parts. Tags are stripped: a label may carry markup,
	 * and here it is display text.
	 *
	 * @param array $field Field definition.
	 * @return string
	 */
	private function label_for( array $field ): string {
		$settings = isset( $field['settings'] ) && is_array( $field['settings'] ) ? $field['settings'] : array();

		foreach ( array( 'admin_field_label', 'label' ) as $key ) {
			$label = isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ? trim( wp_strip_all_tags( (string) $settings[ $key ] ) ) : '';

			if ( '' !== $label ) {
				return $label;
			}
		}

		return isset( $field['element'] ) ? (string) $field['element'] : '';
	}

	/**
	 * The choices of a pick-list field, as they will REACH Send4.
	 *
	 * ⚠️ The value, not the label. Fluent Forms renders each choice as
	 * <option value="…"> or <input value="…"> from its `value`
	 * (Components/Select.php, Components/Checkable.php), stores what was
	 * posted, and hands that to fluentform/submission_inserted untranslated. A
	 * choice labelled "Installation" with value "install" arrives as
	 * "install". The builder fills the value in with the label until "Show
	 * values" is used, which is why the two usually agree.
	 *
	 * Choices live in `settings.advanced_options` as {label, value}, with
	 * option groups (`type: group`) holding more of them, the way
	 * Helper::flattenAdvancedOptions() reads them. Older forms, and Ratings,
	 * keep `options` as a value => label map instead, and the value is the key.
	 *
	 * @param array $field Field definition.
	 * @return array<int,string>
	 */
	private function choices_for( array $field ): array {
		$advanced = isset( $field['settings']['advanced_options'] ) && is_array( $field['settings']['advanced_options'] ) ? $field['settings']['advanced_options'] : array();
		$values   = array();

		if ( ! empty( $advanced ) ) {
			foreach ( $this->flatten_choices( $advanced, 0 ) as $choice ) {
				$values[] = isset( $choice['value'] ) && is_scalar( $choice['value'] ) ? (string) $choice['value'] : '';
			}
		} elseif ( isset( $field['options'] ) && is_array( $field['options'] ) ) {
			$values = array_map( 'strval', array_keys( $field['options'] ) );
		}

		$options = array();

		foreach ( $values as $value ) {
			$value = trim( $value );

			// '0' is a legitimate choice — a rating, a count — so compare with
			// the empty string. An empty value is a placeholder choice that
			// submits nothing, not something to branch on.
			if ( '' !== $value && ! in_array( $value, $options, true ) ) {
				$options[] = $value;
			}
		}

		return $options;
	}

	/**
	 * Choices with their groups opened up.
	 *
	 * @param array $choices Choices, some of which may be groups.
	 * @param int   $depth   Group depth.
	 * @return array<int,array>
	 */
	private function flatten_choices( array $choices, $depth ): array {
		$flat = array();

		foreach ( $choices as $choice ) {
			if ( ! is_array( $choice ) ) {
				continue;
			}

			if ( isset( $choice['type'], $choice['options'] ) && 'group' === $choice['type'] && is_array( $choice['options'] ) ) {
				if ( $depth < self::MAX_DEPTH ) {
					$flat = array_merge( $flat, $this->flatten_choices( $choice['options'], $depth + 1 ) );
				}

				continue;
			}

			$flat[] = $choice;
		}

		return $flat;
	}

	/**
	 * Read a property from the form model, a table row or a plain array.
	 *
	 * Fluent Forms' model answers isset() through its attributes, so this
	 * works on it as it does on a stdClass row.
	 *
	 * @param mixed  $form Form.
	 * @param string $key  Property.
	 * @return mixed
	 */
	private function read( $form, $key ) {
		if ( is_array( $form ) ) {
			return isset( $form[ $key ] ) ? $form[ $key ] : '';
		}

		if ( is_object( $form ) && isset( $form->{$key} ) ) {
			return $form->{$key};
		}

		return '';
	}
}
