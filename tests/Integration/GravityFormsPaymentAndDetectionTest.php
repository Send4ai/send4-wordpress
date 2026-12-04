<?php
/**
 * Gravity Forms: paid forms, and sites with many forms.
 *
 * @package Send4
 */

/**
 * Two things the Gravity Forms adapter got wrong.
 *
 * A form with a PayPal or Stripe Checkout feed fires gform_after_submission
 * before the visitor has paid, so a visitor who abandoned the payment page
 * was followed up as if they had ordered.
 *
 * And detection loaded every form with every field on every Send4 screen;
 * now it reads ids, then at most the ceiling's worth of forms, and a form
 * past it is looked up by id.
 */
class Send4_Gravity_Forms_Payment_And_Detection_Test extends Send4_Test_Case {

	const FORM_KEY = 'gravityforms:7';

	/**
	 * Fresh doubles for every test.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		GFAPI::$forms                    = array();
		GFAPI::$loaded                   = 0;
		$GLOBALS['send4_gf_entry_meta'] = array();
	}

	/**
	 * Leave the doubles empty for the tests that do not expect them.
	 *
	 * @return void
	 */
	public function tear_down() {
		GFAPI::$forms                    = array();
		GFAPI::$loaded                   = 0;
		$GLOBALS['send4_gf_entry_meta'] = array();

		parent::tear_down();
	}

	/**
	 * The fixture's form, enabled, with the adapter's hooks registered.
	 *
	 * @return void
	 */
	private function enableFixtureForm() {
		GFAPI::$forms = array( $this->fixture( 'gravityforms/form.php' ) );

		$this->enableForm(
			self::FORM_KEY,
			array(
				'phone' => '2',
				'name'  => '1',
				'email' => '3',
			),
			'Roof quote'
		);
		$this->registerAdapterHooks();
	}

	/**
	 * The fixture entry with a payment status.
	 *
	 * @param string $status Gravity Forms payment status, '' for none.
	 * @return array
	 */
	private function entry( $status ) {
		$entry = $this->fixture( 'gravityforms/entry.php' );

		if ( '' !== $status ) {
			$entry['payment_status'] = $status;
		}

		return $entry;
	}

	/**
	 * Waiting for the payment: nothing is sent when the entry is saved.
	 * Sent once Gravity Forms reports the payment complete.
	 *
	 * @return void
	 */
	public function test_a_lead_waiting_for_its_payment_is_sent_once_it_is_paid() {
		$this->enableFixtureForm();

		do_action( 'gform_after_submission', $this->entry( 'Processing' ), $this->fixture( 'gravityforms/form.php' ) );

		$this->assertSame( 0, $this->http->requestCount(), 'Not paid yet, so not a lead yet.' );

		$this->http->queueToken();
		$this->http->queue202();

		$paid = $this->entry( 'Paid' );

		do_action( 'gform_post_payment_completed', $paid, array( 'type' => 'complete_payment' ) );

		$submissions = $this->http->requestsTo( '/api/integrations/wordpress/submissions' );

		$this->assertCount( 1, $submissions );
		$this->assertStringStartsWith( self::FORM_KEY . ':512:', $submissions[0]['body']['submission_id'] );
		$this->assertSame( '+37060012345', $submissions[0]['body']['lead']['phone'] );

		// A second notice from the gateway does not send it again.
		do_action( 'gform_post_payment_completed', $paid, array( 'type' => 'complete_payment' ) );

		$this->assertCount( 1, $this->http->requestsTo( '/api/integrations/wordpress/submissions' ) );
	}

	/**
	 * A subscription starting is the same as a payment completing.
	 *
	 * @return void
	 */
	public function test_a_lead_waiting_for_its_subscription_is_sent_when_it_starts() {
		$this->enableFixtureForm();

		do_action( 'gform_after_submission', $this->entry( 'Pending' ), $this->fixture( 'gravityforms/form.php' ) );

		$this->http->queueToken();
		$this->http->queue202();

		do_action( 'gform_post_subscription_started', $this->entry( 'Active' ), array( 'subscription_id' => 'sub_1' ) );

		$this->assertCount( 1, $this->http->requestsTo( '/api/integrations/wordpress/submissions' ) );
	}

	/**
	 * A visitor who never pays is never followed up.
	 *
	 * @return void
	 */
	public function test_an_abandoned_payment_sends_nothing() {
		$this->enableFixtureForm();

		do_action( 'gform_after_submission', $this->entry( 'Processing' ), $this->fixture( 'gravityforms/form.php' ) );

		$this->assertSame( 0, $this->http->requestCount() );
		$this->assertSame( array(), $this->queueRows() );
	}

