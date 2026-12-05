<?php
/**
 * Capture, send, and retry. The only path a submission takes to Send4.
 *
 * @package Send4
 */

defined( 'ABSPATH' ) || exit;

/**
 * Synchronous POST first, queue second.
 */
class Send4_Delivery {

	/**
	 * Seconds one queue run may spend sending, filterable as
	 * `send4_queue_time_budget`. A third of WP-Cron's 60 second lock, leaving
	 * room for the one request still in flight when the budget runs out.
	 */
	const TIME_BUDGET = 20;

	/**
	 * Transient set when a visitor's submission found Send4 not answering,
	 * and for how long the submissions after it are queued without trying.
	 */
	const UNREACHABLE   = 'send4_unreachable';
	const UNREACHABLE_S = 60;

	/**
	 * The envelope of a submission claimed and not yet answered for, which
	 * release_open_claim() gives back if the request dies first.
	 *
	 * @var array|null
	 */
	private static ?array $open_claim = null;

	/**
	 * Whether release_open_claim() is registered for this request.
	 *
	 * @var bool
	 */
	private static bool $watching_claims = false;

	/**
	 * Handle a submission an adapter just captured.
	 *
	 * Runs inside the visitor's request, so it must be fast and must never
	 * throw: a Send4 outage may not break somebody's contact form.
	 *
	 * @param Send4_Submission $submission Captured submission.
	 * @return Send4_Api_Result|null Null when nothing was sent: the form is not set up, or this is a repeat.
	 */
	public static function capture( Send4_Submission $submission ) {
		if ( ! Send4_Settings::form_is_active( $submission->form_key ) ) {
			return null;
		}

		if ( ! Send4_Settings::has_credentials() ) {
			Send4_Logger::log( 'warning', 'Submission ignored: Send4 is not connected.', array( 'form' => $submission->form_key ) );

			return null;
		}

		$form          = Send4_Settings::form( $submission->form_key );
		$submission_id = Send4_Submission_Id::generate( $submission );
		$envelope      = Send4_Normalizer::build( $submission, $form['mapping'], $submission_id );

		// Send4 texts a number and emails an address. A submission with either
		// has somebody to reach, and which one the flow uses is Send4's to
		// decide; only one with neither stops here.
		if ( empty( $envelope['lead']['phone'] ) && empty( $envelope['lead']['email'] ) ) {
			Send4_Settings::record_delivery(
				$submission->form_key,
				'failed',
				__( 'The submission had no phone number and no email address, so there is nobody to follow up with.', 'send4' )
			);
			Send4_Logger::log(
				'warning',
				'Submission skipped: the mapped phone and email fields were both empty.',
				array(
					'form'          => $submission->form_key,
					'submission_id' => $submission_id,
					'status'        => 'failed',
				)
			);

			return null;
		}

		// Deliberately not recorded as the form's last delivery: the request
		// that did claim it is running alongside this one, and its real outcome
		// is the one the admin should see.
		if ( ! Send4_Duplicate_Guard::claim( $envelope ) ) {
			Send4_Logger::log(
				'info',
				'Submission skipped: an identical one was captured moments ago.',
				array(
					'form'          => $submission->form_key,
					'submission_id' => $submission_id,
					'status'        => 'duplicate',
				)
			);

			return null;
		}

		// The claim is made before anything is sent or stored. A request that
		// dies in between — a PHP time limit, a fatal error in somebody's
		// filter — left it standing, and the visitor's second try within the
		// minute was skipped as a repeat of a submission nobody has. Given
		// back at shutdown unless the request got as far as an answer.
		self::$open_claim = $envelope;

		if ( ! self::$watching_claims ) {
			register_shutdown_function( array( __CLASS__, 'release_open_claim' ) );
			self::$watching_claims = true;
		}

		$result           = self::send_for_visitor( $envelope, $submission->form_key );
		self::$open_claim = null;

		// Answered, but neither delivered nor kept: the queue could not take
		// it. The same goes for the visitor's second try.
		if ( ! $result->is_final() && null === Send4_Queue::find_by_submission_id( $submission_id ) ) {
			Send4_Duplicate_Guard::release( $envelope );
		}

		return $result;
	}

