<?php
/**
 * WPForms (Lite and Pro).
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hooks wpforms_process_complete, which runs after validation and after the
 * entry (Pro) has been stored.
 */
class Send4_Adapter_Wpforms implements Send4_Form_Adapter, Send4_Validating_Adapter, Send4_Findable_Adapter {

	/**
	 * Field types that are never sent, in either direction: detect_forms() and
	 * capture() both skip them, so the declared keys and the payload agree.
	 *
	 * Three kinds:
	 *
	 * - Carry no answer: layout, markup and navigation. `layout`, `repeater`
	 *   and `internal-information` are WPForms Pro containers and builder-only
	 *   notes — declared on the form, never holding a value of their own, so
	 *   declaring them offered Send4 variables no submission ever fills. A
	 *   repeater's or layout's children are fields in their own right.
	 * - Secrets: `password` (Pro) carries the visitor's cleartext password.
	 *   It must never leave the site, let alone reach a messaging flow.
	 * - Payment cards: the card fields of Stripe, Square and Authorize.Net.
	 *   Whatever part of a card they record, it is cardholder data with no
	 *   place in an SMS flow.
	 *
	 * @var string[]
	 */
	private static array $ignored_types = array(
		'divider',
		'html',
		'pagebreak',
		'captcha',
		'entry-preview',
		'content',
		'layout',
		'repeater',
		'internal-information',
		'password',
		'credit-card',
		'stripe-credit-card',
		'square',
		'authorize_net',
	);

	/**
	 * The raw submitted fields of each form being processed, keyed by form id,
	 * held between wpforms_process_before and wpforms_process_initial_errors.
	 *
	 * Keyed by form id rather than a single slot, so two forms on one page
	 * cannot hand each other their answers.
	 *
	 * @var array<string,array>
	 */
	private array $entries = array();

	/**
	 * Phone checks put off until WPForms Pro has decided whether the field
	 * was shown, keyed by form id: form key, field id and the raw value.
	 *
	 * @var array<string,array{0:string,1:string,2:mixed}>
	 */
	private array $deferred = array();

	/**
	 * Transient that remembers a masked phone field was already reported, so
	 * the warning lands in the log once a day rather than on every submission.
	 */
	const MASK_NOTICE = 'send4_wpf_mask_';

	/**
	 * Transient that remembers a US-format phone field was already reported.
	 */
	const US_FORMAT_NOTICE = 'send4_wpf_us_phone_';