	/**
	 * A card taken on the spot is paid before gform_after_submission and is
	 * sent from there. The payment hook, which fired while the entry was
	 * being saved, must not send it a second time.
	 *
	 * @return void
	 */
	public function test_a_payment_taken_on_the_spot_is_sent_once() {
		$this->enableFixtureForm();

		$this->http->queueToken();
		$this->http->queue202();

		do_action( 'gform_post_payment_completed', $this->entry( 'Paid' ), array( 'type' => 'complete_payment' ) );
		do_action( 'gform_after_submission', $this->entry( 'Paid' ), $this->fixture( 'gravityforms/form.php' ) );

		$this->assertCount( 1, $this->http->requestsTo( '/api/integrations/wordpress/submissions' ) );
	}

	/**
	 * A form without payments has no payment status, and goes out at once.
	 *
	 * @return void
	 */
	public function test_a_form_without_payments_is_sent_at_once() {
		$this->enableFixtureForm();

		$this->http->queueToken();
		$this->http->queue202();

		do_action( 'gform_after_submission', $this->entry( '' ), $this->fixture( 'gravityforms/form.php' ) );

		$this->assertCount( 1, $this->http->requestsTo( '/api/integrations/wordpress/submissions' ) );
	}

	/**
	 * A form Send4 is not set up for is not marked: nothing would release it.
	 *
	 * @return void
	 */
	public function test_a_form_send4_is_not_set_up_for_is_not_held() {
		$this->registerAdapterHooks();

		do_action( 'gform_after_submission', $this->entry( 'Processing' ), $this->fixture( 'gravityforms/form.php' ) );

		$this->assertSame( array(), $GLOBALS['send4_gf_entry_meta'] );
	}

	/**
	 * A form definition for the doubles.
	 *
	 * @param int  $id     Form id.
	 * @param bool $active Is the form active.
	 * @param bool $trash  Is it in the trash.
	 * @return array
	 */
	private function form( $id, $active = true, $trash = false ) {
		return array(
			'id'        => (string) $id,
			'title'     => 'Form ' . $id,
			'is_active' => $active,
			'is_trash'  => $trash,
			'fields'    => array(
				array(
					'id'    => 1,
					'label' => 'Phone',
					'type'  => 'phone',
				),
			),
		);
	}

	/**
	 * List at most this many forms per form plugin.
	 *
	 * @param int $limit The ceiling.
	 * @return void
	 */
	private function limitDetectionTo( $limit ) {
		add_filter(
			'send4_detection_limit',
			static function () use ( $limit ) {
				return $limit;
			}
		);
	}

	/**
	 * Only the ceiling's worth of forms is loaded, and a form past it is
	 * still found by its key.
	 *
	 * @return void
	 */
	public function test_detection_loads_no_more_forms_than_the_ceiling() {
		GFAPI::$forms = array( $this->form( 1 ), $this->form( 2 ), $this->form( 3 ), $this->form( 4 ) );
		$this->limitDetectionTo( 2 );

		$adapter = new Send4_Adapter_Gravityforms();
		$forms   = $adapter->detect_forms();

		$this->assertSame( array( 'gravityforms:1', 'gravityforms:2' ), wp_list_pluck( $forms, 'key' ) );
		$this->assertSame( 2, GFAPI::$loaded );
		$this->assertTrue( $adapter->detection_truncated() );

		$fourth = Send4_Adapters::find_form( 'gravityforms:4' );

		$this->assertIsArray( $fourth );
		$this->assertSame( 'Form 4', $fourth['title'] );
	}

	/**
	 * Exactly the ceiling's worth is not "some were left out": the warning
	 * and the one-by-one lookups that follow it are for sites that really
	 * have more.
	 *
	 * @return void
	 */
	public function test_exactly_the_ceilings_worth_is_not_truncated() {
		GFAPI::$forms = array( $this->form( 1 ), $this->form( 2 ) );
		$this->limitDetectionTo( 2 );

		$adapter = new Send4_Adapter_Gravityforms();
		$adapter->detect_forms();

		$this->assertFalse( $adapter->detection_truncated() );

		Send4_Adapters::detect_forms();

		$this->assertSame( array(), Send4_Logger::entries(), 'No "more forms than Send4 lists" warning.' );

		// One more form, and it is said.
		GFAPI::$forms[] = $this->form( 3 );
		Send4_Adapters::reset();
		Send4_Adapters::detect_forms();

		$this->assertStringContainsString( 'more forms than Send4 lists', Send4_Logger::entries()[0]['message'] );
	}

	/**
	 * Inactive and trashed forms are neither listed nor found.
	 *
	 * @return void
	 */
	public function test_inactive_and_trashed_forms_are_left_out() {
		GFAPI::$forms = array( $this->form( 1 ), $this->form( 2, false ), $this->form( 3, true, true ) );

		$adapter = new Send4_Adapter_Gravityforms();

		$this->assertSame( array( 'gravityforms:1' ), wp_list_pluck( $adapter->detect_forms(), 'key' ) );
		$this->assertNull( $adapter->find_form( '2' ) );
		$this->assertNull( $adapter->find_form( '3' ) );
		$this->assertNull( $adapter->find_form( '1 OR 1=1' ) );
		$this->assertNull( $adapter->find_form( '9' ) );
	}
}
