<?php
/**
 * What the plugin does with each answer Send4 can give a submission POST.
 *
 * @package Send4
 */

/**
 * The queue decision is the whole point of this class: a lead must never be
 * lost to a deploy, and must never be sent twice because a 202 was misread.
 */
class Send4_Delivery_Test extends Send4_Test_Case {

	const FORM_KEY = 'gravityforms:7';

	/**
	 * A captured Gravity Forms submission, on an enabled form.
	 *
	 * @return Send4_Submission
	 */
	private function captureFixture() {
		$this->enableForm(
			self::FORM_KEY,
			array(
				'phone' => '2',
				'name'  => '1',
				'email' => '3',
			)
		);

		return ( new Send4_Adapter_Gravityforms() )->capture(
			$this->fixture( 'gravityforms/entry.php' ),
			$this->fixture( 'gravityforms/form.php' )
		);
	}

	/**
	 * The most recent log entry.
	 *
	 * @return array
	 */
	private function lastLogEntry() {
		$entries = Send4_Logger::entries();

		$this->assertNotEmpty( $entries );

		return $entries[0];
	}

	/**
	 * Send4 binds a credential to the site it was minted for and answers 403
	 * {status:'rejected'} when a submission arrives from anywhere else. That
	 * needs a different fix from the other 403 (a key missing the ability), so
	 * the admin has to be told which one happened.
	 *
	 * @return void
	 */
	public function test_a_site_mismatch_403_reports_what_send4_said() {
		$submission = $this->captureFixture();

		$this->http->queueToken();
		$this->http->queue(
			Send4_Http_Recorder::response(
				403,
				array(
					'status'  => 'rejected',
					'routed'  => false,
					'message' => 'This credential is connected to a different site.',
				)
			)
		);

		$result = Send4_Delivery::capture( $submission );

		$this->assertSame( Send4_Api_Result::PERMANENT, $result->outcome );
		$this->assertSame(
			'This credential is connected to a different site.',
			$result->message,
			'Telling this admin to tick an ability sends them to the wrong fix.'
		);
	}

	/**
	 * A 403 Send4 did not explain is not Send4 refusing the lead. It is what
	 * a firewall or a proxy in front of Send4 answers, and the next attempt
	 * gets through; parked as permanent, every lead of the outage needed
	 * Resend.
	 *
	 * @return void
	 */
	public function test_a_403_without_a_message_is_retried() {
		$submission = $this->captureFixture();

		$this->http->queueToken();
		$this->http->queue( Send4_Http_Recorder::response( 403, array() ) );

		$result = Send4_Delivery::capture( $submission );

		$this->assertSame( Send4_Api_Result::TRANSIENT, $result->outcome );
		$this->assertStringContainsString( '403', $result->message );
		$this->assertSame( Send4_Queue::STATUS_PENDING, $this->onlyQueueRow()->status );
	}

	/**
	 * The same from a firewall's HTML page.
	 *
	 * @return void
	 */
	public function test_a_403_page_from_a_firewall_is_retried() {
		$submission = $this->captureFixture();

		$this->http->queueToken();
		$this->http->queueNonJson( 403, '<!DOCTYPE html><title>Attention Required!</title>' );

		$result = Send4_Delivery::capture( $submission );

		$this->assertSame( Send4_Api_Result::TRANSIENT, $result->outcome );
		$this->assertSame( Send4_Queue::STATUS_PENDING, $this->onlyQueueRow()->status );
	}

	/**
	 * A 403 Send4 explains is still final: that is Send4 saying no.
	 *
	 * @return void
	 */
	public function test_a_403_with_send4s_message_is_permanent() {
		$submission = $this->captureFixture();

		$this->http->queueToken();
		$this->http->queue( Send4_Http_Recorder::response( 403, array( 'message' => 'This key may not submit leads.' ) ) );

		$result = Send4_Delivery::capture( $submission );

		$this->assertSame( Send4_Api_Result::PERMANENT, $result->outcome );
		$this->assertSame( 'This key may not submit leads.', $result->message );
	}

