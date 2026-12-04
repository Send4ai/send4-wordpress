<?php
/**
 * The schema version, and what it promises.
 *
 * @package Send4
 */

/**
 * send4_db_version is what stops maybe_upgrade() from running dbDelta on every
 * request, so it must only ever claim a table that really exists — and, being
 * read on every request, it must come out of the autoloaded options.
 */
class Send4_Installer_Test extends Send4_Test_Case {

	/**
	 * Put the version back the way the bootstrap left it.
	 *
	 * @return void
	 */
	public function tear_down() {
		update_option( Send4_Installer::DB_VERSION_OPTION, Send4_Installer::DB_VERSION, true );

		parent::tear_down();
	}

	/**
	 * Make the queue table look missing, and every attempt to create it fail.
	 *
	 * Nothing is really dropped: SHOW TABLES is pointed at a name that does not
	 * exist, and CREATE is swallowed — which also keeps WP_UnitTestCase's
	 * CREATE TEMPORARY TABLE rewrite from shadowing the real table for the rest
	 * of the run.
	 *
	 * @return void
	 */
	private function breakTheTable() {
		add_filter(
			'query',
			static function ( $query ) {
				$trimmed = ltrim( (string) $query );

				if ( 0 === stripos( $trimmed, 'CREATE' ) ) {
					return '';
				}

				// esc_like() has escaped the underscores by now: send4\_queue.
				if ( 0 === stripos( $trimmed, 'SHOW TABLES LIKE' ) && false !== strpos( $trimmed, 'send4' ) ) {
					return "SHOW TABLES LIKE 'send4_no_such_table'";
				}

				return $query;
			},
			PHP_INT_MAX
		);
	}

	/**
	 * A create that failed must be retried on the next request, which only
	 * happens while the version is not recorded. Recording it anyway left the
	 * site with no queue for good, and every lead that needed one dropped.
	 *
	 * @return void
	 */
	public function test_the_version_is_not_recorded_when_the_table_is_missing() {
		delete_option( Send4_Installer::DB_VERSION_OPTION );

		$this->breakTheTable();

		Send4_Installer::install();

		$this->assertFalse( get_option( Send4_Installer::DB_VERSION_OPTION, false ) );
	}

	/**
	 * With the table there, the version is recorded as usual.
	 *
	 * @return void
	 */
	public function test_the_version_is_recorded_once_the_table_exists() {
		delete_option( Send4_Installer::DB_VERSION_OPTION );

		Send4_Installer::install();

		$this->assertSame( Send4_Installer::DB_VERSION, (int) get_option( Send4_Installer::DB_VERSION_OPTION ) );
	}

	/**
	 * Read on every request by maybe_upgrade(), so autoloaded. An upgrading
	 * site stored it with autoload off; the version bump is what moves it,
	 * since update_option() only applies a new flag with a new value.
	 *
	 * @return void
	 */
	public function test_the_version_is_autoloaded_after_an_upgrade() {
		global $wpdb;

		delete_option( Send4_Installer::DB_VERSION_OPTION );
		add_option( Send4_Installer::DB_VERSION_OPTION, 1, '', false );

		Send4_Installer::maybe_upgrade();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$autoload = $wpdb->get_var(
			$wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Send4_Installer::DB_VERSION_OPTION )
		);

		$autoloaded = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes' );