	/**
	 * Give back a duplicate-guard claim whose request ended before an answer.
	 *
	 * Registered as a shutdown function, which PHP still runs after a fatal
	 * error or a time limit.
	 *
	 * @return void
	 */
	public static function release_open_claim(): void {
		if ( null === self::$open_claim ) {
			return;
		}

		$envelope         = self::$open_claim;
		self::$open_claim = null;

		Send4_Duplicate_Guard::release( $envelope );
	}

	/**
	 * Send a visitor's submission, or queue it straight away while Send4 is
	 * known not to be answering.
	 *
	 * The visitor waits for this. When Send4 is slow rather than refusing,
	 * every submission spent the whole timeout before it was queued — longer
	 * when the token had to be exchanged first — and a visitor watching a
	 * spinner clicks again. After one timeout or 5xx, the submissions of the
	 * next UNREACHABLE_S seconds go to the queue without a request, and the
	 * queue sends them once Send4 answers.
	 *
	 * @param array  $envelope The envelope.
	 * @param string $form_key Routing key.
	 * @return Send4_Api_Result
	 */
	private static function send_for_visitor( array $envelope, $form_key ): Send4_Api_Result {
		if ( false !== get_transient( self::UNREACHABLE ) ) {
			return self::send(
				$envelope,
				$form_key,
				null,
				new Send4_Api_Result(
					Send4_Api_Result::TRANSIENT,
					0,
					__( 'Send4 did not answer a moment ago, so this submission was queued without waiting for it.', 'send4' )
				)
			);
		}

		$result = self::send( $envelope, $form_key, Send4_Api_Client::for_visitor() );

		if ( Send4_Api_Result::TRANSIENT === $result->outcome && ( 0 === $result->code || $result->code >= 500 ) ) {
			set_transient( self::UNREACHABLE, 1, self::UNREACHABLE_S );
		}

		return $result;
	}

	/**
	 * Send one envelope, queueing it when the attempt fails in a recoverable way.
	 *
	 * @param array                 $envelope The envelope.
	 * @param string                $form_key Routing key.
	 * @param Send4_Api_Client|null $client   API client, defaults to the interactive one.
	 * @param Send4_Api_Result|null $known    An outcome already known, to be handled as if
	 *                                        Send4 had answered it, without a request.
	 * @return Send4_Api_Result
	 */
	public static function send( array $envelope, $form_key, $client = null, $known = null ) {
		// What JSON cannot write now, it cannot write on a retry either, and the
		// queue would store an empty body. Nothing is sent and nothing is kept:
		// the failure is this site's, and the log says so.
		if ( false === wp_json_encode( $envelope ) ) {
			$message = __( 'The request could not be written as JSON, so it was not sent.', 'send4' );

			Send4_Settings::record_delivery( $form_key, 'failed', $message );
			Send4_Logger::log(
				'error',
				'The submission could not be written as JSON: it was not sent and is not on the queue.',
				array(
					'form'          => $form_key,
					'submission_id' => isset( $envelope['submission_id'] ) && is_scalar( $envelope['submission_id'] ) ? (string) $envelope['submission_id'] : '',
					'status'        => 'failed',
					'error'         => $message,
				)
			);

			return new Send4_Api_Result( Send4_Api_Result::PERMANENT, 0, $message );
		}

		if ( $known instanceof Send4_Api_Result ) {
			$result = $known;
		} else {
			$client = $client instanceof Send4_Api_Client ? $client : new Send4_Api_Client();
			$result = $client->submit( $envelope );
		}

		$context = array(
			'form'          => $form_key,
			'submission_id' => isset( $envelope['submission_id'] ) ? $envelope['submission_id'] : '',
			'code'          => $result->code,
		);

		switch ( $result->outcome ) {
			case Send4_Api_Result::DELIVERED:
				$context['run_id'] = $result->run_id;
				Send4_Settings::record_delivery( $form_key, 'delivered' );
				$context['status'] = 'delivered';
				Send4_Logger::log( 'info', 'Submission delivered and routed to a flow.', $context );
				break;

			case Send4_Api_Result::DUPLICATE:
				Send4_Settings::record_delivery( $form_key, 'duplicate' );
				$context['status'] = 'duplicate';
				Send4_Logger::log( 'info', 'Send4 had already received this submission.', $context );
				break;

			case Send4_Api_Result::UNROUTED:
				Send4_Settings::record_delivery( $form_key, 'unrouted', $result->message );
				$context['status'] = 'unrouted';
				Send4_Logger::log( 'warning', 'Delivered, but no flow is listening for this form.', $context );
				break;

			case Send4_Api_Result::PERMANENT:
				$context['error']  = $result->message;
				$context['status'] = 'failed';
				Send4_Settings::record_delivery( $form_key, 'failed', $result->message );

				if ( self::store( $envelope, $form_key, $result->message, Send4_Queue::STATUS_PERMANENT ) ) {
					Send4_Logger::log( 'error', 'Send4 rejected the submission; it will not be retried.', $context );
				} else {
					Send4_Logger::log( 'error', 'Send4 rejected the submission, and it could not be kept on the queue: the lead is lost.', $context );
				}
				break;

			case Send4_Api_Result::TRANSIENT:
			default:
				$context['error'] = $result->message;

				if ( ! self::store( $envelope, $form_key, $result->message, Send4_Queue::STATUS_PENDING, $result->retry_after ) ) {
					// Saying "queued" here would be a lie the admin has no way
					// to catch: nothing is on the queue, and nothing will retry.
					Send4_Settings::record_delivery(
						$form_key,
						'failed',
						__( 'Send4 was unreachable and the submission could not be queued for a retry: the queue table is missing or not writable.', 'send4' )
					);
					$context['status'] = 'failed';
					Send4_Logger::log( 'error', 'Send4 was unreachable and the queue could not store the submission: the lead is lost.', $context );
					break;
				}

				Send4_Settings::record_delivery( $form_key, 'queued', $result->message );
				$context['status'] = 'queued';
				Send4_Logger::log( 'warning', 'Send4 was unreachable; submission queued for retry.', $context );
				Send4_Cron::ensure_scheduled();
				break;
		}

		return $result;
	}

