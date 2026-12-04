<?php
/**
 * Hand-written Gravity Forms stubs, for static analysis only.
 *
 * Gravity Forms is a paid plugin, so it is never installed in CI and its
 * adapter is never executed there. Without these, PHPStan reports the adapter's
 * class_exists() guards as always false and every GFAPI call as unknown.
 *
 * Only the surface Send4_Adapter_Gravityforms touches is declared.
 *
 * @see https://docs.gravityforms.com/api-functions/
 * @package Send4
 */

/**
 * Marker class the adapter checks for.
 */
class GFForms {}

/**
 * The Gravity Forms API.
 */
class GFAPI {

	/**
	 * Every form definition.
	 *
	 * Entries in the returned array can be arrays or GF_Field-carrying objects
	 * depending on the Gravity Forms version, which is why the adapter checks.
	 *
	 * @param bool $active  Only active forms.
	 * @param bool $trash   Only trashed forms.
	 * @return array<int,mixed>
	 */
	public static function get_forms( $active = true, $trash = false ) {}

	/**
	 * One form definition.
	 *
	 * @param int|string $form_id Form id.
	 * @return mixed
	 */
	public static function get_form( $form_id ) {}

	/**
	 * One entry.
	 *
	 * @param int|string $entry_id Entry id.
	 * @return mixed
	 */
	public static function get_entry( $entry_id ) {}
}

/**
 * The model behind GFAPI.
 */
class GFFormsModel {

	/**
	 * Form ids, without loading the forms.
	 *
	 * @param bool|null $active      Only active (true) or inactive (false) forms; null for both.
	 * @param bool|null $trash       Only trashed (true) or untrashed (false) forms; null for both.
	 * @param string    $sort_column Column to sort on.
	 * @param string    $sort_dir    ASC or DESC.
	 * @return array<int,string>
	 */
	public static function get_form_ids( $active = true, $trash = false, $sort_column = 'id', $sort_dir = 'ASC' ) {}
}

/**
 * Read an entry's meta.
 *
 * @param int    $entry_id Entry id.
 * @param string $meta_key Meta key.
 * @param int    $form_id  Form id.
 * @return mixed
 */
function gform_get_meta( $entry_id, $meta_key, $form_id = null ) {}

/**
 * Write an entry's meta.
 *
 * @param int    $entry_id   Entry id.
 * @param string $meta_key   Meta key.
 * @param mixed  $meta_value Value.
 * @param int    $form_id    Form id.
 * @return void
 */
function gform_update_meta( $entry_id, $meta_key, $meta_value, $form_id = null ) {}

/**
 * Delete an entry's meta.
 *
 * @param int    $entry_id Entry id.
 * @param string $meta_key Meta key.
 * @return void
 */
function gform_delete_meta( $entry_id, $meta_key = '' ) {}
