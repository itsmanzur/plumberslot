<?php
/**
 * /plumberslot/v1/bookings/{id}/quotes and /plumberslot/v1/quotes/{id}/*
 *
 * On-site digital quotes (estimate-to-job line items, customer approval, and
 * payment).
 *
 * @package PlumberSlot
 */

declare( strict_types = 1 );

namespace PlumberSlot\Rest;

use PlumberSlot\Database\Repository\BookingRepository;
use PlumberSlot\Database\Repository\QuoteRepository;
use PlumberSlot\Domain\PaymentService;
use PlumberSlot\Support\AuditLog;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class QuotesController extends AbstractController {

	public function __construct(
		Guard $guard,
		private readonly QuoteRepository $quotes,
		private readonly BookingRepository $bookings,
		private readonly PaymentService $payments
	) {
		parent::__construct( $guard );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/bookings/(?P<id>\d+)/quotes',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index_for_booking' ),
					'permission_callback' => array( $this, 'can_touch_booking' ),
					'args'                => array( 'id' => array( 'sanitize_callback' => 'absint' ) ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_manage_booking_quotes' ),
					'args'                => array(
						'id'    => array( 'sanitize_callback' => 'absint' ),
						'title' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'items' => array(
							'required' => true,
							'type'     => 'array',
						),
						'notes' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/quotes/(?P<id>\d+)/approve',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'approve' ),
				'permission_callback' => array( $this, 'can_decide_quote' ),
				'args'                => array( 'id' => array( 'sanitize_callback' => 'absint' ) ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/quotes/(?P<id>\d+)/decline',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'decline' ),
				'permission_callback' => array( $this, 'can_decide_quote' ),
				'args'                => array( 'id' => array( 'sanitize_callback' => 'absint' ) ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/quotes/(?P<id>\d+)/pay',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'pay' ),
				'permission_callback' => array( $this, 'can_decide_quote' ),
				'args'                => array(
					'id'          => array( 'sanitize_callback' => 'absint' ),
					'gateway'     => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'success_url' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'esc_url_raw',
					),
					'cancel_url'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'esc_url_raw',
					),
				),
			)
		);
	}

	public function can_touch_booking( WP_REST_Request $request ): bool|WP_Error {
		$auth = $this->require_login();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		$nonce = $this->verify_nonce( $request );
		if ( is_wp_error( $nonce ) ) {
			return $nonce;
		}
		$booking = $this->bookings->find( (int) $request['id'] );

		return ( $booking && $this->guard->may_touch_booking( $booking ) ) ? true : $this->guard->deny();
	}

	public function can_manage_booking_quotes( WP_REST_Request $request ): bool|WP_Error {
		$auth = $this->can_touch_booking( $request );
		if ( true !== $auth ) {
			return $auth;
		}
		$booking = $this->bookings->find( (int) $request['id'] );
		if ( ! $booking ) {
			return $this->guard->deny();
		}

		return ( $this->guard->is_site_manager() || $this->guard->owns_technician( (int) $booking->technician_id ) )
			? true
			: $this->guard->deny();
	}

	public function can_decide_quote( WP_REST_Request $request ): bool|WP_Error {
		$auth = $this->require_login();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		$nonce = $this->verify_nonce( $request );
		if ( is_wp_error( $nonce ) ) {
			return $nonce;
		}
		$quote = $this->quotes->find( (int) $request['id'] );
		if ( ! $quote ) {
			return $this->guard->deny();
		}

		return ( $this->guard->is_site_manager() || (int) $quote->customer_id === get_current_user_id() )
			? true
			: $this->guard->deny();
	}

	public function index_for_booking( WP_REST_Request $request ): WP_REST_Response {
		$rows = $this->quotes->find_for_booking( (int) $request['id'] );

		return $this->ok(
			array(
				'quotes' => array_map( array( $this, 'present' ), $rows ),
			)
		);
	}

	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$booking = $this->bookings->find( (int) $request['id'] );
		if ( ! $booking ) {
			return $this->guard->deny();
		}

		$raw_items = (array) $request['items'];
		$items     = array();
		$total     = 0;

		foreach ( $raw_items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$desc = sanitize_text_field( (string) ( $item['description'] ?? '' ) );
			$qty  = max( 1, (int) ( $item['qty'] ?? 1 ) );
			$unit = max( 0, (int) ( $item['unit_price_minor'] ?? 0 ) );

			if ( '' === $desc ) {
				continue;
			}

			$items[] = array(
				'description'      => $desc,
				'qty'              => $qty,
				'unit_price_minor' => $unit,
			);
			$total  += $qty * $unit;
		}

		if ( empty( $items ) || $total <= 0 ) {
			return new WP_Error(
				'plumberslot_invalid_quote',
				__( 'Add at least one line item with a positive price.', 'plumberslot' ),
				array( 'status' => 422 )
			);
		}

		$id = $this->quotes->create(
			array(
				'booking_id'    => (int) $booking->id,
				'technician_id' => (int) $booking->technician_id,
				'customer_id'   => (int) $booking->customer_id,
				'title'         => (string) $request['title'],
				'items'         => $items,
				'total_minor'   => $total,
				'currency'      => (string) ( $booking->currency ?? 'USD' ),
				'status'        => 'sent',
				'token'         => bin2hex( random_bytes( 32 ) ),
				'notes'         => $request['notes'] ? (string) $request['notes'] : null,
			)
		);

		AuditLog::record( 'quote.created', 'quote', $id, array( 'booking_id' => (int) $booking->id, 'total_minor' => $total ) );

		$row = $this->quotes->find( $id );

		return $this->ok( $row ? $this->present( $row ) : array( 'id' => $id ), 201 );
	}

	public function approve( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$quote = $this->quotes->find( (int) $request['id'] );
		if ( ! $quote ) {
			return $this->guard->deny();
		}
		if ( 'approved' === (string) $quote->status ) {
			return $this->ok( $this->present( $quote ) );
		}
		if ( 'sent' !== (string) $quote->status ) {
			return new WP_Error( 'plumberslot_invalid_transition', __( 'Only a sent quote can be approved.', 'plumberslot' ), array( 'status' => 409 ) );
		}

		$this->quotes->update_status( (int) $quote->id, 'approved' );
		AuditLog::record( 'quote.approved', 'quote', (int) $quote->id );

		$updated = $this->quotes->find( (int) $quote->id );

		return $this->ok( $updated ? $this->present( $updated ) : array( 'status' => 'approved' ) );
	}

	public function decline( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$quote = $this->quotes->find( (int) $request['id'] );
		if ( ! $quote ) {
			return $this->guard->deny();
		}
		if ( 'declined' === (string) $quote->status ) {
			return $this->ok( $this->present( $quote ) );
		}
		if ( 'sent' !== (string) $quote->status ) {
			return new WP_Error( 'plumberslot_invalid_transition', __( 'Only a sent quote can be declined.', 'plumberslot' ), array( 'status' => 409 ) );
		}

		$this->quotes->update_status( (int) $quote->id, 'declined' );
		AuditLog::record( 'quote.declined', 'quote', (int) $quote->id );

		$updated = $this->quotes->find( (int) $quote->id );

		return $this->ok( $updated ? $this->present( $updated ) : array( 'status' => 'declined' ) );
	}

	public function pay( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->payments->start_quote(
			(int) $request['id'],
			(string) $request['gateway'],
			(string) $request['success_url'],
			(string) $request['cancel_url']
		);

		return is_wp_error( $result ) ? $result : $this->ok( $result );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function present( object $quote ): array {
		$items = json_decode( (string) $quote->items, true );

		return array(
			'id'            => (int) $quote->id,
			'booking_id'    => (int) $quote->booking_id,
			'technician_id' => (int) $quote->technician_id,
			'customer_id'   => (int) $quote->customer_id,
			'title'         => (string) $quote->title,
			'items'         => is_array( $items ) ? $items : array(),
			'total_minor'   => (int) $quote->total_minor,
			'currency'      => (string) $quote->currency,
			'status'        => (string) $quote->status,
			'notes'         => $quote->notes ? (string) $quote->notes : '',
			'approved_at'   => $quote->approved_at ? (string) $quote->approved_at : null,
			'created_at'    => (string) $quote->created_at,
		);
	}
}
