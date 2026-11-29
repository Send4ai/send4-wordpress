<?php
/**
 * Forminator.
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hooks forminator_custom_form_submit_before_set_fields, which Forminator
 * fires from save_entry_fields() once the submission has passed validation,
 * the entry row has been stored (so it carries an id), payments have been
 * taken and uploads moved into place, and just before the answers are written
 * beside it. Its third argument is the processed field list, which is what
 * capture() reads. What is captured there is sent once Forminator has said
 * the submission went through: see register_hooks().
 *
 * Forminator keeps a form as a `forminator_forms` post: the title is the post
 * title, and every field definition and setting lives in one serialized post
 * meta, `forminator_form_meta`, as array( 'fields' => [...], 'settings' => [...] ).
 * That shape has held since 1.0, so it is read directly rather than through
 * Forminator_API, whose models run migrations and decode HTML on every load.
 *
 * One AJAX submission is one request, through
 * wp_ajax(_nopriv)_forminator_submit_form_custom-forms; a form with AJAX off
 * submits to the page and is handled on `wp`. Both paths run the same
 * handle_form(), so both reach the hooks below.
 */
class Send4_Adapter_Forminator implements Send4_Form_Adapter, Send4_Validating_Adapter, Send4_Findable_Adapter, Send4_Truncating_Adapter {

	/** The post type a Forminator form is stored as. Polls and quizzes have their own. */
	const POST_TYPE = 'forminator_forms';

	/** The post meta holding a form's fields and settings. */
	const META_KEY = 'forminator_form_meta';

	/**
	 * Transient that remembers a phone field whose own Forminator validation
	 * keeps one of Send4's checks off was already reported, so the warning
	 * lands in the log once a day rather than on every submission.
	 */
	const RESTRICTED_NOTICE = 'send4_forminator_phone_';

	/**
	 * The longest number with its country code: a plus and fifteen digits,
	 * which is all E.164 allows.
	 */
	const LONGEST_NUMBER = 16;

	/**
	 * Field types that are never sent, in either direction: detect_forms() and
	 * capture() both skip them, so the declared keys and the payload agree.
	 *
	 * - Carry no answer: `html`, `section`, `page-break` and `captcha` are
	 *   markup, layout, navigation and a bot check. `group` is Forminator's
	 *   repeater: a container whose children are fields in their own right
	 *   and are listed as such. `honeypot` is the bot trap Forminator drops
	 *   itself when it loads a form; it is here in case an old one is stored.
	 * - Secrets: `password` carries the visitor's cleartext password on a
	 *   registration form. Forminator's own remove_password() only takes out
	 *   the first password field before this hook, so the list does not rely
	 *   on it.
	 * - Payment: `stripe` (the legacy card element), `stripe-ocs` (the payment
	 *   element) and `paypal`. Their entry data is a charge — transaction id,
	 *   amount, status — and has no place in a messaging flow.
	 * - `postdata` creates a WordPress post. Its value is the post's title,
	 *   body, term ids and an uploaded image with its path on the server: not
	 *   an answer about the lead, and the path must not leave the site.
	 * - `signature` (Forminator Pro) is a picture of the visitor's handwriting,
	 *   stored like an upload with its server path. Nothing an SMS flow can use.
	 *
	 * @var string[]
	 */
	private static array $ignored_types = array(
		'html',
		'section',
		'page-break',
		'captcha',
		'group',
		'honeypot',
		'password',
		'stripe',
		'stripe-ocs',
		'paypal',
		'postdata',
		'signature',
	);

	/**
	 * The pick-list types. Their options are reported, and their submitted
	 * values are turned into labels.
	 *
	 * @var string[]
	 */
	private static array $choice_types = array( 'select', 'radio', 'checkbox' );

	/**
	 * The post statuses a form has while it exists: Forminator offers only
	 * these two (update_module_status() refuses any other). Its other statuses
	 * on the same post type are not forms a visitor fills in on their own:
	 * `leads` is the lead-capture step of a quiz, and `pdf_form` a PDF
	 * template. Forminator deletes a form outright rather than trashing it, so
	 * a trashed post is something else that happened to it, and is not a form
	 * either.
	 *
	 * @var string[]
	 */
	private static array $listed_statuses = array( 'publish', 'draft' );

	/**
	 * Forms whose submission on this request is a "save and continue" draft or
	 * an abandonment ping, keyed by form id. See register_validation().
	 *
	 * @var array<string,bool>
	 */
	private array $not_submitting = array();

	/**
	 * Whether the last detect_forms() read as many posts as the ceiling
	 * allows, and so may have left forms out.
	 *
	 * @var bool
	 */
	private bool $truncated = false;

