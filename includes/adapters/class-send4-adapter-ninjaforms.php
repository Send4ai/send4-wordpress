<?php
/**
 * Ninja Forms (3.x).
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hooks ninja_forms_after_submission, which runs once every field has been
 * validated and every action has run, the Save action included, so a form
 * that stores its submissions hands over the submission's id.
 *
 * Ninja Forms differs from the other builders in three ways that shape this
 * class:
 *
 * - Its forms live in tables of its own (nf3_forms, nf3_fields,
 *   nf3_field_meta), and what it renders and processes is not those tables
 *   but a copy of the whole form, serialized into nf3_upgrades.cache when the
 *   builder publishes. WPN_Helper::use_cache() has answered true
 *   unconditionally since 3.4, and NF_Abstracts_ModelFactory::get_fields()
 *   reads that copy first and the tables only when there is none. This class
 *   reads them in the same order, so what it lists is what the visitor sees.
 * - It renders fields in the browser and submits over admin-ajax, reading
 *   values from its Backbone models rather than from the page.
 * - A field error it does not recognise is never cleared in the browser, and
 *   leaves the submit button disabled. See validate().
 */
class Send4_Adapter_Ninjaforms implements Send4_Form_Adapter, Send4_Validating_Adapter, Send4_Findable_Adapter {

	/**
	 * Field types that are never sent, in either direction: detect_forms() and
	 * capture() both skip them, so the declared keys and the payload agree.
	 *
	 * Mostly the list Ninja Forms itself keeps off a stored submission through
	 * `nf_sub_hidden_field_types`, plus the few it stores and Send4 has no use
	 * for:
	 *
	 * - Carry no answer: `html`, `hr`, `note` (builder-only), `submit` and
	 *   `timedsubmit`, `button`, the captchas (`recaptcha`, `recaptcha_v3`,
	 *   `hcaptcha`, `turnstile`) and `spam`, whose answer is the anti-spam
	 *   question's. `unknown` is what a field becomes when its add-on is off.
	 * - Duplicates: `confirm` repeats another field's answer to check it.
	 * - Secrets: `password` and `passwordconfirm` carry a cleartext password.
	 * - Payment cards: `creditcard` and its parts. Ninja Forms only registers
	 *   them behind a filter, but a form built while it was on still has them.
	 * - `signature`: a drawn signature arrives as a base64 PNG of up to 137 KB.
	 *   Nothing a text flow can use, and the largest thing in any envelope.
	 * - `repeater`: its answer is a list of child answers keyed by child id,
	 *   which flatten() would turn into "5.1_0, Jonas, 5.2_0, …".
	 *
	 * Paid add-ons add their own payment fields to `nf_sub_hidden_field_types`
	 * too, which is why ignored() asks it as well.
	 *
	 * @var string[]
	 */
	private static array $ignored_types = array(
		'html',
		'hr',
		'note',
		'submit',
		'timedsubmit',
		'button',
		'recaptcha',
		'recaptcha_v3',
		'hcaptcha',
		'turnstile',
		'spam',
		'unknown',
		'confirm',
		'password',
		'passwordconfirm',
		'creditcard',
		'creditcardcvc',
		'creditcardexpiration',
		'creditcardfullname',
		'creditcardnumber',
		'creditcardzip',
		'signature',
		'repeater',
	);

	/**
	 * List types whose choices are not the ones stored on the field: Ninja
	 * Forms fills them in at render time through `ninja_forms_render_options_*`
	 * (the country list, a taxonomy's terms). What the field stores is not
	 * what a visitor picks from, so no list is reported rather than a wrong one.
	 *
	 * @var string[]
	 */
	private static array $dynamic_choice_types = array( 'listcountry', 'terms' );

	/**
	 * Transient that remembers a masked phone field was already reported, so
	 * the warning lands in the log once a day rather than on every submission.
	 */
	const MASK_NOTICE = 'send4_nf_masked_phone_';

	/**
	 * The error slug a refusal carries. See validate() for why it is this one.
	 */
	const ERROR_SLUG = 'unique_field';