	/**
	 * Put an envelope on the queue, creating the table once if that is why it failed.
	 *
	 * The table can be missing when the schema install failed on activation, or
	 * someone dropped it. Before this the insert failed silently and the lead
	 * was reported as queued while nothing was stored.
	 *
	 * @param array  $envelope    The envelope.
	 * @param string $form_key    Routing key.
	 * @param string $error       Why the attempt failed.
	 * @param string $status      Queue status to store.
	 * @param int    $retry_after Seconds Send4 asked us to wait, 0 for none.
	 * @return bool True when the row is on the queue.
	 */
	private static function store( array $envelope, $form_key, $error, $status, $retry_after = 0 ): bool {
		$id = Send4_Queue::enqueue( $envelope, $form_key, $error, $status );

		if ( false === $id ) {
			Send4_Queue::install();
			$id = Send4_Queue::enqueue( $envelope, $form_key, $error, $status );
		}

		if ( false === $id ) {
			return false;
		}

		// A 429 names its own wait, and a retry sooner than that only earns
		// another 429 and burns an attempt.
		if ( Send4_Queue::STATUS_PENDING === $status && $retry_after > Send4_Queue::delay_for_attempt( 1 ) ) {
			Send4_Queue::postpone( $id, $retry_after );
		}

		return true;
	}

