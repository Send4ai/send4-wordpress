<?php
/**
 * Gravity Forms.
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hooks gform_after_submission, which runs once the entry has been saved, so
 * every submission carries an entry id and the idempotency key is stable.
 */
class Send4_Adapter_Gravityforms implements Send4_Form_Adapter, Send4_Validating_Adapter, Send4_Findable_Adapter, Send4_Truncating_Adapter {

	/**
	 * Whether the last detect_forms() stopped at the ceiling.
	 *
	 * @var bool
	 */
	private bool $truncated = false;

	/**
	 * Entry meta marking a lead held back until its payment goes through.
	 */
	const HELD_META = 'send4_held_for_payment';

	/**
	 * Field types that are never sent: those that carry no answer, and those
	 * that carry a secret or a payment. A card number (even the masked one
	 * Gravity Forms keeps) and a password have no place in a messaging flow.
	 * The payment add-ons bring card fields of their own: Stripe's
	 * `stripe_creditcard`, Square's `square_creditcard`, PayPal Checkout's
	 * `paypal` and Mollie's `mollie`. The honeypot is the spam trap Gravity
	 * Forms adds to the form itself.
	 *
	 * A Single Line Text field can be a password too: see is_password().
	 *
	 * @var string[]
	 */
	private static array $ignored_types = array(
		'html',
		'section',
		'page',
		'captcha',
		'submit',
		'honeypot',
		'creditcard',
		'stripe_creditcard',
		'square_creditcard',
		'paypal',
		'mollie',
		'password',
	);

	/**
	 * Transient that remembers a US-only phone field was already reported, so
	 * the warning lands in the log once a day rather than on every submission.
	 */
	const US_FORMAT_NOTICE = 'send4_gf_us_phone_';