		$this->assertSame( Send4_Installer::DB_VERSION, (int) get_option( Send4_Installer::DB_VERSION_OPTION ) );
		$this->assertContains( $autoload, $autoloaded );
	}

	/**
	 * Up to 0.3.0 a form needed a phone field to send, and a refused attempt
	 * to enable one with only an email field kept its "on" switch. The update
	 * must not start sending those forms: they are switched off, and nothing
	 * else is touched.
	 *
	 * @return void
	 */
	public function test_an_upgrade_switches_off_forms_left_on_without_a_phone_field() {
		$this->beOnAnOlderVersion();
		update_option( Send4_Settings::FORMS_OPTION, $this->storedForms(), false );

		Send4_Installer::maybe_upgrade();

		$forms = Send4_Settings::forms();

		$this->assertFalse( $forms['contact-form-7:1']['enabled'], 'Email field only: it was not sending, and still is not.' );
		$this->assertSame( 'your-email', $forms['contact-form-7:1']['mapping']['email'], 'Only the switch changes.' );
		$this->assertTrue( $forms['contact-form-7:2']['enabled'] );
		$this->assertFalse( $forms['contact-form-7:3']['enabled'] );
		$this->assertTrue( $forms['contact-form-7:4']['enabled'], 'Nothing mapped: it cannot send either way, so it is left as stored.' );
		$this->assertSame( Send4_Installer::DB_VERSION, (int) get_option( Send4_Installer::DB_VERSION_OPTION ) );

		$entry = Send4_Logger::entries()[0];

		$this->assertSame( 'info', $entry['level'] );
		$this->assertSame( 'contact-form-7:1', $entry['context']['forms'] );
	}

	/**
	 * It runs once, on the upgrade from an older schema: not on a fresh
	 * install, not on a reactivation, and not again once recorded, so a form
	 * switched on with only an email field since stays on.
	 *
	 * @return void
	 */
	public function test_forms_switched_on_since_are_left_alone() {
		update_option( Send4_Settings::FORMS_OPTION, $this->storedForms(), false );

		Send4_Installer::maybe_upgrade();
		Send4_Installer::install();

		$this->assertTrue( Send4_Settings::forms()['contact-form-7:1']['enabled'] );

		delete_option( Send4_Installer::DB_VERSION_OPTION );

		Send4_Installer::install();

		$this->assertTrue( Send4_Settings::forms()['contact-form-7:1']['enabled'], 'A first install has nothing from an older version to undo.' );
		$this->assertSame( array(), Send4_Logger::entries() );
	}

	/**
	 * A WPForms field can have the id "0". A form with its phone field mapped
	 * to that one was sending on 0.3.0 and must keep sending; empty() read the
	 * "0" as no phone field and switched it off. The same id as the only email
	 * field is an email-only form like any other.
	 *
	 * @return void
	 */
	public function test_a_field_with_the_id_zero_is_a_mapped_field() {
		$this->beOnAnOlderVersion();

		$form = static function ( $phone, $email ) {
			return array(
				'enabled' => true,
				'name'    => 'Roof quote',
				'mapping' => array(
					'phone' => $phone,
					'name'  => '',
					'email' => $email,
				),
			);
		};

		update_option(
			Send4_Settings::FORMS_OPTION,
			array(
				'wpforms:1' => $form( '0', '1' ),
				'wpforms:2' => $form( '', '0' ),
				'wpforms:3' => $form( 0, 1 ),
			),
			false
		);

		Send4_Installer::maybe_upgrade();

		$forms = Send4_Settings::forms();

		$this->assertTrue( $forms['wpforms:1']['enabled'], 'Phone field 0 is a phone field: this form was sending and still is.' );
		$this->assertFalse( $forms['wpforms:2']['enabled'], 'Email field 0 and no phone field: it was not sending, and still is not.' );
		$this->assertTrue( $forms['wpforms:3']['enabled'], 'The same, stored as numbers.' );
		$this->assertSame( 'wpforms:2', Send4_Logger::entries()[0]['context']['forms'] );
	}

	/**
	 * The step has one turn per site. A site rolled back to 0.3.0 has its
	 * schema version written back to 3, and the update after that is not a
	 * first upgrade: the email-only form the owner switched on in between
	 * stays on.
	 *
	 * @return void
	 */
	public function test_a_rollback_and_a_second_update_switch_nothing_off() {
		$this->beOnAnOlderVersion();
		update_option( Send4_Settings::FORMS_OPTION, $this->storedForms(), false );

		Send4_Installer::maybe_upgrade();

		$this->assertFalse( Send4_Settings::forms()['contact-form-7:1']['enabled'] );

		// The owner reads the log, sets the flow up and switches it on.
		$forms                                = Send4_Settings::forms();
		$forms['contact-form-7:1']['enabled'] = true;
		update_option( Send4_Settings::FORMS_OPTION, $forms, false );

		// 0.3.0 again: its maybe_upgrade() sees a version that is not its own
		// and writes 3. Then this version once more.
		update_option( Send4_Installer::DB_VERSION_OPTION, 3, true );

		Send4_Installer::maybe_upgrade();

		$this->assertTrue( Send4_Settings::forms()['contact-form-7:1']['enabled'] );
		$this->assertSame( Send4_Installer::DB_VERSION, (int) get_option( Send4_Installer::DB_VERSION_OPTION ) );
		$this->assertCount( 1, Send4_Logger::entries(), 'Nothing was switched off the second time.' );
	}

	/**
	 * The same for a site that started on this version: it never had an older
	 * version's forms, and a detour through 0.3.0 does not give it any.
	 *
	 * @return void
	 */
	public function test_a_site_first_installed_on_this_version_is_never_switched_off() {
		delete_option( Send4_Installer::DB_VERSION_OPTION );
		delete_option( Send4_Installer::PHONELESS_OPTION );

		Send4_Installer::install();

		update_option( Send4_Settings::FORMS_OPTION, $this->storedForms(), false );
		update_option( Send4_Installer::DB_VERSION_OPTION, 3, true );

		Send4_Installer::maybe_upgrade();

		$this->assertTrue( Send4_Settings::forms()['contact-form-7:1']['enabled'] );
		$this->assertSame( array(), Send4_Logger::entries() );
	}

	/**
	 * 0.4.0 ran the step and kept no record of it. A site it brought to schema
	 * 4 gets the record on this update, without the step running again, so the
	 * email-only form its owner switched on under 0.4.0 stays on: now, and
	 * after a rollback to 0.3.0 and a second update.
	 *
	 * @return void
	 */
	public function test_a_site_that_0_4_0_already_updated_gets_the_record_and_keeps_its_forms() {
		update_option( Send4_Installer::DB_VERSION_OPTION, 4, true );
		delete_option( Send4_Installer::PHONELESS_OPTION );
		update_option( Send4_Settings::FORMS_OPTION, $this->storedForms(), false );

		Send4_Installer::maybe_upgrade();

		$this->assertTrue( Send4_Settings::forms()['contact-form-7:1']['enabled'] );
		$this->assertNotEmpty( get_option( Send4_Installer::PHONELESS_OPTION ) );
		$this->assertSame( Send4_Installer::DB_VERSION, (int) get_option( Send4_Installer::DB_VERSION_OPTION ) );

		update_option( Send4_Installer::DB_VERSION_OPTION, 3, true );

		Send4_Installer::maybe_upgrade();

		$this->assertTrue( Send4_Settings::forms()['contact-form-7:1']['enabled'] );
		$this->assertSame( array(), Send4_Logger::entries() );
	}

	/**
	 * A site as 0.3.0 left it: schema 3, and no record of a step that version
	 * did not have.
	 *
	 * @return void
	 */
	private function beOnAnOlderVersion() {
		update_option( Send4_Installer::DB_VERSION_OPTION, 3, true );
		delete_option( Send4_Installer::PHONELESS_OPTION );
	}

	/**
	 * Forms as an older version stored them.
	 *
	 * @return array<string,array>
	 */
	private function storedForms() {
		$form = static function ( $enabled, $phone, $email ) {
			return array(
				'enabled' => $enabled,
				'name'    => 'Roof quote',
				'mapping' => array(
					'phone' => $phone,
					'name'  => 'your-name',
					'email' => $email,
				),
			);
		};

		return array(
			'contact-form-7:1' => $form( true, '', 'your-email' ),
			'contact-form-7:2' => $form( true, 'your-phone', 'your-email' ),
			'contact-form-7:3' => $form( false, '', 'your-email' ),
			'contact-form-7:4' => $form( true, '', '' ),
		);
	}

	/**
	 * A row is unique per submission and client, and schema 2's key on the
	 * submission alone is gone: it would refuse the new account's row.
	 *
	 * @return void
	 */
	public function test_the_queue_is_unique_per_submission_and_client() {
		global $wpdb;

		$table = Send4_Queue::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$indexes = $wpdb->get_results( "SHOW INDEX FROM {$table}" );
		$unique  = array();

		foreach ( $indexes as $index ) {
			if ( 0 === (int) $index->Non_unique ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$unique[ $index->Key_name ][] = $index->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
		}

		$this->assertSame( array( 'submission_id', 'client_id' ), $unique['submission_client'] );
		$this->assertArrayNotHasKey( 'submission_id', $unique );
	}

	/**
	 * The upgrade adds client_id to an existing table.
	 *
	 * @return void
	 */
	public function test_the_queue_has_a_client_id_column() {
		global $wpdb;

		$table = Send4_Queue::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns = $wpdb->get_col( "DESCRIBE {$table}" );

		$this->assertContains( 'client_id', $columns );
	}

	/**
	 * If the table is missing when a lead needs it, the lead path creates it
	 * and queues the lead, rather than dropping it.
	 *
	 * @return void
	 */
	public function test_a_failed_enqueue_installs_the_table_and_tries_once_more() {
		$failures = 1;

		add_filter(
			'query',
			static function ( $query ) use ( &$failures ) {
				if ( $failures > 0 && 0 === stripos( ltrim( (string) $query ), 'INSERT INTO `' . Send4_Queue::table() . '`' ) ) {
					--$failures;

					return '';
				}

				return $query;
			}
		);

		$this->http->queueToken();
		$this->http->queue500();

		Send4_Delivery::send( $this->envelope(), 'contact-form-7:1' );

		$this->assertSame( 0, $failures, 'The first insert should have been made to fail.' );
		$this->assertSame( Send4_Queue::STATUS_PENDING, $this->onlyQueueRow()->status );
		$this->assertSame( 'queued', Send4_Settings::form( 'contact-form-7:1' )['last_status'] );
	}

	/**
	 * And when even that fails, the admin is told the truth: the lead was not
	 * queued. It used to say "queued" with nothing on the queue.
	 *
	 * @return void
	 */
	public function test_a_lead_that_cannot_be_queued_is_reported_as_failed() {
		add_filter(
			'query',
			static function ( $query ) {
				return 0 === stripos( ltrim( (string) $query ), 'INSERT INTO `' . Send4_Queue::table() . '`' ) ? '' : $query;
			}
		);

		$this->http->queueToken();
		$this->http->queue500();

		Send4_Delivery::send( $this->envelope(), 'contact-form-7:1' );

		$this->assertSame( array(), $this->queueRows() );
		$this->assertSame( 'failed', Send4_Settings::form( 'contact-form-7:1' )['last_status'] );
		$this->assertStringContainsString( 'could not be queued', Send4_Settings::form( 'contact-form-7:1' )['last_error'] );

		$entry = Send4_Logger::entries()[0];

		$this->assertSame( 'error', $entry['level'] );
		$this->assertSame( 'failed', $entry['context']['status'] );
	}

	/**
	 * A minimal envelope.
	 *
	 * @return array
	 */
	private function envelope() {
		return array(
			'submission_id' => 'contact-form-7:1:1700000000:install',
			'site_url'      => 'http://example.org/',
			'form'          => array(
				'key'  => 'contact-form-7:1',
				'name' => 'Send4 test form',
			),
			'lead'          => array( 'phone' => '+37060012345' ),
			'data'          => array(),
		);
	}
}