	/**
	 * The happy path: accepted, routed, nothing left behind.
	 *
	 * @return void
	 */
	public function test_a_routed_202_is_delivered_and_not_queued() {
		$this->http->queueToken();
		$this->http->queue202( true, 4242 );

		$result = Send4_Delivery::capture( $this->captureFixture() );

		$this->assertSame( Send4_Api_Result::DELIVERED, $result->outcome );
		$this->assertSame( 4242, $result->run_id );
		$this->assertSame( array(), $this->queueRows() );

		$form = Send4_Settings::form( self::FORM_KEY );

		$this->assertSame( 'delivered', $form['last_status'] );
		$this->assertSame( '', $form['last_error'] );
		$this->assertSame( 'info', $this->lastLogEntry()['level'] );

		// The envelope really went to the submissions endpoint, whole.
		$posted = $this->http->lastBody();

		$this->assertSame( '+37060012345', $posted['lead']['phone'] );
		$this->assertSame( self::FORM_KEY, $posted['form']['key'] );
	}

	/**
	 * Accepted but unrouted means "connect a flow", not "retry".
	 *
	 * @return void
	 */
	public function test_an_unrouted_202_is_recorded_but_never_queued_or_retried() {
		$this->http->queueToken();
		$this->http->queue202( false );

		$result = Send4_Delivery::capture( $this->captureFixture() );

		$this->assertSame( Send4_Api_Result::UNROUTED, $result->outcome );
		$this->assertTrue( $result->is_final() );
		$this->assertFalse( $result->is_retryable() );
		$this->assertSame( array(), $this->queueRows() );

		$this->assertSame( 'unrouted', Send4_Settings::form( self::FORM_KEY )['last_status'] );

		// Nothing to retry, so a queue pass makes no further requests.
		$before = $this->http->requestCount();

		Send4_Delivery::process_queue();

		$this->assertSame( $before, $this->http->requestCount() );
	}

	/**
	 * Send4 having seen the submission already is a success, not a warning.
	 *
	 * @return void
	 */
	public function test_a_duplicate_is_treated_as_delivered() {
		$this->http->queueToken();
		$this->http->queueDuplicate();

		$result = Send4_Delivery::capture( $this->captureFixture() );

		$this->assertSame( Send4_Api_Result::DUPLICATE, $result->outcome );
		$this->assertTrue( $result->is_final() );
		$this->assertSame( array(), $this->queueRows() );
		$this->assertSame( 'duplicate', Send4_Settings::form( self::FORM_KEY )['last_status'] );

		$entry = $this->lastLogEntry();

		$this->assertSame( 'info', $entry['level'] );
		$this->assertNotSame( 'warning', $entry['level'] );
	}

	/**
	 * A filter can put something in the envelope that JSON cannot write: INF,
	 * NAN. Sent anyway the body was empty, Send4 answered 422, and the log said
	 * Send4 had refused the lead.
	 *
	 * @return void
	 */
	public function test_an_envelope_that_cannot_be_written_as_json_is_not_sent() {
		add_filter(
			'send4_envelope',
			static function ( $envelope ) {
				$envelope['ratio'] = INF;

				return $envelope;
			}
		);

		$result = Send4_Delivery::capture( $this->captureFixture() );

		$this->assertSame( Send4_Api_Result::PERMANENT, $result->outcome );
		$this->assertSame( 'The request could not be written as JSON, so it was not sent.', $result->message );
		$this->assertSame( 0, $this->http->requestCount(), 'Not even a token is asked for.' );

		// The failure is this site's, and the log does not blame Send4 for it.
		$entry = $this->lastLogEntry();

		$this->assertSame( 'error', $entry['level'] );
		$this->assertSame( 'The submission could not be written as JSON: it was not sent and is not on the queue.', $entry['message'] );

		// Nothing to retry and nothing to resend: a row would hold an empty body.
		$this->assertSame( 0, array_sum( Send4_Queue::counts() ) );
	}

	/**
	 * A malformed envelope will be malformed forever, so it is parked, not
	 * retried, and the error is kept for the settings screen.
	 *
	 * @return void
	 */
	public function test_a_422_is_parked_as_a_permanent_failure() {
		$this->http->queueToken();
		$this->http->queue422( array( 'lead.phone' => array( 'The lead.phone field is required.' ) ) );

		$result = Send4_Delivery::capture( $this->captureFixture() );

		$this->assertSame( Send4_Api_Result::PERMANENT, $result->outcome );

		$row = $this->onlyQueueRow();

		$this->assertSame( Send4_Queue::STATUS_PERMANENT, $row->status );
		$this->assertSame( 'lead.phone: The lead.phone field is required.', $row->last_error );

		$form = Send4_Settings::form( self::FORM_KEY );

		$this->assertSame( 'failed', $form['last_status'] );
		$this->assertSame( 'error', $this->lastLogEntry()['level'] );

		$before = $this->http->requestCount();

		$this->assertSame( 0, Send4_Delivery::process_queue()['attempted'] );
		$this->assertSame( $before, $this->http->requestCount() );
	}

