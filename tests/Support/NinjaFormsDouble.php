<?php
/**
 * Ninja Forms for the suite: its marker symbols, and its real tables.
 *
 * Ninja Forms is not a dev dependency, so its adapter would otherwise be
 * invisible: is_available() looks for Ninja_Forms(), the Ninja_Forms class and
 * its DB_VERSION constant. Those are declared here, and nothing else of the
 * plugin — the adapter reads Ninja Forms' tables directly, so what the suite
 * needs is those tables, in the shape Ninja Forms creates them.
 *
 * Loaded from tests/bootstrap.php, which creates the tables as well, and
 * again by the Ninja Forms test files. After the plugin's own plugins_loaded
 * registration either way, so a test that wants the adapter hooked asks for it.
 *
 * @package Send4
 */

if ( ! class_exists( 'Ninja_Forms' ) ) {

	/**
	 * Marker class; the adapter checks that it exists and has DB_VERSION.
	 */
	final class Ninja_Forms { // phpcs:ignore

		/**
		 * Mirror of the plugin's version.
		 */
		const VERSION = '3.16.2';

		/**
		 * Mirror of the nf3_* table version.
		 */
		const DB_VERSION = '1.4';
	}
}

if ( ! function_exists( 'Ninja_Forms' ) ) {

	/**
	 * Marker function; the adapter only checks that it exists.
	 *
	 * @return null
	 */
	function Ninja_Forms() { // phpcs:ignore
		return null;
	}
}

/**
 * Creates Ninja Forms' tables and stores forms in them the way it does.
 */
class Send4_Ninja_Forms_Double {

	/**
	 * Create the four tables the adapter reads, if they are not there yet.
	 *
	 * tests/bootstrap.php calls this before any test runs, because every test
	 * that lists forms queries these tables; the Ninja Forms test classes call
	 * it again from wpSetUpBeforeClass(), and find the tables there.
	 *
	 * ⚠️ Never call it from a test. Inside a test WP_UnitTestCase rewrites
	 * CREATE TABLE into CREATE TEMPORARY TABLE, and MySQL commits the test's
	 * transaction on any DDL. Before the first test of a class neither is
	 * running, so these become ordinary tables that outlive the class, and
	 * each test's rows are still rolled back with it.
	 *
	 * The definitions are the plugin's own, from
	 * includes/Database/Migrations/{Forms,Fields,FieldMeta,Upgrades}.php in
	 * Ninja Forms 3.16.2.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		$charset = $wpdb->get_charset_collate();

		$tables = array(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}nf3_forms (
				`id` int NOT NULL AUTO_INCREMENT,
				`title` longtext,
				`key` longtext,
				`created_at` TIMESTAMP,
				`updated_at` DATETIME,
				`views` int(11),
				`subs` int(11),
				`form_title` longtext,
				`default_label_pos` varchar(15),
				`show_title` bit,
				`clear_complete` bit,
				`hide_complete` bit,
				`logged_in` bit,
				`seq_num` int,
				UNIQUE KEY (`id`)
			) {$charset}",
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}nf3_fields (
				`id` int NOT NULL AUTO_INCREMENT,
				`label` longtext,
				`key` longtext,
				`type` longtext,
				`parent_id` int NOT NULL,
				`created_at` TIMESTAMP,
				`updated_at` DATETIME,
				`field_label` longtext,
				`field_key` longtext,
				`order` int(11),
				`required` bit,
				`default_value` longtext,
				`label_pos` varchar(15),
				`personally_identifiable` bit,
				UNIQUE KEY (`id`)
			) {$charset}",
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}nf3_field_meta (
				`id` int NOT NULL AUTO_INCREMENT,
				`parent_id` int NOT NULL,
				`key` longtext NOT NULL,
				`value` longtext,
				`meta_key` longtext,
				`meta_value` longtext,
				UNIQUE KEY (`id`)
			) {$charset}",
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}nf3_upgrades (
				`id` INT(11) NOT NULL,
				`cache` LONGTEXT,
				`stage` INT(11) NOT NULL DEFAULT 0,
				`maintenance` bit DEFAULT 0,
				PRIMARY KEY ( id )
			) {$charset}",
		);

		foreach ( $tables as $sql ) {
			$wpdb->query( $sql ); // phpcs:ignore
		}
	}

	/**
	 * Store a form as the builder's Publish does: a row in nf3_forms, a row per
	 * field in nf3_fields with every setting again in nf3_field_meta, and the
	 * whole form serialized into nf3_upgrades.cache
	 * (NF_AJAX_Controllers_Form::save() and WPN_Helper::update_nf_cache()).
	 *
	 * @param array $form       A definition shaped like
	 *                          tests/fixtures/ninjaforms/form.php.
	 * @param bool  $with_cache False to store no cached copy, as after an edit
	 *                          through Ninja Forms' Abilities API.
	 * @return int The form id.
	 */
	public static function add_form( array $form, $with_cache = true ) {
		global $wpdb;

		$row = array(
			'title'      => $form['settings']['title'],
			'form_title' => $form['settings']['title'],
		);

		if ( ! empty( $form['id'] ) ) {
			$row['id'] = (int) $form['id'];
		}

		$wpdb->insert( $wpdb->prefix . 'nf3_forms', $row ); // phpcs:ignore

		$form_id    = (int) $wpdb->insert_id;
		$form['id'] = $form_id;

		foreach ( $form['fields'] as $index => $field ) {
			$settings = $field['settings'];

			$wpdb->insert( // phpcs:ignore
				$wpdb->prefix . 'nf3_fields',
				array(
					'id'          => (int) $field['id'],
					'label'       => $settings['label'],
					'key'         => $settings['key'],
					'type'        => $settings['type'],
					'parent_id'   => $form_id,
					'field_label' => $settings['label'],
					'field_key'   => $settings['key'],
					'order'       => isset( $settings['order'] ) ? (int) $settings['order'] : 0,
				)
			);

			foreach ( $settings as $key => $value ) {
				$value = maybe_serialize( $value );

				$wpdb->insert( // phpcs:ignore
					$wpdb->prefix . 'nf3_field_meta',
					array(
						'parent_id'  => (int) $field['id'],
						'key'        => $key,
						'value'      => $value,
						'meta_key'   => $key, // phpcs:ignore
						'meta_value' => $value, // phpcs:ignore
					)
				);
			}

			$form['fields'][ $index ]['settings']['parent_id'] = $form_id;
		}

		if ( $with_cache ) {
			$wpdb->insert( // phpcs:ignore
				$wpdb->prefix . 'nf3_upgrades',
				array(
					'id'    => $form_id,
					'cache' => serialize( $form ), // phpcs:ignore
					'stage' => 4,
				)
			);
		}

		return $form_id;
	}

