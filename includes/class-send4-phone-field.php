<?php
/**
 * The country picker on a customer's own phone field.
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * The front-end half of phone validation: the plugin's first
 * front-end asset, loaded only on a page that renders a form that asked for it.
 *
 * Nothing is enqueued on wp_enqueue_scripts unconditionally. Each form plugin
 * has a hook that fires while it renders one form, and that is the only moment
 * this class learns a picker is wanted — which also bakes correctly into a
 * page cache, because "does this page contain form 12" is a property of the
 * page, not of the visitor. Parsing post content for shortcodes and blocks was
 * rejected: widgets, template parts, builder trees and popups make it wrong
 * often enough to be useless.
 *
 * ⚠️ One case this cannot cover: an Elementor popup fetched over admin-ajax
 * after the page loaded. Elementor's asset manager owns that response and
 * drops anything enqueued inside it. A site in that position declares the
 * form through the send4_phone_targets filter (see "More questions" in
 * README.md).
 */
class Send4_Phone_Field {

	/**
	 * The bundled intl-tel-input release. Versions the vendor handles on their
	 * own, so a plugin release does not bust a 50 KB cache entry, and names the
	 * major the controller insists on.
	 */
	const ITI_VERSION = '29.2.3';

	const LIBRARY_HANDLE = 'send4-intl-tel-input';
	const HANDLE         = 'send4-phone-field';
	const FLAGS_HANDLE   = 'send4-phone-flags';
	const CONFIG_ID      = 'send4-phone-config';

	/**
	 * Every country the bundled picker can select, as lowercase ISO 3166-1
	 * alpha-2 codes (plus `ac` and `xk`, which intl-tel-input carries).
	 *
	 * Kept in lockstep with public/lib/intl-tel-input by
	 * PhoneFieldSelectorsTest::test_the_country_list_matches_the_picker, so a
	 * saved default can never name a country the picker would ignore.
	 *
	 * One string rather than an array literal: 244 two-letter items one per line
	 * would bury the class.
	 *
	 * @var string
	 */
	const COUNTRIES = '
		ac ad ae af ag ai al am ao ar as at au aw ax az ba bb bd be bf bg bh bi
		bj bl bm bn bo bq br bs bt bw by bz ca cc cd cf cg ch ci ck cl cm cn co
		cr cu cv cw cx cy cz de dj dk dm do dz ec ee eg eh er es et fi fj fk fm
		fo fr ga gb gd ge gf gg gh gi gl gm gn gp gq gr gt gu gw gy hk hn hr ht
		hu id ie il im in io iq ir is it je jm jo jp ke kg kh ki km kn kp kr kw
		ky kz la lb lc li lk lr ls lt lu lv ly ma mc md me mf mg mh mk ml mm mn
		mo mp mq mr ms mt mu mv mw mx my mz na nc ne nf ng ni nl no np nr nu nz
		om pa pe pf pg ph pk pl pm pr ps pt pw py qa re ro rs ru rw sa sb sc sd
		se sg sh si sj sk sl sm sn so sr ss st sv sx sy sz tc td tg th tj tk tl
		tm tn to tr tt tv tw tz ua ug us uy uz va vc ve vg vi vn vu wf ws xk ye
		yt za zm zw
	';

	/**
	 * Forms rendered on this request that want a picker, keyed by form key.
	 *
	 * @var array<string,array>
	 */
	private static array $targets = array();

	/**
	 * COUNTRIES split into a list, once per request.
	 *
	 * @var string[]|null
	 */
	private static ?array $countries = null;

	/**
	 * The same list as keys, for is_country().
	 *
	 * @var array<string,int>|null
	 */
	private static ?array $country_lookup = null;

