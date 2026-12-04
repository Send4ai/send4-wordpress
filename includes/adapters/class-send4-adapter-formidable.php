<?php
/**
 * Formidable Forms (Lite, and Pro on top of it).
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hooks frm_after_create_entry, which Formidable fires once the entry row and
 * every one of its answers have been written, so each submission carries an
 * entry id and the idempotency key is stable.
 *
 * Formidable keeps its forms, fields and entries in tables of its own
 * ({prefix}frm_forms, frm_fields, frm_items, frm_item_metas), and this adapter
 * reads them with $wpdb rather than through FrmForm, FrmField and FrmEntry.
 * Three reasons, each of which cost another adapter a bug:
 *
 * - Those classes assume a booted Formidable: FrmField::getAll() asks
 *   FrmFieldFactory for every field type, which loads every field class and
 *   runs Pro's filters, and FrmDb caches answers in a transient per form. The
 *   forms list is built on every Send4 screen and by the daily sync, under
 *   WP-CLI too, where WPForms' own API turned out to be null.
 * - The listing has to be paged and stop at Send4_Adapters::detection_limit(),
 *   and FrmForm::getAll() takes a limit but no offset.
 * - The four columns this needs have been the same since Formidable 2.0
 *   (classes/models/FrmMigrate.php::create_tables()), which is a steadier
 *   contract than an internal API that has been renamed twice.
 *
 * What this gives up is Formidable's own decoding, so it is redone here:
 * arrays are stored serialized (see decode()), and everything is stored
 * slashed and unslashed on the way out (FrmEntry::prepare_entry(),
 * FrmField::getAll()), so the same is done here.
 *
 * @phpstan-type FrmFormRow object{id: numeric-string, name: string|null, parent_form_id: numeric-string|null, is_template: numeric-string|null, status: string|null}
 * @phpstan-type FrmEntryRow object{id: numeric-string, form_id: numeric-string, parent_item_id: numeric-string|null, is_draft: numeric-string|null}
 * @phpstan-type FrmField array{id:string,label:string,type:string,options:string[],field_options:array}
 */
class Send4_Adapter_Formidable implements Send4_Form_Adapter, Send4_Validating_Adapter, Send4_Findable_Adapter {

	/**
	 * Field types that are never sent, in either direction: detect_forms() and
	 * capture() both skip them, so the declared keys and the payload agree.
	 *
	 * - Carry no answer: the types FrmField::no_save_fields() says store no
	 *   value (html, divider, end_divider, break, captcha, form, summary and
	 *   submit). `divider` is also the container of a Pro repeater, whose meta
	 *   on the parent entry is a list of child entry ids, and `form` an
	 *   embedded form, whose answers live on a child entry; neither is
	 *   anything a flow can use. `user_id` is filled by Formidable with the
	 *   logged-in WordPress account's id: the visitor never typed it.
	 * - Secrets: `password` (Pro) is the visitor's cleartext password.
	 * - Payment: `credit_card` is the Stripe, Square or PayPal element (Lite's
	 *   "Payment" field). Whatever part of a card it records is cardholder
	 *   data, with no place in an SMS flow.
	 * - `signature` (Pro) holds a drawn image, not text.
	 * - `data` (Pro's Dynamic field) offers the entries of another form as
	 *   its choices, and what it stores is the id of the entry picked: a
	 *   number that means something on this site only. The text it stands for
	 *   is an answer in that other form's entry.
	 *
	 *   Formidable says so itself ("Dynamic fields store an entry ID") and
	 *   Pro's FrmProFieldData reads it that way. It is left out rather than
	 *   resolved: the linked answer can be a post, a taxonomy term or another
	 *   Dynamic field (FrmProFieldsHelper::get_data_value()), and Pro cannot
	 *   be run in this suite to see that what would be sent is right.
	 *
	 * @var string[]
	 */
	private static array $ignored_types = array(
		'html',
		'divider',
		'end_divider',
		'break',
		'captcha',
		'form',
		'summary',
		'submit',
		'user_id',
		'password',
		'credit_card',
		'signature',
		'data',
	);

	/**
	 * The field types whose stored answer is one of the field's choices.
	 *
	 * Others carry an `options` column too (a product's prices, a scale's
	 * numbers), but what they store is not a choice's label or value.
	 *
	 * @var string[]
	 */
	private static array $choice_types = array( 'select', 'radio', 'checkbox' );

	/**
	 * The field types whose answer is a single line or block of text the
	 * visitor typed. Formidable stores it as typed (FrmEntryMeta::
	 * add_entry_meta() only trims a string), so it is never put through
	 * decode(): see value_for().
	 *
	 * @var string[]
	 */
	private static array $typed_types = array( 'text', 'textarea', 'email', 'url', 'phone', 'number', 'rte' );

	/**
	 * The statuses a form has while it exists: Formidable saves new forms
	 * `published`, and `draft` is a form set aside from the list's bulk menu
	 * (FrmForm::set_status). Trashed forms are not forms, in the list or when
	 * looked up by id. A row with no status at all predates the column's use
	 * and is published: FrmForm::add_published_forms_where() reads it so too.
	 *
	 * @var string[]
	 */
	private static array $listed_statuses = array( '', 'published', 'draft' );

	/**
	 * FrmEntriesHelper::SUBMITTED_ENTRY_STATUS: what frm_items.is_draft holds
	 * for an entry that was actually sent. 1 is a saved draft (Pro) and 4 is
	 * spam (FrmSpamEntriesHelper::SPAM_ENTRY_STATUS).
	 */
	const SUBMITTED = 0;