	/**
	 * $ignored_types and the types Ninja Forms hides, once worked out.
	 *
	 * @var string[]|null
	 */
	private ?array $hidden_types = null;

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'ninja-forms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'Ninja Forms';
	}

	/**
	 * {@inheritDoc}
	 *
	 * Ninja_Forms::DB_VERSION is what Ninja Forms 3.4 and later have: the
	 * 2.9 line had the same class and function names and none of the tables
	 * this class reads, and 3.0 to 3.3 had the tables but not the constant
	 * (3.0.34.2, 3.2.28 and 3.3.21.4 were read). So an older 3.x is not
	 * available here, by this test.
	 *
	 * That is also why nf3_upgrades can be joined without asking whether it
	 * exists. The table came with 3.3.7, so every release that has the
	 * constant creates it, on activation and again after each update
	 * (NF_Database_Migrations::migrate()), and reads it unguarded itself.
	 */
	public function is_available(): bool {
		return function_exists( 'Ninja_Forms' ) && class_exists( 'Ninja_Forms' ) && defined( 'Ninja_Forms::DB_VERSION' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * The tables, not Ninja_Forms()->form()->get_forms(). That returns every
	 * form in one go, with no way to page it, and every form model it builds
	 * stays in a static array for the rest of the request.
	 *
	 * A page at a time, up to Send4_Adapters::detection_limit(), by title and
	 * then id so that forms sharing a title keep their places between pages.
	 * The cached copy of each form comes back with it in the same query.
	 */
	public function detect_forms(): array {
		if ( ! $this->is_available() ) {
			return array();
		}

		global $wpdb;

		$forms = array();
		$limit = Send4_Adapters::detection_limit();

		for ( $offset = 0; $offset < $limit; $offset += Send4_Adapters::DETECTION_PAGE ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ninja Forms' own tables, which have no API that pages.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT f.id, f.title, u.id AS copy_id, u.cache FROM %i AS f LEFT JOIN %i AS u ON u.id = f.id ORDER BY f.title ASC, f.id ASC LIMIT %d OFFSET %d',
					$wpdb->prefix . 'nf3_forms',
					$wpdb->prefix . 'nf3_upgrades',
					min( Send4_Adapters::DETECTION_PAGE, $limit - $offset ),
					$offset
				),
				ARRAY_A
			);

			if ( ! is_array( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				if ( is_array( $row ) ) {
					$forms[] = $this->describe( $row );
				}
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
	 * Ninja Forms has no trash: a deleted form's row is gone, and so is it here.
	 */
	public function find_form( $form_id ): ?array {
		$form_id = (string) $form_id;

		if ( ! $this->is_available() || ! ctype_digit( $form_id ) ) {
			return null;
		}

		$row = $this->form_row( (int) $form_id );

		return null === $row ? null : $this->describe( $row );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks( callable $on_submit ): void {
		add_action(
			'ninja_forms_after_submission',
			function ( $data ) use ( $on_submit ) {
				$captured = $this->capture( $data );

				if ( $captured instanceof Send4_Submission ) {
					call_user_func( $on_submit, $captured );
				}
			},
			10,
			1
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * The ninja_forms_submit_data filter runs on the submitted form before any
	 * field is processed. An error placed under `errors.fields.{id}` is picked up right
	 * after that field is processed (NF_AJAX_Controllers_Submission::process()),
	 * and the request answers with it before any action runs: no submission is
	 * saved, and ninja_forms_after_submission never fires. Taking the value
	 * from the filter's argument, rather than reading $_POST['formData'], is
	 * also what keeps this class out of the nonce sniff.
	 */
	public function register_validation( Send4_Phone_Guard $guard ): void {
		add_filter(
			'ninja_forms_submit_data',
			function ( $form_data ) use ( $guard ) {
				return $this->validate( $guard, $form_data );
			},
			20,
			1
		);
	}

	/**
	 * Add an error to the mapped phone field when it cannot be texted.
	 *
	 * ⚠️ The error goes out as `{slug: "unique_field", message}`, the shape and
	 * slug of Ninja Forms' own "this value was already submitted" error. Its
	 * browser code removes a field error only by slug, and only for the slugs
	 * it knows; any other slug stays on the field forever, and while a field
	 * has an error the form's submit button is disabled and submit() refuses
	 * to send. A plain string is no better: it is filed as `required-error`,
	 * which is only cleared on a field marked required. `unique_field` is
	 * cleared on the field's next keyup, blur or change, whatever the field —
	 * which is exactly when the visitor has had a chance to fix the number.
	 *
	 * The message is escaped here, unlike for the other builders: Ninja Forms
	 * prints a field error with `{{{ data.msg }}}`, which is raw HTML.
	 *
	 * @param Send4_Phone_Guard $guard     The phone guard.
	 * @param mixed             $form_data The submitted form: `id` (with an
	 *                                     instance suffix, `3_1`, when the form
	 *                                     appears twice on the page), and
	 *                                     `fields` keyed by field id.
	 * @return mixed
	 */
	public function validate( Send4_Phone_Guard $guard, $form_data ) {
		if ( ! is_array( $form_data ) || empty( $form_data['id'] ) ) {
			return $form_data;
		}

		$form_id = $this->form_id( $form_data['id'] );

		if ( '' === $form_id ) {
			return $form_data;
		}

		$form_key = $this->slug() . ':' . $form_id;
		$field_id = $guard->field_id( $form_key );

		if ( '' === $field_id ) {
			return $form_data;
		}

		// Already refused, by Ninja Forms or an add-on: one message per field.
		if ( ! empty( $form_data['errors']['fields'][ $field_id ] ) ) {
			return $form_data;
		}

		// Fail open, twice. An error on a field the page did not send renders
		// nowhere; and Ninja Forms only looks for errors on the fields the form
		// defines, so one on a field deleted since the page was loaded would be
		// counted as a refusal while the submission went through regardless.
		if ( ! isset( $form_data['fields'][ $field_id ] ) || ! is_array( $form_data['fields'][ $field_id ] ) ) {
			return $form_data;
		}

		// A field conditional logic has hidden is not on the page. An error on
		// it shows nowhere, and Ninja Forms keeps the submit button disabled
		// while any field holds one: the visitor could neither send the form
		// nor see why. The browser posts every field's value, shown or not,
		// and a hidden one keeps whatever was typed before it went.
		if ( $this->is_hidden( $form_data['fields'][ $field_id ] ) ) {
			return $form_data;
		}

		$field = $this->stored_field( (int) $form_id, $field_id );

		if ( null === $field ) {
			return $form_data;
		}

		// An input mask holds the field to its pattern, and no pattern Ninja
		// Forms offers lets a + in: with both on, no number could ever pass and
		// the form would refuse every visitor. The mask wins — the owner chose
		// it on the field — and the log says why Send4's check is not running.
		if ( $this->is_masked( $field ) ) {
			$this->report_mask( $form_key, $field_id );

			return $form_data;
		}

		$value   = isset( $form_data['fields'][ $field_id ]['value'] ) ? $form_data['fields'][ $field_id ]['value'] : '';
		$message = $guard->reject( $form_key, $value );

		if ( '' !== $message ) {
			$form_data['errors']['fields'][ $field_id ] = array(
				'slug'    => self::ERROR_SLUG,
				'message' => esc_html( $message ),
			);
		}

		return $form_data;
	}

	/**
	 * Has conditional logic hidden this submitted field?
	 *
	 * The Conditional Logic add-on runs the form's conditions again on the
	 * server, on this same filter and ahead of validate() (priority 10). For
	 * a field it hides, NF_ConditionalLogic_Triggers_HideField sets `visible`
	 * to false, moves the value to `submitted_value` and leaves `value` false
	 * (read in 3.0.17, 3.0.19, 3.1 and 3.1.5). Exactly `false` is also how
	 * Ninja Forms reads the flag: its all-fields merge tag skips a field with
	 * `isset( $field['visible'] ) && false === $field['visible']`
	 * (NF_MergeTags_Fields). A field without the flag is on the page.
	 *
	 * With those versions the value is already empty by the time it gets
	 * here, and an empty value passes. The flag is asked all the same, so
	 * that a field marked hidden is never refused, whatever became of its
	 * value.
	 *
	 * On a form without the add-on's conditions the flag is whatever the
	 * request says, so a forged one skips this check. It skips nothing else:
	 * the check is there to help a visitor fix a number they mistyped, and
	 * whoever forges a request can as easily post a number that passes.
	 *
	 * @param array $submitted One field of the submitted form.
	 * @return bool
	 */
	private function is_hidden( array $submitted ): bool {
		return isset( $submitted['visible'] ) && false === $submitted['visible'];
	}

	/**
	 * Has this form's field an input mask at all?
	 *
	 * For the country picker, and a wider question than the one validate()
	 * asks. The picker writes +12025550123 into the input and the mask's
	 * script rewrites or refuses it, whatever the mask. ⚠️ One that opens
	 * with + is no exception: `+370 999 99999` can hold a number validate()
	 * accepts, so the check stays on, but its country code is a literal, and
	 * a picker beside it would let the visitor choose a country the mask then
	 * writes over.
	 *
	 * @param string $form_id  Form id.
	 * @param string $field_id Field id.
	 * @return bool False as well when the form has no such field.
	 */
	public function field_is_masked( $form_id, $field_id ): bool {
		$form_id = $this->form_id( $form_id );

		if ( '' === $form_id || '' === (string) $field_id ) {
			return false;
		}

		$field = $this->stored_field( (int) $form_id, (string) $field_id );

		return null !== $field && '' !== $this->mask_of( $field );
	}

	/**
	 * Say, once a day per field, that one of the phone checks is off for it.
	 *
	 * @param string $form_key Form key.
	 * @param string $field_id Field id.
	 * @param string $check    `validation`, or `picker` for the country picker.
	 * @return void
	 */
	public function report_mask( $form_key, $field_id, $check = 'validation' ): void {
		$picker = 'picker' === $check;

		// The two are reported apart: a field can have either check on, and one
		// warning a day must not swallow the other.
		$flag = self::MASK_NOTICE . md5( $form_key . '|' . $field_id . ( $picker ? '|picker' : '' ) );

		if ( get_transient( $flag ) ) {
			return;
		}

		set_transient( $flag, 1, DAY_IN_SECONDS );

		Send4_Logger::log(
			'warning',
			$picker
				? 'The country picker is off for this field: it has a Ninja Forms input mask, which would rewrite or refuse the number the picker sends. Set the field\'s Input Mask to "none" to use the picker.'
				: 'Phone validation is off for this field: it has a Ninja Forms input mask, which cannot hold a number with a country code. Set the field\'s Input Mask to "none" to let Send4 check numbers.',
			array(
				'form'  => $form_key,
				'field' => $field_id,
			)
		);
	}

	/**
	 * Build a submission from what ninja_forms_after_submission carries.
	 *
	 * Every field arrives with its settings flattened onto it next to its
	 * `value`, so the label, type and order come from the same copy of the
	 * form the visitor filled in, the one detect_forms() lists.
	 *
	 * @param mixed $data Ninja Forms' processed submission: `form_id`,
	 *                    `settings`, `fields` keyed by field id, and
	 *                    `actions.save.sub_id` when the Save action stored it.
	 * @return Send4_Submission|null
	 */
	public function capture( $data ): ?Send4_Submission {
		if ( ! is_array( $data ) || empty( $data['form_id'] ) || ! isset( $data['fields'] ) || ! is_array( $data['fields'] ) ) {
			return null;
		}

		$form_id = $this->form_id( $data['form_id'] );

		if ( '' === $form_id ) {
			return null;
		}

		// A submission from the builder's Preview is the site owner trying the
		// form, not a lead: Ninja Forms saves nothing for it, and texting the
		// number typed there would start a real conversation. Forminator's
		// adapter skips its preview for the same reason.
		if ( ! empty( $data['settings']['is_preview'] ) ) {
			return null;
		}

		$stored = array();

		foreach ( $data['fields'] as $id => $field ) {
			if ( is_array( $field ) ) {
				$stored[] = array(
					'id'       => isset( $field['id'] ) ? $field['id'] : $id,
					'settings' => $field,
				);
			}
		}

		$fields = array();

		foreach ( $this->sorted( $stored ) as $field ) {
			$described = $this->describe_field( $field['id'], $field['settings'] );

			if ( null === $described ) {
				continue;
			}

			$fields[] = Send4_Submission::field(
				$described['id'],
				$described['label'],
				$this->value_for( $described['type'], isset( $field['settings']['value'] ) ? $field['settings']['value'] : '' )
			);
		}

		$title = isset( $data['settings']['title'] ) && is_scalar( $data['settings']['title'] ) ? (string) $data['settings']['title'] : '';

		// Only the Save action records a submission. A form without one (or a
		// preview, which saves nothing) has no id, and the submission id is
		// made unique instead.
		$entry_id = isset( $data['actions']['save']['sub_id'] ) && is_scalar( $data['actions']['save']['sub_id'] ) ? (string) $data['actions']['save']['sub_id'] : null;

		return new Send4_Submission(
			$this->slug() . ':' . $form_id,
			$title,
			$fields,
			empty( $entry_id ) ? null : $entry_id
		);
	}

	/**
	 * The answer as it will reach Send4.
	 *
	 * A single checkbox posts 1 or 0. Unticked is sent as nothing rather than
	 * "0", as every other builder's checkbox is: the descriptor declares it a
	 * `boolean`, and a condition on it should not have to know which plugin
	 * drew it. A pick-list posts its option's value, a checkbox list or a
	 * multi-select a list of them, which Send4_Normalizer::flatten() joins.
	 *
	 * @param string $type  Field type.
	 * @param mixed  $value Submitted value.
	 * @return mixed
	 */
	private function value_for( $type, $value ) {
		if ( 'checkbox' === $type ) {
			return empty( $value ) ? '' : '1';
		}

		return $value;
	}

	/**
	 * One form, as detect_forms() lists it.
	 *
	 * @param array $row A row of nf3_forms: id, title, and the cached copy
	 *                   (copy_id, cache) from nf3_upgrades when it has one.
	 * @return array{key:string,id:string,title:string,fields:array}
	 */
	private function describe( array $row ): array {
		$id = isset( $row['id'] ) ? (string) $row['id'] : '';

		return array(
			'key'    => $this->slug() . ':' . $id,
			'id'     => $id,
			'title'  => isset( $row['title'] ) ? (string) $row['title'] : '',
			'fields' => $this->fields_for( $this->stored_fields( (int) $id, $row ) ),
		);
	}

	/**
	 * Mappable fields, in the order the form shows them.
	 *
	 * @param array<int,array{id:mixed,settings:array}> $stored Fields as stored.
	 * @return array<int,array{id:string,label:string,type:string,options:string[],masked?:bool}>
	 */
	private function fields_for( array $stored ): array {
		$fields = array();

		foreach ( $this->sorted( $stored ) as $field ) {
			$described = $this->describe_field( $field['id'], $field['settings'] );

			if ( null !== $described ) {
				$fields[] = $described;
			}
		}

		return $fields;
	}

	/**
	 * One field, or null when it is never sent.
	 *
	 * Keyed by the numeric field id, not the field key. Ids are unique across
	 * the site and never change; the key is editable in the builder ("Field
	 * Key"), and renaming it would silently break a saved mapping.
	 *
	 * @param mixed $id       Field id.
	 * @param array $settings Field settings.
	 * @return array{id:string,label:string,type:string,options:string[],masked?:bool}|null
	 */
	private function describe_field( $id, array $settings ): ?array {
		$id   = is_scalar( $id ) ? (string) $id : '';
		$type = isset( $settings['type'] ) && is_string( $settings['type'] ) ? $settings['type'] : '';

		if ( '' === $id || $this->ignored( $type ) ) {
			return null;
		}

		$described = array(
			'id'      => $id,
			'label'   => $this->label_for( $settings ),
			'type'    => $type,
			'options' => $this->choices_for( $type, $settings ),
		);

		// Set only when true, so every other field keeps the shape it had. The
		// mapping screen can read it to say why the phone checks are off.
		if ( $this->is_masked( $settings ) ) {
			$described['masked'] = true;
		}

		return $described;
	}

	/**
	 * The label, or the admin label when the field shows none.
	 *
	 * Tags stripped: a Ninja Forms label may carry basic formatting, and the
	 * label is what Send4_Normalizer slugs into the data key, so `<strong>`
	 * would end up in it.
	 *
	 * @param array $settings Field settings.
	 * @return string
	 */
	private function label_for( array $settings ): string {
		foreach ( array( 'label', 'admin_label' ) as $key ) {
			if ( isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ) {
				$label = trim( wp_strip_all_tags( (string) $settings[ $key ] ) );

				if ( '' !== $label ) {
					return $label;
				}
			}
		}

		return '';
	}

	/**
	 * The choices of a list field, as they will REACH Send4.
	 *
	 * ⚠️ The value, not the label. The browser posts the chosen option's
	 * `value`, NF_Abstracts_List::validate() refuses anything that is not one
	 * of them, and that value is what ninja_forms_after_submission carries.
	 * An option labelled "Installation" with value "install" arrives as
	 * "install". Image lists keep theirs under `image_options`.
	 *
	 * @param string $type     Field type.
	 * @param array  $settings Field settings.
	 * @return array<int,string>
	 */
	private function choices_for( $type, array $settings ): array {
		if ( in_array( $type, self::$dynamic_choice_types, true ) ) {
			return array();
		}

		$key = 'listimage' === $type ? 'image_options' : 'options';

		if ( empty( $settings[ $key ] ) || ! is_array( $settings[ $key ] ) ) {
			return array();
		}

		$options = array();

		foreach ( $settings[ $key ] as $option ) {
			if ( ! is_array( $option ) || ! isset( $option['value'] ) || ! is_scalar( $option['value'] ) ) {
				continue;
			}

			$value = trim( (string) $option['value'] );

			// '0' is a legitimate choice, so compare against the empty string.
			// An option with no value posts nothing, and is not a choice.
			if ( '' !== $value ) {
				$options[] = $value;
			}
		}

		return $options;
	}

	/**
	 * Is this field type one that is never sent?
	 *
	 * @param string $type Field type.
	 * @return bool
	 */
	private function ignored( $type ): bool {
		if ( null === $this->hidden_types ) {
			/**
			 * The field types Ninja Forms keeps off a stored submission. Its
			 * own field classes and its add-ons register their secrets here;
			 * whatever it will not store, Send4 does not send. Asked once per
			 * request: the field classes register on init, before any form is
			 * listed or submitted.
			 *
			 * @param string[] $types Field types.
			 */
			$hidden = apply_filters( 'nf_sub_hidden_field_types', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Ninja Forms' own filter, read here, not defined.

			$this->hidden_types = array_merge( self::$ignored_types, array_filter( (array) $hidden, 'is_string' ) );
		}

		return in_array( $type, $this->hidden_types, true );
	}

	/**
	 * The input mask a field is held to, or '' when it has none.
	 *
	 * The "US Phone" and "Date" masks are fixed patterns of digits and
	 * "Currency" formats an amount; `custom` is the pattern the owner typed,
	 * kept in `custom_mask`, and no mask at all while that is empty.
	 *
	 * @param array $settings Field settings.
	 * @return string
	 */
	private function mask_of( array $settings ): string {
		$mask = isset( $settings['mask'] ) && is_scalar( $settings['mask'] ) ? trim( (string) $settings['mask'] ) : '';

		if ( 'custom' !== $mask ) {
			return $mask;
		}

		return isset( $settings['custom_mask'] ) && is_scalar( $settings['custom_mask'] ) ? trim( (string) $settings['custom_mask'] ) : '';
	}

	/**
	 * Does an input mask hold this field to a pattern without a country code?
	 *
	 * The question validate() asks. None of the fixed masks lets a + in. A
	 * custom mask is letters, digits and literal characters, so one that
	 * starts with a literal + can carry a country code, and the check stays
	 * on for it. The picker asks the wider question: see field_is_masked().
	 *
	 * @param array $settings Field settings.
	 * @return bool
	 */
	private function is_masked( array $settings ): bool {
		$mask = $this->mask_of( $settings );

		return '' !== $mask && '+' !== $mask[0];
	}

	/**
	 * Fields in the order the form shows them: by their `order` setting, then
	 * by id.
	 *
	 * Both detect_forms() and capture() sort this way, whatever order their
	 * source lists the fields in. Send4_Normalizer::data_keys_for() numbers
	 * duplicate labels in list order, so the two lists must agree for the keys
	 * Send4 is told about to be the keys a submission carries.
	 *
	 * @param array<int,array{id:mixed,settings:array}> $fields Fields.
	 * @return array<int,array{id:mixed,settings:array}>
	 */
	private function sorted( array $fields ): array {
		usort(
			$fields,
			static function ( $a, $b ) {
				$order_a = isset( $a['settings']['order'] ) && is_numeric( $a['settings']['order'] ) ? (float) $a['settings']['order'] : 0.0;
				$order_b = isset( $b['settings']['order'] ) && is_numeric( $b['settings']['order'] ) ? (float) $b['settings']['order'] : 0.0;

				if ( $order_a !== $order_b ) {
					return $order_a < $order_b ? -1 : 1;
				}

				return (int) $a['id'] <=> (int) $b['id'];
			}
		);

		return $fields;
	}

	/**
	 * The form id without the instance suffix.
	 *
	 * A form shown twice on one page is rendered as `3` and `3_1`, and its
	 * second copy submits as `3_1`. Ninja Forms strips the suffix before it
	 * processes anything, but not from the `id` ninja_forms_submit_data sees.
	 *
	 * @param mixed $form_id Form id, maybe with a suffix.
	 * @return string '' when it is not a form id.
	 */
	private function form_id( $form_id ): string {
		if ( ! is_scalar( $form_id ) ) {
			return '';
		}

		$form_id = explode( '_', (string) $form_id, 2 )[0];

		return ctype_digit( $form_id ) ? $form_id : '';
	}

	/**
	 * One form's row, with its cached copy.
	 *
	 * @param int $form_id Form id.
	 * @return array|null
	 */
	private function form_row( $form_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ninja Forms' own tables.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT f.id, f.title, u.id AS copy_id, u.cache FROM %i AS f LEFT JOIN %i AS u ON u.id = f.id WHERE f.id = %d',
				$wpdb->prefix . 'nf3_forms',
				$wpdb->prefix . 'nf3_upgrades',
				$form_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * One field's stored settings, or null when the form has no such field.
	 *
	 * @param int    $form_id  Form id.
	 * @param string $field_id Field id.
	 * @return array|null
	 */
	private function stored_field( $form_id, $field_id ): ?array {
		$row = $this->form_row( $form_id );

		if ( null === $row ) {
			return null;
		}

		foreach ( $this->stored_fields( $form_id, $row ) as $field ) {
			if ( (string) $field['id'] === (string) $field_id ) {
				return $field['settings'];
			}
		}

		return null;
	}

	/**
	 * A form's fields, from its cached copy when it has one (see copy_of())
	 * and from the tables when it does not — the order
	 * NF_Abstracts_ModelFactory::get_fields() reads them in.
	 *
	 * The copy is not a convenience: right after an import the field rows hold
	 * no settings at all until a background process fills them in, which on a
	 * site whose loopback requests fail may be never, while the form renders
	 * and submits from the copy all along. The other way round, an edit made
	 * through Ninja Forms' Abilities API writes the tables and deletes the copy.
	 *
	 * @param int   $form_id Form id.
	 * @param array $row     The form's row, as form_row() and detect_forms() read it.
	 * @return array<int,array{id:mixed,settings:array}>
	 */
	private function stored_fields( $form_id, array $row ): array {
		$copy = $this->copy_of( $form_id, $row );

		if ( null !== $copy ) {
			$fields = array();

			foreach ( $copy['fields'] as $key => $field ) {
				if ( ! is_array( $field ) || ! isset( $field['settings'] ) || ! is_array( $field['settings'] ) ) {
					continue;
				}

				$fields[] = array(
					'id'       => isset( $field['id'] ) ? $field['id'] : $key,
					'settings' => $field['settings'],
				);
			}

			return $fields;
		}

		return $this->table_fields( $form_id );
	}

	/**
	 * The copy of a form that Ninja Forms renders and processes, or null when
	 * it has none that can be read.
	 *
	 * Looked for in the two places WPN_Helper::get_nf_cache() looks, in its
	 * order:
	 *
	 * - The form's row in nf3_upgrades.
	 * - ⚠️ Only when the form has no such row, the `nf_form_<id>` option. That
	 *   is where the copy was kept before the upgrades table, which
	 *   get_nf_cache() has read since 3.3.7, and a form that has not been
	 *   published since still has it there and nowhere else. Ninja Forms
	 *   renders and submits such a form from the option; skipping it listed
	 *   the form with no fields at all, so there was nothing to map its phone
	 *   to.
	 *
	 * A row whose copy cannot be read is not followed by the option: Ninja
	 * Forms goes to the tables then, and so does stored_fields().
	 *
	 * The option is read with get_option(), as Ninja Forms reads it, where the
	 * column goes through unserialize() below. WordPress itself decodes an
	 * option, and whatever can write one already owns the site.
	 *
	 * @param int   $form_id Form id.
	 * @param array $row     The form's row: copy_id is null without a row in nf3_upgrades.
	 * @return array|null
	 */
	private function copy_of( $form_id, array $row ): ?array {
		if ( isset( $row['copy_id'] ) ) {
			$copy = isset( $row['cache'] ) && is_string( $row['cache'] ) ? $this->unserialize( $row['cache'] ) : null;
		} else {
			$copy = get_option( 'nf_form_' . (int) $form_id );
		}

		return is_array( $copy ) && isset( $copy['fields'] ) && is_array( $copy['fields'] ) ? $copy : null;
	}

	/**
	 * A form's fields, from nf3_fields and nf3_field_meta.
	 *
	 * Every setting is a meta row, the list options serialized; label, key and
	 * type are columns too, and the columns win, as they do in
	 * NF_Abstracts_Model::get_settings().
	 *
	 * @param int $form_id Form id.
	 * @return array<int,array{id:mixed,settings:array}>
	 */
	private function table_fields( $form_id ): array {
		global $wpdb;

		$fields_table = $wpdb->prefix . 'nf3_fields';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ninja Forms' own tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, label, `key`, type FROM %i WHERE parent_id = %d', $fields_table, $form_id ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || array() === $rows ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ninja Forms' own tables.
		$meta = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT m.parent_id, m.`key`, m.value FROM %i AS m INNER JOIN %i AS f ON f.id = m.parent_id WHERE f.parent_id = %d',
				$wpdb->prefix . 'nf3_field_meta',
				$fields_table,
				$form_id
			),
			ARRAY_A
		);

		$settings = array();

		foreach ( is_array( $meta ) ? $meta : array() as $setting ) {
			$value = $setting['value'];

			if ( is_string( $value ) && is_serialized( $value ) ) {
				$value = $this->unserialize( $value );
			}

			$settings[ (string) $setting['parent_id'] ][ (string) $setting['key'] ] = $value;
		}

		$fields = array();

		foreach ( $rows as $row ) {
			$id     = (string) $row['id'];
			$stored = isset( $settings[ $id ] ) ? $settings[ $id ] : array();

			foreach ( array( 'label', 'key', 'type' ) as $column ) {
				if ( null !== $row[ $column ] && '' !== $row[ $column ] ) {
					$stored[ $column ] = $row[ $column ];
				}
			}

			$fields[] = array(
				'id'       => $id,
				'settings' => $stored,
			);
		}

		return $fields;
	}

	/**
	 * Unserialize a value Ninja Forms stored, refusing every class.
	 *
	 * The copy and the meta are written by the form builder, not by visitors,
	 * but nothing in them is ever an object, so none is allowed: what is
	 * unserialized here could otherwise run a class's __wakeup(). Ninja Forms
	 * reads them with the same restriction. A copy that will not unserialize
	 * (one whose string lengths a charset conversion broke, which Ninja Forms
	 * patches up before retrying) yields null, and the tables are read instead.
	 *
	 * @param string $value Serialized value.
	 * @return mixed|null
	 */
	private function unserialize( $value ) {
		if ( ! is_serialized( $value ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- allowed_classes is false; a broken copy falls back to the tables.
		$unserialized = @unserialize( $value, array( 'allowed_classes' => false ) );

		return false === $unserialized && 'b:0;' !== $value ? null : $unserialized;
	}
}