	/**
	 * Register the render hooks. Reads no options: send4_forms is not
	 * autoloaded, so it is read the first time a form actually renders.
	 *
	 * Called on every request, not only when ! is_admin(): Elementor renders
	 * popups through admin-ajax.php, where is_admin() is true.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_declared' ), 20 );

		// Contact Form 7: filters the form's inner markup once per render,
		// with the form as WPCF7_ContactForm::get_current(). Returned
		// untouched. Fallback if it moves: wpcf7_form_class_attr.
		add_filter( 'wpcf7_form_elements', array( __CLASS__, 'on_cf7_render' ), 20 );

		// WPForms: the action that prints the form, carrying $form_data.
		add_action( 'wpforms_frontend_output', array( __CLASS__, 'on_wpforms_render' ), 30, 1 );

		// Gravity Forms: exists for exactly this, once per form on the page.
		// Fallback if it moves: gform_pre_render.
		add_action( 'gform_enqueue_scripts', array( __CLASS__, 'on_gravityforms_render' ), 10, 1 );

		// Elementor Pro: fired from the Form widget's render() with the settings
		// and the widget, outside the editor. ⚠️ A HYPHEN, unlike its
		// submission hooks (elementor_pro/forms/validation, …/new_record):
		// modules/forms/widgets/form.php calls
		// do_action( 'elementor-pro/forms/pre_render', $instance, $this ), and
		// Elementor Pro's own popup form action listens on the same name. The
		// underscore spelling fires nowhere: registered here at first, it
		// left every Elementor form without a picker. Fallback if it moves:
		// elementor/frontend/widget/before_render, filtered on
		// $widget->get_name() === 'form'.
		add_action( 'elementor-pro/forms/pre_render', array( __CLASS__, 'on_elementor_render' ), 10, 2 );

		// Fluent Forms: fired by FormBuilder::build() once per printed copy of
		// a form, with the form row. Conversational forms render as a page of
		// their own and never fire it. Fallback if it moves:
		// fluentform/after_form_render, which carries the form too.
		add_action( 'fluentform/before_form_render', array( __CLASS__, 'on_fluentforms_render' ), 10, 1 );

		// Forminator: fired by Forminator_Render_Form::render() as each module
		// renders, with its id and type ('custom-form', 'poll' or 'quiz').
		// ⚠️ A form with "Load form using AJAX" on renders inside
		// admin-ajax.php and only a placeholder is on the page, so it is not
		// seen here: send4_phone_targets.
		add_action( 'forminator_before_form_render', array( __CLASS__, 'on_forminator_render' ), 10, 2 );

		// Ninja Forms: fired by NF_Display_Render::localize() once per rendered
		// copy of a form, after its logged-in, limit and maintenance checks,
		// with the form id: `3`, or `3_1` for a second copy on the page.
		// Fallback if it moves: ninja_forms_before_form_display.
		add_action( 'ninja_forms_before_container', array( __CLASS__, 'on_ninjaforms_render' ), 10, 1 );

		// Formidable: fired from classes/views/frm-entries/form.php each time a
		// form's fields print, inside its wrapper, with the form row. Fallback
		// if it moves: frm_form_classes, called inside the form tag's class
		// attribute.
		add_action( 'frm_entry_form', array( __CLASS__, 'on_formidable_render' ), 10, 1 );

		// After Elementor's wp_footer:10 popups, before core prints footer
		// scripts at wp_print_footer_scripts:10.
		add_action( 'wp_print_footer_scripts', array( __CLASS__, 'print_config' ), 5 );
	}

	/**
	 * Register the handles without enqueueing them, early enough for
	 * optimisers to see the dependency graph.
	 *
	 * @return void
	 */
	public static function register_assets(): void {
		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			return;
		}

		$lib = SEND4_PLUGIN_URL . 'public/lib/intl-tel-input/';
		$min = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';

		// Not the vendored stylesheet: its selectors are bare, so on a site that
		// runs its own copy of the picker ours restyled theirs, wrong flags and
		// all. This is the same sheet limited to .send4-iti, generated by
		// bin/build-scoped-picker-css.php.
		wp_register_style( self::LIBRARY_HANDLE, Send4_Assets::url( 'public/css/intl-tel-input-scoped.css' ), array(), SEND4_VERSION . '-' . self::ITI_VERSION );
		// Generated by bin/build-flag-css.php: the flag table again, scoped to
		// our picker, so another plugin's older copy of the stylesheet cannot
		// repaint every flag as the first one in the sprite.
		wp_register_style( self::FLAGS_HANDLE, Send4_Assets::url( 'public/css/phone-flags.css' ), array( self::LIBRARY_HANDLE ), SEND4_VERSION . '-' . self::ITI_VERSION );
		wp_register_style( self::HANDLE, Send4_Assets::url( 'public/css/phone-field.css' ), array( self::LIBRARY_HANDLE, self::FLAGS_HANDLE ), SEND4_VERSION );