	/**
	 * FrmEntriesHelper::DRAFT_ENTRY_STATUS: a "Save and Continue" draft.
	 */
	const DRAFT = 1;

	/**
	 * FrmEntriesHelper::SPAM_ENTRY_STATUS: what Formidable's spam checks caught.
	 */
	const SPAM = 4;

	/**
	 * Entries whose update is turning an unfinished entry into a sent one,
	 * keyed by entry id, between frm_update_entry and frm_after_update_entry.
	 *
	 * @var array<int,bool>
	 */
	private array $completing = array();

	/**
	 * Transient that remembers a phone field's format was already reported,
	 * so the warning lands in the log once a day rather than on every page.
	 */
	const FORMAT_NOTICE = 'send4_frm_phone_format_';

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'formidable';
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'Formidable Forms';
	}

	/**
	 * {@inheritDoc}
	 *
	 * FrmForm and FrmEntry are what formidable.php's own autoloader serves
	 * from classes/models/, and that autoloader is registered the moment the
	 * plugin file loads — before plugins_loaded, when Send4 asks.
	 */
	public function is_available(): bool {
		return class_exists( 'FrmForm' ) && class_exists( 'FrmEntry' );
	}

	/**
	 * Has Formidable created its tables yet?
	 *
	 * Not on activation: FrmAppController installs them on the first admin
	 * screen after it (FrmMigrate::upgrade(), which writes frm_db_version once
	 * the tables exist). A site that activated it from WP-CLI and has not opened
	 * wp-admin since has the classes and no tables, and every listing printed a
	 * "table doesn't exist" database error. An autoloaded option, so asking
	 * costs nothing.
	 *
	 * @return bool
	 */
	private function installed(): bool {
		return '' !== (string) get_option( 'frm_db_version', '' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * A page at a time, up to Send4_Adapters::detection_limit(), by name and
	 * then id: forms that share a name (every "Contact Us" copy) have no order
	 * of their own and could change places between two pages.
	 *
	 * Left out, as Formidable's own forms list leaves them out:
	 *
	 * - Templates (`is_template`), which nobody submits.
	 * - Child forms (`parent_form_id`): Pro keeps every repeater and embedded
	 *   form as a form of its own, named after its section, and listing them
	 *   offered forms that can never be submitted on their own.
	 */
	public function detect_forms(): array {
		if ( ! $this->is_available() || ! $this->installed() ) {
			return array();
		}

		global $wpdb;

		$forms = array();
		$limit = Send4_Adapters::detection_limit();

		for ( $offset = 0; $offset < $limit; $offset += Send4_Adapters::DETECTION_PAGE ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, name, parent_form_id, is_template, status
					FROM %i
					WHERE is_template = 0
						AND ( parent_form_id IS NULL OR parent_form_id = 0 )
						AND ( status IS NULL OR status IN ( %s, %s, %s ) )
					ORDER BY name ASC, id ASC
					LIMIT %d OFFSET %d',
					$wpdb->prefix . 'frm_forms',
					self::$listed_statuses[0],
					self::$listed_statuses[1],
					self::$listed_statuses[2],
					min( Send4_Adapters::DETECTION_PAGE, $limit - $offset ),
					$offset
				)
			);

			$rows   = is_array( $rows ) ? $rows : array();
			$fields = $this->fields_by_form( wp_list_pluck( $rows, 'id' ) );

			foreach ( $rows as $row ) {
				$forms[] = $this->describe( $row, isset( $fields[ (int) $row->id ] ) ? $fields[ (int) $row->id ] : array() );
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
	 * Held to the same rules as the list, so a trashed form, a template or a
	 * repeater's child form is not a form here either.
	 */
	public function find_form( $form_id ): ?array {
		$form_id = (string) $form_id;

		if ( ! $this->is_available() || ! $this->installed() || ! ctype_digit( $form_id ) ) {
			return null;
		}

		$row = $this->form_row( (int) $form_id );

		if ( null === $row || ! $this->is_listed( $row ) ) {
			return null;
		}

		$fields = $this->fields_by_form( array( $row->id ) );

		return $this->describe( $row, isset( $fields[ (int) $row->id ] ) ? $fields[ (int) $row->id ] : array() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Priority 30: after Formidable's own form actions (FrmHooksController
	 * hooks FrmFormActionsController::trigger_create_actions at 20), so the
	 * site's own notification email is never held up behind a call to Send4,
	 * and an action that rewrites the entry has done so.
	 *
	 * The third argument, array{is_child:bool}, arrived in a later release
	 * than the hook, hence its default.
	 *
	 * ⚠️ A "Save and Continue" draft is not sent when it is saved: it fires
	 * frm_after_create_entry with is_draft 1, and capture() refuses it. The
	 * visitor finishing it later UPDATES that same entry (FrmEntry::update(),
	 * is_draft 1 → 0) and fires frm_after_update_entry, never the create hook
	 * again, so without the second binding every lead who saved first was lost.
	 * The Abandonment add-on's entries are unfinished in the same way: it saves
	 * what a visitor has typed so far as "In progress" (2) or "Abandoned" (3),
	 * and capture() refuses those as well. See is_unfinished().
	 * Only that transition is sent: any other update — an admin or a visitor
	 * editing an entry that was already sent — must not text anyone twice.
	 */
	public function register_hooks( callable $on_submit ): void {
		$deliver = static function ( $captured ) use ( $on_submit ) {
			if ( $captured instanceof Send4_Submission ) {
				call_user_func( $on_submit, $captured );
			}
		};

		add_action(
			'frm_after_create_entry',
			function ( $entry_id, $form_id, $args = array() ) use ( $deliver ) {
				$deliver( $this->capture( $entry_id, $form_id, $args ) );
			},
			30,
			3
		);

		// Runs just before the row is written (FrmEntry::package_entry_to_update()),
		// so the row still holds the old is_draft and the filter's values the new.
		add_filter(
			'frm_update_entry',
			function ( $new_values, $entry_id = 0 ) {
				$this->note_completion( $new_values, $entry_id );

				return $new_values;
			},
			10,
			2
		);

		// After the answers are saved (FrmEntry::after_update_entry() writes
		// the metas first), at the same priority as the create binding.
		add_action(
			'frm_after_update_entry',
			function ( $entry_id, $form_id = 0 ) use ( $deliver ) {
				$deliver( $this->capture_completed( $entry_id, $form_id ) );
			},
			30,
			2
		);
	}

	/**
	 * Remember an update that turns an unfinished entry into a sent one.
	 *
	 * @param mixed $new_values The columns frm_update_entry is about to write.
	 * @param mixed $entry_id   The entry id.
	 * @return void
	 */
	public function note_completion( $new_values, $entry_id ): void {
		if ( ! is_array( $new_values ) || ! isset( $new_values['is_draft'] ) || ! is_numeric( $entry_id ) || self::SUBMITTED !== (int) $new_values['is_draft'] || ! $this->installed() ) {
			return;
		}

		$entry = $this->entry_row( (int) $entry_id );

		if ( null !== $entry && $this->is_unfinished( (int) $entry->is_draft ) ) {
			$this->completing[ (int) $entry_id ] = true;
		}
	}

	/**
	 * Is this the status of an entry the visitor has not sent yet?
	 *
	 * Every status but two. Formidable's own are 0 (submitted), 1 (draft) and
	 * 4 (spam), and it keeps 2 and 3 for its Abandonment add-on, "In progress"
	 * and "Abandoned" (FrmEntriesHelper::get_entry_statuses()). Holding this to
	 * 1 alone would lose a lead whose entry that add-on saved while they typed:
	 * created as 2, refused by capture(), and finished by an update this did
	 * not count. Formidable reads a status it does not know as a draft too
	 * (FrmEntriesHelper::get_entry_status()), so the rule is its own rather
	 * than a list of the add-ons known today.
	 *
	 * ⚠️ The add-on is paid and no copy of its source could be read. The two
	 * statuses are Lite's and Pro's account of it (Pro 6.34 names them in
	 * FrmProDynamicFieldsController::get_status_to_include()), and its
	 * documentation has the visitor finish the same entry through an edit
	 * link, which is FrmEntry::update(). Should it finish an entry some other
	 * way, neither hook fires and this changes nothing.
	 *
	 * Spam is not unfinished: an entry edited out of spam with FrmEntry::update()
	 * is an admin's doing, long after the visitor left, and texts nobody.
	 *
	 * @param int $status The is_draft an entry holds.
	 * @return bool
	 */
	private function is_unfinished( $status ): bool {
		return self::SUBMITTED !== $status && self::SPAM !== $status;
	}

	/**
	 * A finished entry, once Formidable has saved it; null for any other update.
	 *
	 * @param mixed $entry_id Entry id.
	 * @param mixed $form_id  Form id.
	 * @return Send4_Submission|null
	 */
	public function capture_completed( $entry_id, $form_id ): ?Send4_Submission {
		if ( ! is_numeric( $entry_id ) || ! isset( $this->completing[ (int) $entry_id ] ) ) {
			return null;
		}

		unset( $this->completing[ (int) $entry_id ] );

		return $this->capture( $entry_id, $form_id );
	}

	/**
	 * {@inheritDoc}
	 *
	 * The filter frm_validate_entry runs once per submission at the end of
	 * FrmEntryValidate::validate(), after every field's own checks and the spam
	 * check, with the posted values and the fields that were validated. An
	 * error keyed `field<id>` is drawn under that field, on a page load and in
	 * an AJAX submit alike (FrmEntriesAJAXSubmitController strips the prefix),
	 * and any error at all stops FrmEntriesController::process_entry() before
	 * FrmEntry::create(), so frm_after_create_entry never fires.
	 *
	 * The values are a hook argument, Formidable's own wp_unslash( $_POST ) as
	 * it stood before any field was validated. The one answer this judges is
	 * read as Formidable left it afterwards: see validated_value().
	 *
	 * Priority 5, ahead of the default: Formidable's own field checks have all
	 * run before the filter, and Pro attaches more of its own to it. Running
	 * first means whatever Pro does to the error list afterwards applies to
	 * ours as well.
	 *
	 * ⚠️ Two kinds of request reach this filter that are not a submission,
	 * and validate() leaves both alone before it asks the guard, which logs
	 * and counts a refusal as it answers (read in Pro 6.34):
	 *
	 * - A step back on a multi-page form. Pro's own callback on this filter,
	 *   FrmProFormsHelper::can_submit_form_now() at priority 15, empties the
	 *   error list for it. The visitor was never refused, but the refusal had
	 *   been counted by then.
	 * - A "Save draft" click. Pro drops each field's own errors as it
	 *   validates the field (FrmProEntryMeta::validate()) and leaves this
	 *   filter's alone, and any error left stops FrmEntriesController::
	 *   process_entry() before the entry is created. So an error added here
	 *   kept the draft from being saved at all: nobody could save their
	 *   progress until the phone number was complete.
	 *
	 * See is_saving_draft() and is_going_back().
	 */
	public function register_validation( Send4_Phone_Guard $guard ): void {
		add_filter(
			'frm_validate_entry',
			function ( $errors, $values, $args = array() ) use ( $guard ) {
				return $this->validate( $guard, $errors, $values, $args );
			},
			5,
			3
		);
	}

	/**
	 * Add an error to the mapped phone field when it cannot be texted.
	 *
	 * Every argument is a filter's, and taken as it comes.
	 *
	 * @param Send4_Phone_Guard $guard  The phone guard.
	 * @param mixed             $errors Formidable's errors, keyed `field<id>`.
	 * @param mixed             $values The posted values: form_id, item_meta and the rest.
	 * @param mixed             $args   The exclude list, and posted_fields (5.0.04+).
	 * @return mixed
	 */
	public function validate( Send4_Phone_Guard $guard, $errors, $values, $args = array() ) {
		if ( ! is_array( $errors ) || ! is_array( $values ) || empty( $values['form_id'] ) || ! is_scalar( $values['form_id'] ) ) {
			return $errors;
		}

		$form_id  = (string) absint( $values['form_id'] );
		$form_key = $this->slug() . ':' . $form_id;
		$field_id = $guard->field_id( $form_key );

		if ( '' === $field_id ) {
			return $errors;
		}

		// Not a submission, and nobody is being asked to fix anything.
		if ( $this->is_saving_draft( $values ) || $this->is_going_back( (int) $form_id ) ) {
			return $errors;
		}

		// Nor is an edit of an entry that was submitted long ago, from the
		// entries screen or a Pro front-end edit link. It is never sent to
		// Send4 (only a submission or a finished draft is), and checking it
		// meant an entry stored with a national number before the check was
		// switched on could not be saved again, for a note or a status, until
		// someone rewrote the phone.
		if ( $this->is_edit_of_submitted_entry( $values ) ) {
			return $errors;
		}

		// Already refused by Formidable itself: one message per field.
		if ( ! empty( $errors[ 'field' . $field_id ] ) ) {
			return $errors;
		}

		// Fail open. An error on a field the form no longer has renders
		// nowhere, and the visitor would face a form that refuses to send with
		// nothing on screen to say why.
		$field = $this->validated_field( $args, (int) $form_id, $field_id );

		if ( null === $field ) {
			return $errors;
		}

		if ( '' !== $this->format_conflict( $field ) ) {
			$this->report_format( $form_key, $field_id, $this->format_conflict( $field ) );

			return $errors;
		}

		$message = $guard->reject( $form_key, $this->validated_value( $values, $field_id ) );

		if ( '' !== $message ) {
			// Escaped here, as for Fluent Forms, Forminator and Ninja Forms: a
			// field error is HTML to Formidable. Its script puts one into the
			// page as it comes (addFieldError() in formidable.js), and a page
			// render puts it in place of [error] the same way. The message is
			// plain text by contract, and a site's own wording with a < or an
			// & in it must show as it was written.
			$errors[ 'field' . $field_id ] = esc_html( $message );
		}

		return $errors;
	}

	/**
	 * The mapped field's answer as Formidable left it after validating it.
	 *
	 * ⚠️ Not the value in $values. That array is a copy of the request taken
	 * before any field was validated, and Formidable Pro changes an answer
	 * while it validates: a field hidden by conditional logic, in a hidden
	 * section, on a skipped page or left out by the shortcode has its value
	 * emptied and its own error removed (FrmProEntryMeta::validate()), and
	 * the result is written back to the request, where Formidable reads it
	 * to store the entry (FrmEntriesHelper::set_posted_value()). A phone
	 * field that was filled in and then hidden still had its number in the
	 * copy: judged from there it was refused, and the visitor was left with
	 * a form that would not send and an error on a field they could not see.
	 *
	 * The request is read for that one value, which Formidable has checked and
	 * is about to store, and it is only judged here. Where the request has no
	 * such answer the copy is used.
	 *
	 * @param array  $values   The filter's copy of the posted values.
	 * @param string $field_id Mapped field id.
	 * @return mixed
	 */
	private function validated_value( array $values, $field_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Formidable's own request, after its own checks; the value is judged, never stored or printed.
		if ( isset( $_POST['item_meta'] ) && is_array( $_POST['item_meta'] ) && array_key_exists( $field_id, $_POST['item_meta'] ) ) {
			return wp_unslash( $_POST['item_meta'][ $field_id ] );
		}
		// phpcs:enable

		$posted = isset( $values['item_meta'] ) && is_array( $values['item_meta'] ) ? $values['item_meta'] : array();

		return isset( $posted[ $field_id ] ) ? $posted[ $field_id ] : '';
	}

	/**
	 * Is this request saving a draft rather than sending the form?
	 *
	 * The test is FrmEntry::get_is_draft_value()'s, on the same posted values:
	 * with frm_saving_draft at 1 the entry is stored as a draft, which
	 * capture() never sends. It is checked when the visitor finishes it, a
	 * request that carries no such flag.
	 *
	 * @param array $values The posted values.
	 * @return bool
	 */
	private function is_saving_draft( array $values ): bool {
		return isset( $values['frm_saving_draft'] ) && is_scalar( $values['frm_saving_draft'] ) && self::DRAFT === (int) $values['frm_saving_draft'];
	}

	/**
	 * Is this request saving changes to an entry already submitted?
	 *
	 * Formidable sends the entry's id with an edit and none with a new
	 * submission (FrmEntryValidate::is_new_submission() asks the same). A
	 * draft being finished has an id too, and is checked: that is the moment
	 * it becomes a lead.
	 *
	 * @param array $values The values Formidable is validating.
	 * @return bool
	 */
	private function is_edit_of_submitted_entry( array $values ): bool {
		$entry_id = isset( $values['id'] ) && is_scalar( $values['id'] ) ? absint( $values['id'] ) : 0;

		if ( 0 === $entry_id || ! $this->installed() ) {
			return false;
		}

		$entry = $this->entry_row( $entry_id );

		return null !== $entry && self::SUBMITTED === (int) $entry->is_draft;
	}

	/**
	 * Is this request a step back to an earlier page of a multi-page form?
	 *
	 * Pages are Pro's, and so is the answer: Formidable Lite has no pages and
	 * no such request. Asked the way Lite itself reaches for a Pro helper,
	 * only when it is there to call. FrmProFormsHelper::going_to_prev() is
	 * public, static and takes the form id in every Pro read, 3.05 to 6.34,
	 * and it is what Pro's own callback asks before it empties the errors.
	 *
	 * @param int $form_id Form id.
	 * @return bool
	 */
	private function is_going_back( $form_id ): bool {
		$helper = 'FrmProFormsHelper::going_to_prev';

		return is_callable( $helper ) && (bool) call_user_func( $helper, $form_id );
	}

	/**
	 * The mapped field, as this submission validated it, or null.
	 *
	 * From the posted_fields Formidable hands the filter when it does: those
	 * are the fields it just checked, which on a Pro multi-page form may be
	 * one page's. An older release passes none, and the form's own field row
	 * is read instead. Only a top-level field of this form counts: a
	 * repeater's fields belong to its child form, and are never mapped.
	 *
	 * @param mixed  $args     The filter's third argument.
	 * @param int    $form_id  Form id.
	 * @param string $field_id Mapped field id.
	 * @return array{id:string,type:string,field_options:array}|null
	 */
	private function validated_field( $args, $form_id, $field_id ): ?array {
		if ( is_array( $args ) && isset( $args['posted_fields'] ) && is_array( $args['posted_fields'] ) ) {
			foreach ( $args['posted_fields'] as $posted ) {
				if ( ! is_object( $posted ) || ! isset( $posted->id ) || (string) $posted->id !== $field_id ) {
					continue;
				}

				if ( isset( $posted->form_id ) && (int) $posted->form_id !== $form_id ) {
					return null;
				}

				$options = isset( $posted->field_options ) ? $this->decode( $posted->field_options ) : array();

				return array(
					'id'            => $field_id,
					'type'          => isset( $posted->type ) ? (string) $posted->type : '',
					'field_options' => is_array( $options ) ? $options : array(),
				);
			}

			return null;
		}

		$fields = $this->fields_by_form( array( $form_id ) );

		foreach ( isset( $fields[ $form_id ] ) ? $fields[ $form_id ] : array() as $field ) {
			if ( $field['id'] === $field_id ) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * Why one of Send4's phone checks cannot run beside this field's own
	 * format, or '' when nothing stands in the way.
	 *
	 * A phone field's Format setting (field_options['format']) is one of:
	 *
	 * - '' (None): Formidable still holds the field to its default pattern
	 *   (FrmEntryValidate::default_phone_format()), and prints it as the
	 *   input's pattern attribute. That pattern accepts +37060012345 and every
	 *   E.164 number of ten or more digits, which is what the picker sends
	 *   once it sees a pattern that refuses spaces. Nothing in the way.
	 * - `international`: Pro's own intl-tel-input picker, which already makes
	 *   the visitor choose a country. A second picker on the same input would
	 *   fight it, and the country code Send4 checks for is already there.
	 * - anything else: a format the owner typed — (999) 999-9999, or a
	 *   regular expression. Formidable refuses whatever does not match it, in
	 *   the browser and on the server. A national mask can never match a
	 *   number with a country code, so with Send4's check on as well no number
	 *   at all would pass, and the picker's number would be refused by
	 *   Formidable. The owner chose the format on the field, so it wins.
	 *
	 * A text field mapped as the phone has the same Format setting, and
	 * Formidable validates a text field that has one as a phone number
	 * (FrmEntryValidate::validate_phone_field), so the same holds.
	 *
	 * @param array $field Field, as fields_by_form() describes it.
	 * @return string '', `international` or `custom`.
	 */
	public function format_conflict( array $field ): string {
		$options = isset( $field['field_options'] ) && is_array( $field['field_options'] ) ? $field['field_options'] : array();
		$format  = isset( $options['format'] ) && is_scalar( $options['format'] ) ? trim( (string) $options['format'] ) : '';

		if ( '' === $format ) {
			return '';
		}

		return 'international' === $format ? 'international' : 'custom';
	}

	/**
	 * The same question of one of a form's fields, by id.
	 *
	 * For the country picker, which learns only the form as it renders.
	 *
	 * @param int|string $form_id  Form id.
	 * @param string     $field_id Field id.
	 * @return string '' as well when the form has no such field.
	 */
	public function field_format_conflict( $form_id, $field_id ): string {
		$form_id = (string) $form_id;

		if ( '' === (string) $field_id || ! ctype_digit( $form_id ) ) {
			return '';
		}

		$fields = $this->fields_by_form( array( (int) $form_id ) );

		foreach ( isset( $fields[ (int) $form_id ] ) ? $fields[ (int) $form_id ] : array() as $field ) {
			if ( $field['id'] === (string) $field_id ) {
				return $this->format_conflict( $field );
			}
		}

		return '';
	}

	/**
	 * Say, once a day per field and check, that one of the phone checks is off.
	 *
	 * Pro's international format needs no warning — it does what the check is
	 * for — but it is said once at info level, so an owner who switched the
	 * check on and never sees it refuse anything can find out why.
	 *
	 * @param string $form_key Form key.
	 * @param string $field_id Field id.
	 * @param string $reason   `international` or `custom`, from format_conflict().
	 * @param string $check    `validation`, or `picker` for the country picker.
	 * @return void
	 */
	public function report_format( $form_key, $field_id, $reason, $check = 'validation' ): void {
		$picker = 'picker' === $check;
		$flag   = self::FORMAT_NOTICE . md5( $form_key . '|' . $field_id . '|' . $reason . ( $picker ? '|picker' : '' ) );

		if ( get_transient( $flag ) ) {
			return;
		}

		set_transient( $flag, 1, DAY_IN_SECONDS );

		if ( 'international' === $reason ) {
			$level   = 'info';
			$message = $picker
				? 'The country picker is off for this field: it uses Formidable\'s International phone format, which has a country picker of its own.'
				: 'Send4\'s phone validation is off for this field: it uses Formidable\'s International phone format, which already asks for the country.';
		} else {
			$level   = 'warning';
			$message = $picker
				? 'The country picker is off for this field: it has a Formidable phone format of its own, which would refuse the number the picker sends. Set the field\'s Format to None in Formidable to use the picker.'
				: 'Phone validation is off for this field: it has a Formidable phone format of its own, and a number with a country code may never match it. Set the field\'s Format to None in Formidable to let Send4 check numbers.';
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
	 * Build a submission from a stored Formidable entry.
	 *
	 * Nothing is sent for an entry that is not a submitted, top-level one,
	 * following what FrmFormActionsController::trigger_actions() skips before
	 * it sends the site's own notifications:
	 *
	 * - Spam. Since Formidable 7.0 a submission its spam checks flag is not
	 *   refused but saved, with is_draft = 4, so the bot sees the normal
	 *   success message — and frm_after_create_entry fires for it like any
	 *   other. Texting whoever's number a spambot typed in is the worst
	 *   outcome this plugin has.
	 * - A draft (is_draft = 1), saved by Pro's "Save draft" button, and an
	 *   entry the Abandonment add-on saved while the visitor was still typing
	 *   (2 and 3). Each is sent when it is finished: see register_hooks().
	 * - A child entry: Pro saves each repeater row and embedded form as an
	 *   entry of the child form, fires this hook for each with is_child, and
	 *   the answers belong to the parent submission.
	 * - An import. FrmXMLHelper defines WP_IMPORTING and creates entries
	 *   through the same path, so importing last year's leads would otherwise
	 *   text every one of them.
	 *
	 * @param mixed $entry_id The entry id.
	 * @param mixed $form_id  The form id, as Formidable passes it.
	 * @param mixed $args     array{is_child:bool}.
	 * @return Send4_Submission|null
	 */
	public function capture( $entry_id, $form_id, $args = array() ): ?Send4_Submission {
		if ( ! is_numeric( $entry_id ) || (int) $entry_id <= 0 || ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) ) {
			return null;
		}

		if ( is_array( $args ) && ! empty( $args['is_child'] ) ) {
			return null;
		}

		$entry = $this->entry_row( (int) $entry_id );

		if ( null === $entry || self::SUBMITTED !== (int) $entry->is_draft || ! empty( $entry->parent_item_id ) ) {
			return null;
		}

		if ( is_numeric( $form_id ) && (int) $form_id !== (int) $entry->form_id ) {
			return null;
		}

		$form = $this->form_row( (int) $entry->form_id );

		if ( null === $form || ! empty( $form->parent_form_id ) ) {
			return null;
		}

		$fields = $this->fields_by_form( array( $form->id ) );
		$fields = isset( $fields[ (int) $form->id ] ) ? $fields[ (int) $form->id ] : array();
		$metas  = $this->metas_for( (int) $entry->id );

		$captured = array();

		foreach ( $fields as $field ) {
			$captured[] = Send4_Submission::field(
				$field['id'],
				$field['label'],
				$this->value_for( $field, isset( $metas[ $field['id'] ] ) ? $metas[ $field['id'] ] : '' )
			);
		}

		return new Send4_Submission(
			$this->slug() . ':' . $form->id,
			(string) wp_unslash( (string) $form->name ),
			$captured,
			(string) $entry->id
		);
	}

	/**
	 * One answer, in the shape Send4 should see.
	 *
	 * - name: Formidable stores first, middle and last as one array, and
	 *   draws them in the field's own name_layout (FrmFieldName::
	 *   prepare_display_value()), so they are joined the same way, with a
	 *   space. Send4_Normalizer would have joined them with a comma.
	 * - address: an array keyed line1, line2, city, state, zip, country,
	 *   joined in that order with ", ".
	 * - checkboxes and multiple dropdowns: a list, which Send4_Normalizer
	 *   joins with ", " like every other plugin's multi-value field.
	 * - file (Pro): the file's URL, or several joined with ", ". See
	 *   file_urls().
	 * - everything else: the stored string.
	 *
	 * ⚠️ What a visitor typed is sent as typed and never decoded. A text
	 * answer is stored exactly as it was typed, so one that reads as a
	 * serialized array (`a:1:{i:0;s:5:"hello";}`) would otherwise reach Send4
	 * as something the visitor did not write, and decoding is the one place
	 * here where what they typed is parsed rather than passed on.
	 *
	 * @param array $field Field, as fields_by_form() describes it.
	 * @param mixed $raw   meta_value, as stored.
	 * @return mixed
	 */
	private function value_for( array $field, $raw ) {
		if ( in_array( $field['type'], self::$typed_types, true ) ) {
			return is_scalar( $raw ) ? (string) wp_unslash( (string) $raw ) : '';
		}

		$value = wp_unslash( $this->decode( $raw ) );

		if ( 'file' === $field['type'] ) {
			return $this->file_urls( $value );
		}

		if ( ! is_array( $value ) ) {
			return is_scalar( $value ) ? (string) $value : '';
		}

		if ( 'name' === $field['type'] ) {
			$layout = isset( $field['field_options']['name_layout'] ) ? (string) $field['field_options']['name_layout'] : '';

			switch ( $layout ) {
				case 'last_first':
					$order = array( 'last', 'first' );
					break;
				case 'first_middle_last':
					$order = array( 'first', 'middle', 'last' );
					break;
				default:
					$order = array( 'first', 'last' );
			}

			return $this->join_parts( $value, $order, ' ' );
		}

		if ( 'address' === $field['type'] ) {
			return $this->join_parts( $value, array( 'line1', 'line2', 'city', 'state', 'zip', 'country' ), ', ' );
		}

		return array_values( $value );
	}

	/**
	 * An upload's URL, or several joined with ", ", as the Forminator adapter
	 * sends them.
	 *
	 * Pro's File Upload field puts each file in the media library and stores
	 * the attachment's id: one id, or a list when the field takes several
	 * files. Sent as stored, the lead's photo reached Send4 as "1532", which
	 * neither a flow nor the assistant can open.
	 *
	 * Only an id becomes anything. One whose attachment is gone has no URL
	 * and is left out, and so is whatever else the meta might hold. On a site
	 * that protects its uploads Pro filters wp_get_attachment_url() itself
	 * (FrmProFileField::filter_attachment_url()), so the link is the one Pro
	 * hands out for the file, with whatever it asks of whoever opens it.
	 *
	 * @param mixed $value The decoded answer: an attachment id, or a list of them.
	 * @return string
	 */
	private function file_urls( $value ): string {
		$urls = array();

		foreach ( is_array( $value ) ? $value : array( $value ) as $id ) {
			if ( ! is_scalar( $id ) || ! ctype_digit( (string) $id ) ) {
				continue;
			}

			$url = wp_get_attachment_url( (int) $id );

			if ( is_string( $url ) && '' !== $url ) {
				$urls[] = $url;
			}
		}

		return implode( ', ', $urls );
	}

	/**
	 * The named parts of a composite answer that are filled in, joined.
	 *
	 * @param array    $value     The decoded answer.
	 * @param string[] $order     Part keys, in the order to join them.
	 * @param string   $separator Separator.
	 * @return string
	 */
	private function join_parts( array $value, array $order, $separator ): string {
		$parts = array();

		foreach ( $order as $key ) {
			$part = isset( $value[ $key ] ) && is_scalar( $value[ $key ] ) ? trim( (string) $value[ $key ] ) : '';

			if ( '' !== $part ) {
				$parts[] = $part;
			}
		}

		return implode( $separator, $parts );
	}

	/**
	 * One form, as detect_forms() lists it.
	 *
	 * @param object $row    The form's frm_forms row.
	 * @param array  $fields Its fields, from fields_by_form().
	 * @return array{key:string,id:string,title:string,fields:array}
	 * @phpstan-param FrmFormRow $row
	 */
	private function describe( $row, array $fields ): array {
		$described = array();

		foreach ( $fields as $field ) {
			$described[] = array(
				'id'      => $field['id'],
				'label'   => $field['label'],
				'type'    => $field['type'],
				'options' => $field['options'],
			);
		}

		return array(
			'key'    => $this->slug() . ':' . $row->id,
			'id'     => (string) $row->id,
			'title'  => (string) wp_unslash( (string) $row->name ),
			'fields' => $described,
		);
	}

	/**
	 * Is this form row one the list includes?
	 *
	 * @param object $row A frm_forms row.
	 * @return bool
	 * @phpstan-param FrmFormRow $row
	 */
	private function is_listed( $row ): bool {
		$status = null === $row->status ? '' : (string) $row->status;

		return 0 === (int) $row->is_template
			&& empty( $row->parent_form_id )
			&& in_array( $status, self::$listed_statuses, true );
	}

	/**
	 * One frm_forms row by id, whatever its status.
	 *
	 * @param int $form_id Form id.
	 * @return object|null
	 * @phpstan-return FrmFormRow|null
	 */
	private function form_row( $form_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, name, parent_form_id, is_template, status FROM %i WHERE id = %d',
				$wpdb->prefix . 'frm_forms',
				$form_id
			)
		);
	}

	/**
	 * One frm_items row by id.
	 *
	 * @param int $entry_id Entry id.
	 * @return object|null
	 * @phpstan-return FrmEntryRow|null
	 */
	private function entry_row( $entry_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, form_id, parent_item_id, is_draft FROM %i WHERE id = %d',
				$wpdb->prefix . 'frm_items',
				$entry_id
			)
		);
	}

	/**
	 * An entry's answers, keyed by field id.
	 *
	 * Rows with field_id 0 are Formidable's own bookkeeping — the duplicate
	 * check's unique_id and the captcha score — and are not answers.
	 *
	 * @param int $entry_id Entry id.
	 * @return array<string,string>
	 */
	private function metas_for( $entry_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT field_id, meta_value FROM %i WHERE item_id = %d AND field_id <> 0 ORDER BY id ASC',
				$wpdb->prefix . 'frm_item_metas',
				$entry_id
			)
		);

		$metas = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$metas[ (string) $row->field_id ] = (string) $row->meta_value;
		}

		return $metas;
	}

	/**
	 * The mappable fields of some forms, in the order the builder shows them,
	 * keyed by form id. One query for a whole page of forms.
	 *
	 * Only each form's own fields: a repeater's or embedded form's fields
	 * carry the child form's id, and are not asked for.
	 *
	 * @param array $form_ids Form ids.
	 * @return array<int,array<int,array>>
	 * @phpstan-return array<int,array<int,FrmField>>
	 */
	private function fields_by_form( array $form_ids ): array {
		$form_ids = array_values( array_unique( array_filter( array_map( 'intval', $form_ids ) ) ) );

		if ( array() === $form_ids || ! $this->installed() ) {
			return array();
		}

		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $form_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a run of %d, one per id, filled by prepare().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, form_id, name, type, options, field_options
				FROM %i
				WHERE form_id IN ( {$placeholders} )
				ORDER BY form_id ASC, field_order ASC, id ASC",
				array_merge( array( $wpdb->prefix . 'frm_fields' ), $form_ids )
			)
		);
		// phpcs:enable

		$fields = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$type = strtolower( (string) $row->type );

			if ( in_array( $type, self::$ignored_types, true ) ) {
				continue;
			}

			$field_options = wp_unslash( $this->decode( $row->field_options ) );
			$field_options = is_array( $field_options ) ? $field_options : array();

			$fields[ (int) $row->form_id ][] = array(
				'id'            => (string) $row->id,
				'label'         => (string) wp_unslash( (string) $row->name ),
				'type'          => $type,
				'options'       => in_array( $type, self::$choice_types, true ) ? $this->choices_for( $row->options, $field_options ) : array(),
				'field_options' => $field_options,
			);
		}

		return $fields;
	}

	/**
	 * The choices of a pick-list field, as they will REACH Send4.
	 *
	 * ⚠️ Which half depends on the field's "Use separate values" setting,
	 * exactly as FrmFieldsController::check_value() decides what the radio,
	 * checkbox or option posts — and the posted string is what is stored, and
	 * what capture() reads:
	 *
	 * - off (the default): the LABEL, even where a value was once typed.
	 * - on: the VALUE, and the label where the value is missing.
	 *
	 * An "Other" choice (key other_N, Pro) is left out: what it stores is the
	 * text the visitor typed beside it, never its label.
	 *
	 * @param mixed $stored        The options column, as stored.
	 * @param array $field_options The field's decoded field_options.
	 * @return array<int,string>
	 */
	private function choices_for( $stored, array $field_options ): array {
		$choices = wp_unslash( $this->decode( $stored ) );

		if ( ! is_array( $choices ) ) {
			return array();
		}

		$separate = ! empty( $field_options['separate_value'] );
		$options  = array();

		foreach ( $choices as $key => $choice ) {
			if ( 0 === strpos( (string) $key, 'other_' ) ) {
				continue;
			}

			if ( is_array( $choice ) ) {
				$label  = isset( $choice['label'] ) && is_scalar( $choice['label'] ) ? (string) $choice['label'] : '';
				$value  = isset( $choice['value'] ) && is_scalar( $choice['value'] ) ? (string) $choice['value'] : '';
				$choice = $separate && '' !== $value ? $value : $label;
			}

			$choice = is_scalar( $choice ) ? trim( (string) $choice ) : '';

			// '0' is a legitimate choice, so compare against the empty string.
			if ( '' !== $choice && ! in_array( $choice, $options, true ) ) {
				$options[] = $choice;
			}
		}

		return $options;
	}

	/**
	 * A stored array back as an array; anything else untouched.
	 *
	 * Formidable serializes every array it stores (FrmEntryMeta::
	 * add_entry_meta(), FrmField::create()). It reads them back with a string
	 * parser of its own, FrmAppHelper::maybe_unserialize_array(), which only
	 * exists since 6.2; this is unserialize() with classes refused instead,
	 * one path on every release and the one the suite exercises. An answer is
	 * visitor data, and an object in it would be an injection hole for the
	 * sake of formatting: with allowed_classes off none can be built, and a
	 * decoded array holding anything but scalars is discarded all the same.
	 *
	 * ⚠️ The serialized string is not always Formidable's own. serialize()
	 * writes it around an array answer, but a field can also store whatever
	 * string was posted to it, and a visitor can post one that parses. So
	 * what comes out is checked by is_plain(), references included.
	 *
	 * Nothing is JSON-decoded: Formidable writes JSON only into default_value,
	 * which is never read here, and a visitor may well type JSON into a field.
	 *
	 * @param mixed $value Stored value.
	 * @return mixed
	 */
	private function decode( $value ) {
		if ( ! is_string( $value ) || 0 !== strpos( $value, 'a:' ) || ! is_serialized( $value ) ) {
			return $value;
		}

		// A malformed string is passed on as stored, without a notice.
		$parsed = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged

		return is_array( $parsed ) && $this->is_plain( $parsed ) ? $parsed : $value;
	}

	/**
	 * Does a decoded array hold only scalars and arrays of them, each its own?
	 *
	 * ⚠️ unserialize() builds references (`R:`) whether or not it may build
	 * classes, and `a:1:{i:0;R:1;}` is an array that holds itself: walking it
	 * never ends, and PHP dies of it. Nothing serialize() made of an array of
	 * answers has a reference in it, so one anywhere means the string is not
	 * Formidable's, and the answer is passed on as stored. Asked of each
	 * element before it is entered.
	 *
	 * @param array $value Decoded array.
	 * @return bool
	 */
	private function is_plain( array $value ): bool {
		foreach ( $value as $key => $item ) {
			if ( null !== ReflectionReference::fromArrayElement( $value, $key ) ) {
				return false;
			}

			if ( is_array( $item ) ? ! $this->is_plain( $item ) : null !== $item && ! is_scalar( $item ) ) {
				return false;
			}
		}

		return true;
	}
}