	/**
	 * Work the queue. Called by WP-Cron, by the dashboard and by WP-CLI.
	 *
	 * Built for the moment it matters most, which is an outage: the token is
	 * exchanged once for the whole batch (sign-in is rate limited to ten a
	 * minute), each row is claimed before it is sent so an overlapping run
	 * cannot send it too, and the batch stops at the first sign Send4 is down
	 * or once TIME_BUDGET is spent, rather than spending a timeout on every row.
	 *
	 * @param int $limit Maximum rows to attempt in one pass.
	 * @return array{attempted:int,delivered:int,failed:int}
	 */
	public static function process_queue( $limit = 20 ): array {
		$summary = array(
			'attempted' => 0,
			'delivered' => 0,
			'failed'    => 0,
		);

		if ( ! Send4_Settings::has_credentials() ) {
			// Nothing can be sent, but a pending row must keep the event alive
			// for the moment the site is reconnected.
			self::unschedule_when_idle();

			return $summary;
		}

		// Rows queued under another API client belong to another workspace.
		// Send4 dedupes per client, so sending one here would be accepted as
		// a new lead by the wrong account. Parked, never sent; retention
		// deletes it like any other dead letter.
		$quarantined = Send4_Queue::quarantine_foreign(
			Send4_Queue::current_client_id(),
			__( 'Queued while this site was connected to a different Send4 account, so it was not sent to this one.', 'send4' )
		);

		if ( $quarantined > 0 ) {
			Send4_Logger::log(
				'warning',
				'Queued submissions from a previous Send4 connection were set aside, not sent.',
				array( 'count' => $quarantined )
			);
		}

		$abandoned = Send4_Queue::fail_abandoned(
			__( 'Every attempt to send this submission was cut off before Send4 answered, so it was set aside.', 'send4' )
		);

		if ( $abandoned > 0 ) {
			Send4_Logger::log(
				'error',
				'Queued submissions whose every attempt was cut off were set aside.',
				array( 'count' => $abandoned )
			);
		}

		$rows = Send4_Queue::due( $limit );

		if ( empty( $rows ) ) {
			self::unschedule_when_idle();

			return $summary;
		}

		$client  = new Send4_Api_Client();
		$token   = $client->token();
		$failure = null;

		if ( is_wp_error( $token ) ) {
			$failure = $client->result_from_token_error( $token );

			if ( $failure->is_retryable() ) {
				// Send4 is down, rate limiting sign-in, or refusing this key.
				// Every row would fail the same way, and each one would cost
				// an exchange and an attempt; leave them exactly as they are
				// for the next run. A refused key is the connection's fault,
				// not any lead's, so nothing is parked: they go out once it
				// works again, or retention removes them. While a Retry-After
				// runs no request was made at all, and that was logged when
				// Send4 asked for it.
				if ( 'send4_sign_in_cooldown' === $token->get_error_code() ) {
					return $summary;
				}

				$refused = Send4_Api_Client::credentials_refused( $token );

				Send4_Logger::log(
					$refused ? 'error' : 'warning',
					$refused
						? 'Send4 refused this site\'s credentials; queued submissions are kept until the connection works again.'
						: 'Could not sign in to Send4; queued submissions left for the next run.',
					array(
						'code'  => $failure->code,
						'error' => $failure->message,
					)
				);

				return $summary;
			}
		}

		$started = microtime( true );

		/**
		 * Seconds one queue run may spend sending before it leaves the rest.
		 *
		 * @param int $budget Seconds. Default Send4_Delivery::TIME_BUDGET.
		 */
		$budget = (float) apply_filters( 'send4_queue_time_budget', self::TIME_BUDGET );

		foreach ( $rows as $row ) {
			// Checked before every row but the first, so a run always makes
			// progress however small the budget.
			if ( $summary['attempted'] > 0 && ( microtime( true ) - $started ) >= $budget ) {
				break;
			}

			if ( ! Send4_Queue::claim( $row ) ) {
				// Another run took it between our SELECT and now.
				continue;
			}

			$envelope = Send4_Queue::envelope( $row );
			++$summary['attempted'];

			if ( empty( $envelope ) ) {
				Send4_Queue::record_permanent_failure( $row, __( 'The stored envelope could not be read.', 'send4' ) );
				++$summary['failed'];
				continue;
			}

			// A destination this site's configuration rules out is the same
			// answer for every row, and it is already known: no request
			// needed to learn it.
			$result  = null !== $failure ? $failure : $client->submit( $envelope );
			$context = array(
				'form'          => $row->form_key,
				'submission_id' => $row->submission_id,
				'attempt'       => (int) $row->attempts + 1,
				'code'          => $result->code,
			);

			if ( $result->is_final() ) {
				// Send4 is answering again: visitors stop being queued
				// without a try.
				if ( 0 === $summary['delivered'] ) {
					delete_transient( self::UNREACHABLE );
				}

				Send4_Queue::delete( (int) $row->id );
				self::record_retried( $row->form_key, $result, $context );
				++$summary['delivered'];
				continue;
			}

			$context['error'] = $result->message;

			if ( Send4_Api_Result::PERMANENT === $result->outcome ) {
				Send4_Queue::record_permanent_failure( $row, $result->message );
				Send4_Settings::record_delivery( $row->form_key, 'failed', $result->message );
				$context['status'] = 'failed';
				Send4_Logger::log( 'error', 'Queued submission rejected; it will not be retried.', $context );
				++$summary['failed'];
				continue;
			}

			$status = Send4_Queue::record_failure( $row, $result->message, $result->retry_after );
			++$summary['failed'];

			if ( Send4_Queue::STATUS_FAILED === $status ) {
				Send4_Settings::record_delivery( $row->form_key, 'failed', $result->message );
				$context['status'] = 'failed';
				Send4_Logger::log(
					'error',
					sprintf( 'Queued submission still failing; giving up after %d attempts.', Send4_Queue::MAX_ATTEMPTS ),
					$context
				);
			} else {
				$context['status'] = 'queued';
				Send4_Logger::log( 'warning', 'Queued submission still failing; rescheduled.', $context );
			}

			// Unreachable, down, telling us to slow down, refusing the key, or
			// something in front of Send4 answering for it: the rows behind
			// this one would get the same answer, each after its own timeout.
			if ( 0 === $result->code || $result->code >= 400 ) {
				break;
			}
		}

		self::unschedule_when_idle();

		return $summary;
	}

