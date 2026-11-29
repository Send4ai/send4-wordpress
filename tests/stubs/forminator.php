<?php
/**
 * Hand-written Forminator stubs, for static analysis only.
 *
 * Forminator is not installed in CI, so without these PHPStan reports the
 * adapter's class_exists() guards as always false and the entry it is handed
 * as an unknown class.
 *
 * Only the surface Send4_Adapter_Forminator touches is declared. Forms are read
 * as posts and post meta, which the WordPress stubs already cover.
 *
 * @see https://wordpress.org/plugins/forminator/
 * @package Send4
 */

/**
 * The main plugin class, defined by forminator.php.
 */
class Forminator {}

/**
 * Forminator's public API, loaded by forminator.php on every request.
 */
class Forminator_API {}

/**
 * One stored submission (library/model/class-form-entry-model.php).
 */
class Forminator_Form_Entry_Model {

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
	 * One meta value.
	 *
	 * @param string $name    Meta key.
	 * @param mixed  $default What to answer when there is none.
	 * @return mixed
	 */
	public function get_meta( $name, $default = '' ) {
		return $default;
	}
}
