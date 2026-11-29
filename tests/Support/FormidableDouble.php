<?php
/**
 * What the suite needs of Formidable Forms: its two marker classes and its
 * four tables.
 *
 * Send4_Adapter_Formidable reads Formidable's tables itself and never calls
 * the plugin, so nothing of Formidable's behaviour is imitated here. The
 * marker classes make is_available() true, which is all the registry asks;
 * the tables are created with the DDL Formidable 7.1.1 runs on activation
 * (classes/models/FrmMigrate.php::create_tables()), so every query the
 * adapter makes runs against the real column types — a LIMIT on a
 * varchar, or a NULL parent_form_id, behaves as it would on a site.
 *
 * Loaded from tests/bootstrap.php, which creates the tables as well, and
 * again with require_once from the Formidable tests. The bootstrap loads it
 * once WordPress has booted, not before: with the classes defined ahead of
 * the plugin's own plugins_loaded registration, the adapter would be hooked
 * by the plugin and a test could not tell its own registration from that one.
 *
 * @package Send4
 */

if ( ! class_exists( 'FrmForm', false ) ) {

	/**
	 * Marker class; the adapter only checks that it exists.
	 */
	class FrmForm {} // phpcs:ignore
}

if ( ! class_exists( 'FrmEntry', false ) ) {

	/**
	 * Marker class; the adapter only checks that it exists.
	 */
	class FrmEntry {} // phpcs:ignore
}

if ( ! class_exists( 'FrmProFormsHelper', false ) ) {

	/**
	 * A stand-in for the one Formidable Pro helper the adapter calls: whether
	 * this request is a step back on a multi-page form.
	 *
	 * Pro is paid, is not a dev dependency and its source was not read, so
	 * unlike the rest of this file it copies nothing: the method's name and
	 * argument are as remembered, and a test sets the answer.
	 */
	class FrmProFormsHelper { // phpcs:ignore

		/**
		 * The forms whose request is a step back, keyed by form id.
		 *
		 * @var array<int,bool>
		 */
		public static $going_back = array();

		/**
		 * Is the visitor going back a page of this form?
		 *
		 * @param int|string $form_id Form id.
		 * @return bool
		 */
		public static function going_to_prev( $form_id ) {
			return ! empty( self::$going_back[ (int) $form_id ] );
		}
	}
}

/**
 * Formidable's tables, and rows in them shaped as Formidable writes them.
 */
class Send4_Formidable_Double {

