<?php
/**
 * Executes one automation step.
 *
 * Every action goes through the existing repositories. Email steps only insert
 * a durable queue row; the mailer sends later. Nothing calls wp_mail here.
 *
 * @package NowCRM
 */

namespace NowCRM\Automation;

use NowCRM\Companies\CompanyRepository;
use NowCRM\Cart\Automation as CartAutomation;
use NowCRM\Cart\CartRepository;
use NowCRM\Cart\Reminder;
use NowCRM\Contacts\ContactRepository;
use NowCRM\Contacts\CustomFieldValues;
use NowCRM\Contacts\NoteRepository;
use NowCRM\Contacts\Status;
use NowCRM\Email\EmailJobRepository;
use NowCRM\Email\Queue;
use NowCRM\Email\Smartcodes;
use NowCRM\Webhooks\UrlGuard;
use NowCRM\Email\SuppressionRepository;
use NowCRM\Sequences\Engine as SequenceEngine;
use NowCRM\Terms\TermRepository;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class ActionExecutor {

	private ContactRepository $contacts;
	private TermRepository $terms;
	private CompanyRepository $companies;
	private EmailJobRepository $jobs;

	public function __construct() {
		$this->contacts  = new ContactRepository();
		$this->terms     = new TermRepository();
		$this->companies = new CompanyRepository();
		$this->jobs      = new EmailJobRepository();
	}

	/**
	 * Apply one action or email step.
	 *
	 * @param array<string, mixed> $automation Automation row.
	 * @param array<string, mixed> $step       Step row.
	 * @param array<string, mixed> $contact    Contact row.
	 * @param array<string, mixed> $run        Run row.
	 * @return array{status: string, payload: array<string, mixed>}|WP_Error
	 */
	public function execute( array $automation, array $step, array $contact, array $run ) {
		if ( AutomationRepository::KIND_EMAIL === $step['kind'] ) {
			return $this->send_email( $automation, $step, $contact, $run );
		}

		return $this->action( $automation, $step, $contact, $run );
	}

	/**
	 * Run one non-email action.
	 *
	 * @param array<string, mixed> $automation Automation row.
	 * @param array<string, mixed> $step       Step row.
	 * @param array<string, mixed> $contact    Contact row.
	 * @param array<string, mixed> $run        Run row.
	 * @return array{status: string, payload: array<string, mixed>}|WP_Error
	 */
	private function action( array $automation, array $step, array $contact, array $run ) {
		$config = (array) $step['config'];
		$key    = (string) $step['action_key'];
		$id     = (int) $contact['id'];

		if ( in_array( $key, array( ActionRegistry::APPLY_LIST, ActionRegistry::REMOVE_LIST, ActionRegistry::APPLY_TAG, ActionRegistry::REMOVE_TAG ), true ) ) {
			$ids       = array_map( 'intval', (array) ( $config['term_ids'] ?? array() ) );
			$attach    = in_array( $key, array( ActionRegistry::APPLY_LIST, ActionRegistry::APPLY_TAG ), true );
			$term_type = ActionRegistry::term_type( $key );

			foreach ( $ids as $term_id ) {
				$term = $this->terms->get( $term_id );

				if ( ! $term || $term_type !== $term['type'] ) {
					return new WP_Error( 'nowcrm_automation_term_missing', __( '名單或標籤已不存在。', 'now-mailer' ) );
				}

				$attach ? $this->terms->attach( $id, $term_id ) : $this->terms->detach( $id, $term_id );
			}

			return array(
				'status'  => 'completed',
				'payload' => array(
					'operation' => $key,
					'term_ids'  => $ids,
				),
			);
		}

		if ( ActionRegistry::SET_STATUS === $key ) {
			$status = (string) ( $config['status'] ?? '' );
			$result = $this->contacts->set_status(
				$id,
				$status,
				'automation:' . (int) $step['automation_id'],
				/* translators: %d: automation step ID. */
				sprintf( __( '自動化步驟 #%d', 'now-mailer' ), (int) $step['id'] )
			);

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return array(
				'status'  => 'completed',
				'payload' => array( 'status' => $status ),
			);
		}

		if ( ActionRegistry::ADD_TO_SEQUENCE === $key ) {
			$sequence_id = (int) ( $config['sequence_id'] ?? 0 );
			$result      = ( new SequenceEngine() )->enroll( $sequence_id, array( $id ) );

			if ( is_wp_error( $result ) ) {
				if ( 'nowcrm_sequence_inactive' === $result->get_error_code() ) {
					return array(
						'status'  => 'skipped',
						'payload' => array(
							'reason'      => 'sequence_inactive',
							'sequence_id' => $sequence_id,
						),
					);
				}

				return $result;
			}

			if ( (int) $result['enrolled'] > 0 ) {
				return array(
					'status'  => 'completed',
					'payload' => array(
						'sequence_id' => $sequence_id,
						'queued'      => (int) $result['queued'],
					),
				);
			}

			if ( (int) $result['failed'] > 0 ) {
				return new WP_Error( 'nowcrm_automation_sequence_failed', __( '加入序列失敗。', 'now-mailer' ) );
			}

			$reason = 'enrollment_failed';

			foreach ( array(
				'duplicates'             => 'duplicate_enrollment',
				'skipped_suppressed'     => 'suppressed_address',
				'skipped_not_subscribed' => 'not_subscribed',
				'skipped_missing'        => 'contact_missing',
			) as $counter => $code ) {
				if ( (int) ( $result[ $counter ] ?? 0 ) > 0 ) {
					$reason = $code;
					break;
				}
			}

			return array(
				'status'  => 'skipped',
				'payload' => array(
					'reason'      => $reason,
					'sequence_id' => $sequence_id,
				),
			);
		}

		if ( ActionRegistry::UPDATE_CONTACT === $key ) {
			$base   = (array) ( $config['fields'] ?? array() );
			$custom = (array) ( $config['custom'] ?? array() );
			$values = new CustomFieldValues();

			if ( array() !== $custom ) {
				$prepared = $values->prepare( $id, $custom );

				if ( is_wp_error( $prepared ) ) {
					return $prepared;
				}
			}

			if ( array() !== $base ) {
				$result = $this->contacts->update( $id, $base, 'automation:' . (int) $step['automation_id'] );

				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}

			if ( array() !== $custom ) {
				$saved = $values->commit( $id, $prepared );

				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
			}

			return array(
				'status'  => 'completed',
				'payload' => array(
					'operation' => $key,
					'fields'    => array_keys( $base ),
					'custom'    => array_keys( $custom ),
				),
			);
		}

		if ( ActionRegistry::ADD_NOTE === $key ) {
			$context = $this->render_context( $contact, $automation, $run );
			$kind    = (string) ( $config['kind'] ?? NoteRepository::KIND_NOTE );
			$body    = Smartcodes::replace( (string) ( $config['body'] ?? '' ), $context, false );
			$title   = Smartcodes::replace( (string) ( $config['title'] ?? '' ), $context, false );
			$marker  = sprintf( '[nowcrm automation:%d run:%d step:%d]', (int) $automation['id'], (int) $run['id'], (int) $step['id'] );
			$notes   = new NoteRepository();
			$exists  = $notes->search( $id, array( 'search' => $marker, 'per_page' => 1 ) );

			if ( (int) ( $exists['total'] ?? 0 ) > 0 ) {
				return array(
					'status'  => 'completed',
					'payload' => array(
						'operation'   => $key,
						'note_id'     => (int) ( $exists['items'][0]['id'] ?? 0 ),
						'deduplicated' => true,
					),
				);
			}

			$note_title = mb_substr( trim( $marker . ' ' . ( '' !== trim( $title ) ? $title : NoteRepository::label( $kind ) ) ), 0, 255 );
			$note_id    = $notes->create(
				$id,
				array(
					'kind'  => $kind,
					'title' => $note_title,
					'body'  => $body,
				)
			);

			if ( is_wp_error( $note_id ) ) {
				return $note_id;
			}

			return array(
				'status'  => 'completed',
				'payload' => array(
					'operation' => $key,
					'note_id'   => (int) $note_id,
					'kind'      => $kind,
				),
			);
		}

		if ( ActionRegistry::CANCEL_SEQUENCE === $key ) {
			$sequence_id = (int) ( $config['sequence_id'] ?? 0 );
			$cancelled   = ( new SequenceEngine() )->cancel( $sequence_id, $id );

			if ( $cancelled < 1 ) {
				return array(
					'status'  => 'skipped',
					'payload' => array(
						'reason'      => 'not_enrolled',
						'sequence_id' => $sequence_id,
					),
				);
			}

			return array(
				'status'  => 'completed',
				'payload' => array(
					'operation'   => $key,
					'sequence_id' => $sequence_id,
					'cancelled'   => $cancelled,
				),
			);
		}

		if ( ActionRegistry::OUTGOING_WEBHOOK === $key ) {
			return $this->send_webhook( $config, $contact, $automation, $run, $step );
		}

		if ( ActionRegistry::CREATE_COUPON === $key ) {
			return $this->create_coupon( $config, $contact, $automation, $run, $step );
		}

		if ( ActionRegistry::ADD_ORDER_NOTE === $key ) {
			return $this->add_order_note( $config, $contact, $automation, $run, $step );
		}

		if ( ! in_array( $key, array( ActionRegistry::APPLY_COMPANY, ActionRegistry::DETACH_COMPANY ), true ) ) {
			return new WP_Error( 'nowcrm_automation_invalid_action', __( '不支援的自動化動作。', 'now-mailer' ) );
		}

		$company_id = (int) ( $config['company_id'] ?? 0 );
		if ( ActionRegistry::APPLY_COMPANY === $key ) {
			$result = $this->companies->attach_contacts( $company_id, array( $id ) );
		} else {
			$result = $this->companies->detach_contacts( $company_id, array( $id ) );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'status'  => 'completed',
			'payload' => array(
				'operation'  => $key,
				'company_id' => $company_id,
			),
		);
	}

	/**
	 * Freeze one cart Email into the existing queue.
	 *
	 * The job carries the immutable cart source, run and step links. The
	 * recovery URL and template are frozen in the payload, so a replayed step
	 * or a crash before handoff never rotates a live token. The run stays
	 * parked until the queue reports the actual transport outcome.
	 *
	 * @param array<string, mixed> $automation Automation row.
	 * @param array<string, mixed> $step       Email step.
	 * @param array<string, mixed> $contact    Contact row.
	 * @param array<string, mixed> $run        Run row.
	 * @return array{status: string, payload: array<string, mixed>}|WP_Error
	 */
	private function send_cart_email( array $automation, array $step, array $contact, array $run ) {
		if ( ! Status::allows_cart_email( (string) $contact['status'] ) ) {
			return array( 'status' => 'skipped', 'payload' => array( 'reason' => 'not_subscribed', 'outcome' => 'suppressed' ) );
		}

		$email = (string) $contact['email'];

		if ( ( new SuppressionRepository() )->is_suppressed( $email ) ) {
			return array( 'status' => 'skipped', 'payload' => array( 'reason' => 'suppressed_address', 'outcome' => 'suppressed' ) );
		}

		$cart_id = (int) $run['cart_id'];
		$version = (int) ( $run['cart_version'] ?? 0 );
		$cart    = ( new CartRepository() )->get( $cart_id );

		if ( ! $cart || CartRepository::STATUS_ABANDONED !== (string) $cart['status'] || (int) $cart['version'] !== $version ) {
			return array( 'status' => 'skipped', 'payload' => array( 'reason' => CartAutomation::REASON_CART_VERSION_CHANGED, 'outcome' => 'suppressed' ) );
		}

		if ( mb_strtolower( trim( $email ) ) !== (string) $cart['email_normalized'] ) {
			return array( 'status' => 'skipped', 'payload' => array( 'reason' => CartAutomation::REASON_RECIPIENT_MISMATCH, 'outcome' => 'suppressed' ) );
		}

		$source  = 'cart:' . $cart_id . ':' . $version;
		$job_key = sprintf( 'cart:%d:v%d:run:%d:step:%d', $cart_id, $version, (int) $run['id'], (int) $step['id'] );
		$existing = $this->jobs->get_by_key( $job_key );

		if ( $existing ) {
			return array(
				'status'  => 'waiting',
				'payload' => array(
					'job_id'      => (int) $existing['id'],
					'job_key'     => $job_key,
					'outcome'     => 'queued',
					'handoff'     => 'pending',
					'source_key'  => $source,
					'cart_version' => $version,
				),
			);
		}

		$recovery_url = (string) $this->jobs->recovery_url_for_source( $source );

		if ( '' === $recovery_url ) {
			$raw     = bin2hex( random_bytes( 32 ) );
			$expires = gmdate( 'Y-m-d H:i:s', time() + max( 1, \NowCRM\Support\Settings::int( 'cart_recovery_days' ) ) * DAY_IN_SECONDS );

			( new CartRepository() )->set_recovery_token( $cart_id, hash( 'sha256', $raw ), $expires );

			$recovery_url = add_query_arg(
				array(
					'nowcrm_recover' => '1',
					'token'          => rawurlencode( $raw ),
				),
				home_url( '/' )
			);
		}

		$config = (array) $step['config'];

		$template = Reminder::render_cart_template( $config, $cart, $recovery_url );

		$available = (string) ( $cart['reminder_due_at'] ?? '' );
		$available = '' !== $available && strtotime( $available . ' UTC' ) > time()
			? $available
			: gmdate( 'Y-m-d H:i:s' );

		$job_id = $this->jobs->enqueue(
			array(
				'job_key'        => $job_key,
				'kind'           => 'automation',
				'cart_id'        => $cart_id,
				'run_id'         => (int) $run['id'],
				'source_key'     => $source,
				'contact_id'     => (int) $contact['id'],
				'recipient'      => $email,
				'recipient_name' => trim( (string) $contact['first_name'] . ' ' . (string) $contact['last_name'] ),
				'subject'        => (string) $template['subject'],
				'payload'        => array(
					'template'      => $template,
					'automation_id' => (int) $automation['id'],
					'run_id'        => (int) $run['id'],
					'step_id'       => (int) $step['id'],
					'cart_id'       => $cart_id,
					'cart_version'  => $version,
					'entry_key'     => $source,
					'source_key'    => $source,
					'recovery_url'  => $recovery_url,
					'order_total'   => (string) $cart['total'],
				),
				'available_at'   => $available,
				'priority'       => 5,
			)
		);

		if ( is_wp_error( $job_id ) ) {
			return $job_id;
		}

		Queue::schedule( 0 );

		return array(
			'status'  => 'waiting',
			'payload' => array(
				'job_id'        => (int) $job_id,
				'job_key'       => $job_key,
				'outcome'       => 'queued',
				'handoff'       => 'pending',
				'source_key'    => $source,
				'cart_version'  => $version,
			),
		);
	}

	/**
	 * Freeze one email into the existing queue.
	 *
	 * @param array<string, mixed> $automation Automation row.
	 * @param array<string, mixed> $step       Email step.
	 * @param array<string, mixed> $contact    Contact row.
	 * @param array<string, mixed> $run        Run row.
	 * @return array{status: string, payload: array<string, mixed>}|WP_Error
	 */
	private function send_email( array $automation, array $step, array $contact, array $run ) {
		if ( (int) ( $run['cart_id'] ?? 0 ) > 0 ) {
			return $this->send_cart_email( $automation, $step, $contact, $run );
		}

		$email = (string) $contact['email'];

		// The queue repeats these gates at send time. Skipping here avoids a job
		// that can never be delivered.
		if ( Status::SUBSCRIBED !== $contact['status'] ) {
			return array(
				'status'  => 'skipped',
				'payload' => array( 'reason' => 'not_subscribed' ),
			);
		}

		if ( ( new SuppressionRepository() )->is_suppressed( $email ) ) {
			return array(
				'status'  => 'skipped',
				'payload' => array( 'reason' => 'suppressed_address' ),
			);
		}

		$config = (array) $step['config'];

		$template = array(
			'mode'      => (string) ( $config['mode'] ?? 'html' ),
			'content'   => (string) ( $config['content'] ?? '' ),
			'subject'   => (string) ( $config['subject'] ?? '' ),
			'preheader' => (string) ( $config['preheader'] ?? '' ),
		);

		foreach ( array( 'from_name', 'from_address', 'reply_to', 'footer_text' ) as $key ) {
			if ( ! empty( $config[ $key ] ) ) {
				$template[ $key ] = (string) $config[ $key ];
			}
		}

		$job_key = sprintf(
			'automation:%d:run:%d:start:%s:step:%d',
			(int) $automation['id'],
			(int) $run['id'],
			substr( md5( (string) $run['started_at'] ), 0, 12 ),
			(int) $step['id']
		);

		$order  = $this->order_context( $automation, $run );
		$coupon = $this->coupon_context( $run );
		$payload = array(
			'template'      => $template,
			'automation_id' => (int) $automation['id'],
			'run_id'        => (int) $run['id'],
			'step_id'       => (int) $step['id'],
			'tracking'      => array( 'automation' => \NowCRM\Support\Settings::bool( 'campaign_tracking_enabled' ) ),
		);

		if ( array() !== $order ) {
			$payload['order']      = $order;
			$payload['order_id']   = (string) ( $order['id'] ?? '' );
			$payload['order_total'] = (string) ( $order['total'] ?? '' );
		}

		if ( array() !== $coupon ) {
			$payload['coupon'] = $coupon;
		}

		$job_id = $this->jobs->enqueue(
			array(
				'job_key'      => $job_key,
				'kind'         => 'automation',
				'contact_id'   => (int) $contact['id'],
				'recipient'    => $email,
				'recipient_name' => trim( (string) $contact['first_name'] . ' ' . (string) $contact['last_name'] ),
				'subject'      => (string) ( $config['subject'] ?? '' ),
				'payload'      => $payload,
				'available_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		if ( is_wp_error( $job_id ) ) {
			return $job_id;
		}

		Queue::schedule( 0 );

		return array(
			'status'  => 'completed',
			'payload' => array(
				'job_id'  => (int) $job_id,
				'job_key' => $job_key,
			),
		);
	}

	/**
	 * Flat smartcode context for non-email actions.
	 *
	 * @param array<string, mixed> $contact    Contact row.
	 * @param array<string, mixed> $automation Automation row.
	 * @param array<string, mixed> $run        Run row.
	 * @return array<string, mixed>
	 */
	private function render_context( array $contact, array $automation, array $run ): array {
		$context = array_merge(
			Smartcodes::contact_values( $contact ),
			array(
				'site_name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'site_url'  => home_url( '/' ),
				'custom_fields' => ( new CustomFieldValues() )->for_contact( (int) $contact['id'] ),
			)
		);

		$order = $this->order_context( $automation, $run );

		if ( array() !== $order ) {
			$context['order']      = $order;
			$context['order_id']   = (string) ( $order['id'] ?? '' );
			$context['order_total'] = (string) ( $order['total'] ?? '' );
		}

		$coupon = $this->coupon_context( $run );

		if ( array() !== $coupon ) {
			$context['coupon'] = $coupon;
		}

		return $context;
	}

	/**
	 * Current order for an order-triggered run.
	 *
	 * Only the run's own source reference is used. A missing order never falls
	 * back to the contact's latest order.
	 *
	 * @param array<string, mixed> $automation Automation row.
	 * @param array<string, mixed> $run        Run row.
	 * @return array<string, mixed>
	 */
	private function order_context( array $automation, array $run ): array {
		$trigger = (string) ( $automation['trigger_key'] ?? '' );
		$source  = (string) ( $run['source_ref'] ?? '' );
		$order_triggers = array(
			TriggerRegistry::ORDER_COMPLETED,
			TriggerRegistry::ORDER_REFUNDED,
			TriggerRegistry::ORDER_CANCELLED,
			TriggerRegistry::ORDER_STATUS_CHANGED,
		);

		if ( ! in_array( $trigger, $order_triggers, true ) && ! preg_match( '/^(?:order|refund):/', $source ) ) {
			return array();
		}

		if ( ! preg_match( '/^(?:order|refund):(\d+)/', $source, $match ) || ! function_exists( 'wc_get_order' ) ) {
			return array();
		}

		$order = wc_get_order( (int) $match[1] );

		return $order instanceof \WC_Order ? Smartcodes::order_snapshot( $order ) : array();
	}

	/**
	 * Coupon created earlier in this run.
	 *
	 * @param array<string, mixed> $run Run row.
	 * @return array<string, mixed>
	 */
	private function coupon_context( array $run ): array {
		$payload = ( new RunRepository() )->action_payload( (int) $run['id'], ActionRegistry::CREATE_COUPON );

		if ( ! $payload || empty( $payload['coupon_code'] ) ) {
			return array();
		}

		return array(
			'code'       => (string) $payload['coupon_code'],
			'expires_at' => (string) ( $payload['expires_at'] ?? '' ),
		);
	}

	/**
	 * Send one user-mapped HTTP request without a second delivery engine.
	 *
	 * @param array<string, mixed> $config     Normalized action config.
	 * @param array<string, mixed> $contact    Contact row.
	 * @param array<string, mixed> $automation Automation row.
	 * @param array<string, mixed> $run        Run row.
	 * @param array<string, mixed> $step       Step row.
	 * @return array{status: string, payload: array<string, mixed>}|WP_Error
	 */
	private function send_webhook( array $config, array $contact, array $automation, array $run, array $step ) {
		$url = UrlGuard::validate( (string) ( $config['url'] ?? '' ) );

		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$context = $this->render_context( $contact, $automation, $run );
		$payload = array();

		foreach ( (array) ( $config['payload'] ?? array() ) as $key => $value ) {
			$payload[ (string) $key ] = Smartcodes::replace( (string) $value, $context, false );
		}

		$headers = array();

		foreach ( (array) ( $config['headers'] ?? array() ) as $key => $value ) {
			$headers[ (string) $key ] = Smartcodes::replace( (string) $value, $context, false );
		}

		$headers['X-NOWCRM-Idempotency-Key'] = sprintf( 'automation:%d:run:%d:step:%d', (int) $automation['id'], (int) $run['id'], (int) $step['id'] );

		$method = (string) ( $config['method'] ?? 'POST' );
		$format = (string) ( $config['format'] ?? 'json' );
		$body   = null;

		if ( 'GET' === $method ) {
			$url = add_query_arg( $payload, $url );
		} elseif ( 'form' === $format ) {
			$headers['Content-Type'] = 'application/x-www-form-urlencoded; charset=utf-8';
			$body = http_build_query( $payload, '', '&', PHP_QUERY_RFC3986 );
		} else {
			$headers['Content-Type'] = 'application/json; charset=utf-8';
			$body = wp_json_encode( $payload );

			if ( ! is_string( $body ) ) {
				return new WP_Error( 'nowcrm_automation_webhook_payload', __( 'HTTP 資料無法編碼。', 'now-mailer' ) );
			}
		}

		$response = wp_safe_remote_request(
			$url,
			array(
				'method'      => $method,
				'timeout'     => 5,
				'redirection' => 0,
				'sslverify'   => true,
				'blocking'    => true,
				'headers'     => $headers,
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'nowcrm_automation_webhook_unknown',
				sprintf(
					/* translators: %s: transport error. */
					__( 'HTTP 請求結果不明：%s', 'now-mailer' ),
					$response->get_error_message()
				),
				array( 'outcome' => 'unknown' )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code < 200 || $code >= 300 ) {
			// A non-2xx response proves the request reached a server, not that
			// the remote side skipped the side effect. Treat it like a lost
			// response so the run cannot blindly replay the request.
			return new WP_Error(
				'nowcrm_automation_webhook_failed',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'HTTP 請求失敗（%d）。', 'now-mailer' ),
					$code
				),
				array( 'outcome' => 'unknown', 'status' => $code )
			);
		}

		return array(
			'status'  => 'completed',
			'payload' => array(
				'operation'   => ActionRegistry::OUTGOING_WEBHOOK,
				'status_code' => $code,
				'url'         => self::redacted_url( $url ),
			),
		);
	}

	/**
	 * Store only scheme, host, port and path for an outgoing request.
	 *
	 * Query strings can contain mapped contact data (email, name, order data),
	 * so they must not become part of the durable run payload.
	 */
	private static function redacted_url( string $url ): string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$safe = ( isset( $parts['scheme'] ) ? (string) $parts['scheme'] : 'https' ) . '://' . (string) $parts['host'];

		if ( ! empty( $parts['port'] ) ) {
			$safe .= ':' . (int) $parts['port'];
		}

		$safe .= (string) ( $parts['path'] ?? '' );

		return $safe;
	}

	/**
	 * Create or reuse one coupon keyed by run and step.
	 *
	 * @param array<string, mixed> $config     Normalized action config.
	 * @param array<string, mixed> $contact    Contact row.
	 * @param array<string, mixed> $automation Automation row.
	 * @param array<string, mixed> $run        Run row.
	 * @param array<string, mixed> $step       Step row.
	 * @return array{status: string, payload: array<string, mixed>}|WP_Error
	 */
	private function create_coupon( array $config, array $contact, array $automation, array $run, array $step ) {
		if ( ! class_exists( '\WC_Coupon' ) || ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
			return new WP_Error( 'nowcrm_automation_woocommerce', __( 'WooCommerce 未啟用，無法建立優惠券。', 'now-mailer' ) );
		}

		$code = sprintf(
			'%s-%d-%d',
			(string) ( $config['prefix'] ?? 'NOW' ),
			(int) $run['id'],
			(int) $step['id']
		);
		$code = (string) apply_filters( 'nowcrm_automation_coupon_code', $code, $automation, $run, $step );

		$existing_id = (int) wc_get_coupon_id_by_code( $code );

		if ( $existing_id > 0 ) {
			$existing = new \WC_Coupon( $existing_id );
			$run_meta = (int) $existing->get_meta( '_nowcrm_automation_run' );
			$step_meta = (int) $existing->get_meta( '_nowcrm_automation_step' );

			if ( $run_meta !== (int) $run['id'] || $step_meta !== (int) $step['id'] ) {
				return new WP_Error( 'nowcrm_automation_coupon_exists', __( '優惠券代碼已存在，且不是這個步驟建立的。', 'now-mailer' ) );
			}

			return array(
				'status'  => 'completed',
				'payload' => array(
					'operation'    => ActionRegistry::CREATE_COUPON,
					'coupon_id'    => $existing_id,
					'coupon_code'  => $code,
					'expires_at'   => $existing->get_date_expires() ? $existing->get_date_expires()->date_i18n( 'Y-m-d' ) : '',
					'deduplicated' => true,
				),
			);
		}

		try {
			$coupon = new \WC_Coupon();
			$coupon->set_code( $code );
			$coupon->set_discount_type( (string) ( $config['discount_type'] ?? 'percent' ) );
			$coupon->set_amount( (float) ( $config['amount'] ?? 0 ) );
			$coupon->set_usage_limit( (int) ( $config['usage_limit'] ?? 0 ) );

			if ( ! empty( $config['restrict_email'] ) ) {
				$coupon->set_email_restrictions( array( (string) $contact['email'] ) );
			}

			if ( ! empty( $config['product_ids'] ) ) {
				$coupon->set_product_ids( array_map( 'intval', (array) $config['product_ids'] ) );
			}

			if ( ! empty( $config['category_ids'] ) ) {
				$coupon->set_product_categories( array_map( 'intval', (array) $config['category_ids'] ) );
			}

			$expires_at = '';

			if ( (int) ( $config['expiry_days'] ?? 0 ) > 0 ) {
				$timestamp = time() + (int) ( $config['expiry_days'] ?? 0 ) * DAY_IN_SECONDS;
				$coupon->set_date_expires( $timestamp );
				$expires_at = gmdate( 'Y-m-d', $timestamp );
			}

			$coupon->update_meta_data( '_nowcrm_automation_id', (int) $automation['id'] );
			$coupon->update_meta_data( '_nowcrm_automation_run', (int) $run['id'] );
			$coupon->update_meta_data( '_nowcrm_automation_step', (int) $step['id'] );
			$coupon->save();
		} catch ( \Throwable $error ) {
			return new WP_Error( 'nowcrm_automation_coupon_failed', $error->getMessage() );
		}

		return array(
			'status'  => 'completed',
			'payload' => array(
				'operation'   => ActionRegistry::CREATE_COUPON,
				'coupon_id'   => (int) $coupon->get_id(),
				'coupon_code' => $code,
				'expires_at'  => $expires_at,
			),
		);
	}

	/**
	 * Add one private note to the run's actual order.
	 *
	 * @param array<string, mixed> $config     Normalized action config.
	 * @param array<string, mixed> $contact    Contact row.
	 * @param array<string, mixed> $automation Automation row.
	 * @param array<string, mixed> $run        Run row.
	 * @param array<string, mixed> $step       Step row.
	 * @return array{status: string, payload: array<string, mixed>}|WP_Error
	 */
	private function add_order_note( array $config, array $contact, array $automation, array $run, array $step ) {
		$order = $this->order_context( $automation, $run );

		if ( array() === $order || ! function_exists( 'wc_get_order' ) ) {
			return array(
				'status'  => 'skipped',
				'payload' => array( 'reason' => 'order_context_missing' ),
			);
		}

		$live = wc_get_order( (int) $order['id'] );

		if ( ! $live instanceof \WC_Order ) {
			return array(
				'status'  => 'skipped',
				'payload' => array( 'reason' => 'order_context_missing' ),
			);
		}

		$context = $this->render_context( $contact, $automation, $run );
		$note    = Smartcodes::replace( (string) ( $config['note'] ?? '' ), $context, false );
		$marker  = sprintf( '[nowcrm automation:%d run:%d step:%d]', (int) $automation['id'], (int) $run['id'], (int) $step['id'] );

		$notes = function_exists( 'wc_get_order_notes' )
			? wc_get_order_notes( array( 'order_id' => $live->get_id() ) )
			: ( method_exists( $live, 'get_customer_order_notes' ) ? $live->get_customer_order_notes() : array() );

		foreach ( $notes as $existing ) {
			if ( is_object( $existing ) && str_contains( (string) ( $existing->content ?? '' ), $marker ) ) {
				return array(
					'status'  => 'completed',
					'payload' => array(
						'operation'    => ActionRegistry::ADD_ORDER_NOTE,
						'order_id'     => (int) $live->get_id(),
						'note_id'      => (int) ( $existing->id ?? 0 ),
						'deduplicated' => true,
					),
				);
			}
		}

		$note_id = $live->add_order_note( $marker . ' ' . $note, false, false );

		if ( ! $note_id ) {
			return new WP_Error( 'nowcrm_automation_order_note_failed', __( '無法新增訂單備註。', 'now-mailer' ) );
		}

		return array(
			'status'  => 'completed',
			'payload' => array(
				'operation' => ActionRegistry::ADD_ORDER_NOTE,
				'order_id'  => (int) $live->get_id(),
				'note_id'   => (int) $note_id,
			),
		);
	}

}