	/**
	 * A server error is somebody else's outage: keep the lead and try later.
	 *
	 * @return void
	 */
	public function test_a_500_is_queued_for_retry() {
		$this->http->queueToken();
		$this->http->queue500();

		$result = Send4_Delivery::capture( $this->captureFixture() );

		$this->assertSame( Send4_Api_Result::TRANSIENT, $result->outcome );

		$row = $this->onlyQueueRow();

		$this->assertSame( Send4_Queue::STATUS_PENDING, $row->status );
		$this->assertSame( 1, (int) $row->attempts );
		$this->assertSame( self::FORM_KEY, $row->form_key );

		$this->assertSame( 'queued', Send4_Settings::form( self::FORM_KEY )['last_status'] );

		// The retry is scheduled, and the first backoff step is a minute.
		$this->assertNotFalse( wp_next_scheduled( Send4_Cron::HOOK ) );
		$this->assertEqualsWithDelta(
			time() + 60,
			strtotime( $row->next_attempt_at . ' UTC' ),
			5
		);
	}

	/**
	 * A request that never completes is the same class of problem as a 500.
	 *
	 * @return void
	 */
	public function test_a_network_timeout_is_queued_for_retry() {
		$this->http->queueToken();
		$this->http->queueTimeout();

		$result = Send4_Delivery::capture( $this->captureFixture() );

		$this->assertSame( Send4_Api_Result::TRANSIENT, $result->outcome );
		$this->assertSame( 0, $result->code );

		$row = $this->onlyQueueRow();

		$this->assertSame( Send4_Queue::STATUS_PENDING, $row->status );
		$this->assertStringContainsString( 'timed out', $row->last_error );

		// The envelope is stored intact so the retry sends the same lead.
		$this->assertSame( '+37060012345', Send4_Queue::envelope( $row )['lead']['phone'] );
	}

	/**
	 * A form nobody has enabled is not Send4's business.
	 *
	 * @return void
	 */
	public function test_it_ignores_a_form_that_is_not_enabled() {
		$submission = ( new Send4_Adapter_Gravityforms() )->capture(
			$this->fixture( 'gravityforms/entry.php' ),
			$this->fixture( 'gravityforms/form.php' )
		);

		$this->assertNull( Send4_Delivery::capture( $submission ) );
		$this->assertSame( 0, $this->http->requestCount() );
	}

	/**
	 * No phone and no email means nobody to reach, so nothing is sent and the
	 * operator is told why on the settings screen.
	 *
	 * @return void
	 */
	public function test_it_refuses_a_submission_with_no_phone_number_and_no_email() {
		$entry = $this->fixture( 'gravityforms/entry.php' );

		$entry['2'] = '';
		$entry['3'] = '';

		$this->enableForm(
			self::FORM_KEY,
			array(
				'phone' => '2',
				'name'  => '1',
				'email' => '3',
			)
		);

		$submission = ( new Send4_Adapter_Gravityforms() )->capture( $entry, $this->fixture( 'gravityforms/form.php' ) );

		$this->assertNull( Send4_Delivery::capture( $submission ) );
		$this->assertSame( 0, $this->http->requestCount() );
		$this->assertSame( array(), $this->queueRows() );

		$form = Send4_Settings::form( self::FORM_KEY );

		$this->assertSame( 'failed', $form['last_status'] );
		$this->assertStringContainsString( 'no phone number and no email address', $form['last_error'] );
	}

	/**
	 * A visitor who skipped an optional phone field but left an address can
	 * still be emailed. Dropping them here, as the plugin did while Send4 only
	 * texted, lost a lead Send4 could have reached.
	 *
	 * @return void
	 */
	public function test_a_submission_with_an_email_and_no_phone_number_is_sent() {
		$entry = $this->fixture( 'gravityforms/entry.php' );

		$entry['2'] = '';

		$this->enableForm(
			self::FORM_KEY,
			array(
				'phone' => '2',
				'name'  => '1',
				'email' => '3',
			)
		);

		$this->http->queueToken();
		$this->http->queue202( true, 4242 );

		$result = Send4_Delivery::capture(
			( new Send4_Adapter_Gravityforms() )->capture( $entry, $this->fixture( 'gravityforms/form.php' ) )
		);

		$this->assertSame( Send4_Api_Result::DELIVERED, $result->outcome );

		$body = $this->http->lastBody();

		$this->assertSame( 'j@x.lt', $body['lead']['email'] );
		$this->assertArrayNotHasKey( 'phone', $body['lead'] );
	}