	/**
	 * Create the four tables, unless they are there already.
	 *
	 * tests/bootstrap.php calls it before any test runs, because every test
	 * that lists forms queries these tables; the Formidable test classes call
	 * it again from setUpBeforeClass(), and find the tables there. Never call
	 * it from a test. Every test runs in a transaction that is rolled back,
	 * and MySQL commits that transaction the moment DDL runs; WP_UnitTestCase
	 * also rewrites CREATE TABLE inside a test into CREATE TEMPORARY TABLE,
	 * which would be gone by the next test. Before a class's first test
	 * neither is in force. The rows a test inserts are rolled back with it;
	 * the empty tables stay.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		$collate = $wpdb->get_charset_collate();
		$prefix  = $wpdb->prefix;

		$tables = array(
			"CREATE TABLE IF NOT EXISTS {$prefix}frm_fields (
				id BIGINT(20) NOT NULL auto_increment,
				field_key varchar(100) default NULL,
				name text default NULL,
				description longtext default NULL,
				type text default NULL,
				default_value longtext default NULL,
				options longtext default NULL,
				field_order int(11) default 0,
				required int(1) default NULL,
				field_options longtext default NULL,
				form_id int(11) default NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY form_id (form_id),
				UNIQUE KEY field_key (field_key)
			) {$collate}",
			"CREATE TABLE IF NOT EXISTS {$prefix}frm_forms (
				id int(11) NOT NULL auto_increment,
				form_key varchar(100) default NULL,
				name varchar(255) default NULL,
				description text default NULL,
				parent_form_id int(11) default 0,
				logged_in tinyint(1) default NULL,
				editable tinyint(1) default NULL,
				is_template tinyint(1) default 0,
				default_template tinyint(1) default 0,
				status varchar(255) default NULL,
				options longtext default NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY form_key (form_key)
			) {$collate}",
			"CREATE TABLE IF NOT EXISTS {$prefix}frm_items (
				id BIGINT(20) NOT NULL auto_increment,
				item_key varchar(100) default NULL,
				name varchar(255) default NULL,
				description text default NULL,
				ip text default NULL,
				form_id BIGINT(20) default NULL,
				post_id BIGINT(20) default NULL,
				user_id BIGINT(20) default NULL,
				parent_item_id BIGINT(20) default 0,
				is_draft tinyint(1) default 0,
				updated_by BIGINT(20) default NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY form_id (form_id),
				KEY post_id (post_id),
				KEY user_id (user_id),
				KEY parent_item_id (parent_item_id),
				UNIQUE KEY item_key (item_key)
			) {$collate}",
			"CREATE TABLE IF NOT EXISTS {$prefix}frm_item_metas (
				id BIGINT(20) NOT NULL auto_increment,
				meta_value longtext default NULL,
				field_id BIGINT(20) NOT NULL,
				item_id BIGINT(20) NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY field_id (field_id),
				KEY item_id (item_id)
			) {$collate}",
		);

		foreach ( $tables as $sql ) {
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		}

		// What FrmMigrate::upgrade() writes once the tables exist, and what
		// the adapter asks before it queries them.
		update_option( 'frm_db_version', '7.1.1-105' );
	}

	/**
	 * Are all four tables there?
	 *
	 * @return bool
	 */
	public static function tables_exist() {
		global $wpdb;

		foreach ( array( 'frm_fields', 'frm_forms', 'frm_items', 'frm_item_metas' ) as $table ) {
			$name = $wpdb->prefix . $table;

			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) !== $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return false;
			}
		}

		return true;
	}

	/**
	 * Store every form, field, entry and answer of a fixture.
	 *
	 * @param array $fixture array{forms?:array,fields?:array,entries?:array,metas?:array}, rows as stored.
	 * @return void
	 */
	public static function seed( array $fixture ) {
		$tables = array(
			'forms'   => 'frm_forms',
			'fields'  => 'frm_fields',
			'entries' => 'frm_items',
			'metas'   => 'frm_item_metas',
		);

		foreach ( $tables as $key => $table ) {
			foreach ( isset( $fixture[ $key ] ) ? $fixture[ $key ] : array() as $row ) {
				self::insert( $table, $row );
			}
		}
	}

	/**
	 * One row, with the NOT NULL timestamps filled in.
	 *
	 * @param string $table Table name without the prefix.
	 * @param array  $row   Columns.
	 * @return int The row's id.
	 */
	public static function insert( $table, array $row ) {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );
		$row = array_merge( array( 'created_at' => $now ), $row );

		if ( 'frm_items' === $table && ! isset( $row['updated_at'] ) ) {
			$row['updated_at'] = $now;
		}

		$wpdb->insert( $wpdb->prefix . $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return (int) $wpdb->insert_id;
	}

	/**
	 * A form's top-level fields as FrmField::getAll() hands them to
	 * frm_validate_entry in `posted_fields`: objects, with options and
	 * field_options decoded and every string unslashed.
	 *
	 * @param array  $fixture  The form fixture.
	 * @param string $form_id  Form id.
	 * @param array  $override Field id => field_options to merge in.
	 * @return array<int,object>
	 */
	public static function posted_fields( array $fixture, $form_id, array $override = array() ) {
		$fields = array();

		foreach ( $fixture['fields'] as $row ) {
			if ( (string) $row['form_id'] !== (string) $form_id ) {
				continue;
			}

			// Decoded first and unslashed after, in FrmField::getAll()'s order:
			// unslashing a serialized string first would break its lengths.
			$row['options']       = maybe_unserialize( $row['options'] );
			$row['field_options'] = maybe_unserialize( $row['field_options'] );

			if ( isset( $override[ (string) $row['id'] ] ) ) {
				$row['field_options'] = array_merge( (array) $row['field_options'], $override[ (string) $row['id'] ] );
			}

			$fields[] = (object) wp_unslash( $row );
		}

		return $fields;
	}
}
