<?php
/**
 * The Send4 admin menu.
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * The whole wp-admin surface: an overview, the form list, and the connection.
 */
class Send4_Admin {

	const PAGE_SLUG       = 'send4';
	const FORMS_SLUG      = 'send4-forms';
	const CONNECTION_SLUG = 'send4-connection';
	const CAPABILITY      = 'manage_options';
	const NOTICE_CACHE_S  = 60;

	/**
	 * What a pending notice's transient is called, before the user id. A
	 * constant so the uninstall test can plant one: uninstall.php has to sweep
	 * these up by prefix, as it cannot know who was half way through a redirect.
	 */
	const NOTICE_PREFIX = 'send4_notice_';

	/**
	 * The hook suffixes WordPress gave our screens, keyed dashboard, forms and
	 * connection.
	 *
	 * @var array<string,string>
	 */
	private array $hooks = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect_legacy_url' ) );
		add_action( 'admin_init', array( $this, 'maybe_complete_connect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SEND4_PLUGIN_FILE ), array( $this, 'action_links' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_action( 'admin_post_send4_connect', array( $this, 'handle_connect' ) );
		add_action( 'admin_post_send4_start_connect', array( $this, 'handle_start_connect' ) );
		add_action( 'admin_post_send4_disconnect', array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_send4_test', array( $this, 'handle_test' ) );
		add_action( 'admin_post_send4_save_mapping', array( $this, 'handle_save_mapping' ) );
		add_action( 'admin_post_send4_disable_form', array( $this, 'handle_disable_form' ) );
		add_action( 'admin_post_send4_sync_forms', array( $this, 'handle_sync_forms' ) );
		add_action( 'admin_post_send4_run_queue', array( $this, 'handle_run_queue' ) );
		add_action( 'admin_post_send4_requeue', array( $this, 'handle_requeue' ) );
		add_action( 'admin_post_send4_clear_log', array( $this, 'handle_clear_log' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the menu and its screens.
	 *
	 * @return void
	 */
	public function register_page(): void {
		// The hook suffixes are kept rather than rebuilt from the slugs later:
		// WordPress names a submenu's screen after sanitize_title() of the
		// parent's *translated* menu title, so "send4_page_send4-forms" only
		// holds while the title is untranslated. A site in another language
		// would lose the stylesheet on every screen but the dashboard.
		$this->hooks = array();

		$this->hooks['dashboard'] = (string) add_menu_page(
			__( 'Send4', 'send4' ),
			__( 'Send4', 'send4' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_dashboard' ),
			'dashicons-format-chat',
			26
		);

		add_submenu_page(
			self::PAGE_SLUG,
			__( 'Send4 Dashboard', 'send4' ),
			__( 'Dashboard', 'send4' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_dashboard' )
		);

		$this->hooks['forms'] = (string) add_submenu_page(
			self::PAGE_SLUG,
			__( 'Forms & Triggers', 'send4' ),
			__( 'Forms & Triggers', 'send4' ),
			self::CAPABILITY,
			self::FORMS_SLUG,
			array( $this, 'render_forms' )
		);

		$this->hooks['connection'] = (string) add_submenu_page(
			self::PAGE_SLUG,
			__( 'Connection', 'send4' ),
			__( 'Connection', 'send4' ),
			self::CAPABILITY,
			self::CONNECTION_SLUG,
			array( $this, 'render_connection' )
		);

		// add_submenu_page() answers false for a user without the capability.
		$this->hooks = array_filter( $this->hooks );
	}

	/**
	 * Answer for options-general.php?page=send4, where this plugin used to
	 * live.
	 *
	 * A connection started before the upgrade told Send4 to return the browser
	 * to that URL and has 24 hours to do so, and bookmarks outlive releases.
	 *
	 * Done on admin_init rather than by registering the old slug as a hidden
	 * page: the slug is now a top-level menu, so WordPress resolves a
	 * Settings-parented page with the same slug to `toplevel_page_send4` —
	 * the dashboard's own hook — and the redirect would fire on the dashboard
	 * instead. admin_init runs before wp-admin dispatches the page, so this
	 * lands earlier and cannot collide with anything.
	 *
	 * @return void
	 */
	public function maybe_redirect_legacy_url(): void {
		global $pagenow;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( 'options-general.php' !== $pagenow || ! isset( $_GET['page'] ) || self::PAGE_SLUG !== $_GET['page'] ) {
			return;
		}

		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$args = array();

		foreach ( array( 'send4_code', 'send4_connect_id' ) as $key ) {
			if ( ! empty( $_GET[ $key ] ) ) {
				// Encoded here because add_query_arg() does not encode what it
				// is given: unencoded, a code carrying an ampersand would be
				// split into extra query arguments — one of which could be
				// `page`, and the last `page` wins.
				$args[ $key ] = rawurlencode( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		wp_safe_redirect( $this->page_url( $args, self::CONNECTION_SLUG ) );
		exit;
	}

	/**
	 * Redeem the one-time code Send4 sends the browser back with.
	 *
	 * It arrives as a GET on the Connection screen rather than through
	 * admin-post.php, because Send4 is redirecting a browser, not posting a
	 * form. There is no WP nonce to check. The exchange requires the
	 * registration secret, which never left this site, and the attempt only
	 * answers to the browser and the user that started it (see
	 * Send4_Connect_Attempt), so a link carrying a code somebody else
	 * approved connects nothing.
	 *
	 * On admin_init and not in render_connection(), because every path out of
	 * here ends in a redirect and wp-admin prints admin-header.php before it
	 * calls a page's render callback. Redirecting from the renderer means
	 * wp_redirect() cannot send Location — "headers already sent" — and the
	 * exit that follows truncates the page, so the admin gets a blank screen
	 * whether the connection succeeded or failed. admin_init runs before a
	 * byte of output.
	 *
	 * @return void
	 */
	public function maybe_complete_connect(): void {
		global $pagenow;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( 'admin.php' !== $pagenow || ! isset( $_GET['page'] ) || self::CONNECTION_SLUG !== $_GET['page'] ) {
			return;
		}

		if ( empty( $_GET['send4_code'] ) || empty( $_GET['send4_connect_id'] ) ) {
			return;
		}

		// Not wp_die(): someone without the capability cannot reach the screen
		// anyway, and WordPress says so in its own words a moment later.
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$this->complete_connect(
			sanitize_text_field( wp_unslash( $_GET['send4_code'] ) ),
			sanitize_text_field( wp_unslash( $_GET['send4_connect_id'] ) )
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * "Settings" link on the plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$links[] = '<a href="' . esc_url( $this->page_url() ) . '">' . esc_html__( 'Settings', 'send4' ) . '</a>';

		return $links;
	}

	/**
	 * Stylesheet for the Send4 screens.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue( $hook_suffix ): void {
		if ( ! $this->is_send4_screen( $hook_suffix ) ) {
			return;
		}

		wp_enqueue_style( 'send4-admin', Send4_Assets::url( 'admin/css/admin.css' ), array(), SEND4_VERSION );

		// Names the default-country options in the admin's own language. The
		// select works without it, showing country codes.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $this->hooks['forms'] ) && $this->hooks['forms'] === $hook_suffix && ! empty( $_GET['form'] ) ) {
			wp_enqueue_script( 'send4-phone-country', Send4_Assets::url( 'admin/js/phone-country.js' ), array(), SEND4_VERSION, true );
		}
	}

	/**
	 * Mark our own screens so the stylesheet can restyle the content area
	 * without reaching into any other plugin's page.
	 *
	 * @param string $classes Space separated body classes.
	 * @return string
	 */
	public function body_class( $classes ) {
		$screen = get_current_screen();

		if ( null !== $screen && $this->is_send4_screen( $screen->id ) ) {
			$classes .= ' send4-screen';
		}

		return $classes;
	}

	/**
	 * Is this hook suffix / screen id one of ours?
	 *
	 * @param string $hook_suffix Hook suffix or screen id.
	 * @return bool
	 */
	private function is_send4_screen( $hook_suffix ): bool {
		return '' !== (string) $hook_suffix && in_array( (string) $hook_suffix, $this->hooks, true );
	}

	/**
	 * URL of one of our screens.
	 *
	 * @param array  $args Extra query args.
	 * @param string $slug Page slug, defaulting to the dashboard.
	 * @return string
	 */
	public function page_url( array $args = array(), $slug = self::PAGE_SLUG ) {
		return add_query_arg(
			array_merge( array( 'page' => $slug ), $args ),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The overview screen.
	 *
	 * @return void
	 */
	public function render_dashboard(): void {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$range = isset( $_GET['range'] ) ? sanitize_text_field( wp_unslash( $_GET['range'] ) ) : '30d';

		$admin = $this;
		$data  = Send4_Admin_Dashboard::build( $this, Send4_Stats::valid_range( $range ) );

		require SEND4_PLUGIN_DIR . 'admin/views/dashboard.php';
	}

	/**
	 * The form list, or one form's field mapping.
	 *
	 * @return void
	 */
	public function render_forms(): void {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$form_key = isset( $_GET['form'] ) ? sanitize_text_field( wp_unslash( $_GET['form'] ) ) : '';

		if ( '' !== $form_key ) {
			$this->render_mapping( $form_key );

			return;
		}

		$handshake = Send4_Settings::has_credentials() ? Send4_Connection::handshake( false ) : null;
		$forms     = Send4_Adapters::detect_forms();
		$adapters  = Send4_Adapters::all();
		$admin     = $this;

		require SEND4_PLUGIN_DIR . 'admin/views/forms.php';
	}

	/**
	 * The connection screen.
	 *
	 * @return void
	 */
	public function render_connection(): void {
		$this->guard();

		$connection = Send4_Settings::connection();
		$handshake  = Send4_Settings::has_credentials() ? Send4_Connection::handshake( false ) : null;
		$admin      = $this;

		require SEND4_PLUGIN_DIR . 'admin/views/connection.php';
	}

	/**
	 * Render the per-form mapping screen.
	 *
	 * @param string $form_key Form key.
	 * @return void
	 */
	private function render_mapping( $form_key ): void {
		$descriptor = $this->find_form( $form_key );

		if ( null === $descriptor ) {
			echo '<div class="wrap send4-wrap"><h1>' . esc_html__( 'Send4', 'send4' ) . '</h1><div class="notice notice-error"><p>'
				. esc_html__( 'That form no longer exists.', 'send4' ) . '</p></div><p><a href="'
				. esc_url( $this->page_url( array(), self::FORMS_SLUG ) ) . '">' . esc_html__( 'Back to forms', 'send4' ) . '</a></p></div>';

			return;
		}

		$form = Send4_Settings::form( $form_key );

		// The app bar's pill reads this, and the warning about a flow that
		// cannot reach these leads. The admin almost always arrives from the
		// form list, which has just checked, so it is not worth a network
		// round trip before the page can draw; with nothing cached the
		// warning falls back to what the mapping alone says.
		$handshake = Send4_Settings::has_credentials() ? Send4_Connection::cached_handshake() : null;
		$admin     = $this;

		require SEND4_PLUGIN_DIR . 'admin/views/mapping.php';
	}

	/**
	 * Every screen starts by proving the caller may be here.
	 *
	 * @return void
	 */
	private function guard(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to configure Send4.', 'send4' ) );
		}
	}

	/**
	 * Find a detected form by key.
	 *
	 * @param string $form_key Form key.
	 * @return array|null
	 */
	public function find_form( $form_key ) {
		return Send4_Adapters::find_form( $form_key );
	}

	/**
	 * Save credentials and immediately prove they work.
	 *
	 * @return void
	 */
	public function handle_connect(): void {
		$this->require_capability();
		check_admin_referer( 'send4_connect' );

		$client_id     = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
		$client_secret = isset( $_POST['client_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['client_secret'] ) ) : '';
		$existing      = Send4_Settings::connection();

		// sanitize_text_field() leaves a real secret exactly as it was: only
		// letters, digits, "_" and "-", which it never touches. Anything else
		// was not a Send4 secret to begin with, so it is refused, never sent.
		if ( '' !== $client_secret && ! Send4_Settings::is_client_secret( $client_secret ) ) {
			$this->redirect_with_notice( 'error', __( 'That is not a Send4 client secret. Copy it again from your API key in Send4.', 'send4' ), array(), self::CONNECTION_SLUG );
		}

		if ( '' === $client_secret ) {
			$client_secret = $existing['client_secret'];
		}

		if ( '' === $client_id || '' === $client_secret ) {
			$this->redirect_with_notice( 'error', __( 'Both the client ID and the client secret are required.', 'send4' ), array(), self::CONNECTION_SLUG );
		}

		$this->confirm_connection( $client_id, $client_secret );
	}

	/**
	 * Connect with a candidate credential and say how it went.
	 *
	 * Always redirects, back to the Connection screen the admin acted on.
	 *
	 * @param string $client_id     Candidate client ID.
	 * @param string $client_secret Candidate client secret.
	 * @return void
	 */
	private function confirm_connection( $client_id, $client_secret ): void {
		$had_credentials = Send4_Settings::has_credentials();
		$result          = Send4_Connection::establish_connection( $client_id, $client_secret );

		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice(
				'error',
				$had_credentials
					/* translators: %s: why Send4 refused, e.g. "Send4 rejected these credentials." */
					? sprintf( __( '%s The new credentials were not saved; this site is still using the ones it had.', 'send4' ), $result->get_error_message() )
					/* translators: %s: why Send4 refused, e.g. "Send4 rejected these credentials." */
					: sprintf( __( '%s The credentials were not saved.', 'send4' ), $result->get_error_message() ),
				array(),
				self::CONNECTION_SLUG
			);
		}

		$this->redirect_with_notice(
			'success',
			/* translators: %s: Send4 account name. */
			sprintf( __( 'Connected to %s.', 'send4' ), isset( $result['client']['name'] ) ? (string) $result['client']['name'] : '' ),
			array(),
			self::CONNECTION_SLUG
		);
	}

	/**
	 * Start a connection: introduce this site to Send4 and send the admin there
	 * to approve it.
	 *
	 * @return void
	 */
	public function handle_start_connect(): void {
		$this->require_capability();
		check_admin_referer( 'send4_start_connect' );

		$client       = new Send4_Api_Client();
		$registration = $client->register_site();

		if ( is_wp_error( $registration ) ) {
			$this->redirect_with_notice( 'error', $registration->get_error_message(), array(), self::CONNECTION_SLUG );
		}

		Send4_Connect_Attempt::start( $registration['connect_id'], $registration['connect_secret'] );

		// Off to Send4 to approve. wp_redirect rather than wp_safe_redirect:
		// the whole point is to leave this site. The destination is not taken
		// on faith, though — register_site() has already refused anything that
		// is not a Send4 or development address, because the API is trusted
		// with the submissions, not with where the administrator's browser
		// ends up.
		wp_redirect( $registration['authorize_url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Finish a connection that Send4 just approved.
	 *
	 * Always redirects. See maybe_complete_connect(), which is the only caller
	 * and where the capability check and the reasoning about nonces live.
	 *
	 * @param string $code       The one-time code from the redirect.
	 * @param string $connect_id The connection the code belongs to.
	 * @return void
	 */
	private function complete_connect( $code, $connect_id ): void {
		$attempt = Send4_Connect_Attempt::claim( $connect_id );

		if ( null === $attempt ) {
			$this->redirect_with_notice(
				'error',
				__( 'That connection was not started from this browser, took longer than an hour, or a newer Connect attempt replaced it. Click Connect with Send4 to try again.', 'send4' ),
				array(),
				self::CONNECTION_SLUG
			);
		}

		$client      = new Send4_Api_Client();
		$credentials = $client->exchange_code( $attempt['connect_id'], $attempt['connect_secret'], $code );

		if ( is_wp_error( $credentials ) ) {
			// Send4 refused the code (a 4xx): the attempt is spent. Unanswered
			// or a server error, it is kept, so reloading the page tries again.
			$data   = $credentials->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

			if ( $status >= 400 && $status < 500 ) {
				Send4_Connect_Attempt::forget();
			}

			$this->redirect_with_notice( 'error', $credentials->get_error_message(), array(), self::CONNECTION_SLUG );
		}

		// One-shot: keeping it would only ever be a replay target.
		// adopt_minted_credentials() forgets it as well; this is for the
		// handshake that may take its time below.
		Send4_Connect_Attempt::forget();

		// Saved whatever the handshake says: redeeming the code has already
		// revoked the key a reconnect replaces. See adopt_minted_credentials().
		$result = Send4_Connection::adopt_minted_credentials( $credentials['client_id'], $credentials['client_secret'] );

		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice(
				'warn',
				sprintf(
					/* translators: %s: why the check failed, e.g. "Send4 did not answer in time." */
					__( 'Connected, but Send4 could not confirm the connection just now: %s Click Test connection in a minute to check it again.', 'send4' ),
					$result->get_error_message()
				),
				array(),
				self::CONNECTION_SLUG
			);
		}

		$this->redirect_with_notice(
			'success',
			/* translators: %s: Send4 account name. */
			sprintf( __( 'Connected to %s.', 'send4' ), isset( $result['client']['name'] ) ? (string) $result['client']['name'] : '' ),
			array(),
			self::CONNECTION_SLUG
		);
	}

	/**
	 * Re-run the handshake.
	 *
	 * @return void
	 */
	public function handle_test(): void {
		$this->require_capability();
		check_admin_referer( 'send4_test' );

		$result = Send4_Connection::handshake( true );

		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice( 'error', $result->get_error_message(), array(), self::CONNECTION_SLUG );
		}

		$flows = Send4_Connection::flow_count( isset( $result['flows'] ) ? $result['flows'] : array() );

		$this->redirect_with_notice(
			'success',
			sprintf(
				/* translators: 1: Send4 account name, 2: number of flows. */
				_n(
					'Connected to %1$s. %2$d flow is listening for WordPress forms.',
					'Connected to %1$s. %2$d flows are listening for WordPress forms.',
					$flows,
					'send4'
				),
				isset( $result['client']['name'] ) ? $result['client']['name'] : '',
				$flows
			),
			array(),
			self::CONNECTION_SLUG
		);
	}

	/**
	 * Forget the credentials.
	 *
	 * @return void
	 */
	public function handle_disconnect(): void {
		$this->require_capability();
		check_admin_referer( 'send4_disconnect' );

		// Before the credentials go: rows queued before rows carried a client
		// id must be bound to this connection, or a reconnect to a different
		// workspace would send them there as new leads.
		if ( Send4_Queue::table_exists() ) {
			Send4_Queue::adopt_unowned( Send4_Queue::current_client_id() );
		}

		Send4_Settings::disconnect();
		Send4_Connection::forget_handshake();

		// The next connection may be a different workspace, which has never been
		// told anything about this site's forms — so the next push must be
		// unconditional rather than skipped as "unchanged".
		Send4_Forms_Sync::forget();

		$this->redirect_with_notice( 'success', __( 'Disconnected from Send4. Your field mappings were kept.', 'send4' ), array(), self::CONNECTION_SLUG );
	}

	/**
	 * Save one form's mapping, and enable or disable it.
	 *
	 * @return void
	 */
	public function handle_save_mapping(): void {
		$this->require_capability();
		check_admin_referer( 'send4_save_mapping' );

		$form_key = isset( $_POST['form_key'] ) ? sanitize_text_field( wp_unslash( $_POST['form_key'] ) ) : '';

		// Looked up once: detection reads every form plugin, and this used to
		// do it twice before the save had even started.
		$descriptor = '' === $form_key ? null : $this->find_form( $form_key );

		if ( null === $descriptor ) {
			$this->redirect_with_notice( 'error', __( 'That form no longer exists.', 'send4' ), array(), self::FORMS_SLUG );
		}

		$mapping = array(
			'phone' => isset( $_POST['map_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['map_phone'] ) ) : '',
			'name'  => isset( $_POST['map_name'] ) ? sanitize_text_field( wp_unslash( $_POST['map_name'] ) ) : '',
			'email' => isset( $_POST['map_email'] ) ? sanitize_text_field( wp_unslash( $_POST['map_email'] ) ) : '',
		);

		$valid_ids = array_map( 'strval', wp_list_pluck( $descriptor['fields'], 'id' ) );

		foreach ( $mapping as $role => $field_id ) {
			if ( '' !== $field_id && ! in_array( $field_id, $valid_ids, true ) ) {
				$mapping[ $role ] = '';
			}
		}

		$enable = ! empty( $_POST['enabled'] );

		// Phone checks. Saved on BOTH paths below: the enable-with-nobody-
		// to-reach path redirects early, and dropping the operator's ticks
		// there would silently switch validation off on their next save.
		$default_country = isset( $_POST['phone_default_country'] ) ? sanitize_key( wp_unslash( $_POST['phone_default_country'] ) ) : '';
		$phone_checks    = array(
			'validate_phone' => ! empty( $_POST['validate_phone'] ),
			'phone_field'    => array(
				'picker'          => ! empty( $_POST['phone_picker'] ),
				'default_country' => Send4_Phone_Field::is_country( $default_country ) ? $default_country : '',
			),
		);

		if ( $enable && ! Send4_Settings::mapping_reaches_lead( $mapping ) ) {
			$kept = array_merge( array( 'name' => $descriptor['title'] ), $phone_checks );

			// A form that is sending keeps the mapping it sends with. The answer
			// below reads as "not saved", and storing the empty mapping under
			// it stopped a working form while its switch still showed on.
			if ( ! Send4_Settings::form_is_active( $form_key ) ) {
				$kept['mapping'] = $mapping;
			}

			Send4_Settings::update_form( $form_key, $kept );

			$this->redirect_with_notice(
				'error',
				__( 'Pick the field that holds the phone number or the email address before enabling this form. Send4 texts a number and emails an address, so a submission with neither has nobody to reach.', 'send4' ),
				array( 'form' => $form_key ),
				self::FORMS_SLUG
			);
		}

		Send4_Settings::update_form(
			$form_key,
			array_merge(
				array(
					'enabled' => $enable,
					'mapping' => $mapping,
					'name'    => $descriptor['title'],
				),
				$phone_checks
			)
		);

		// The mapping decides which fields land in `lead.*` and which keep a
		// top-level key, so saving one changes the descriptors Send4 holds.
		self::defer_forms_sync();

		if ( ! $enable ) {
			$this->redirect_with_notice( 'success', __( 'Form saved. It is not sending to Send4.', 'send4' ), array(), self::FORMS_SLUG );
		}

		// Said at the moment it is switched on: Send4 accepts the lead either
		// way, and a flow that texts reaches nobody without a phone field, as
		// one that emails does without an email field. From the cached
		// handshake only: the save should not wait on the network, and the
		// forms list it lands on has usually just asked.
		$handshake = Send4_Connection::cached_handshake();
		$check     = Send4_Connection::reach_check( $handshake, $form_key, $mapping );
		$warning   = Send4_Connection::reach_warning( $check, $mapping );

		if ( '' === $warning ) {
			$this->redirect_with_notice( 'success', __( 'Form saved and enabled.', 'send4' ), array(), self::FORMS_SLUG );
		}

		$this->redirect_with_notice( 'warn', __( 'Form saved and enabled.', 'send4' ) . ' ' . $warning, array(), self::FORMS_SLUG );
	}

	/**
	 * Turn one form off from the list screen.
	 *
	 * @return void
	 */
	public function handle_disable_form(): void {
		$this->require_capability();
		check_admin_referer( 'send4_disable_form' );

		$form_key = isset( $_POST['form_key'] ) ? sanitize_text_field( wp_unslash( $_POST['form_key'] ) ) : '';

		// update_form() creates the entry it is asked for, so an unchecked key
		// would leave a junk form behind that nothing ever prunes. A form that
		// is stored but not detected right now (its plugin is deactivated) can
		// still be switched off.
		if ( '' === $form_key || ( null === $this->find_form( $form_key ) && ! Send4_Settings::has_form( $form_key ) ) ) {
			$this->redirect_with_notice( 'error', __( 'That form no longer exists.', 'send4' ), array(), self::FORMS_SLUG );
		}

		Send4_Settings::update_form( $form_key, array( 'enabled' => false ) );
		self::defer_forms_sync();

		$this->redirect_with_notice( 'success', __( 'Form disabled.', 'send4' ), array(), self::FORMS_SLUG );
	}

	/**
	 * Report the forms to Send4 shortly, rather than while the admin waits.
	 *
	 * Saving a mapping or turning a form off used to push inline, before the
	 * redirect, so during an outage the Save button hung for the whole
	 * timeout — twice over on a path that signs in again — for metadata whose
	 * failure is only ever logged. The push now runs on the next cron tick,
	 * which wp-admin's own next page load spawns. It reads the settings when
	 * it runs, so several saves in a row still send the latest state, and a
	 * push that does not land is retried by the daily sweep as before.
	 *
	 * Same hook and no arguments as the daily sweep, so deactivation's
	 * unschedule() clears this too.
	 *
	 * @return void
	 */
	private static function defer_forms_sync(): void {
		wp_schedule_single_event( time(), Send4_Forms_Sync::HOOK );
	}

	/**
	 * Report this site's forms to Send4 now.
	 *
	 * The escape hatch for the gap the automatic triggers cannot close: a form
	 * created, renamed or deleted in the CMS fires no hook this plugin sees, so
	 * without this the list is only as fresh as the daily sweep.
	 *
	 * @return void
	 */
	public function handle_sync_forms(): void {
		$this->require_capability();
		check_admin_referer( 'send4_sync_forms' );

		$result = Send4_Forms_Sync::maybe_push( true );

		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice( 'error', $result->get_error_message(), array(), self::FORMS_SLUG );
		}

		if ( null === $result ) {
			$this->redirect_with_notice(
				'error',
				__( 'Connect this site to Send4 before syncing its forms.', 'send4' ),
				array(),
				self::FORMS_SLUG
			);
		}

		$this->redirect_with_notice(
			'success',
			__( 'Your forms were sent to Send4. They are now selectable on a WordPress trigger.', 'send4' ),
			array(),
			self::FORMS_SLUG
		);
	}

	/**
	 * Drain the retry queue now.
	 *
	 * @return void
	 */
	public function handle_run_queue(): void {
		$this->require_capability();
		check_admin_referer( 'send4_run_queue' );

		$summary = Send4_Delivery::process_queue();

		$this->redirect_with_notice(
			'success',
			sprintf(
				/* translators: 1: attempted count, 2: delivered count. */
				_n(
					'Retried %1$s queued submission; %2$s delivered.',
					'Retried %1$s queued submissions; %2$s delivered.',
					(int) $summary['attempted'],
					'send4'
				),
				number_format_i18n( (int) $summary['attempted'] ),
				number_format_i18n( (int) $summary['delivered'] )
			)
		);
	}

	/**
	 * Empty the activity log.
	 *
	 * @return void
	 */
	public function handle_clear_log(): void {
		$this->require_capability();
		check_admin_referer( 'send4_clear_log' );

		Send4_Logger::clear();

		$this->redirect_with_notice( 'success', __( 'Activity log cleared.', 'send4' ) );
	}

	/**
	 * Put dead-lettered submissions back on the queue.
	 *
	 * For after the cause has been fixed — an ability ticked, a key replaced,
	 * the destination corrected — which the plugin has no way to notice.
	 *
	 * @return void
	 */
	public function handle_requeue(): void {
		$this->require_capability();
		check_admin_referer( 'send4_requeue' );

		if ( ! Send4_Settings::has_credentials() ) {
			$this->redirect_with_notice( 'error', __( 'Connect this site to Send4 before resending failed submissions.', 'send4' ) );
		}

		$moved = Send4_Delivery::requeue();

		if ( 0 === $moved ) {
			$this->redirect_with_notice( 'success', __( 'There were no failed submissions for this Send4 account to resend.', 'send4' ) );
		}

		$this->redirect_with_notice(
			'success',
			sprintf(
				/* translators: %d: number of submissions. */
				_n( '%d failed submission will be resent within a minute.', '%d failed submissions will be resent within a minute.', $moved, 'send4' ),
				$moved
			)
		);
	}

	/**
	 * The capability check every admin-post handler makes first.
	 *
	 * Each handler then calls check_admin_referer() itself, on the next line.
	 * That check used to live in here too, and the nonce was always verified,
	 * but Plugin Check only sees a nonce check written in the same function
	 * that reads $_POST, so a wrapper reads to it, and to a reviewer, as none.
	 *
	 * @return void
	 */
	private function require_capability(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to configure Send4.', 'send4' ) );
		}
	}

	/**
	 * Redirect back to one of our screens carrying a notice.
	 *
	 * The text travels in a short-lived transient keyed to the current user —
	 * the arrangement core uses for settings_errors — and the URL carries only
	 * a marker. Carrying the text in the URL, as this used to, meant anybody
	 * could link an administrator to a Send4 screen showing a notice of their
	 * choosing, in the plugin's own voice; escaping stops markup, not lies.
	 *
	 * @param string $type    success|warn|error.
	 * @param string $message Message.
	 * @param array  $args    Extra query args.
	 * @param string $slug    Page slug to land on.
	 * @return void
	 * @phpstan-return never
	 */
	private function redirect_with_notice( $type, $message, array $args = array(), $slug = self::PAGE_SLUG ): void {
		$type = self::notice_type( $type );

		set_transient(
			self::notice_key(),
			array(
				'type'    => $type,
				'message' => (string) $message,
			),
			self::NOTICE_CACHE_S
		);

		$url = $this->page_url( array_merge( $args, array( 'send4_notice' => $type ) ), $slug );

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * The notice carried on the current request, if any.
	 *
	 * One-shot: reading it removes it, so a reload does not repeat an outcome
	 * that is no longer news.
	 *
	 * @return array{type:string,message:string}|null Type is success, warn or error.
	 */
	public function current_notice(): ?array {
		// The marker only says a notice may be waiting; nothing in the URL is
		// rendered. A marker with nothing stored behind it — a forged link, or
		// one older than the transient — shows nothing at all.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['send4_notice'] ) ) {
			return null;
		}

		$notice = get_transient( self::notice_key() );

		if ( ! is_array( $notice ) || empty( $notice['message'] ) || ! is_string( $notice['message'] ) ) {
			return null;
		}

		delete_transient( self::notice_key() );

		return array(
			'type'    => self::notice_type( isset( $notice['type'] ) ? $notice['type'] : '' ),
			'message' => $notice['message'],
		);
	}

	/**
	 * A notice's type, one of the three the screens style. Anything else is
	 * an error, so an unexpected value is never shown as good news.
	 *
	 * @param mixed $type Requested type.
	 * @return string success|warn|error.
	 */
	private static function notice_type( $type ): string {
		return in_array( $type, array( 'success', 'warn' ), true ) ? (string) $type : 'error';
	}

	/**
	 * Where the current user's pending notice is kept.
	 *
	 * Per user, so two administrators cannot read each other's outcomes; per
	 * site by virtue of being a transient.
	 *
	 * @return string
	 */
	private static function notice_key(): string {
		return self::NOTICE_PREFIX . get_current_user_id();
	}

	/**
	 * Human readable label for a stored delivery status.
	 *
	 * @param string $status Stored status.
	 * @return string
	 */
	public function status_label( $status ) {
		switch ( $status ) {
			case 'delivered':
				return __( 'Delivered', 'send4' );
			case 'duplicate':
				return __( 'Already received', 'send4' );
			case 'unrouted':
				return __( 'Not connected to a flow', 'send4' );
			case 'queued':
				return __( 'Queued for retry', 'send4' );
			case 'failed':
				return __( 'Failed', 'send4' );
			default:
				return __( 'No submissions yet', 'send4' );
		}
	}

	/**
	 * Which badge tone a stored delivery status deserves.
	 *
	 * @param string $status Stored status.
	 * @return string One of ok|info|warn|bad|neutral.
	 */
	public function status_tone( $status ): string {
		switch ( $status ) {
			case 'delivered':
				return 'ok';
			case 'duplicate':
				return 'info';
			case 'unrouted':
			case 'queued':
				return 'warn';
			case 'failed':
				return 'bad';
			default:
				return 'neutral';
		}
	}

	/**
	 * A translated label for a flow status Send4 reports.
	 *
	 * The API answers in its own English keywords. The known ones are named in
	 * the admin's language; anything newer is shown as sent rather than hidden.
	 *
	 * @param string $status Flow status from the handshake.
	 * @return string
	 */
	public function flow_status_label( $status ) {
		switch ( (string) $status ) {
			case '':
				return __( 'Unknown', 'send4' );
			case 'active':
				return _x( 'Active', 'flow status', 'send4' );
			case 'inactive':
				return _x( 'Inactive', 'flow status', 'send4' );
			case 'draft':
				return _x( 'Draft', 'flow status', 'send4' );
			case 'paused':
				return _x( 'Paused', 'flow status', 'send4' );
			case 'archived':
				return _x( 'Archived', 'flow status', 'send4' );
			default:
				return (string) $status;
		}
	}

	/**
	 * A stored UTC timestamp in the site's own date and time format and zone.
	 *
	 * @param string $utc Timestamp as stored, Y-m-d H:i:s in UTC.
	 * @return string Empty when there is nothing readable to show.
	 */
	public function format_utc( $utc ): string {
		$stamp = '' === (string) $utc ? false : strtotime( $utc . ' UTC' );

		if ( false === $stamp ) {
			return '';
		}

		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $stamp );
	}

	/**
	 * Print a nonce for one of the several small forms on a screen.
	 *
	 * Core's wp_nonce_field() prints id="_wpnonce" — and a referer field with an id
	 * of its own — every time it is called, so a screen with more than one
	 * form ends up with duplicate ids. check_admin_referer() needs only the
	 * field's name, and the handlers redirect to a fixed screen rather than to
	 * the referer.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	public function nonce_field( $action ): void {
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
	}
}