	/**
	 * The mirror case: a number and no address is what the plugin always sent.
	 *
	 * @return void
	 */
	public function test_a_submission_with_a_phone_number_and_no_email_is_sent() {
		$entry = $this->fixture( 'gravityforms/entry.php' );

		$entry['3'] = '';

		$this->enableForm(
			self::FORM_KEY,
			array(
				'phone' => '2',
				'name'  => '1',
				'email' => '3',
			)
		);

		$this->http->queueToken();
		$this->http->queue202( true, 4242 );

		$result = Send4_Delivery::capture(
			( new Send4_Adapter_Gravityforms() )->capture( $entry, $this->fixture( 'gravityforms/form.php' ) )
		);

		$this->assertSame( Send4_Api_Result::DELIVERED, $result->outcome );

		$body = $this->http->lastBody();

		$this->assertSame( '+37060012345', $body['lead']['phone'] );
		$this->assertArrayNotHasKey( 'email', $body['lead'] );
	}

	/**
	 * A disconnected site keeps quiet rather than throwing on a visitor's
	 * request; the contact form itself must still work.
	 *
	 * @return void
	 */
	public function test_it_does_nothing_when_the_site_is_not_connected() {
		$submission = $this->captureFixture();

		Send4_Settings::disconnect();

		$this->assertNull( Send4_Delivery::capture( $submission ) );
		$this->assertSame( 0, $this->http->requestCount() );
		$this->assertSame( 'warning', $this->lastLogEntry()['level'] );
	}

	/**
	 * After Send4 times out on one visitor, the next visitors of the minute
	 * are queued without a request instead of each waiting out the timeout.
	 *
	 * @return void
	 */
	public function test_after_a_timeout_the_next_visitors_are_queued_without_waiting() {
		$this->http->queueToken();
		$this->http->queueTimeout();

		$first = Send4_Delivery::capture( $this->captureFixture() );

		$this->assertSame( Send4_Api_Result::TRANSIENT, $first->outcome );

		$requests = $this->http->requestCount();
		$entry    = $this->fixture( 'gravityforms/entry.php' );
		$entry['3'] = 'someone-else@example.com';
		$entry['id'] = '513';

		$second = Send4_Delivery::capture(
			( new Send4_Adapter_Gravityforms() )->capture( $entry, $this->fixture( 'gravityforms/form.php' ) )
		);

		$this->assertSame( Send4_Api_Result::TRANSIENT, $second->outcome );
		$this->assertSame( $requests, $this->http->requestCount(), 'No request while Send4 is known not to answer.' );
		$this->assertCount( 2, $this->queueRows() );
	}

	/**
	 * The same after a 5xx, and not after a 4xx: a refusal says Send4 is up.
	 *
	 * @return void
	 */
	public function test_only_an_outage_holds_the_next_visitors_back() {
		$this->http->queueToken();
		$this->http->queue500();
		Send4_Delivery::capture( $this->captureFixture() );

		$this->assertNotFalse( get_transient( Send4_Delivery::UNREACHABLE ) );

		delete_transient( Send4_Delivery::UNREACHABLE );

		$this->http->queue( Send4_Http_Recorder::response( 409, array() ) );
		$entry      = $this->fixture( 'gravityforms/entry.php' );
		$entry['3'] = 'another@example.com';
		Send4_Delivery::capture( ( new Send4_Adapter_Gravityforms() )->capture( $entry, $this->fixture( 'gravityforms/form.php' ) ) );

		$this->assertFalse( get_transient( Send4_Delivery::UNREACHABLE ) );
	}

	/**
	 * The queue delivering again lifts the hold at once.
	 *
	 * @return void
	 */
	public function test_a_delivery_from_the_queue_lifts_the_hold() {
		$this->http->queueToken();
		$this->http->queueTimeout();
		Send4_Delivery::capture( $this->captureFixture() );

		$this->makeDue( $this->onlyQueueRow() );
		$this->http->queue202();

		$this->assertSame( 1, Send4_Delivery::process_queue()['delivered'] );
		$this->assertFalse( get_transient( Send4_Delivery::UNREACHABLE ) );
	}
}
