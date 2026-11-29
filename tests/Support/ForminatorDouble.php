<?php
/**
 * Runtime stand-ins for the three Forminator classes the adapter touches.
 *
 * Forminator is not a dev dependency, so without these its adapter would never
 * be available: is_available() is a class_exists() pair. The forms themselves
 * need no double. Forminator keeps them as `forminator_forms` posts with their
 * definition in the `forminator_form_meta` post meta, and the tests seed
 * exactly that, so detection runs against the storage a real site has.
 *
 * Loaded from tests/bootstrap.php, and again by the Forminator tests. The
 * classes then stay for the whole run, which is harmless: the bootstrap loads
 * this once WordPress has booted, after the plugin's own plugins_loaded
 * registration, so the adapter's hooks are only ever wired up by a test that
 * asks for them.
 *
 * Only the surface the adapter touches is declared.
 *
 * @package Send4
 */

if ( ! class_exists( 'Forminator' ) ) {

	/**
	 * Marker class; the adapter only ever checks that it exists.
	 */
	class Forminator {} // phpcs:ignore
}

if ( ! class_exists( 'Forminator_API' ) ) {

	/**
	 * Marker class; the adapter only ever checks that it exists.
	 */
	class Forminator_API {} // phpcs:ignore
}

if ( ! class_exists( 'Forminator_Form_Entry_Model' ) ) {

	/**
	 * The entry Forminator passes to forminator_custom_form_submit_before_set_fields.
	 *
	 * The real one loads itself from Forminator's entry tables in its
	 * constructor. Here the properties are set by hand.
	 */
	class Forminator_Form_Entry_Model { // phpcs:ignore

		/**
		 * Entry id; 0 when the form does not store submissions.
		 *
		 * @var int
		 */
		public $entry_id = 0;

		/**
		 * The form id.
		 *
		 * @var int
		 */
		public $form_id;

		/**
		 * 'active', 'spam', 'draft', 'abandoned' or 'pending'.
		 *
		 * @var string
		 */
		public $status = 'active';

		/**
		 * Set when Forminator's spam check caught the entry; what marks spam
		 * on a Forminator whose entries have no status.
		 *
		 * @var bool|int
		 */
		public $is_spam = false;

		/**
		 * Set on a saved draft; what marks a draft on a Forminator whose
		 * entries have no status.
		 *
		 * @var string|null
		 */
		public $draft_id;

		/**
		 * The entry's meta, by key: array{id:int,value:mixed}.
		 *
		 * @var array<string,array>
		 */
		public $meta_data = array();

		/**
		 * Build an entry.
		 *
		 * @param int    $entry_id Entry id.
		 * @param int    $form_id  Form id.
		 * @param string $status   Status.
		 */
		public function __construct( $entry_id = 0, $form_id = 0, $status = 'active' ) {
			$this->entry_id = (int) $entry_id;
			$this->form_id  = (int) $form_id;
			$this->status   = (string) $status;
		}

		/**
		 * One meta value, as the real model reads it.
		 *
		 * @param string $name    Meta key.
		 * @param mixed  $default What to answer when there is none.
		 * @return mixed
		 */
		public function get_meta( $name, $default = '' ) {
			return isset( $this->meta_data[ $name ]['value'] ) ? $this->meta_data[ $name ]['value'] : $default;
		}
	}
}
