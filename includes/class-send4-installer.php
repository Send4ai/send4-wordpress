<?php
/**
 * Activation, deactivation and the schema.
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Everything that has to happen once, rather than on every request.
 */
class Send4_Installer {

	const DB_VERSION_OPTION = 'send4_db_version';

	/**
	 * Schema version.
	 *
	 * 2: queue rows carry the client_id they were queued under.
	 * 3: a queue row is unique per submission and client, not per submission.
	 * 4: no table change. A form an older version left switched on with an
	 *    email field and no phone field is switched off (see
	 *    switch_off_phoneless_forms()).
	 * 5: no table change. Records that schema 4's step has had its turn (see
	 *    PHONELESS_OPTION). 0.4.0 ran the step and kept no record of it, and a
	 *    site already on schema 4 would never have reached install() to write
	 *    one: the bump is what takes it there, once.
	 */
	const DB_VERSION = 5;

	/**
	 * Set once schema 4's step has had its turn on this site, whether or not
	 * it found a form to switch off.
	 *
	 * Its own record, apart from the schema version, because the version does
	 * not only go up. A site rolled back to 0.3.0 has it written back to 3,
	 * and the next update would take that for a first upgrade and switch off
	 * the email-only forms the owner had switched on in between.
	 */
	const PHONELESS_OPTION = 'send4_phoneless_checked';

	/**
	 * Runs on activation.
	 *
	 * On a network activation the hook fires once, for whichever site happened
	 * to be current, so every other subsite would silently have no queue table
	 * and lose leads. Hence the loop — and hence maybe_upgrade(), which catches
	 * subsites created later.
	 *
	 * @param bool $network_wide True when activated across a multisite network.
	 * @return void
	 */
	public static function activate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			foreach ( self::site_ids() as $site_id ) {
				switch_to_blog( $site_id );
				self::install();
				self::ensure_events();
				Send4_Cron::ensure_scheduled_if_pending();
				restore_current_blog();
			}

