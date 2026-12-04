<?php
/**
 * Runtime stand-ins for the two Gravity Forms classes the adapter looks for.
 *
 * Gravity Forms is a paid plugin, so it can never be a dev dependency and its
 * adapter would otherwise be invisible to Send4_Adapters: is_available() is a
 * class_exists() pair, so without these the adapter is never registered and
 * `gform_after_submission` is never wired up — which is exactly the wiring
 * these doubles exist to let the suite test.
 *
 * Loaded from tests/bootstrap.php *after* WordPress has booted, so the plugin's
 * own plugins_loaded registration has already happened by the time they appear.
 * A test that wants the adapter hooked asks for it explicitly, through
 * Send4_Test_Case::registerAdapterHooks().
 *
 * Only the surface the adapter touches is declared. The envelope itself is
 * built from tests/fixtures/gravityforms/*, not from these.
 *
 * @package Send4
 */

if ( ! class_exists( 'GFForms' ) ) {

	/**
	 * Marker class; the adapter only ever checks that it exists.
	 */
	class GFForms {} // phpcs:ignore
}

if ( ! class_exists( 'GFAPI' ) ) {

	/**
	 * The slice of the Gravity Forms API the adapter calls.
	 */
	class GFAPI { // phpcs:ignore

		/**
		 * Form definitions the double should report.
		 *
		 * @var array<int,array>
		 */
		public static $forms = array();

		/**
		 * Mirror of GFAPI::get_forms().
		 *
		 * @param bool $active Only active forms.
		 * @param bool $trash  Only trashed forms.
		 * @return array<int,array>
		 */
		public static function get_forms( $active = true, $trash = false ) {
			unset( $active, $trash );

			return self::$forms;
		}

		/**
		 * Mirror of GFAPI::get_form(): one of $forms by id, or false.
		 *
		 * @param int|string $form_id Form id.
		 * @return array|false
		 */
		public static function get_form( $form_id ) {
			++self::$loaded;

			foreach ( self::$forms as $form ) {
				if ( is_array( $form ) && isset( $form['id'] ) && (string) $form['id'] === (string) $form_id ) {
					return $form;
				}
			}

			return false;
		}

		/**
		 * How many forms get_form() has loaded, for tests that count.
		 *
		 * @var int
		 */
		public static $loaded = 0;
	}
}

if ( ! class_exists( 'GFFormsModel' ) ) {

	/**
	 * The slice of GFFormsModel the adapter calls.
	 */
	class GFFormsModel { // phpcs:ignore

		/**
		 * Mirror of GFFormsModel::get_form_ids(): the ids of GFAPI::$forms
		 * that are active and not in the trash.
		 *
		 * @param bool|null $active Only active forms.
		 * @param bool|null $trash  Only trashed forms.
		 * @return array<int,string>
		 */
		public static function get_form_ids( $active = true, $trash = false ) {
			$ids = array();

			foreach ( GFAPI::$forms as $form ) {
				if ( ! is_array( $form ) || empty( $form['id'] ) ) {
					continue;
				}

				if ( null !== $active && ( isset( $form['is_active'] ) ? (bool) $form['is_active'] : true ) !== (bool) $active ) {
					continue;
				}

				if ( null !== $trash && ! empty( $form['is_trash'] ) !== (bool) $trash ) {
					continue;
				}

				$ids[] = (string) $form['id'];
			}

			return $ids;
		}
	}
}

if ( ! function_exists( 'gform_get_meta' ) ) {

	/**
	 * Entry meta the doubles below keep, by entry id then key.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	$GLOBALS['send4_gf_entry_meta'] = array();

	/**
	 * Mirror of gform_get_meta().
	 *
	 * @param int    $entry_id Entry id.
	 * @param string $meta_key Meta key.
	 * @return mixed
	 */
	function gform_get_meta( $entry_id, $meta_key ) { // phpcs:ignore
		return $GLOBALS['send4_gf_entry_meta'][ (int) $entry_id ][ $meta_key ] ?? false;
	}

	/**
	 * Mirror of gform_update_meta().
	 *
	 * @param int    $entry_id   Entry id.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Value.
	 * @return void
	 */
	function gform_update_meta( $entry_id, $meta_key, $meta_value ) { // phpcs:ignore
		$GLOBALS['send4_gf_entry_meta'][ (int) $entry_id ][ $meta_key ] = $meta_value;
	}

	/**
	 * Mirror of gform_delete_meta().
	 *
	 * @param int    $entry_id Entry id.
	 * @param string $meta_key Meta key.
	 * @return void
	 */
	function gform_delete_meta( $entry_id, $meta_key = '' ) { // phpcs:ignore
		unset( $GLOBALS['send4_gf_entry_meta'][ (int) $entry_id ][ $meta_key ] );
	}
}
