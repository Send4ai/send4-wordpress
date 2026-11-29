<?php
/**
 * Hand-written Fluent Forms stubs, for static analysis only.
 *
 * Fluent Forms is not a dev dependency, so PHPStan never sees the plugin.
 * Send4_Adapter_Fluentforms touches almost none of it on purpose: it checks
 * one constant, reads the plugin's two tables with $wpdb, and takes the form
 * and the submitted data as hook arguments. This declares that constant, and
 * the model the hooks pass as `$form`, so the shape the adapter reads off it
 * is written down somewhere checkable.
 *
 * Only the surface the adapter relies on is declared. The source of truth is
 * Fluent Forms 6.2.17: fluentform.php and app/Models/Form.php.
 *
 * @package Send4
 */

namespace {

	/**
	 * Defined at the top of fluentform.php, before plugins_loaded.
	 */
	define( 'FLUENTFORM_VERSION', '6.2.17' );
}

namespace FluentForm\App\Models {

	/**
	 * A row of {prefix}fluentform_forms, as fluentform/submission_inserted,
	 * fluentform/validation_errors and fluentform/before_form_render pass it.
	 *
	 * The columns are read as properties through the ORM's __get, and
	 * isset() answers through __isset.
	 *
	 * @property int         $id
	 * @property string      $title
	 * @property string|null $status      `published` or `unpublished`.
	 * @property string|null $form_fields The builder tree as JSON: {"fields":[…],"submitButton":{…}}.
	 * @property int         $has_payment
	 * @property string|null $type        `form`, or `post` for a post form.
	 */
	class Form {

		/**
		 * Read a column.
		 *
		 * @param string $key Column.
		 * @return mixed
		 */
		public function __get( $key ) {}

		/**
		 * Whether a column is set.
		 *
		 * @param string $key Column.
		 * @return bool
		 */
		public function __isset( $key ) {}
	}
}
