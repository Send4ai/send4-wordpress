<?php
/**
 * A stand-in for the slice of Fluent Forms the adapter can see.
 *
 * Fluent Forms is free, but it is not a dev dependency of this suite, and
 * loading the real plugin would boot its whole framework, migrations and REST
 * routes in every test. The adapter never touches any of that anyway: it asks
 * whether FLUENTFORM_VERSION is defined, reads the plugin's own two tables, and
 * receives everything else as hook arguments. So this file provides exactly
 * those three things:
 *
 * - the constant, so is_available() is true;
 * - `{prefix}fluentform_forms` and `{prefix}fluentform_submissions`, with the
 *   columns the plugin's migrations create (database/Migrations/Forms.php and
 *   Submissions.php in Fluent Forms 6.2), trimmed to the ones the adapter or
 *   a realistic row needs;
 * - helpers that store a form or an entry the way Fluent Forms does.
 *
 * ⚠️ The tables are created when this file is first required, not in a test
 * class's setup. The constant appears at that moment for the whole run —
 * PHPUnit loads every test file before it runs any — so from then on, once
 * the adapter is in the registry, every test that lists forms queries these
 * tables, including tests that run before any Fluent Forms test class has been
 * set up. Created here, they exist exactly when the constant does. This runs
 * outside any test's transaction, where WP_UnitTestCase does not yet rewrite
 * CREATE TABLE into CREATE TEMPORARY TABLE — the same reason the bootstrap
 * creates the queue table before the first test. Rows are inserted inside
 * tests and rolled back with them.
 *
 * Required from tests/bootstrap.php once WordPress has booted, and again from
 * the Fluent Forms test files: by then the plugin's own plugins_loaded
 * registration has long run, so a test's call to
 * Send4_Adapters::register_hooks() is the only thing that hooks the adapter up.
 *
 * @package Send4
 */

if ( ! defined( 'FLUENTFORM_VERSION' ) ) {
	define( 'FLUENTFORM_VERSION', '6.2.17' );
}

/**
 * Storage for Fluent Forms forms and entries, in the plugin's own shape.
 */
class Send4_Fluent_Forms_Double {

	/**
	 * Create the two tables if they are not there.
	 *
	 * IF NOT EXISTS, so a second call is free and a run that already has them
	 * keeps them.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		$charset = $wpdb->get_charset_collate();
		$forms   = $wpdb->prefix . 'fluentform_forms';
		$entries = $wpdb->prefix . 'fluentform_submissions';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$forms} (
				`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
				`title` VARCHAR(255) NOT NULL,
				`status` VARCHAR(45) NULL DEFAULT 'Draft',
				`appearance_settings` TEXT NULL,
				`form_fields` LONGTEXT NULL,
				`has_payment` TINYINT(1) NOT NULL DEFAULT 0,
				`type` VARCHAR(45) NULL,
				`conditions` TEXT NULL,
				`created_by` INT NULL,
				`created_at` TIMESTAMP NULL,
				`updated_at` TIMESTAMP NULL,
				PRIMARY KEY (`id`)
			) {$charset}"
		);

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$entries} (
				`id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				`form_id` INT UNSIGNED NULL,
				`serial_number` INT UNSIGNED NULL,
				`response` LONGTEXT NULL,
				`source_url` VARCHAR(255) NULL,
				`user_id` INT UNSIGNED NULL,
				`status` VARCHAR(45) NULL DEFAULT 'unread',
				`created_at` TIMESTAMP NULL,
				`updated_at` TIMESTAMP NULL,
				PRIMARY KEY (`id`),
				KEY `form_id_status` (`form_id`, `status`)
			) {$charset}"
		);
		// phpcs:enable
	}

	/**
	 * Store a form, the way FormService::store() leaves one.
	 *
	 * @param string $title  Form title.
	 * @param array  $fields The builder elements: form_fields' `fields` list.
	 * @param string $status `published` or `unpublished`.
	 * @return int Form id.
	 */
	public static function insert_form( $title, array $fields, $status = 'published' ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$wpdb->prefix . 'fluentform_forms',
			array(
				'title'       => $title,
				'status'      => $status,
				'form_fields' => wp_json_encode(
					array(
						'fields'       => $fields,
						'submitButton' => array(
							'element'    => 'button',
							'attributes' => array( 'type' => 'submit' ),
							'settings'   => array( 'btn_text' => 'Submit Form' ),
						),
					)
				),
				'type'        => 'form',
				'created_at'  => current_time( 'mysql' ),
				'updated_at'  => current_time( 'mysql' ),
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Store a form under a chosen id, as the fixture names it.
	 *
	 * @param array $form A form fixture: id, title, status, form_fields.
	 * @return int Form id.
	 */
	public static function insert_fixture_form( array $form ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$wpdb->prefix . 'fluentform_forms',
			array(
				'id'          => (int) $form['id'],
				'title'       => $form['title'],
				'status'      => $form['status'],
				'form_fields' => $form['form_fields'],
				'type'        => $form['type'],
				'created_at'  => current_time( 'mysql' ),
				'updated_at'  => current_time( 'mysql' ),
			)
		);

		return (int) $form['id'];
	}

	/**
	 * Delete a form, as Form::remove() does: the row goes, there is no trash.
	 *
	 * @param int $form_id Form id.
	 * @return void
	 */
	public static function delete_form( $form_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->prefix . 'fluentform_forms', array( 'id' => (int) $form_id ) );
	}

	/**
	 * Store an entry, as SubmissionHandlerService::insertSubmission() does.
	 *
	 * @param int    $form_id   Form id.
	 * @param array  $form_data Submitted values.
	 * @param string $status    `unread`, or `spam` when Akismet or CleanTalk flagged it.
	 * @param int    $id        Entry id to use; 0 for the next one.
	 * @return int Entry id.
	 */
	public static function insert_entry( $form_id, array $form_data, $status = 'unread', $id = 0 ) {
		global $wpdb;

		$row = array(
			'form_id'    => (int) $form_id,
			'response'   => wp_json_encode( $form_data ),
			'status'     => $status,
			'created_at' => current_time( 'mysql' ),
			'updated_at' => current_time( 'mysql' ),
		);

		if ( $id > 0 ) {
			$row['id'] = (int) $id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( $wpdb->prefix . 'fluentform_submissions', $row );

		return (int) $wpdb->insert_id;
	}

	/**
	 * The form as Fluent Forms hands it to its hooks.
	 *
	 * The real thing is a FluentForm\App\Models\Form: an ORM model whose
	 * columns are read as properties. A stdClass with the same columns is what
	 * the adapter can tell apart from it, which is nothing.
	 *
	 * @param array $form A form fixture: id, title, status, form_fields, type.
	 * @return stdClass
	 */
	public static function model( array $form ) {
		return (object) array(
			'id'          => (int) $form['id'],
			'title'       => $form['title'],
			'status'      => $form['status'],
			'form_fields' => $form['form_fields'],
			'type'        => $form['type'],
			'has_payment' => 0,
		);
	}
}

Send4_Fluent_Forms_Double::install();