	/**
	 * Store a form the way one last published before the upgrades table is
	 * still stored: its row in nf3_forms, its copy in the `nf_form_<id>`
	 * option, and nothing in nf3_upgrades, nf3_fields or nf3_field_meta.
	 * WPN_Helper::get_nf_cache() reads the option when the form has no row
	 * in nf3_upgrades, and Ninja Forms renders and submits it from there.
	 *
	 * @param array $form A definition shaped like
	 *                    tests/fixtures/ninjaforms/form.php.
	 * @return int The form id.
	 */
	public static function add_legacy_form( array $form ) {
		global $wpdb;

		$row = array(
			'title'      => $form['settings']['title'],
			'form_title' => $form['settings']['title'],
		);

		if ( ! empty( $form['id'] ) ) {
			$row['id'] = (int) $form['id'];
		}

		$wpdb->insert( $wpdb->prefix . 'nf3_forms', $row ); // phpcs:ignore

		$form_id    = (int) $wpdb->insert_id;
		$form['id'] = $form_id;

		update_option( 'nf_form_' . $form_id, $form );

		return $form_id;
	}

	/**
	 * A form with a title and one phone field, for the listing tests.
	 *
	 * @param string $title    Form title.
	 * @param int    $field_id Field id, unique across the site as in Ninja Forms.
	 * @return int The form id.
	 */
	public static function add_simple_form( $title, $field_id ) {
		return self::add_form(
			array(
				'settings' => array( 'title' => $title ),
				'fields'   => array(
					array(
						'id'       => $field_id,
						'settings' => array(
							'type'  => 'phone',
							'label' => 'Phone',
							'key'   => 'phone_' . $field_id,
							'order' => 1,
						),
					),
				),
			)
		);
	}

	/**
	 * Delete a form the way NF_Database_Models_Form::delete() leaves things:
	 * no form row, no field rows, no cached copy.
	 *
	 * @param int $form_id Form id.
	 * @return void
	 */
	public static function delete_form( $form_id ) {
		global $wpdb;

		// phpcs:disable
		$wpdb->query( $wpdb->prepare( "DELETE m FROM {$wpdb->prefix}nf3_field_meta m INNER JOIN {$wpdb->prefix}nf3_fields f ON f.id = m.parent_id WHERE f.parent_id = %d", $form_id ) );
		$wpdb->delete( $wpdb->prefix . 'nf3_fields', array( 'parent_id' => $form_id ) );
		$wpdb->delete( $wpdb->prefix . 'nf3_forms', array( 'id' => $form_id ) );
		$wpdb->delete( $wpdb->prefix . 'nf3_upgrades', array( 'id' => $form_id ) );
		// phpcs:enable
	}
}