	/**
	 * The post statuses a form has while it exists: WPForms publishes a form
	 * when it is saved, and a draft is one that was imported or set aside.
	 * Trashed forms are not forms, in the list or when looked up by id.
	 *
	 * @var string[]
	 */
	private static array $listed_statuses = array( 'publish', 'draft' );

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'wpforms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'WPForms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available(): bool {
		return function_exists( 'wpforms' ) || class_exists( 'WPForms\WPForms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function detect_forms(): array {
		if ( ! $this->is_available() || ! function_exists( 'wpforms_decode' ) ) {
			return array();
		}

		// Read the posts directly rather than going through wpforms()->form.
		// That property is an internal that has come and gone across versions
		// and is not populated in every context — under WP-CLI it is null — so
		// depending on it left a site's forms simply invisible. The post id is
		// the form id either way: it is what $form_data['id'] carries in
		// wpforms_process_complete.
		//
		// A page at a time, up to Send4_Adapters::detection_limit(). This was
		// one query for 100 forms, and because the list is by title, adding a
		// form could push an existing one off the end of it. The id breaks
		// ties: forms that share a title (every "Contact us" copy) have no
		// order of their own, and could change places between two pages.
		$forms = array();
		$limit = Send4_Adapters::detection_limit();

		for ( $offset = 0; $offset < $limit; $offset += Send4_Adapters::DETECTION_PAGE ) {
			$posts = get_posts(
				array(
					'post_type'        => 'wpforms',
					'post_status'      => self::$listed_statuses,
					'posts_per_page'   => min( Send4_Adapters::DETECTION_PAGE, $limit - $offset ),
					'offset'           => $offset,
					'orderby'          => array(
						'title' => 'ASC',
						'ID'    => 'ASC',
					),
					'suppress_filters' => false,
				)
			);

			foreach ( $posts as $post ) {
				$forms[] = $this->describe( $post );
			}

			if ( count( $posts ) < Send4_Adapters::DETECTION_PAGE ) {
				break;
			}
		}

		return $forms;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Held to the post type and statuses the list above is built from, so a
	 * trashed form, or another post type's id, is not a form here either.
	 */
	public function find_form( $form_id ): ?array {
		$form_id = (string) $form_id;

		if ( ! $this->is_available() || ! function_exists( 'wpforms_decode' ) || ! ctype_digit( $form_id ) ) {
			return null;
		}

		$post = get_post( (int) $form_id );

		if ( ! $post instanceof WP_Post || 'wpforms' !== $post->post_type || ! in_array( $post->post_status, self::$listed_statuses, true ) ) {
			return null;
		}

		return $this->describe( $post );
	}

	/**
	 * One form, as detect_forms() lists it.
	 *
	 * @param WP_Post $post The form's post.
	 * @return array{key:string,id:string,title:string,fields:array}
	 */
	private function describe( $post ): array {
		$form_data = function_exists( 'wpforms_decode' ) ? wpforms_decode( $post->post_content ) : null;
		$form_data = is_array( $form_data ) ? $form_data : array();

		return array(
			'key'    => $this->slug() . ':' . $post->ID,
			'id'     => (string) $post->ID,
			'title'  => $post->post_title,
			'fields' => $this->fields_from_form_data( $form_data ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks( callable $on_submit ): void {
		add_action(
			'wpforms_process_complete',
			function ( $fields, $entry, $form_data, $entry_id = 0 ) use ( $on_submit ) {
				unset( $entry );

				$captured = $this->capture( $fields, $form_data, $entry_id );

				if ( $captured instanceof Send4_Submission ) {
					call_user_func( $on_submit, $captured );
				}
			},
			10,
			4
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Two hooks, because the filter that can stop processing does not carry the
	 * entry: wpforms_process_before hands over the raw fields, and
	 * wpforms_process_initial_errors takes an error. WPForms then returns
	 * before it saves an entry or fires wpforms_process_complete, so capture
	 * never runs. Taking the entry from a hook argument, rather than reading
	 * $_POST['wpforms'], is also what keeps this class out of the nonce sniff.
	 */
	public function register_validation( Send4_Phone_Guard $guard ): void {
		add_action(
			'wpforms_process_before',
			function ( $entry, $form_data ) {
				$this->remember_entry( $entry, $form_data );
			},
			10,
			2
		);

		add_filter(
			'wpforms_process_initial_errors',
			function ( $errors, $form_data ) use ( $guard ) {
				return $this->validate( $guard, $errors, $form_data );
			},
			20,
			2
		);

		// After WPForms Pro's own visibility pass, which runs at 5.
		add_action(
			'wpforms_process_format_after',
			function ( $form_data ) use ( $guard ) {
				$this->validate_deferred( $guard, $form_data );
			},
			20
		);
	}

	/**
	 * Hold on to a submission's raw fields until the errors filter runs.
	 *
	 * @param array $entry     The raw entry WPForms is processing.
	 * @param array $form_data The form definition.
	 * @return void
	 */
	public function remember_entry( $entry, $form_data ): void {
		if ( ! is_array( $form_data ) || empty( $form_data['id'] ) ) {
			return;
		}

		$this->entries[ (string) $form_data['id'] ] = is_array( $entry ) && isset( $entry['fields'] ) && is_array( $entry['fields'] ) ? $entry['fields'] : array();
	}

	/**
	 * Add an error to the mapped phone field when it cannot be texted.
	 *
	 * @param Send4_Phone_Guard $guard     The phone guard.
	 * @param array             $errors    WPForms' errors, keyed by form id then field id.
	 * @param array             $form_data The form definition.
	 * @return array
	 */
	public function validate( Send4_Phone_Guard $guard, $errors, $form_data ) {
		if ( ! is_array( $errors ) || ! is_array( $form_data ) || empty( $form_data['id'] ) ) {
			return $errors;
		}

		$form_id  = (string) $form_data['id'];
		$form_key = $this->slug() . ':' . $form_id;
		$field_id = $guard->field_id( $form_key );

		if ( '' === $field_id || ! isset( $this->entries[ $form_id ] ) ) {
			return $errors;
		}

		$fields = $this->entries[ $form_id ];

		unset( $this->entries[ $form_id ] );

		// Fail open. An error on a field id the form no longer defines renders
		// nowhere, and the visitor would face a form that refuses to send with
		// nothing on screen to say why.
		if ( empty( $form_data['fields'] ) || ! is_array( $form_data['fields'] ) || ! isset( $form_data['fields'][ $field_id ] ) ) {
			return $errors;
		}

		if ( ! empty( $errors[ $form_id ][ $field_id ] ) ) {
			return $errors;
		}

		// An input mask that cannot begin with + keeps the country code out of
		// the field as it is typed, and Send4 accepts only numbers that have
		// one: with both on no number could pass, and the form would refuse
		// every visitor over a field they cannot fix. The owner chose the mask
		// on the field, so it wins, as it does for Fluent Forms and Ninja
		// Forms, and the log says why Send4 is not checking.
		if ( $this->mask_refuses_plus( $this->field_mask( $form_data, $field_id ) ) ) {
			$this->report_mask( $form_key, $field_id );

			return $errors;
		}

		// The same deadlock from WPForms Pro's Phone field in its US format,
		// which takes ten digits and nothing else: no country code can get in.
		if ( 'us' === $this->phone_format( $form_data, $field_id ) ) {
			$this->report_us_format( $form_key, $field_id );

			return $errors;
		}

		$value = isset( $fields[ $field_id ] ) ? $fields[ $field_id ] : '';

		// A field with conditional logic (WPForms Pro) may be hidden. Pro
		// cannot tell yet: it removes every error on such a field from this
		// filter and decides which fields were shown only after formatting,
		// in wpforms_process_format_after. An error added here, after Pro's
		// pass, stayed on a field the visitor had hidden, with no way to fix
		// it and no lead. So the check waits for that decision.
		if ( $this->has_conditional_logic( $form_data, $field_id ) ) {
			$this->deferred[ $form_id ] = array( $form_key, $field_id, $value );

			return $errors;
		}

		$message = $guard->reject( $form_key, $value );

		if ( '' !== $message ) {
			$errors[ $form_id ][ $field_id ] = $message;
		}

		return $errors;
	}

	/**
	 * Does WPForms Pro show or hide this field by conditional logic?
	 *
	 * Pro lists such fields in `conditional_fields` when it prepares a form
	 * for processing.
	 *
	 * @param array  $form_data The form definition.
	 * @param string $field_id  Field id.
	 * @return bool
	 */
	private function has_conditional_logic( array $form_data, $field_id ): bool {
		if ( empty( $form_data['conditional_fields'] ) || ! is_array( $form_data['conditional_fields'] ) ) {
			return false;
		}

		return in_array( (string) $field_id, array_map( 'strval', $form_data['conditional_fields'] ), true );
	}

	/**
	 * The phone check for a field with conditional logic, once WPForms Pro
	 * has worked out whether it was shown.
	 *
	 * Pro records that as `visible` on the formatted field and empties a
	 * hidden field's value. An error put on WPForms_Process::$errors here
	 * stops the submission at WPForms' last error check, on the field, like
	 * a required field Pro found visible.
	 *
	 * @param Send4_Phone_Guard $guard     The phone guard.
	 * @param mixed             $form_data The form definition.
	 * @return void
	 */
	public function validate_deferred( Send4_Phone_Guard $guard, $form_data ): void {
		if ( ! is_array( $form_data ) || empty( $form_data['id'] ) ) {
			return;
		}

		$form_id = (string) $form_data['id'];

		if ( ! isset( $this->deferred[ $form_id ] ) ) {
			return;
		}

		list( $form_key, $field_id, $value ) = $this->deferred[ $form_id ];
		unset( $this->deferred[ $form_id ] );

		$process = function_exists( 'wpforms' ) && is_callable( array( wpforms(), 'obj' ) ) ? wpforms()->obj( 'process' ) : null;

		// Fail open: without the processor there is nowhere to put an error.
		if ( ! $process instanceof WPForms_Process ) {
			return;
		}

		$field = isset( $process->fields[ $field_id ] ) && is_array( $process->fields[ $field_id ] ) ? $process->fields[ $field_id ] : null;

		if ( null === $field || ( isset( $field['visible'] ) && ! $field['visible'] ) ) {
			return;
		}

		if ( ! empty( $process->errors[ $form_id ][ $field_id ] ) ) {
			return;
		}

		$message = $guard->reject( $form_key, $value );

		if ( '' !== $message ) {
			$process->errors[ $form_id ][ $field_id ] = $message;
		}
	}

	/**
	 * The input mask on one of a form's fields, or '' when it has none.
	 *
	 * WPForms Lite has no Phone field, so a Lite site collects numbers in a
	 * Single Line Text field, and that field's Advanced tab offers an Input
	 * Mask: stored as `input_mask`, drawn with the Inputmask library.
	 *
	 * @param mixed  $form_data The form definition.
	 * @param string $field_id  Field id.
	 * @return string
	 */
	public function field_mask( $form_data, $field_id ): string {
		if ( ! is_array( $form_data ) || empty( $form_data['fields'] ) || ! is_array( $form_data['fields'] ) ) {
			return '';
		}

		$field = isset( $form_data['fields'][ $field_id ] ) ? $form_data['fields'][ $field_id ] : null;

		if ( ! is_array( $field ) || ! isset( $field['input_mask'] ) || ! is_scalar( $field['input_mask'] ) ) {
			return '';
		}

		return trim( (string) $field['input_mask'] );
	}

	/**
	 * The Format of a WPForms Pro Phone field, or '' for any other field.
	 *
	 * `smart` (the default) draws WPForms' own country picker, `us` holds the
	 * field to (###) ###-####, ten digits and no country code, and
	 * `international` takes a number as typed.
	 *
	 * @param mixed  $form_data The form definition.
	 * @param string $field_id  Field id.
	 * @return string
	 */
	public function phone_format( $form_data, $field_id ): string {
		if ( ! is_array( $form_data ) || empty( $form_data['fields'] ) || ! is_array( $form_data['fields'] ) ) {
			return '';
		}

		$field = isset( $form_data['fields'][ $field_id ] ) ? $form_data['fields'][ $field_id ] : null;

		return $this->format_of( $field );
	}

	/**
	 * The same, of a field definition.
	 *
	 * @param mixed $field Field definition.
	 * @return string
	 */
	private function format_of( $field ): string {
		if ( ! is_array( $field ) || ! isset( $field['type'], $field['format'] ) || 'phone' !== $field['type'] || ! is_scalar( $field['format'] ) ) {
			return '';
		}

		return (string) $field['format'];
	}

	/**
	 * Say, once a day per field, that a phone check is off for a Phone field
	 * in the US format.
	 *
	 * @param string $form_key Form key.
	 * @param string $field_id Field id.
	 * @param string $check    `validation`, or `picker` for the country picker.
	 * @return void
	 */
	public function report_us_format( $form_key, $field_id, $check = 'validation' ): void {
		$picker = 'picker' === $check;
		$flag   = self::US_FORMAT_NOTICE . md5( $form_key . '|' . $field_id . ( $picker ? '|picker' : '' ) );

		if ( get_transient( $flag ) ) {
			return;
		}

		set_transient( $flag, 1, DAY_IN_SECONDS );

		Send4_Logger::log(
			'warning',
			$picker
				? 'The country picker is off for this field: its WPForms phone format is "US", which only accepts US numbers written (###) ###-#### and would refuse the number the picker sends. Set the field\'s Format to Smart or International to use the picker.'
				: 'Phone validation is off for this field: its WPForms phone format is "US", which only accepts US numbers without a country code. Set the field\'s Format to Smart or International to let Send4 check numbers.',
			array(
				'form'  => $form_key,
				'field' => $field_id,
			)
		);
	}

	/**
	 * Does this mask keep a country code out of the field?
	 *
	 * In an Inputmask pattern 9, a and * stand for what may be typed and any
	 * other character is a literal the library puts in itself, so a pattern
	 * that opens with + always yields a number that opens with one. Any other
	 * pattern does not, and neither does one of WPForms' prefixed kinds
	 * (alias:, date:, regex:), whose answer cannot be read off the pattern:
	 * standing aside there costs a check, never a lead.
	 *
	 * @param string $mask The field's mask.
	 * @return bool
	 */
	private function mask_refuses_plus( $mask ): bool {
		return '' !== $mask && '+' !== $mask[0];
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
				? 'The country picker is off for this field: it has a WPForms Input Mask, which would rewrite or refuse the number the picker sends. Clear the field\'s Input Mask to use the picker.'
				: 'Phone validation is off for this field: its WPForms Input Mask does not begin with +, so it cannot hold a country code and every number would be refused. Clear the field\'s Input Mask to let Send4 check numbers.',
			array(
				'form'  => $form_key,
				'field' => $field_id,
			)
		);
	}

	/**
	 * Build a submission from WPForms' processed fields.
	 *
	 * @param array $fields    Processed fields keyed by field id.
	 * @param array $form_data The form definition.
	 * @param mixed $entry_id  Entry id; 0 on Lite, which stores no entries.
	 * @return Send4_Submission|null
	 */
	public function capture( $fields, $form_data, $entry_id = 0 ): ?Send4_Submission {
		if ( ! is_array( $fields ) || ! is_array( $form_data ) || empty( $form_data['id'] ) ) {
			return null;
		}

		$captured = array();

		foreach ( $fields as $id => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$type = isset( $field['type'] ) ? (string) $field['type'] : '';

			if ( in_array( $type, self::$ignored_types, true ) ) {
				continue;
			}

			$captured[] = Send4_Submission::field(
				(string) $id,
				isset( $field['name'] ) ? (string) $field['name'] : '',
				isset( $field['value'] ) ? $field['value'] : ''
			);
		}

		$title = '';

		if ( isset( $form_data['settings']['form_title'] ) ) {
			$title = (string) $form_data['settings']['form_title'];
		}

		return new Send4_Submission(
			$this->slug() . ':' . $form_data['id'],
			$title,
			$captured,
			empty( $entry_id ) ? null : (string) $entry_id
		);
	}

	/**
	 * Mappable fields from a stored form definition.
	 *
	 * @param array $form_data Decoded form definition.
	 * @return array<int,array{id:string,label:string,type:string}>
	 */
	private function fields_from_form_data( array $form_data ) {
		if ( empty( $form_data['fields'] ) || ! is_array( $form_data['fields'] ) ) {
			return array();
		}

		$fields = array();

		foreach ( $form_data['fields'] as $id => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$type = isset( $field['type'] ) ? (string) $field['type'] : '';

			if ( in_array( $type, self::$ignored_types, true ) ) {
				continue;
			}

			$described = array(
				'id'      => (string) $id,
				'label'   => isset( $field['label'] ) ? (string) $field['label'] : '',
				'type'    => $type,
				'options' => $this->choices_for( $field ),
			);

			// Set only when true, so every other field keeps the shape it had.
			// The mapping screen reads it to say why the phone checks are off.
			if ( 'us' === $this->format_of( $field ) ) {
				$described['us_only'] = true;
			}

			$fields[] = $described;
		}

		return $fields;
	}

	/**
	 * The choices of a pick-list field, as they will REACH Send4.
	 *
	 * ⚠️ The label, never the custom value — even when the choice has one.
	 * WPForms posts the raw value with "Show Values" on, but
	 * `WPForms_Field_Select::format()` then looks the LABEL back up and stores
	 * that as the field's `value`, which is what capture() reads and sends. A
	 * choice labelled "Installation" with value "install" therefore arrives as
	 * "Installation", and reporting "install" here would build a condition in
	 * Send4's builder that can never match.
	 *
	 * @param array $field Field definition.
	 * @return array<int,string>
	 */
	private function choices_for( array $field ) {
		if ( empty( $field['choices'] ) || ! is_array( $field['choices'] ) ) {
			return array();
		}

		$options = array();

		foreach ( $field['choices'] as $choice ) {
			if ( ! is_array( $choice ) || ! isset( $choice['label'] ) ) {
				continue;
			}

			$label = trim( (string) $choice['label'] );

			// '0' is a legitimate choice, so compare against the empty string
			// rather than testing truthiness.
			if ( '' !== $label ) {
				$options[] = $label;
			}
		}

		return $options;
	}
}