		// A plain true rather than array( 'strategy' => 'defer' ): the floor is
		// WordPress 6.0, where the fifth argument is a bool.
		wp_register_script( self::LIBRARY_HANDLE, $lib . 'js/intlTelInput' . $min . '.js', array(), self::ITI_VERSION, true );
		wp_register_script( self::HANDLE, Send4_Assets::url( 'public/js/phone-field.js' ), array( self::LIBRARY_HANDLE ), SEND4_VERSION, true );

		// Our copy must never be what window.intlTelInput answers to. WPForms
		// Pro's Smart phone field ships an older one under that name; and a site's
		// own snippet calling intlTelInput( input, … ) on a page where its library
		// is not loaded would otherwise find ours, and build a second, unstyled
		// picker out of it on a field that already has one.
		//
		// The library ends `var intlTelInput = …`, which on a fresh window makes a
		// non-configurable property nothing can take back. So the name is claimed
		// first, as an accessor: while our file runs, what it assigns goes to
		// window.send4Iti, and whoever held the name before, or takes it after,
		// keeps it. If somebody else's `var` got there first the accessor cannot
		// be defined, and the global is handed back the old way.
		//
		// ⚠️ "While our file runs" cannot be told by the order of the three
		// scripts alone. An optimizer that defers every <script src> and no
		// inline one (WP Rocket, LiteSpeed Cache, Perfmatters and others do)
		// runs both inline scripts before the library: the window had closed
		// by the time it assigned, it went to the name, and no picker was
		// ever drawn. So the setter also takes the exact release this plugin
		// ships, whenever it comes, as long as it has not taken one yet; and
		// the swap only happens once that release is what the name holds.
		// phone-field.js looks on window.intlTelInput for the same release
		// as a last resort.
		$release = wp_json_encode( self::ITI_VERSION );