	/**
	 * The same for a field with an input mask.
	 */
	const MASK_NOTICE = 'send4_gf_mask_';

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'gravityforms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'Gravity Forms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available(): bool {
		return class_exists( 'GFAPI' ) && class_exists( 'GFForms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function detect_forms(): array {
		$this->truncated = false;

		if ( ! $this->is_available() ) {
			return array();
		}

		// The ids first, then at most Send4_Adapters::detection_limit() whole
		// forms. GFAPI::get_forms() loads every active form with every field
		// on every Send4 screen and in the daily sync; it is these two calls
		// inside too, so this is the same work, only bounded. A mapped form
		// past the ceiling is looked up through find_form().
		$limit = Send4_Adapters::detection_limit();
		$ids   = (array) GFFormsModel::get_form_ids( true, false );
		$forms = array();

		$this->truncated = count( $ids ) > $limit;

		foreach ( array_slice( $ids, 0, $limit ) as $id ) {
			$form = GFAPI::get_form( $id );

			if ( is_array( $form ) && ! empty( $form['id'] ) ) {
				$forms[] = $this->describe( $form );
			}
		}

		return $forms;
	}

	/**
	 * {@inheritDoc}
	 */
	public function detection_truncated(): bool {
		return $this->truncated;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Only an active form, as detect_forms() lists only those: an inactive
	 * one cannot be submitted.
	 */
	public function find_form( $form_id ): ?array {
		$form_id = (string) $form_id;

		if ( ! $this->is_available() || ! ctype_digit( $form_id ) ) {
			return null;
		}

		$form = GFAPI::get_form( (int) $form_id );

		if ( ! is_array( $form ) || empty( $form['id'] ) || ( isset( $form['is_active'] ) && ! $form['is_active'] ) || ! empty( $form['is_trash'] ) ) {
			return null;
		}

		return $this->describe( $form );
	}

	/**
	 * One form, as detect_forms() lists it.
	 *
	 * @param array $form Gravity Forms form object.
	 * @return array{key:string,id:string,title:string,fields:array}
	 */
	private function describe( array $form ): array {
		return array(
			'key'    => $this->slug() . ':' . $form['id'],
			'id'     => (string) $form['id'],
			'title'  => isset( $form['title'] ) ? (string) $form['title'] : '',
			'fields' => $this->fields_for( $form ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks( callable $on_submit ): void {
		add_action(
			'gform_after_submission',
			function ( $entry, $form ) use ( $on_submit ) {
				if ( $this->hold_until_paid( $entry, $form ) ) {
					return;
				}

				$captured = $this->capture( $entry, $form );

				if ( $captured instanceof Send4_Submission ) {
					call_user_func( $on_submit, $captured );
				}
			},
			10,
			2
		);

		$on_paid = function ( $entry ) use ( $on_submit ) {
			$captured = $this->capture_paid( $entry );

			if ( $captured instanceof Send4_Submission ) {
				call_user_func( $on_submit, $captured );
			}
		};

		add_action( 'gform_post_payment_completed', $on_paid, 10, 1 );
		add_action( 'gform_post_subscription_started', $on_paid, 10, 1 );
	}

	/**
	 * Hold back a lead whose payment has not gone through yet.
	 *
	 * A form with a PayPal Standard, PayPal Checkout or Stripe Checkout feed
	 * saves its entry as Processing (Pending for some gateways) and sends the
	 * visitor off to pay; gform_after_submission fires right then. Delivered
	 * there, a visitor who abandoned the payment page was followed up as if
	 * they had ordered. The entry is marked instead, and capture_paid() sends
	 * it when Gravity Forms reports the payment complete or the subscription
	 * started — the same wait the Forminator adapter makes for Stripe
	 * Checkout.
	 *
	 * Only for a form Send4 is set up for, and only when the mark can be
	 * written: a lead is never held where nothing would release it.
	 *
	 * @param mixed $entry The entry.
	 * @param mixed $form  The form.
	 * @return bool True when the lead was held.
	 */
	private function hold_until_paid( $entry, $form ): bool {
		if ( ! is_array( $entry ) || empty( $entry['id'] ) || ! is_array( $form ) || empty( $form['id'] ) ) {
			return false;
		}

		$status = isset( $entry['payment_status'] ) && is_scalar( $entry['payment_status'] ) ? (string) $entry['payment_status'] : '';

		if ( ! in_array( $status, array( 'Processing', 'Pending' ), true ) || ! function_exists( 'gform_update_meta' ) ) {
			return false;
		}

		if ( ! Send4_Settings::form_is_active( $this->slug() . ':' . $form['id'] ) ) {
			return false;
		}

		gform_update_meta( (int) $entry['id'], self::HELD_META, '1' );

		return true;
	}

	/**
	 * A held lead, once its payment has gone through.
	 *
	 * Only an entry hold_until_paid() marked. A card payment taken on the
	 * spot completes while the entry is being saved, before
	 * gform_after_submission, and that lead is sent from there: answering
	 * this hook for it too would send it twice.
	 *
	 * @param mixed $entry The entry Gravity Forms passes the hook.
	 * @return Send4_Submission|null
	 */
	public function capture_paid( $entry ): ?Send4_Submission {
		if ( ! is_array( $entry ) || empty( $entry['id'] ) || empty( $entry['form_id'] ) || ! function_exists( 'gform_get_meta' ) ) {
			return null;
		}

		if ( ! gform_get_meta( (int) $entry['id'], self::HELD_META ) ) {
			return null;
		}

		if ( function_exists( 'gform_delete_meta' ) ) {
			gform_delete_meta( (int) $entry['id'], self::HELD_META );
		}

		$form = GFAPI::get_form( (int) $entry['form_id'] );

		return is_array( $form ) ? $this->capture( $entry, $form ) : null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * The gform_field_validation filter runs per field during validation, before the entry
	 * exists. Unlike the other three this is not an earlier stage of the hook
	 * capture uses — gform_after_submission fires only once an entry is saved
	 * — but the outcome is the same: a refused submission saves no entry, so
	 * that hook never fires. Gravity Forms skips the filter for a field hidden
	 * by conditional logic, which is right: a hidden field is empty, and empty
	 * is accepted anyway.
	 *
	 * @see https://docs.gravityforms.com/gform_field_validation/
	 */
	public function register_validation( Send4_Phone_Guard $guard ): void {
		add_filter(
			'gform_field_validation',
			function ( $result, $value, $form, $field ) use ( $guard ) {
				return $this->validate( $guard, $result, $value, $form, $field );
			},
			20,
			4
		);
	}

	/**
	 * Refuse the mapped phone field when it cannot be texted.
	 *
	 * @param Send4_Phone_Guard $guard  The phone guard.
	 * @param array             $result array{is_valid:bool,message:string}.
	 * @param mixed             $value  The submitted value.
	 * @param array             $form   The form definition.
	 * @param mixed             $field  GF_Field, or an array in older releases.
	 * @return array
	 */
	public function validate( Send4_Phone_Guard $guard, $result, $value, $form, $field ) {
		if ( ! is_array( $result ) || ! is_array( $form ) || empty( $form['id'] ) ) {
			return $result;
		}

		// Already refused by Gravity Forms itself: one message per field.
		if ( isset( $result['is_valid'] ) && ! $result['is_valid'] ) {
			return $result;
		}

		$form_key = $this->slug() . ':' . $form['id'];
		$field_id = $guard->field_id( $form_key );

		// The filter only ever runs for fields the form has, so a mapping that
		// points at a deleted field simply never matches — failing open.
		if ( '' === $field_id || (string) $this->read( $field, 'id' ) !== $field_id ) {
			return $result;
		}

		// Gravity Forms' "standard" phone format accepts only (###) ###-####,
		// and Send4 accepts only numbers with a country code, so with both on
		// no number could ever pass and the form would refuse every visitor.
		// Gravity Forms' own format wins — the owner chose it on the field —
		// and the log says why Send4's check is not running.
		if ( $this->is_us_only( $field ) ) {
			$this->report_us_format( $form_key, $field_id );

			return $result;
		}

		// The same deadlock from a Single Line Text field with an Input Mask
		// that cannot begin with +: the mask drops the country code as it is
		// typed, and Send4 would then refuse every number.
		$mask = $this->mask_of( $field );

		if ( '' !== $mask && '+' !== $mask[0] ) {
			$this->report_mask( $form_key, $field_id );

			return $result;
		}

		$message = $guard->reject( $form_key, $value );

		if ( '' === $message ) {
			return $result;
		}

		return array(
			'is_valid' => false,
			'message'  => $message,
		);
	}

	/**
	 * Does Gravity Forms hold this field to its "standard" phone format?
	 *
	 * That format, the one a new phone field starts with, accepts
	 * (###) ###-#### and nothing else. A number with a country code can never
	 * pass it, so neither of Send4's phone checks can run beside it: validate()
	 * above stands aside, and Send4_Phone_Field attaches no picker.
	 *
	 * @param mixed $field GF_Field, or an array in older releases.
	 * @return bool
	 */
	private function is_us_only( $field ): bool {
		return 'standard' === (string) $this->read( $field, 'phoneFormat' );
	}

	/**
	 * The same question of one of a form's fields, by id.
	 *
	 * @param array  $form     The form definition.
	 * @param string $field_id Field id.
	 * @return bool False as well when the form has no such field.
	 */
	public function field_is_us_only( array $form, $field_id ) {
		if ( '' === (string) $field_id || empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return false;
		}

		foreach ( $form['fields'] as $field ) {
			if ( (string) $this->read( $field, 'id' ) === (string) $field_id ) {
				return $this->is_us_only( $field );
			}
		}

		return false;
	}

	/**
	 * Say, once a day per field, that one of the phone checks is off for it.
	 *
	 * @param string $form_key Form key.
	 * @param string $field_id Field id.
	 * @param string $check    `validation`, or `picker` for the country picker.
	 * @return void
	 */
	public function report_us_format( $form_key, $field_id, $check = 'validation' ): void {
		$picker = 'picker' === $check;

		// The two are reported apart: a field can have either check on, and one
		// warning a day must not swallow the other.
		$flag = self::US_FORMAT_NOTICE . md5( $form_key . '|' . $field_id . ( $picker ? '|picker' : '' ) );

		if ( get_transient( $flag ) ) {
			return;
		}

		set_transient( $flag, 1, DAY_IN_SECONDS );

		Send4_Logger::log(
			'warning',
			$picker
				? 'The country picker is off for this field: its Gravity Forms phone format is "standard", which only accepts US numbers written (###) ###-#### and would refuse the number the picker sends. Switch the field to "international" to use the picker.'
				: 'Phone validation is off for this field: its Gravity Forms phone format is "standard", which only accepts US numbers without a country code. Switch the field to "international" to let Send4 check numbers.',
			array(
				'form'  => $form_key,
				'field' => $field_id,
			)
		);
	}

	/**
	 * The input mask Gravity Forms holds this field to, or '' for none.
	 *
	 * A Single Line Text field's "Input Mask" setting: `inputMask` switches it
	 * on and `inputMaskValue` is the pattern, where 9, a and * stand for what
	 * may be typed and every other character is a literal. Gravity Forms
	 * applies none to a field shown as a password input.
	 *
	 * @param mixed $field GF_Field, or an array in older releases.
	 * @return string
	 */
	private function mask_of( $field ): string {
		$mask = $this->read( $field, 'inputMaskValue' );

		if ( empty( $this->read( $field, 'inputMask' ) ) || ! is_scalar( $mask ) || ! empty( $this->read( $field, 'enablePasswordInput' ) ) ) {
			return '';
		}

		return trim( (string) $mask );
	}

	/**
	 * Does one of a form's fields, by id, have an input mask?
	 *
	 * @param array  $form     The form definition.
	 * @param string $field_id Field id.
	 * @return bool False as well when the form has no such field.
	 */
	public function field_is_masked( array $form, $field_id ): bool {
		if ( '' === (string) $field_id || empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return false;
		}

		foreach ( $form['fields'] as $field ) {
			if ( (string) $this->read( $field, 'id' ) === (string) $field_id ) {
				return '' !== $this->mask_of( $field );
			}
		}

		return false;
	}

	/**
	 * Say, once a day per field, that one of the phone checks is off for it
	 * because of its input mask.
	 *
	 * @param string $form_key Form key.
	 * @param string $field_id Field id.
	 * @param string $check    `validation`, or `picker` for the country picker.
	 * @return void
	 */
	public function report_mask( $form_key, $field_id, $check = 'validation' ): void {
		$picker = 'picker' === $check;
		$flag   = self::MASK_NOTICE . md5( $form_key . '|' . $field_id . ( $picker ? '|picker' : '' ) );

		if ( get_transient( $flag ) ) {
			return;
		}

		set_transient( $flag, 1, DAY_IN_SECONDS );

		Send4_Logger::log(
			'warning',
			$picker
				? 'The country picker is off for this field: it has a Gravity Forms Input Mask, which would rewrite or refuse the number the picker sends. Turn the field\'s Input Mask off to use the picker.'
				: 'Phone validation is off for this field: its Gravity Forms Input Mask does not begin with +, so it cannot hold a country code and every number would be refused. Turn the field\'s Input Mask off to let Send4 check numbers.',
			array(
				'form'  => $form_key,
				'field' => $field_id,
			)
		);
	}

	/**
	 * Build a submission from a Gravity Forms entry.
	 *
	 * @param array $entry The saved entry.
	 * @param array $form  The form definition.
	 * @return Send4_Submission|null
	 */
	public function capture( $entry, $form ): ?Send4_Submission {
		if ( ! is_array( $entry ) || ! is_array( $form ) || empty( $form['id'] ) ) {
			return null;
		}

		// Gravity Forms is the only one of the four that still fires its hook
		// for an entry the spam filter rejected. Texting that person would be
		// the worst possible outcome, so the guard lives here rather than in
		// shared code where it would read as paranoia.
		if ( isset( $entry['status'] ) && 'spam' === $entry['status'] ) {
			return null;
		}

		$fields = array();

		foreach ( $this->fields_for( $form ) as $field ) {
			$fields[] = Send4_Submission::field(
				$field['id'],
				$field['label'],
				$this->value_for( $entry, $field )
			);
		}

		return new Send4_Submission(
			$this->slug() . ':' . $form['id'],
			isset( $form['title'] ) ? (string) $form['title'] : '',
			$fields,
			empty( $entry['id'] ) ? null : (string) $entry['id']
		);
	}

	/**
	 * Read one field's value out of the entry.
	 *
	 * Gravity Forms stores some fields under sub-input keys like "1.3" and
	 * others under the field id, and which one depends on the field type rather
	 * than on whether the field declares inputs:
	 *
	 * - name, address: one sub-input per part, stitched back with a space.
	 * - checkbox: one sub-input per ticked choice, joined with ", " — the
	 *   separator Send4_Normalizer::flatten() gives every other plugin's
	 *   multi-value field. A space made "New York Boston" ambiguous.
	 * - consent: X.1 is the tick ("1"), X.2 the agreement text and X.3 its
	 *   revision id. Only the tick is the answer, which is what the `boolean`
	 *   the descriptor declares for it expects.
	 * - time, and date in its field or dropdown styles: declare inputs, but the
	 *   combined value lives under the field id. Hence the fallback to it
	 *   whenever the sub-inputs come back empty.
	 * - multiselect: a JSON array string, decoded and joined like a checkbox.
	 * - list: a serialized PHP array. Sent as stored. Visitor data is never
	 *   unserialized here — that is an object-injection hole for the sake of
	 *   formatting — so a List field arrives in Send4 as Gravity Forms keeps it.
	 *
	 * @see https://docs.gravityforms.com/entry-object/
	 *
	 * @param array $entry Entry.
	 * @param array $field Field descriptor produced by fields_for().
	 * @return string
	 */
	private function value_for( array $entry, array $field ) {
		$type = isset( $field['input_type'] ) && '' !== $field['input_type'] ? $field['input_type'] : $field['type'];

		if ( 'consent' === $type ) {
			$tick = $field['id'] . '.1';

			return isset( $entry[ $tick ] ) ? trim( (string) $entry[ $tick ] ) : '';
		}

		$stitched = '';

		if ( ! empty( $field['inputs'] ) ) {
			$parts = array();

			foreach ( $field['inputs'] as $input_id ) {
				$value = isset( $entry[ $input_id ] ) ? trim( (string) $entry[ $input_id ] ) : '';

				if ( '' !== $value ) {
					$parts[] = $value;
				}
			}

			$stitched = implode( 'checkbox' === $type ? ', ' : ' ', $parts );
		}

		if ( '' !== $stitched ) {
			return $stitched;
		}

		$value = isset( $entry[ $field['id'] ] ) ? (string) $entry[ $field['id'] ] : '';

		if ( 'multiselect' === $type ) {
			return $this->multiselect_value( $value );
		}

		return $value;
	}

	/**
	 * A multiselect's stored JSON array, as a comma-separated string.
	 *
	 * Gravity Forms 2.5 and later store `["a","b"]`; earlier releases stored
	 * "a,b". Anything that does not decode to a list of scalars is passed on
	 * untouched rather than guessed at.
	 *
	 * @param string $value Stored value.
	 * @return string
	 */
	private function multiselect_value( $value ) {
		if ( '' === $value || '[' !== $value[0] ) {
			return $value;
		}

		$decoded = json_decode( $value, true );

		if ( ! is_array( $decoded ) ) {
			return $value;
		}

		foreach ( $decoded as $item ) {
			if ( ! is_scalar( $item ) ) {
				return $value;
			}
		}

		return Send4_Normalizer::flatten( array_values( $decoded ) );
	}

	/**
	 * Is this a Single Line Text field drawn as a password box?
	 *
	 * "Enable Password Input" on a Single Line Text field renders it as
	 * <input type="password"> and keeps the type `text`, so the type list
	 * above does not catch it. What the visitor typed there is a password,
	 * and it is neither shown on the mapping screen nor sent.
	 *
	 * @param mixed $field GF_Field, or an array in older releases.
	 * @return bool
	 */
	private function is_password( $field ): bool {
		return ! empty( $this->read( $field, 'enablePasswordInput' ) );
	}

	/**
	 * Describe the form's fields, flattening GF_Field objects into arrays.
	 *
	 * @param array $form Form definition.
	 * @return array<int,array{id:string,label:string,type:string,input_type:string,inputs:string[],options:string[],us_only?:bool}>
	 */
	private function fields_for( array $form ) {
		if ( empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return array();
		}

		$fields = array();

		foreach ( $form['fields'] as $field ) {
			$id    = $this->read( $field, 'id' );
			$type  = (string) $this->read( $field, 'type' );
			$label = (string) $this->read( $field, 'label' );

			if ( '' === (string) $id || in_array( $type, self::$ignored_types, true ) || $this->is_password( $field ) ) {
				continue;
			}

			$inputs    = $this->read( $field, 'inputs' );
			$input_ids = array();

			if ( is_array( $inputs ) ) {
				foreach ( $inputs as $input ) {
					$input_id = $this->read( $input, 'id' );

					if ( '' !== (string) $input_id ) {
						$input_ids[] = (string) $input_id;
					}
				}
			}

			$described = array(
				'id'         => (string) $id,
				'label'      => $label,
				'type'       => $type,
				// What the field really is when it wraps another: a Product
				// or Post Custom Field drawn as a checkbox stores its value the
				// way a checkbox does. GF_Field::get_input_type() reads the same.
				'input_type' => (string) $this->read( $field, 'inputType' ),
				'inputs'     => $input_ids,
				'options'    => $this->choices_for( $field ),
			);

			// Set only when true, so every other field keeps the shape it had.
			// The mapping screen reads it to say why the phone checks are off.
			if ( $this->is_us_only( $field ) ) {
				$described['us_only'] = true;
			}

			$fields[] = $described;
		}

		return $fields;
	}

	/**
	 * Read a property from a GF_Field object or a plain array.
	 *
	 * @param mixed  $field Field.
	 * @param string $key   Property.
	 * @return mixed
	 */
	private function read( $field, $key ) {
		if ( is_array( $field ) ) {
			return isset( $field[ $key ] ) ? $field[ $key ] : '';
		}

		if ( is_object( $field ) && isset( $field->{$key} ) ) {
			return $field->{$key};
		}

		return '';
	}

	/**
	 * The values of a pick-list field's choices, so Send4's conditional card can
	 * offer them. Gravity Forms stores them on the field as
	 * `choices => [['text' => …, 'value' => …]]`, on an object or an array.
	 *
	 * @param mixed $field Field.
	 * @return array<int,string>
	 */
	private function choices_for( $field ) {
		$choices = $this->read( $field, 'choices' );

		if ( ! is_array( $choices ) ) {
			return array();
		}

		$options = array();

		foreach ( $choices as $choice ) {
			// GF submits the value when one is set, and the text otherwise.
			$value = (string) $this->read( $choice, 'value' );

			if ( '' === $value ) {
				$value = (string) $this->read( $choice, 'text' );
			}

			if ( '' !== $value ) {
				$options[] = $value;
			}
		}

		return $options;
	}
}
