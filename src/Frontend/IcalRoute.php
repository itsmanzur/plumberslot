<?php
/**
 * /plumberslot/ical — read-only RFC 5545 iCalendar feed per technician.
 *
 * Allows technicians to subscribe to their confirmed PlumberSlot schedule in
 * Google Calendar, Apple Calendar, or Outlook using a secret per-technician
 * token.
 *
 * @package PlumberSlot
 */

declare( strict_types = 1 );

namespace PlumberSlot\Frontend;

use PlumberSlot\Database\Repository\BookingRepository;
use PlumberSlot\Database\Repository\ServiceRepository;
use PlumberSlot\Database\Repository\TechnicianRepository;
use PlumberSlot\Support\RateLimiter;
use PlumberSlot\Support\Time;

defined( 'ABSPATH' ) || exit;

final class IcalRoute {

	public function __construct(
		private readonly TechnicianRepository $technicians,
		private readonly BookingRepository $bookings,
		private readonly ServiceRepository $services
	) {}

	public function register(): void {
		add_action( 'init', array( $this, 'add_rewrite' ) );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_action( 'template_redirect', array( $this, 'handle' ) );
	}

	public function add_rewrite(): void {
		add_rewrite_rule( '^plumberslot/ical/?$', 'index.php?plumberslot_ical=1', 'top' );
	}

	/**
	 * @param list<string> $vars Public query variables.
	 * @return list<string>
	 */
	public function query_vars( array $vars ): array {
		$vars[] = 'plumberslot_ical';

		return $vars;
	}

	public function handle(): void {
		if ( ! get_query_var( 'plumberslot_ical' ) ) {
			return;
		}

		if ( ! RateLimiter::allow( 'ical_feed', 60 ) ) {
			status_header( 429 );
			exit;
		}

		$tech_id = isset( $_GET['tech'] ) ? absint( wp_unslash( $_GET['tech'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token   = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		/** @var object{id:int,display_name:string,ical_token:?string}|null $technician */
		$technician = $tech_id > 0 ? $this->technicians->find( $tech_id ) : null;

		if ( ! $technician
			|| '' === $token
			|| empty( $technician->ical_token )
			|| ! hash_equals( (string) $technician->ical_token, $token ) ) {
			status_header( 404 );
			exit;
		}

		$from = gmdate( 'Y-m-d H:i:s', time() - ( 7 * DAY_IN_SECONDS ) );
		$to   = gmdate( 'Y-m-d H:i:s', time() + ( 90 * DAY_IN_SECONDS ) );
		$rows = $this->bookings->find_in_range( $tech_id, $from, $to );

		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = is_string( $host ) && '' !== $host ? $host : 'plumberslot.local';

		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//PlumberSlot//Schedule//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . $this->escape_ical( (string) $technician->display_name . ' — PlumberSlot' ),
		);

		foreach ( $rows as $row ) {
			if ( ! in_array( (string) $row->status, array( 'confirmed', 'completed' ), true ) ) {
				continue;
			}

			$service  = ! empty( $row->service_id ) ? $this->services->find( (int) $row->service_id ) : null;
			$customer = get_userdata( (int) $row->customer_id );
			$summary  = ( $service ? (string) $service->name : __( 'Service Call', 'plumberslot' ) )
				. ' — ' . ( $customer ? $customer->display_name : __( 'Customer', 'plumberslot' ) );

			$full_row = $this->bookings->find( (int) $row->id );
			$location = '';
			if ( $full_row && ! empty( $full_row->address_line1 ) ) {
				$location = trim(
					implode(
						', ',
						array_filter(
							array(
								(string) ( $full_row->address_line1 ?? '' ),
								(string) ( $full_row->address_city ?? '' ),
								(string) ( $full_row->address_state ?? '' ),
								(string) ( $full_row->address_zip ?? '' ),
							)
						)
					)
				);
			}

			$dt_start = Time::from_sql( (string) $row->start_utc )->format( 'Ymd\THis\Z' );
			$dt_end   = Time::from_sql( (string) $row->end_utc )->format( 'Ymd\THis\Z' );
			$dt_stamp = gmdate( 'Ymd\THis\Z' );

			$lines[] = 'BEGIN:VEVENT';
			$lines[] = 'UID:plumberslot-' . (int) $row->id . '@' . $host;
			$lines[] = 'DTSTAMP:' . $dt_stamp;
			$lines[] = 'DTSTART:' . $dt_start;
			$lines[] = 'DTEND:' . $dt_end;
			$lines[] = 'SUMMARY:' . $this->escape_ical( $summary );
			if ( '' !== $location ) {
				$lines[] = 'LOCATION:' . $this->escape_ical( $location );
			}
			if ( $full_row && ! empty( $full_row->notes ) ) {
				$lines[] = 'DESCRIPTION:' . $this->escape_ical( (string) $full_row->notes );
			}
			$lines[] = 'STATUS:' . ( 'confirmed' === (string) $row->status ? 'CONFIRMED' : 'COMPLETED' );
			$lines[] = 'END:VEVENT';
		}

		$lines[] = 'END:VCALENDAR';

		status_header( 200 );
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="plumberslot-' . $tech_id . '.ics"' );
		nocache_headers();
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RFC 5545 text/calendar output.
		echo implode( "\r\n", $lines ) . "\r\n";
		exit;
	}

	private function escape_ical( string $text ): string {
		$text = str_replace( array( '\\', ';', ',', "\r\n", "\n", "\r" ), array( '\\\\', '\;', '\,', '\n', '\n', '' ), $text );

		return $text;
	}
}
