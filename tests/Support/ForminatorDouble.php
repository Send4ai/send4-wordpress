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
 * Required by the Forminator tests themselves rather than by tests/bootstrap.php.
 * Once loaded the classes stay for the rest of the run, which is harmless: the
 * adapter is not in Send4_Adapters' built-in list, so it is only ever wired up
 * by a test that adds it through the send4_form_adapters filter.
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
	}
}