		wp_add_inline_script(
			self::LIBRARY_HANDLE,
			'(function(w,r){var held=w.intlTelInput,loading=true;w.send4ItiLoaded=function(){loading=false;};'
			. 'function ours(v){return !w.send4Iti&&typeof v==="function"&&v.version===r;}'
			. 'try{Object.defineProperty(w,"intlTelInput",{configurable:true,enumerable:true,'
			. 'get:function(){return held;},set:function(v){if(loading||ours(v)){w.send4Iti=v;}else{held=v;}}});}'
			. 'catch(e){w.send4ItiPrevious=held;w.send4ItiSwap=true;}})(window,' . $release . ');',
			'before'
		);
		wp_add_inline_script(
			self::LIBRARY_HANDLE,
			'(function(w,r){var v=w.intlTelInput;'
			. 'if(w.send4ItiSwap&&typeof v==="function"&&v.version===r){w.send4Iti=v;if(w.send4ItiPrevious){w.intlTelInput=w.send4ItiPrevious;}}'
			. 'if(w.send4ItiLoaded){w.send4ItiLoaded();}})(window,' . $release . ');',
			'after'
		);
	}

	/**
	 * Enqueue once, whenever the first form that wants a picker renders.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		self::register_assets();

		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );
	}

	/**
	 * Enqueue for forms a site declared by hand through send4_phone_targets —
	 * the escape hatch for a form this class cannot see render.
	 *
	 * @return void
	 */
	public static function enqueue_declared(): void {
		if ( ! empty( self::targets() ) ) {
			self::enqueue();
		}
	}

	/**
	 * Contact Form 7 render hook.
	 *
	 * @param string $elements The form's inner markup.
	 * @return string Unchanged.
	 */
	public static function on_cf7_render( $elements ) {
		$form = class_exists( 'WPCF7_ContactForm' ) ? WPCF7_ContactForm::get_current() : null;

		if ( $form instanceof WPCF7_ContactForm ) {
			self::register_target( 'contact-form-7', (string) $form->id() );
		}

		return $elements;
	}

	/**
	 * WPForms render hook.
	 *
	 * @param array $form_data The form definition.
	 * @return void
	 */
	public static function on_wpforms_render( $form_data ): void {
		if ( ! is_array( $form_data ) || empty( $form_data['id'] ) ) {
			return;
		}

		$form_key = 'wpforms:' . $form_data['id'];

		// An Input Mask on the field holds it to a pattern, and its script
		// rewrites what the picker writes. The owner chose the mask, so it
		// wins here as it does for validation, and here for any mask, one that
		// opens with a country code included: the same rule as Ninja Forms.
		if ( Send4_Settings::form_uses_phone_picker( $form_key ) ) {
			$adapter  = Send4_Adapters::get( 'wpforms' );
			$field_id = Send4_Settings::form( $form_key )['mapping']['phone'];

			if ( $adapter instanceof Send4_Adapter_Wpforms && '' !== $adapter->field_mask( $form_data, $field_id ) ) {
				$adapter->report_mask( $form_key, $field_id, 'picker' );

				return;
			}

			// WPForms Pro's Phone field. In its US format it takes ten digits
			// and would refuse the +12025550123 the picker writes; in its Smart
			// format it draws a country picker of its own, and ours would
			// only find that one there and stand aside.
			if ( $adapter instanceof Send4_Adapter_Wpforms ) {
				$format = $adapter->phone_format( $form_data, $field_id );

				if ( 'us' === $format ) {
					$adapter->report_us_format( $form_key, $field_id, 'picker' );

					return;
				}

				if ( 'smart' === $format ) {
					return;
				}
			}
		}

		self::register_target( 'wpforms', (string) $form_data['id'] );
	}

	/**
	 * Gravity Forms render hook.
	 *
	 * @param array $form The form definition.
	 * @return void
	 */
	public static function on_gravityforms_render( $form ): void {
		if ( ! is_array( $form ) || empty( $form['id'] ) ) {
			return;
		}

		$form_key = 'gravityforms:' . $form['id'];

		// Gravity Forms' "standard" phone format, the one a new phone field
		// starts with, accepts (###) ###-#### and nothing else, and the picker
		// rewrites the field to +12025550123. With both on, Gravity Forms itself
		// refused every submission, whether or not Send4's own check was on.
		// The owner chose the format on the field, so it wins here as it does
		// for validation: no picker, and the log and the mapping screen say why.
		if ( Send4_Settings::form_uses_phone_picker( $form_key ) ) {
			$adapter  = Send4_Adapters::get( 'gravityforms' );
			$field_id = Send4_Settings::form( $form_key )['mapping']['phone'];

			if ( $adapter instanceof Send4_Adapter_Gravityforms && $adapter->field_is_us_only( $form, $field_id ) ) {
				$adapter->report_us_format( $form_key, $field_id, 'picker' );

				return;
			}

			// And a text field with an Input Mask, whose script rewrites or
			// refuses what the picker writes.
			if ( $adapter instanceof Send4_Adapter_Gravityforms && $adapter->field_is_masked( $form, $field_id ) ) {
				$adapter->report_mask( $form_key, $field_id, 'picker' );

				return;
			}
		}

		self::register_target( 'gravityforms', (string) $form['id'] );
	}

	/**
	 * Elementor Pro render hook.
	 *
	 * @param array  $instance Widget settings.
	 * @param object $widget   The Form widget.
	 * @return void
	 */
	public static function on_elementor_render( $instance, $widget = null ): void {
		unset( $instance );

		if ( is_object( $widget ) && method_exists( $widget, 'get_id' ) ) {
			self::register_target( 'elementor', (string) $widget->get_id() );
		}
	}

	/**
	 * Fluent Forms render hook.
	 *
	 * @param mixed $form The form row: a FluentForm\App\Models\Form, or a
	 *                    stdClass from its query builder.
	 * @return void
	 */
	public static function on_fluentforms_render( $form ): void {
		if ( ! is_object( $form ) || ! isset( $form->id ) || '' === (string) $form->id ) {
			return;
		}

		$form_id  = (string) $form->id;
		$form_key = 'fluentforms:' . $form_id;

		// Two phone fields the picker must stay off: a Numeric field, which
		// renders as <input type="number"> and cannot hold the "+" the picker
		// writes, and a Pro Phone field with "Validate Phone Number" on, which
		// draws a picker of its own. The adapter knows the field and logs why.
		if ( Send4_Settings::form_uses_phone_picker( $form_key ) ) {
			$adapter = Send4_Adapters::get( 'fluentforms' );

			if ( $adapter instanceof Send4_Adapter_Fluentforms && ! $adapter->picker_fits( $form, Send4_Settings::form( $form_key )['mapping']['phone'] ) ) {
				return;
			}
		}

		self::register_target( 'fluentforms', $form_id );
	}

	/**
	 * Forminator render hook.
	 *
	 * @param int|string $form_id   The module id.
	 * @param string     $form_type 'custom-form', 'poll' or 'quiz'.
	 * @return void
	 */
	public static function on_forminator_render( $form_id, $form_type = '' ): void {
		if ( 'custom-form' !== $form_type || ! is_numeric( $form_id ) ) {
			return;
		}

		$form_id  = (string) (int) $form_id;
		$form_key = 'forminator:' . $form_id;

		// A phone field with Forminator's "International" validation already has
		// intl-tel-input, and "National" or a short character limit would refuse
		// the number the picker writes. The adapter decides, and logs the latter.
		if ( Send4_Settings::form_uses_phone_picker( $form_key ) ) {
			$adapter = Send4_Adapters::get( 'forminator' );

			if ( $adapter instanceof Send4_Adapter_Forminator && $adapter->field_blocks_picker( $form_id, Send4_Settings::form( $form_key )['mapping']['phone'] ) ) {
				return;
			}
		}

		self::register_target( 'forminator', $form_id );
	}

	/**
	 * Ninja Forms render hook.
	 *
	 * @param mixed $form_id The form id, with `_1`, `_2`… on later copies.
	 * @return void
	 */
	public static function on_ninjaforms_render( $form_id ): void {
		$form_id = is_scalar( $form_id ) ? explode( '_', (string) $form_id, 2 )[0] : '';

		if ( '' === $form_id || ! ctype_digit( $form_id ) ) {
			return;
		}

		$form_key = 'ninja-forms:' . $form_id;

		// An input mask holds the field to a pattern the picker's +12025550123
		// does not fit, and its script rewrites what the picker writes. The
		// owner chose the mask, so it wins here as it does for validation —
		// and here for any mask, one that opens with a country code included.
		if ( Send4_Settings::form_uses_phone_picker( $form_key ) ) {
			$adapter  = Send4_Adapters::get( 'ninja-forms' );
			$field_id = Send4_Settings::form( $form_key )['mapping']['phone'];

			if ( $adapter instanceof Send4_Adapter_Ninjaforms && $adapter->field_is_masked( $form_id, $field_id ) ) {
				$adapter->report_mask( $form_key, $field_id, 'picker' );

				return;
			}
		}

		self::register_target( 'ninja-forms', $form_id );
	}

	/**
	 * Formidable Forms render hook.
	 *
	 * @param mixed $form The form row, as a stdClass; a hook argument, so
	 *                    checked rather than trusted.
	 * @return void
	 */
	public static function on_formidable_render( $form ): void {
		if ( ! is_object( $form ) || empty( $form->id ) || ! empty( $form->parent_form_id ) ) {
			return;
		}

		$form_key = 'formidable:' . $form->id;

		// A phone format of the field's own wins, as it does for validation: a
		// custom mask refuses the number the picker writes, and Pro's
		// International format brings a picker of its own.
		if ( Send4_Settings::form_uses_phone_picker( $form_key ) ) {
			$adapter  = Send4_Adapters::get( 'formidable' );
			$field_id = Send4_Settings::form( $form_key )['mapping']['phone'];

			if ( $adapter instanceof Send4_Adapter_Formidable ) {
				$conflict = $adapter->field_format_conflict( $form->id, $field_id );

				if ( '' !== $conflict ) {
					$adapter->report_format( $form_key, $field_id, $conflict, 'picker' );

					return;
				}
			}
		}

		self::register_target( 'formidable', (string) $form->id );
	}

	/**
	 * Note that a rendered form wants a picker, and load the assets.
	 *
	 * The same form twice on one page is one target: its selector matches
	 * every copy.
	 *
	 * @param string $slug    Adapter slug.
	 * @param string $form_id The form plugin's id for the form.
	 * @return void
	 */
	public static function register_target( $slug, $form_id ): void {
		$form_key = $slug . ':' . $form_id;

		if ( isset( self::$targets[ $form_key ] ) || ! Send4_Settings::form_uses_phone_picker( $form_key ) ) {
			return;
		}

		$selectors = self::selectors_for( $slug, $form_id, Send4_Settings::form( $form_key )['mapping']['phone'] );

		if ( null === $selectors ) {
			return;
		}

		self::$targets[ $form_key ] = array(
			'key'      => $form_key,
			'scope'    => $selectors['scope'],
			'input'    => $selectors['input'],
			'country'  => self::default_country( $form_key ),
			// The browser refuses only when the site owner opted in to refusing.
			// With just the picker on, it tidies the number and never blocks.
			'validate' => Send4_Settings::form_validates_phone( $form_key ),
			'message'  => Send4_Phone_Guard::message( 'client', $form_key ),
		);

		self::enqueue();
	}

	/**
	 * Where a form's phone input is on the page: a scope matching each
	 * rendered copy of the form, and the input inside it.
	 *
	 * A name selector, never an id, wherever the form plugin allows it: Gravity
	 * Forms and Elementor repeat input ids when a form appears twice, and
	 * #input_1_5 would quietly match only the first. Ninja Forms is the one
	 * exception — its phone inputs all share the name `phone` by default, and
	 * it numbers the ids of a second copy instead. A Gravity Forms phone mapping is always a parent field id
	 * — sub-inputs like 1.3 never reach the mapping — so a composite field
	 * mapped as the phone matches nothing and gets no picker, which is right.
	 *
	 * @param string $slug     Adapter slug.
	 * @param string $form_id  The form plugin's id for the form.
	 * @param string $field_id The mapped phone field id.
	 * @return array{scope:string,input:string}|null Null for an adapter this does not know.
	 */
	public static function selectors_for( $slug, $form_id, $field_id ): ?array {
		$form  = self::css_string( (string) $form_id );
		$field = (string) $field_id;

		if ( '' === $field || '' === (string) $form_id ) {
			return null;
		}

		switch ( $slug ) {
			case 'contact-form-7':
				// data-wpcf7-id is recent Contact Form 7 markup: a 5.x wrapper
				// carries only its unit tag, id="wpcf7-f42-p10-o1" (wpcf7-f42-o1
				// outside a post), and got no picker at all. 6.x renders both, so
				// both are matched. The trailing dash keeps
				// form 42 from matching form 420, and a selector list never
				// returns the same wrapper twice.
				return array(
					'scope' => '.wpcf7[data-wpcf7-id="' . $form . '"], .wpcf7[id^="' . self::css_string( 'wpcf7-f' . $form_id . '-' ) . '"]',
					'input' => '[name="' . self::css_string( $field ) . '"]',
				);

			case 'wpforms':
				return array(
					'scope' => 'form.wpforms-form[data-formid="' . $form . '"]',
					'input' => '[name="' . self::css_string( 'wpforms[fields][' . $field . ']' ) . '"]',
				);

			case 'gravityforms':
				return array(
					'scope' => 'form[id="' . self::css_string( 'gform_' . $form_id ) . '"]',
					'input' => '[name="' . self::css_string( 'input_' . $field ) . '"]',
				);

			case 'fluentforms':
				// data-form_id, not id="fluentform_5": every copy of a form
				// on one page repeats the id. A Fluent Forms field id is the
				// input's name; a name or address composite submits as
				// names[first_name], so mapped as the phone it matches nothing.
				return array(
					'scope' => 'form.frm-fluent-form[data-form_id="' . $form . '"]',
					'input' => '[name="' . self::css_string( $field ) . '"]',
				);

			case 'forminator':
				// <form id="forminator-module-12" … data-form-id="12">: the id
				// repeats when the form is on the page twice, the data attribute
				// matches every copy. The input's name is the element id, e.g.
				// phone-1.
				return array(
					'scope' => 'form.forminator-custom-form[data-form-id="' . $form . '"]',
					'input' => '[name="' . self::css_string( $field ) . '"]',
				);

			case 'ninja-forms':
				// Drawn in the browser into <div id="nf-form-3-cont">; the input is
				// id="nf-field-13". An id is the only handle: the name is the
				// field's Custom Name Attribute, `phone` on every phone field by
				// default. A second copy is numbered (nf-form-3_1-cont,
				// nf-field-13_1), so both are matched; the underscore keeps 13
				// from matching 130, and input[] keeps out the -wrap and
				// -container divs that reuse the id.
				return array(
					'scope' => '.nf-form-cont[id="' . self::css_string( 'nf-form-' . $form_id . '-cont' ) . '"], .nf-form-cont[id^="' . self::css_string( 'nf-form-' . $form_id . '_' ) . '"]',
					'input' => 'input[id="' . self::css_string( 'nf-field-' . $field ) . '"], input[id^="' . self::css_string( 'nf-field-' . $field . '_' ) . '"]',
				);

			case 'formidable':
				// The wrapper new.php prints around every copy, with or without
				// its own <form> tag. The <form> id is form_<form_key>, which the
				// owner can edit, so it is not used.
				return array(
					'scope' => 'div.frm_forms[id="' . self::css_string( 'frm_form_' . $form_id . '_container' ) . '"]',
					'input' => '[name="' . self::css_string( 'item_meta[' . $field . ']' ) . '"]',
				);

			case 'elementor':
				return array(
					'scope' => '[data-id="' . $form . '"]',
					'input' => '[name="' . self::css_string( 'form_fields[' . $field . ']' ) . '"]',
				);
		}

		return null;
	}

	/**
	 * Escape a value for a double-quoted CSS attribute selector.
	 *
	 * Form and field ids are customer-authored, so a quote or a backslash in
	 * one must not end the string early.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function css_string( $value ): string {
		return str_replace(
			array( '\\', '"', "\n", "\r", "\f" ),
			array( '\\\\', '\\"', '\\a ', '\\d ', '\\c ' ),
			(string) $value
		);
	}

	/**
	 * The country the picker starts on.
	 *
	 * The saved setting, then the region of the site's locale, then nothing. A
	 * site's phone geography is not its language — a UK trade site running
	 * en_US is common — which is why the setting exists. There is deliberately
	 * no hardcoded fallback: a wrong preselection is worse than none, because
	 * strict mode caps the length at that country's maximum and the visitor
	 * cannot tell why their number is being cut short.
	 *
	 * @param string $form_key Form key.
	 * @return string Lowercase ISO 3166-1 alpha-2, or ''.
	 */
	public static function default_country( $form_key ) {
		$country = Send4_Settings::form( $form_key )['phone_field']['default_country'];

		if ( ! self::is_country( $country ) ) {
			$parts   = explode( '_', (string) get_locale() );
			$region  = isset( $parts[1] ) ? strtolower( $parts[1] ) : '';
			$country = self::is_country( $region ) ? $region : '';
		}

		/**
		 * Filter the country a form's phone picker starts on.
		 *
		 * @param string $country  Lowercase ISO 3166-1 alpha-2, or '' for none.
		 * @param string $form_key The form key.
		 */
		$country = apply_filters( 'send4_phone_default_country', $country, $form_key );

		return self::is_country( $country ) ? $country : '';
	}

	/**
	 * Every target the controller should attach to on this page.
	 *
	 * @return array<int,array>
	 */
	public static function targets(): array {
		/**
		 * Filter the forms that get a phone picker on this page.
		 *
		 * For a form this plugin cannot see render — an Elementor popup
		 * fetched over admin-ajax after the page loaded is the known case.
		 * Each target is an array: `scope` (CSS selector for each copy of the
		 * form) and `input` (CSS selector for the phone input inside it) are
		 * required; `key`, `country`, `validate` and `message` are optional.
		 * Adding a target on a page also loads the picker there.
		 *
		 * @param array<int,array> $targets Targets found so far.
		 */
		$targets = apply_filters( 'send4_phone_targets', array_values( self::$targets ) );
		$clean   = array();

		foreach ( is_array( $targets ) ? $targets : array() as $target ) {
			if ( ! is_array( $target ) || empty( $target['scope'] ) || empty( $target['input'] ) ) {
				continue;
			}

			$key = isset( $target['key'] ) ? (string) $target['key'] : '';

			$clean[] = array(
				'key'      => $key,
				'scope'    => (string) $target['scope'],
				'input'    => (string) $target['input'],
				'country'  => isset( $target['country'] ) && self::is_country( $target['country'] ) ? $target['country'] : '',
				'validate' => ! empty( $target['validate'] ),
				'message'  => isset( $target['message'] ) ? (string) $target['message'] : Send4_Phone_Guard::message( 'client', $key ),
			);
		}

		return $clean;
	}

	/**
	 * The controller's configuration, or null when this page has no target.
	 *
	 * @return array|null
	 */
	public static function config(): ?array {
		$targets = self::targets();

		if ( empty( $targets ) ) {
			return null;
		}

		return array(
			'major'    => strtok( self::ITI_VERSION, '.' ),
			'release'  => self::ITI_VERSION,
			// Absolute: utils.js is an ES module loaded with import(), and a
			// relative specifier would resolve against the page, not this file.
			'utilsUrl' => SEND4_PLUGIN_URL . 'public/lib/intl-tel-input/js/utils.js?ver=' . self::ITI_VERSION,
			'locale'   => str_replace( '_', '-', determine_locale() ),
			'targets'  => $targets,
			'i18n'     => array(
				/* translators: Screen-reader name of the country button. Keep ${countryName} and ${dialCode} exactly as written; the picker fills them in. */
				'selectedCountryAriaLabel' => __( 'Change the country of the phone number, currently ${countryName} (${dialCode})', 'send4' ),
				'noCountrySelected'        => __( 'Choose the country of the phone number', 'send4' ),
				'countryListAriaLabel'     => __( 'List of countries', 'send4' ),
				'searchPlaceholder'        => __( 'Search countries', 'send4' ),
				'clearSearchAriaLabel'     => __( 'Clear search', 'send4' ),
				'searchEmptyState'         => __( 'No countries found', 'send4' ),
				'searchOneResult'          => __( '1 country found', 'send4' ),
				/* translators: %d: number of countries matching the search. */
				'searchManyResults'        => __( '%d countries found', 'send4' ),
			),
		);
	}

	/**
	 * Print the configuration as a JSON block.
	 *
	 * Not wp_localize_script() or wp_add_inline_script(): both emit executable
	 * JavaScript, which concatenators hoist, reorder, defer or delay until the
	 * visitor interacts. A type="application/json" block is not JavaScript, so
	 * no optimiser touches it.
	 *
	 * @return void
	 */
	public static function print_config(): void {
		$config = self::config();

		if ( null === $config ) {
			return;
		}

		$json = wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		// The hex flags ARE the escaping: <, >, &, ' and " inside customer-
		// authored form and field ids come out as < and friends, so the
		// block cannot be closed early by a </script> in a field name, and
		// esc_html() would corrupt the JSON the controller parses.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<script type="application/json" id="' . esc_attr( self::CONFIG_ID ) . '">' . $json . "</script>\n";
	}

	/**
	 * Every country the picker can select.
	 *
	 * @return string[]
	 */
	public static function countries(): array {
		if ( null === self::$countries ) {
			$countries = preg_split( '/\s+/', trim( self::COUNTRIES ) );

			self::$countries = is_array( $countries ) ? $countries : array();
		}

		return self::$countries;
	}

	/**
	 * Is this a country code the picker knows?
	 *
	 * A key lookup rather than in_array() over the list: this runs for every
	 * target on every page that renders a form, and several times per save.
	 *
	 * @param mixed $iso2 Candidate code.
	 * @return bool
	 */
	public static function is_country( $iso2 ) {
		if ( ! is_string( $iso2 ) || 2 !== strlen( $iso2 ) ) {
			return false;
		}

		if ( null === self::$country_lookup ) {
			self::$country_lookup = array_flip( self::countries() );
		}

		return isset( self::$country_lookup[ $iso2 ] );
	}

	/**
	 * Forget this request's targets. Tests only.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$targets = array();
	}
}