			return;
		}

		self::install();
		self::ensure_events();

		// Deactivating dropped the queue's event; leads still waiting from
		// before then need it back now rather than at the next daily sweep.
		Send4_Cron::ensure_scheduled_if_pending();
	}

	/**
	 * Give a subsite created after a network activation its own table.
	 *
	 * @param WP_Site|int $site The new site.
	 * @return void
	 */
	public static function on_new_site( $site ): void {
		if ( ! is_multisite() ) {
			return;
		}

		// wp_insert_site() can be called from the front end, from REST or from
		// WP-CLI, and is_plugin_active_for_network() lives in an admin include
		// that is not loaded there.
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! is_plugin_active_for_network( plugin_basename( SEND4_PLUGIN_FILE ) ) ) {
			return;
		}

		$site_id = $site instanceof WP_Site ? (int) $site->blog_id : (int) $site;

		switch_to_blog( $site_id );
		self::install();
		restore_current_blog();
	}

	/**
	 * Every site id in the network, or just this one.
	 *
	 * @return int[]
	 */
	public static function site_ids(): array {
		if ( ! is_multisite() ) {
			return array( get_current_blog_id() );
		}

		return array_map(
			'intval',
			get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			)
		);
	}

	/**
	 * Runs on deactivation. Data is kept: uninstall.php is what removes it.
	 *
	 * A network deactivation is the mirror of a network activation: the hook
	 * fires once, so without the loop every other subsite would keep waking
	 * WP-Cron for a plugin that is no longer running there.
	 *
	 * @param bool $network_wide True when deactivated across a multisite network.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			foreach ( self::site_ids() as $site_id ) {
				switch_to_blog( $site_id );
				self::unschedule_events();
				restore_current_blog();
			}

			return;
		}

		self::unschedule_events();
	}

	/**
	 * Remove this site's recurring events.
	 *
	 * @return void
	 */
	private static function unschedule_events(): void {
		Send4_Cron::unschedule();
		Send4_Forms_Sync::unschedule();
	}

	/**
	 * Create or upgrade the schema.
	 *
	 * The version is recorded only once the table is really there. Recording it
	 * regardless meant one failed create (a permissions hiccup, a storage engine
	 * dbDelta misreads) was never retried: maybe_upgrade() saw a current
	 * version and every later lead that needed the queue was dropped.
	 *
	 * Autoloaded, because maybe_upgrade() reads it on every request; not
	 * autoloading it cost a query per page view. The version bump is what
	 * moves existing installs over, since update_option() only applies a new
	 * autoload flag when the value changes.
	 *
	 * @return void
	 */
	public static function install(): void {
		$from = (int) get_option( self::DB_VERSION_OPTION, 0 );

		Send4_Queue::install();

		if ( Send4_Queue::table_exists() ) {
			// With the version it belongs to, so it runs once: an install that
			// could not record the version would otherwise repeat it on every
			// request, switching off forms switched on since. And once per
			// site, not once per climb to this version: see PHONELESS_OPTION.
			if ( ! get_option( self::PHONELESS_OPTION ) ) {
				if ( $from > 0 && $from < 4 ) {
					self::switch_off_phoneless_forms();
				}

				update_option( self::PHONELESS_OPTION, 1, false );
			}

			update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
		}
	}

	/**
	 * Switch off the forms an older version left on with no phone field.
	 *
	 * Up to 0.3.0 a form sent only with a phone field mapped. Enabling one
	 * with only an email field was refused, but the refusal kept the form's
	 * old "on" switch, so the screens showed it off and nothing was sent. The
	 * same stored settings now mean a form that emails its leads. Left alone,
	 * the update would start sending visitors' details to Send4 from a form
	 * nobody switched on, and whose consent line may only mention texts. Off
	 * is what the owner last saw; they switch it on again knowingly.
	 *
	 * @return void
	 */
	private static function switch_off_phoneless_forms(): void {
		$forms    = Send4_Settings::forms();
		$switched = array();

		foreach ( $forms as $form_key => $form ) {
			if ( empty( $form['enabled'] ) ) {
				continue;
			}

			$mapping = isset( $form['mapping'] ) && is_array( $form['mapping'] ) ? $form['mapping'] : array();

			if ( self::maps( $mapping, 'phone' ) || ! self::maps( $mapping, 'email' ) ) {
				continue;
			}

			$forms[ $form_key ]['enabled'] = false;
			$switched[]                    = (string) $form_key;
		}

		if ( empty( $switched ) ) {
			return;
		}

		// Written as stored rather than through update_form(): this runs on
		// plugins_loaded, before the adapters are registered.
		update_option( Send4_Settings::FORMS_OPTION, $forms, false );

		Send4_Logger::log(
			'info',
			'Forms switched off on update: they were left on without a phone field, which older versions did not send. Switch them on again to email their leads.',
			array( 'forms' => implode( ', ', $switched ) )
		);
	}

	/**
	 * Whether a stored mapping names a field for this slot.
	 *
	 * Asked the way delivery asks, never with empty(): a WPForms field can
	 * have the id "0", and a form with its phone field mapped to that one was
	 * sending all along. empty() called it a form with no phone field and
	 * switched it off.
	 *
	 * @param array  $mapping A form's mapping as stored.
	 * @param string $slot    phone, name or email.
	 * @return bool
	 */
	private static function maps( array $mapping, $slot ): bool {
		return isset( $mapping[ $slot ] ) && is_scalar( $mapping[ $slot ] ) && '' !== (string) $mapping[ $slot ];
	}

	/**
	 * Bring an older install up to date on a normal request.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) === self::DB_VERSION ) {
			return;
		}

		self::install();
	}

	/**
	 * Make sure this site's recurring events exist.
	 *
	 * Separate from maybe_upgrade() because cron events are NOT part of the
	 * schema version: updating a plugin runs no activation hook, so a site
	 * activated before an event existed would never schedule it. For the forms
	 * sync that means no automatic discovery at all until somebody deactivates
	 * and reactivates, which nobody would think to do.
	 *
	 * The every-minute queue event is deliberately NOT ensured here. It only
	 * has work while something is pending, so Send4_Delivery schedules it when
	 * it enqueues, requeueing schedules it, process_queue() drops it once the
	 * queue is empty, and the daily sweep re-ensures it if rows are pending.
	 * Ensuring it on every init kept an idle site waking WP-Cron every minute.
	 *
	 * ⚠️ Call this on `init`, never earlier. wp_schedule_event() runs the
	 * `cron_schedules` filter, and Send4_Cron::add_schedule() translates its
	 * display name — doing that before the textdomain is loaded earns a
	 * `_load_textdomain_just_in_time` notice on the customer's site.
	 *
	 * Idempotent, and reads only the one autoloaded `cron` option.
	 *
	 * @return void
	 */
	public static function ensure_events(): void {
		Send4_Forms_Sync::ensure_scheduled();
	}
}