	/**
	 * Record a queued submission Send4 has now taken, the way send() records
	 * one it took first time.
	 *
	 * A duplicate is not "delivered" with Send4's "already received" as its
	 * error: that showed a warning under a green badge. It usually means an
	 * earlier attempt did get through and only the answer was lost.
	 *
	 * @param string           $form_key Form key.
	 * @param Send4_Api_Result $result   A final result.
	 * @param array            $context  Log context so far.
	 * @return void
	 */
	private static function record_retried( $form_key, Send4_Api_Result $result, array $context ): void {
		switch ( $result->outcome ) {
			case Send4_Api_Result::DUPLICATE:
				Send4_Settings::record_delivery( $form_key, 'duplicate' );
				$context['status'] = 'duplicate';
				Send4_Logger::log( 'info', 'Queued submission was already in Send4; nothing more to send.', $context );
				break;

			case Send4_Api_Result::UNROUTED:
				Send4_Settings::record_delivery( $form_key, 'unrouted', $result->message );
				$context['status'] = 'unrouted';
				Send4_Logger::log( 'warning', 'Queued submission delivered on retry, but no flow is listening for this form.', $context );
				break;

			default:
				Send4_Settings::record_delivery( $form_key, 'delivered' );
				$context['status'] = 'delivered';
				$context['run_id'] = $result->run_id;
				Send4_Logger::log( 'info', 'Queued submission delivered on retry.', $context );
		}
	}

	/**
	 * Move this connection's dead letters back to pending and wake the worker.
	 *
	 * Called from the dashboard and `wp send4 requeue`, once whatever made the
	 * rows fail has been fixed.
	 *
	 * @return int Rows requeued.
	 */
	public static function requeue(): int {
		if ( ! Send4_Settings::has_credentials() || ! Send4_Queue::table_exists() ) {
			return 0;
		}

		$moved = Send4_Queue::requeue( Send4_Queue::current_client_id() );

		if ( $moved > 0 ) {
			Send4_Cron::ensure_scheduled();
			Send4_Logger::log( 'info', 'Failed submissions put back on the queue for another attempt.', array( 'count' => $moved ) );
		}

		return $moved;
	}

	/**
	 * Drop the every-minute event once there is nothing left for it to do.
	 *
	 * An idle site should not wake WP-Cron sixty times an hour. Enqueueing and
	 * requeueing schedule it again, and the daily sweep re-ensures it as a
	 * safety net.
	 *
	 * @return void
	 */
	private static function unschedule_when_idle(): void {
		if ( Send4_Queue::has_pending() ) {
			return;
		}

		Send4_Cron::unschedule();

		// Asked again once the event is gone. A submission on another request
		// can queue its lead between the question above and the removal: it
		// found the event still scheduled, added none, and its lead would then
		// wait for the daily sweep instead of a minute.
		Send4_Cron::ensure_scheduled_if_pending();
	}
}