	/**
	 * Submissions captured and waiting for Forminator to say how the request
	 * went, keyed by form id. See register_hooks().
	 *
	 * @var array<string,Send4_Submission>
	 */
	private array $held = array();

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'forminator';
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'Forminator';
	}

	/**
	 * {@inheritDoc}
	 *
	 * The main plugin file, forminator.php, defines the Forminator class and
	 * loads Forminator_API on every request once the plugin is active. The
	 * pair rather than either alone, because "Forminator" is a short enough
	 * name for something else to have taken.
	 */
	public function is_available(): bool {
		return class_exists( 'Forminator' ) && class_exists( 'Forminator_API' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * ⚠️ The ceiling counts the posts read, not the forms listed. An
	 * unmigrated lead or PDF form is read and then dropped (is_custom_form()),
	 * so a listing that stopped at the ceiling can come back shorter than it,
	 * and the registry, which takes a list as long as the ceiling to have
	 * stopped there, would conclude nothing was left out. A form set up beyond
	 * the ceiling then vanished from the forms screen and from what Send4 is
	 * told. detection_truncated() says what the count cannot.
	 */
	public function detect_forms(): array {
		$this->truncated = false;

		if ( ! $this->is_available() ) {
			return array();
		}

		// A page at a time, up to Send4_Adapters::detection_limit(), ordered by
		// title with the id breaking ties, for the reasons the WPForms adapter
		// gives: forms that share a title must not change places between pages.
		$forms = array();
		$limit = Send4_Adapters::detection_limit();
		$read  = 0;

		for ( $offset = 0; $offset < $limit; $offset += Send4_Adapters::DETECTION_PAGE ) {
			$posts = get_posts(
				array(
					'post_type'        => self::POST_TYPE,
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

			$read += count( $posts );

			foreach ( $posts as $post ) {
				if ( $this->is_custom_form( $post ) ) {
					$forms[] = $this->describe( $post );
				}
			}

			if ( count( $posts ) < Send4_Adapters::DETECTION_PAGE ) {
				break;
			}
		}

		$this->truncated = $read >= $limit;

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
	 * Held to the post type and statuses the list above is built from, so a
	 * trashed form, a quiz's lead form, or another post type's id, is not a
	 * form here either.
	 */
	public function find_form( $form_id ): ?array {
		$form_id = (string) $form_id;

		if ( ! $this->is_available() || ! ctype_digit( $form_id ) ) {
			return null;
		}

		$post = get_post( (int) $form_id );

		if ( ! $post instanceof WP_Post || self::POST_TYPE !== $post->post_type || ! in_array( $post->post_status, self::$listed_statuses, true ) || ! $this->is_custom_form( $post ) ) {
			return null;
		}

		return $this->describe( $post );
	}

	/**
	 * Is this post a form a visitor fills in, rather than one of the other
	 * things Forminator stores as a form?
	 *
	 * The statuses already keep out lead and PDF forms that Forminator has
	 * migrated. Its own listing (Forminator_Base_Form_Model::get_all_paged())
	 * also excludes them by `form-type`, which is what an unmigrated one
	 * still carries, so this does the same.
	 *
	 * @param WP_Post $post The form's post.
	 * @return bool
	 */
	private function is_custom_form( WP_Post $post ): bool {
		$settings = $this->meta( $post->ID )['settings'];
		$type     = isset( $settings['form-type'] ) ? (string) $settings['form-type'] : '';

		return ! in_array( $type, array( 'leads', 'pdf-form' ), true );
	}

	/**
	 * One form, as detect_forms() lists it.
	 *
	 * @param WP_Post $post The form's post.
	 * @return array{key:string,id:string,title:string,fields:array}
	 */
	private function describe( WP_Post $post ): array {
		$fields = array();

		foreach ( $this->definitions( $post->ID ) as $definition ) {
			$fields[] = array(
				'id'      => $definition['id'],
				'label'   => $this->label_of( $definition ),
				'type'    => $this->type_of( $definition ),
				'options' => $this->choices_for( $definition ),
			);
		}

		return array(
			'key'    => $this->slug() . ':' . $post->ID,
			'id'     => (string) $post->ID,
			'title'  => $this->title_of( $post ),
			'fields' => $fields,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks( callable $on_submit ): void {
		$deliver = static function ( $captured ) use ( $on_submit ) {
			if ( $captured instanceof Send4_Submission ) {
				call_user_func( $on_submit, $captured );
			}
		};

		// ⚠️ Captured here, sent later. This hook fires once the entry is stored
		// and before Forminator has finished with the submission: it goes on to
		// create the WordPress post of a Post Data field and to register the
		// user of a registration form (post_submission_process()), and either
		// can fail, in which case the visitor is shown an error and asked to
		// try again. Sent from here, that visitor was already being texted
		// about a submission they had been told did not go through, and would
		// be texted again for the one that did.
		add_action(
			'forminator_custom_form_submit_before_set_fields',
			function ( $entry, $form_id, $field_data_array = array() ) {
				$this->hold( $form_id, $this->capture( $entry, $form_id, $field_data_array ) );
			},
			10,
			3
		);

		// Forminator says how the request went on one of two hooks, with the
		// response it is about to give the visitor: the first when the form
		// submits over AJAX (save_entry()), the second when it submits to the
		// page (handle_submit()). Both are in 1.45.1 and in 1.58.6, and
		// between them they end every request that makes an `active` entry.
		$settle = function ( $form_id = 0, $response = null ) use ( $deliver ) {
			$deliver( $this->settle( $form_id, $response ) );
		};

		add_action( 'forminator_form_after_save_entry', $settle, 10, 2 );
		add_action( 'forminator_form_after_handle_submit', $settle, 10, 2 );

		// A submission Forminator never reported on is still an `active` entry
		// it stored, and is sent as the request ends, as it used to be on the
		// spot. Only a failure Forminator reports withholds a lead; a path this
		// class does not know of must not lose one.
		add_action(
			'shutdown',
			function () use ( $deliver ) {
				foreach ( $this->unsettled() as $captured ) {
					$deliver( $captured );
				}
			},
			10,
			0
		);

		// ⚠️ A form paid through Stripe Checkout saves its entry as `pending`
		// before the visitor pays, and the hook above refuses it. Once Stripe
		// confirms, process_successful_checkout() flips the entry to `active`
		// and runs the rest of the submission, emails included, without firing
		// that hook again: every lead who paid was lost. Nothing there has a
		// hook of its own except the mail step, which always runs and carries
		// the entry and the rebuilt answers (all but its uploads: see
		// stored_uploads()). It is the last step of post_submission_process(),
		// after the post and the registration that can fail, so nothing is
		// held here. The entry still has its `_stripe_checkout_session_id`
		// then (removed only after the emails), which is what tells this apart
		// from an ordinary submission — held above — and from a notification
		// an admin resends later.
		add_action(
			'forminator_custom_form_mail_before_send_mail',
			function ( $mail, $custom_form = null, $data = array(), $entry = null ) use ( $deliver ) {
				unset( $mail, $custom_form );

				$deliver( $this->capture_paid( $entry, $data ) );
			},
			10,
			4
		);
	}

	/**
	 * A Stripe Checkout entry, once its payment has turned it active.
	 *
	 * @param mixed $entry The saved entry.
	 * @param mixed $data  Forminator's prepared data: every answer by element
	 *                     id, rebuilt from the entry with the posted choice
	 *                     values (recreate_prepared_data()).
	 * @return Send4_Submission|null
	 */
	public function capture_paid( $entry, $data ): ?Send4_Submission {
		if ( ! $entry instanceof Forminator_Form_Entry_Model || ! is_array( $data ) ) {
			return null;
		}

		$session = $entry->get_meta( '_stripe_checkout_session_id', '' );

		if ( ! is_scalar( $session ) || '' === (string) $session ) {
			return null;
		}

		$fields = array();

		foreach ( $data as $name => $value ) {
			$fields[] = array(
				'name'  => (string) $name,
				'value' => $value,
			);
		}

		// After $data, so that these win: values_by_name() keeps the last.
		foreach ( $this->stored_uploads( $entry ) as $name => $value ) {
			$fields[] = array(
				'name'  => $name,
				'value' => $value,
			);
		}

		return $this->capture( $entry, (string) $entry->form_id, $fields );
	}

	/**
	 * The uploads of a stored entry, by element id.
	 *
	 * ⚠️ They are not in the data a paid Checkout entry's mail step is handed.
	 * To rebuild that data Forminator runs every field of the entry through
	 * set_field_data() again, and an upload that already has its `file_path`
	 * is taken there for a forged request value and unset ("clearing request
	 * values here is intentional"). So a form with a photo upload delivered
	 * the link on an ordinary submission and nothing at all on a paid one,
	 * while the entry held the file all along. The entry is where it is read
	 * from: under the field's element id, and under `<id>-2`, `-3`, … for the
	 * extra rows of a repeater.
	 *
	 * @param Forminator_Form_Entry_Model $entry The stored entry.
	 * @return array<string,array>
	 */
	private function stored_uploads( $entry ): array {
		$meta = get_object_vars( $entry );
		$meta = isset( $meta['meta_data'] ) && is_array( $meta['meta_data'] ) ? $meta['meta_data'] : array();

		// Upload fields, and whether each sits in a repeater.
		$grouped = array();

		foreach ( $this->definitions( (string) $entry->form_id ) as $definition ) {
			if ( 'upload' === $definition['type'] ) {
				$grouped[ $definition['id'] ] = '' !== $definition['parent_group'];
			}
		}

		$uploads = array();

		foreach ( $meta as $name => $item ) {
			$name = (string) $name;

			if ( ! is_array( $item ) || ! isset( $item['value'] ) || ! is_array( $item['value'] ) ) {
				continue;
			}

			$is_row = ! isset( $grouped[ $name ] ) && preg_match( '/^(.+)-\d+$/', $name, $match ) && ! empty( $grouped[ $match[1] ] );

			if ( isset( $grouped[ $name ] ) || $is_row ) {
				$uploads[ $name ] = $item['value'];
			}
		}

		return $uploads;
	}

	/**
	 * Keep a captured submission until Forminator says how the request went.
	 *
	 * @param mixed $form_id  The form id.
	 * @param mixed $captured What capture() made of the entry; null is not kept.
	 * @return void
	 */
	public function hold( $form_id, $captured ): void {
		if ( $captured instanceof Send4_Submission && is_scalar( $form_id ) ) {
			$this->held[ (string) $form_id ] = $captured;
		}
	}

	/**
	 * The submission held for a form, now that Forminator has answered, or
	 * null when it is not to be sent.
	 *
	 * Not sent when Forminator says the submission failed: its response is
	 * the array return_error() builds, `success` false. Nor when it says the
	 * visitor still has a two-factor passcode to enter: a login form answers
	 * `success` true with `authentication` set to `show`, having stored an
	 * active entry, and shows the challenge. Whoever never passes it has not
	 * submitted anything; whoever does sends the form again, and that request
	 * is the one that counts. Anything else, including a response some filter
	 * has turned into something this cannot read, sends it: withholding a
	 * lead takes Forminator's word that there is none.
	 *
	 * Either way the submission is forgotten, so a second hook for the same
	 * request, or the end of it, sends nothing twice.
	 *
	 * @param mixed $form_id  The form id.
	 * @param mixed $response Forminator's response: array{success:bool,…}.
	 * @return Send4_Submission|null
	 */
	public function settle( $form_id, $response ): ?Send4_Submission {
		$form_id = is_scalar( $form_id ) ? (string) $form_id : '';

		if ( ! isset( $this->held[ $form_id ] ) ) {
			return null;
		}

		$captured = $this->held[ $form_id ];

		unset( $this->held[ $form_id ] );

		if ( ! is_array( $response ) ) {
			return $captured;
		}

		$failed     = array_key_exists( 'success', $response ) && ! $response['success'];
		$challenged = isset( $response['authentication'] ) && 'show' === $response['authentication'];

		return $failed || $challenged ? null : $captured;
	}

	/**
	 * Every submission still held, each forgotten as it is handed over.
	 *
	 * @return Send4_Submission[]
	 */
	public function unsettled(): array {
		$held       = array_values( $this->held );
		$this->held = array();

		return $held;
	}

	/**
	 * Is this entry one a visitor actually sent?
	 *
	 * `status` arrived in a later Forminator than the hook. An entry model
	 * without it (1.45.1 has none) marks spam with `is_spam` and a saved draft
	 * with a `draft_id`, and knew neither abandoned forms nor pending payments,
	 * so those two are what decide. Reading `status` there was a PHP warning
	 * and an empty string, and every submission on such a site was dropped.
	 *
	 * @param Forminator_Form_Entry_Model $entry The entry.
	 * @return bool
	 */
	private function is_sent( $entry ): bool {
		// get_object_vars(), not ->status: on a model without the property
		// that read is the warning this replaces.
		$properties = get_object_vars( $entry );

		if ( array_key_exists( 'status', $properties ) ) {
			return 'active' === (string) $properties['status'];
		}

		return empty( $properties['is_spam'] ) && empty( $properties['draft_id'] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Forminator applies forminator_custom_form_submit_errors in check_errors()
	 * with the errors so far, the form id and the processed fields, once every
	 * field has been validated and before anything is stored. An error added there
	 * makes check_errors() throw, so the visitor sees it under the field
	 * (return_error() hands Forminator's script the `errors` list) and no entry
	 * is saved — so capture never runs.
	 *
	 * Forminator applies the same filter to a "save and continue" draft and to
	 * the abandonment ping its script sends when a visitor leaves a form half
	 * filled, neither of which it validates itself. Refusing those would stop a
	 * visitor saving their progress and count a refusal for every abandoned
	 * form, so the two hooks Forminator fires just before handling them, with
	 * their status in the name, mark the form as not submitting.
	 */
	public function register_validation( Send4_Phone_Guard $guard ): void {
		$mark = function ( $form_id ) {
			$this->not_submitting[ (string) $form_id ] = true;
		};

		add_action( 'forminator_form_draft_before_save_entry', $mark, 10, 1 );
		add_action( 'forminator_form_abandoned_before_save_entry', $mark, 10, 1 );

		add_filter(
			'forminator_custom_form_submit_errors',
			function ( $errors, $form_id = 0, $field_data_array = array() ) use ( $guard ) {
				return $this->validate( $guard, $errors, $form_id, $field_data_array );
			},
			20,
			3
		);
	}

	/**
	 * Add an error to the mapped phone field when it cannot be texted.
	 *
	 * @param Send4_Phone_Guard $guard            The phone guard.
	 * @param mixed             $errors           Forminator's errors: a list of array( field id => message ).
	 * @param mixed             $form_id          The form id.
	 * @param mixed             $field_data_array The processed fields. Missing in
	 *                                            releases that passed two arguments,
	 *                                            which reads as an empty phone and
	 *                                            so fails open.
	 * @return mixed
	 */
	public function validate( Send4_Phone_Guard $guard, $errors, $form_id, $field_data_array = array() ) {
		$form_id = (string) $form_id;

		if ( ! is_array( $errors ) || ! ctype_digit( $form_id ) ) {
			return $errors;
		}

		$form_key = $this->slug() . ':' . $form_id;
		$field_id = $guard->field_id( $form_key );

		if ( '' === $field_id || isset( $this->not_submitting[ $form_id ] ) ) {
			return $errors;
		}

		// Fail open. An error on a field id the form no longer defines renders
		// nowhere, and the visitor would face a form that refuses to send with
		// nothing on screen to say why.
		$definition = $this->definition( $form_id, $field_id );

		if ( null === $definition ) {
			return $errors;
		}

		// The field's own Forminator validation cannot accept what Send4's would
		// ask for. Forminator's setting wins — the owner chose it on the field —
		// and the log says why Send4 is not checking.
		$restriction = $this->restriction( $definition );

		if ( '' !== $restriction ) {
			$this->report_restricted( $form_key, $field_id, $restriction );

			return $errors;
		}

		// Already refused by Forminator itself (required, its own format): one
		// message per field.
		foreach ( $errors as $error ) {
			if ( is_array( $error ) && isset( $error[ $field_id ] ) ) {
				return $errors;
			}
		}

		// A field hidden by conditional logic is not in the list at all, which
		// reads as empty, and empty is accepted.
		$values  = $this->values_by_name( $field_data_array );
		$message = $guard->reject( $form_key, isset( $values[ $field_id ] ) ? $values[ $field_id ] : '' );

		if ( '' !== $message ) {
			// Escaped here, as for Fluent Forms and Ninja Forms: Forminator's
			// script writes each field error into the page with .html()
			// (show_messages()), and its own messages come already escaped.
			// The message is plain text by contract, and a site's own wording
			// with a < or an & in it must show as it was written.
			$errors[] = array( $field_id => esc_html( $message ) );
		}

		return $errors;
	}

	/**
	 * Build a submission from what Forminator hands the before-set-fields hook.
	 *
	 * Walks the form's stored definitions in order, and reads each one's
	 * answer out of the processed fields by element id. The order matters:
	 * Send4_Normalizer gives fields that share a label their keys by position,
	 * and Forminator's own list does not follow the form — a calculation's
	 * result is appended before every other field. Walking the definitions is
	 * what keeps the keys detect_forms() declared and the keys a submission
	 * carries the same. It is also what keeps out the values Forminator adds
	 * of its own: the visitor's IP (`_forminator_user_ip`), the user id, the
	 * draft page, an "Other" choice's text (`custom-<id>`, folded into its
	 * pick-list below), and whatever an integration appends.
	 *
	 * @param mixed $entry            Forminator_Form_Entry_Model.
	 * @param mixed $form_id          The form id.
	 * @param mixed $field_data_array The processed fields: a list of
	 *                                array( name, value, field_type, field_array, … ).
	 * @return Send4_Submission|null
	 */
	public function capture( $entry, $form_id, $field_data_array ): ?Send4_Submission {
		$form_id = (string) $form_id;

		if ( ! $entry instanceof Forminator_Form_Entry_Model || ! ctype_digit( $form_id ) || ! is_array( $field_data_array ) ) {
			return null;
		}

		// The hook fires for every entry save_entry_fields() writes, not only a
		// real submission: `spam` (Forminator still stores what its spam check
		// caught), `draft` (save and continue), `abandoned` (the visitor left)
		// and `pending` (a Stripe Checkout payment not yet confirmed; it is
		// sent once paid, see register_hooks()). Texting anyone but a visitor
		// who actually sent the form would be the worst possible outcome, so
		// only `active` passes.
		if ( ! $this->is_sent( $entry ) || $this->is_preview() ) {
			return null;
		}

		$values      = $this->values_by_name( $field_data_array );
		$definitions = $this->definitions( $form_id );

		// The stored form could not be read. Every real field in the list
		// carries its own definition as `field_array`, so fall back to those,
		// in Forminator's order.
		if ( array() === $definitions ) {
			$definitions = $this->definitions_from( $field_data_array );
		}

		$by_id    = array();
		$captured = array();

		foreach ( $definitions as $definition ) {
			$by_id[ $definition['id'] ] = $definition;

			$captured[] = Send4_Submission::field(
				$definition['id'],
				$this->label_of( $definition ),
				$this->value_for( $definition, $definition['id'], $values )
			);
		}

		// A repeater's extra rows arrive as `<element id>-2`, `-3`, … Those are
		// answers too, but no form definition names them, so they go after every
		// declared field: anywhere earlier and they would shift the key of a
		// later field that shares their label.
		foreach ( array_keys( $values ) as $name ) {
			$name = (string) $name;

			if ( isset( $by_id[ $name ] ) || ! preg_match( '/^(.+)-\d+$/', $name, $match ) || ! isset( $by_id[ $match[1] ] ) || '' === $by_id[ $match[1] ]['parent_group'] ) {
				continue;
			}

			$captured[] = Send4_Submission::field(
				$name,
				$this->label_of( $by_id[ $match[1] ] ),
				$this->value_for( $by_id[ $match[1] ], $name, $values )
			);
		}

		$post = get_post( (int) $form_id );

		return new Send4_Submission(
			$this->slug() . ':' . $form_id,
			$post instanceof WP_Post ? $this->title_of( $post ) : '',
			$captured,
			empty( $entry->entry_id ) ? null : (string) $entry->entry_id
		);
	}

	/**
	 * Is this the form builder's preview, rather than a visitor?
	 *
	 * The preview submits through an action of its own, and Forminator skips
	 * its integrations for it ("If preview, skip integrations") but still runs
	 * save_entry_fields(), with an entry it never stored and the default status
	 * of `active`. So the action is the only thing that tells it apart.
	 *
	 * @return bool
	 */
	private function is_preview(): bool {
		return doing_action( 'wp_ajax_forminator_submit_preview_form_custom-forms' ) || doing_action( 'wp_ajax_nopriv_forminator_submit_preview_form_custom-forms' );
	}

	/**
	 * The processed fields' values, keyed by element id.
	 *
	 * @param mixed $field_data_array The processed fields.
	 * @return array<string,mixed>
	 */
	private function values_by_name( $field_data_array ): array {
		$values = array();

		foreach ( is_array( $field_data_array ) ? $field_data_array : array() as $item ) {
			if ( is_array( $item ) && isset( $item['name'] ) && is_scalar( $item['name'] ) ) {
				$values[ (string) $item['name'] ] = isset( $item['value'] ) ? $item['value'] : '';
			}
		}

		return $values;
	}

	/**
	 * One field's answer, as Send4 should receive it.
	 *
	 * Forminator hands most answers over as typed, and some as arrays keyed by
	 * part. Each array is put back together the way Forminator shows it on its
	 * own Submissions screen (Forminator_Form_Entry_Model::meta_value_to_string()),
	 * because joining the parts in the order they happen to arrive would give
	 * "2026, 29, 11" for a date: the parts come in the order of
	 * Forminator_Form_Entry_Model::field_suffix(), year before day before month.
	 *
	 * - name (multiple): prefix, first, middle and last name, with a space.
	 * - address: street, line 2, city, state, ZIP and country, with ", ".
	 * - time: "09:30 am", as Forminator prints it.
	 * - date: a picker posts the text as typed; the dropdown and input styles
	 *   post the parts, which become YYYY-MM-DD. Forminator prints those in the
	 *   site's date format, but a flow that branches on a date wants the one
	 *   format that cannot be misread.
	 * - upload: the file's URL, or several joined with ", ". ⚠️ Never the
	 *   `file_path` beside it, which is where the file sits on the server.
	 * - slider: a range slider posts min and max, sent as "min - max".
	 * - calculation: the result, as a number. Forminator 1.58 hands it over
	 *   bare. Forminator 1.45.1 hands over array( 'result', 'formatting_result' ),
	 *   the second being the first through forminator_number_formatting():
	 *   separators, then a prefix and suffix or the currency, "1,234.50 USD".
	 *   ⚠️ `result` first, as Forminator 1.58 reads the pair. The field is
	 *   declared a number, and a flow's "greater than 1000" cannot match
	 *   formatted text.
	 * - select, radio, checkbox: see labels_for().
	 *
	 * @param array               $definition The field's definition.
	 * @param string              $name       The element id the answer is under.
	 * @param array<string,mixed> $values     Every answer, by element id.
	 * @return mixed
	 */
	private function value_for( array $definition, $name, array $values ) {
		$value = isset( $values[ $name ] ) ? $values[ $name ] : '';

		if ( in_array( $definition['type'], self::$choice_types, true ) ) {
			return $this->labels_for( $definition, $value, isset( $values[ 'custom-' . $name ] ) ? $values[ 'custom-' . $name ] : '' );
		}

		if ( ! is_array( $value ) ) {
			return $value;
		}

		switch ( $definition['type'] ) {
			case 'name':
				return $this->join_parts( $value, array( 'prefix', 'first-name', 'middle-name', 'last-name' ), ' ' );

			case 'address':
				return $this->join_parts( $value, array( 'street_address', 'address_line', 'city', 'state', 'zip', 'country' ), ', ' );

			case 'time':
				if ( ! isset( $value['hours'], $value['minutes'] ) || '' === (string) $value['hours'] ) {
					return '';
				}

				return trim( sprintf( '%02d:%02d', (int) $value['hours'], (int) $value['minutes'] ) . ' ' . ( isset( $value['ampm'] ) && is_scalar( $value['ampm'] ) ? (string) $value['ampm'] : '' ) );

			case 'date':
				if ( empty( $value['year'] ) || empty( $value['month'] ) || empty( $value['day'] ) ) {
					return '';
				}

				return sprintf( '%04d-%02d-%02d', (int) $value['year'], (int) $value['month'], (int) $value['day'] );

			case 'upload':
				return $this->file_urls( $value );

			case 'slider':
				if ( isset( $value['min'], $value['max'] ) && is_scalar( $value['min'] ) && is_scalar( $value['max'] ) ) {
					return $value['min'] . ' - ' . $value['max'];
				}

				return $value;

			case 'calculation':
				foreach ( array( 'result', 'formatting_result' ) as $key ) {
					if ( isset( $value[ $key ] ) && is_scalar( $value[ $key ] ) ) {
						return (string) $value[ $key ];
					}
				}

				return '';
		}

		return $value;
	}

	/**
	 * The named parts of a composite answer that were filled in, in order.
	 *
	 * @param array    $value     The answer.
	 * @param string[] $parts     Its part keys, in the order to join them.
	 * @param string   $separator What goes between them.
	 * @return string
	 */
	private function join_parts( array $value, array $parts, $separator ): string {
		$filled = array();

		foreach ( $parts as $part ) {
			$text = isset( $value[ $part ] ) && is_scalar( $value[ $part ] ) ? trim( (string) $value[ $part ] ) : '';

			if ( '' !== $text ) {
				$filled[] = $text;
			}
		}

		return implode( $separator, $filled );
	}

	/**
	 * An upload's URL or URLs. Forminator keeps them under `file` once the
	 * file has been moved into place, and `file_url` is one string, or a list
	 * when the field takes several files.
	 *
	 * @param array $value The upload's answer.
	 * @return string
	 */
	private function file_urls( array $value ): string {
		$file = isset( $value['file'] ) && is_array( $value['file'] ) ? $value['file'] : $value;
		$urls = isset( $file['file_url'] ) ? $file['file_url'] : '';
		$kept = array();

		foreach ( is_array( $urls ) ? $urls : array( $urls ) as $url ) {
			if ( is_scalar( $url ) && '' !== (string) $url ) {
				$kept[] = (string) $url;
			}
		}

		return implode( ', ', $kept );
	}

	/**
	 * A pick-list answer, as the labels of the choices picked.
	 *
	 * ⚠️ The label, not the value the browser posts. Forminator itself stores
	 * the label: save_entry_fields() runs replace_values_to_labels() before it
	 * writes the entry, so the label is what the site owner sees on Forminator's
	 * Submissions screen and in its notification emails. choices_for() reports
	 * the same labels, so a condition built in Send4's builder on "Repair"
	 * matches a submission that chose it. The lookup is
	 * forminator_replace_field_data()'s: by the option's value, with a radio or
	 * checkbox option that has no value posting its label instead. A posted
	 * value that matches no option is passed on as it came.
	 *
	 * The "Other" choice (enable_custom_option) posts `custom_option` and the
	 * visitor's text under `custom-<id>`; Forminator stores "Other: their text",
	 * and so does this.
	 *
	 * @param array $definition The field's definition.
	 * @param mixed $value      The posted value or values.
	 * @param mixed $custom     The text typed for "Other", if any.
	 * @return array<int,string>
	 */
	private function labels_for( array $definition, $value, $custom ): array {
		$labels = array();

		foreach ( $this->options_of( $definition ) as $option ) {
			$posted = $this->normalize_choice( $option['value'] );

			// A radio or checkbox option without a value posts its label
			// (radio.php, multivalue.php). A select option without one posts
			// nothing, so there is nothing to look up.
			if ( '' === $posted && 'select' !== $definition['type'] ) {
				$posted = $this->normalize_choice( $option['label'] );
			}

			if ( '' !== $posted && ! isset( $labels[ $posted ] ) ) {
				$labels[ $posted ] = $option['label'];
			}
		}

		$picked = array();

		foreach ( is_array( $value ) ? $value : array( $value ) as $selected ) {
			if ( ! is_scalar( $selected ) || '' === (string) $selected ) {
				continue;
			}

			$key   = $this->normalize_choice( stripslashes( (string) $selected ) );
			$label = isset( $labels[ $key ] ) ? $labels[ $key ] : (string) $selected;

			if ( 'custom_option' === $key && is_scalar( $custom ) && '' !== trim( (string) $custom ) ) {
				$label .= ': ' . trim( (string) $custom );
			}

			$picked[] = $label;
		}

		return $picked;
	}

	/**
	 * The choices of a pick-list field, as they will REACH Send4: the labels,
	 * for the reason labels_for() gives.
	 *
	 * Two kinds of option are left out, because no submission carries the
	 * label alone: the "Other" choice, which arrives as "Other: their text",
	 * and a select option with no value, which posts an empty string (select.php
	 * writes value="" for it, where a radio or checkbox posts its label).
	 *
	 * @param array $definition The field's definition.
	 * @return array<int,string>
	 */
	private function choices_for( array $definition ): array {
		if ( ! in_array( $definition['type'], self::$choice_types, true ) ) {
			return array();
		}

		$options = array();

		foreach ( $this->options_of( $definition ) as $option ) {
			if ( 'custom_option' === $option['value'] || 'custom_option' === $option['key'] ) {
				continue;
			}

			if ( 'select' === $definition['type'] && '' === $this->normalize_choice( $option['value'] ) ) {
				continue;
			}

			$label = trim( $option['label'] );

			// '0' is a legitimate choice, so compare against the empty string
			// rather than testing truthiness.
			if ( '' !== $label ) {
				$options[] = $label;
			}
		}

		return $options;
	}

	/**
	 * A pick-list's options, each as label, value and key strings.
	 *
	 * @param array $definition The field's definition.
	 * @return array<int,array{label:string,value:string,key:string}>
	 */
	private function options_of( array $definition ): array {
		$options = array();

		foreach ( isset( $definition['options'] ) && is_array( $definition['options'] ) ? $definition['options'] : array() as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}

			$options[] = array(
				'label' => isset( $option['label'] ) && is_scalar( $option['label'] ) ? (string) $option['label'] : '',
				'value' => isset( $option['value'] ) && is_scalar( $option['value'] ) ? (string) $option['value'] : '',
				'key'   => isset( $option['key'] ) && is_scalar( $option['key'] ) ? (string) $option['key'] : '',
			);
		}

		return $options;
	}

	/**
	 * A choice value as Forminator compares it: entities decoded, tags
	 * stripped, trimmed (forminator_normalize_choice_option_value()).
	 *
	 * @param string $value A value or label.
	 * @return string
	 */
	private function normalize_choice( $value ): string {
		return trim( wp_strip_all_tags( htmlspecialchars_decode( (string) $value, ENT_QUOTES ) ) );
	}

	/**
	 * Does this phone field's own Forminator validation keep Send4's checks
	 * off it, and the picker as well?
	 *
	 * Called from Send4_Phone_Field when the form renders. Logs once a day when
	 * the answer is a conflict, as validate() does.
	 *
	 * - "International" already draws intl-tel-input on the field, with a
	 *   country list, and its submit script puts "+<code> " in front of the
	 *   number. A second picker on the same input would fight it, and the
	 *   number already arrives with its country code; nothing is logged.
	 * - "National", or a character limit too short for a full number: see
	 *   restriction().
	 *
	 * @param string $form_id  The form id.
	 * @param string $field_id The mapped phone field's element id.
	 * @return bool False as well when the form has no such field.
	 */
	public function field_blocks_picker( $form_id, $field_id ): bool {
		$definition = $this->definition( (string) $form_id, (string) $field_id );

		if ( null === $definition ) {
			return false;
		}

		if ( 'phone' === $definition['type'] && 'international' === $this->phone_validation( $definition ) ) {
			return true;
		}

		$restriction = $this->restriction( $definition );

		if ( '' === $restriction ) {
			return false;
		}

		$this->report_restricted( $this->slug() . ':' . $form_id, (string) $field_id, $restriction, 'picker' );

		return true;
	}

	/**
	 * Why a phone field's own Forminator validation cannot accept a number
	 * with its country code, or '' when it can.
	 *
	 * - `national`: the "National" setting runs intl-tel-input in national
	 *   mode with the country list off, and validates the number for the one
	 *   country the owner picked. A number with its country code does not pass
	 *   that, and Send4 accepts nothing else, so with both on no number could
	 *   ever pass and the form would refuse every visitor.
	 * - `limit`: "Character Limit" refuses anything longer than its limit (10
	 *   unless the owner changed it), and a number with its country code runs
	 *   to LONGEST_NUMBER. The picker writes the whole number into the field
	 *   whatever its maxlength says, and Forminator refuses it on the server.
	 *
	 * Only Forminator's phone field has these settings. A text field mapped as
	 * the phone is checked like any other.
	 *
	 * @param array $definition The field's definition.
	 * @return string `national`, `limit` or ''.
	 */
	private function restriction( array $definition ): string {
		if ( 'phone' !== $definition['type'] ) {
			return '';
		}

		$validation = $this->phone_validation( $definition );

		if ( 'standard' === $validation ) {
			return 'national';
		}

		if ( 'character_limit' === $validation && $this->phone_limit( $definition ) < self::LONGEST_NUMBER ) {
			return 'limit';
		}

		return '';
	}

	/**
	 * A phone field's validation setting: none, standard (shown as
	 * "National"), international or character_limit.
	 *
	 * Forms saved before the setting existed carry a `phone_validation` flag
	 * instead, which Forminator reads as "none" when off and as a format it
	 * does not know (so: no check) when on. Both read as no restriction here.
	 *
	 * @param array $definition The field's definition.
	 * @return string
	 */
	private function phone_validation( array $definition ): string {
		return isset( $definition['validation'] ) && is_string( $definition['validation'] ) ? $definition['validation'] : 'none';
	}

	/**
	 * A phone field's character limit, defaulting as Forminator does.
	 *
	 * @param array $definition The field's definition.
	 * @return int
	 */
	private function phone_limit( array $definition ): int {
		return isset( $definition['limit'] ) && is_numeric( $definition['limit'] ) ? (int) $definition['limit'] : 10;
	}

	/**
	 * Say, once a day per field, that one of the phone checks is off for it.
	 *
	 * @param string $form_key    Form key.
	 * @param string $field_id    Field id.
	 * @param string $restriction `national` or `limit`, from restriction().
	 * @param string $check       `validation`, or `picker` for the country picker.
	 * @return void
	 */
	public function report_restricted( $form_key, $field_id, $restriction, $check = 'validation' ): void {
		$picker = 'picker' === $check;

		// The two checks are reported apart: a field can have either on, and
		// one warning a day must not swallow the other.
		$flag = self::RESTRICTED_NOTICE . md5( $form_key . '|' . $field_id . '|' . $restriction . ( $picker ? '|picker' : '' ) );

		if ( get_transient( $flag ) ) {
			return;
		}

		set_transient( $flag, 1, DAY_IN_SECONDS );

		if ( 'national' === $restriction ) {
			$message = $picker
				? 'The country picker is off for this field: its Forminator phone validation is "National", which refuses the number with its country code that the picker sends. Set the field\'s validation to "None" to use the picker, or to "International" for Forminator\'s own.'
				: 'Phone validation is off for this field: its Forminator phone validation is "National", which only accepts a number without its country code. Set the field\'s validation to "International" or "None" to let Send4 check numbers.';
		} else {
			$message = $picker
				? 'The country picker is off for this field: its Forminator phone validation is a character limit shorter than a number with its country code, so Forminator would refuse the number the picker sends. Raise the limit to 16, or set the validation to "None", to use the picker.'
				: 'Phone validation is off for this field: its Forminator phone validation is a character limit shorter than a number with its country code. Raise the limit to 16, or set the validation to "None", to let Send4 check numbers.';
		}

		Send4_Logger::log(
			'warning',
			$message,
			array(
				'form'  => $form_key,
				'field' => $field_id,
			)
		);
	}

	/**
	 * A form's stored fields and settings.
	 *
	 * @param int|string $form_id The form id.
	 * @return array{fields:array,settings:array}
	 */
	private function meta( $form_id ): array {
		$meta = get_post_meta( (int) $form_id, self::META_KEY, true );
		$meta = is_array( $meta ) ? $meta : array();

		return array(
			'fields'   => isset( $meta['fields'] ) && is_array( $meta['fields'] ) ? $meta['fields'] : array(),
			'settings' => isset( $meta['settings'] ) && is_array( $meta['settings'] ) ? $meta['settings'] : array(),
		);
	}

	/**
	 * The fields of a stored form that carry an answer Send4 may receive.
	 *
	 * @param int|string $form_id The form id.
	 * @return array<int,array>
	 */
	private function definitions( $form_id ): array {
		return $this->definitions_from( $this->meta( $form_id )['fields'] );
	}

	/**
	 * Field definitions out of a list, keeping those that may be sent.
	 *
	 * Takes either a form's stored `fields`, where each one is a definition,
	 * or the processed fields of a submission, where each real field carries
	 * its definition under `field_array`.
	 *
	 * Each comes back with `id`, `type` and `parent_group` as strings, beside
	 * every setting it was stored with. The element id is the field's id
	 * everywhere: the input's `name`, the key of its answer, and the key of the
	 * error that marks it.
	 *
	 * @param array $items Definitions, or processed fields.
	 * @return array<int,array>
	 */
	private function definitions_from( array $items ): array {
		$definitions = array();
		$seen        = array();

		foreach ( $items as $item ) {
			$definition = is_array( $item ) && isset( $item['field_array'] ) && is_array( $item['field_array'] ) ? $item['field_array'] : $item;

			if ( ! is_array( $definition ) ) {
				continue;
			}

			$id   = isset( $definition['element_id'] ) && is_scalar( $definition['element_id'] ) ? (string) $definition['element_id'] : '';
			$id   = '' === $id && isset( $definition['id'] ) && is_scalar( $definition['id'] ) ? (string) $definition['id'] : $id;
			$type = isset( $definition['type'] ) && is_scalar( $definition['type'] ) ? (string) $definition['type'] : '';

			if ( '' === $id || isset( $seen[ $id ] ) || in_array( $type, self::$ignored_types, true ) ) {
				continue;
			}

			$seen[ $id ] = true;

			$definition['id']           = $id;
			$definition['type']         = $type;
			$definition['parent_group'] = isset( $definition['parent_group'] ) && is_scalar( $definition['parent_group'] ) ? (string) $definition['parent_group'] : '';

			$definitions[] = $definition;
		}

		return $definitions;
	}

	/**
	 * One of a form's fields, by element id.
	 *
	 * @param string $form_id  The form id.
	 * @param string $field_id The element id.
	 * @return array|null Null when the form has no such field, or it is one that is never sent.
	 */
	private function definition( $form_id, $field_id ): ?array {
		foreach ( $this->definitions( $form_id ) as $definition ) {
			if ( $definition['id'] === (string) $field_id ) {
				return $definition;
			}
		}

		return null;
	}

	/**
	 * A field's label.
	 *
	 * @param array $definition The field's definition.
	 * @return string
	 */
	private function label_of( array $definition ): string {
		return isset( $definition['field_label'] ) && is_scalar( $definition['field_label'] ) ? (string) $definition['field_label'] : '';
	}

	/**
	 * A field's type, as reported to Send4.
	 *
	 * Forminator's own, except a range slider: a single slider posts a number,
	 * and a range posts "min - max", which no number condition can match. Its
	 * own name maps to nothing in Send4_Form_Descriptors, which makes it the
	 * `text` it is.
	 *
	 * @param array $definition The field's definition.
	 * @return string
	 */
	private function type_of( array $definition ): string {
		if ( 'slider' === $definition['type'] && isset( $definition['slider_type'] ) && 'range' === $definition['slider_type'] ) {
			return 'slider-range';
		}

		return $definition['type'];
	}

	/**
	 * A form's title, as Forminator itself shows it: the name in its settings,
	 * and the post title only when that is missing
	 * (forminator_get_name_from_model(), library/helpers/helper-forms.php).
	 * ⚠️ Not the other way round: a form made through Forminator_API or an
	 * import has a slug for a post title ("send4-e2e" for "Send4 e2e"), which
	 * is what Send4's picker showed until a real Forminator was tried.
	 *
	 * @param WP_Post $post The form's post.
	 * @return string
	 */
	private function title_of( WP_Post $post ): string {
		$settings = $this->meta( $post->ID )['settings'];

		if ( isset( $settings['formName'] ) && is_scalar( $settings['formName'] ) && '' !== trim( (string) $settings['formName'] ) ) {
			return (string) $settings['formName'];
		}

		return $post->post_title;
	}
}
