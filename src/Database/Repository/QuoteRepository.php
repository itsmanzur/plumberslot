<?php
/**
 * On-site digital quotes (estimate-to-job line items).
 *
 * @package PlumberSlot
 */

declare( strict_types = 1 );

namespace PlumberSlot\Database\Repository;

use PlumberSlot\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class QuoteRepository extends AbstractRepository {

	protected function table(): string {
		return Schema::table( Schema::QUOTES );
	}

	/**
	 * @return list<object>
	 */
	public function find_for_booking( int $booking_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from whitelist.
		return (array) $this->db->get_results(
			$this->db->prepare(
				'SELECT * FROM ' . $this->table() . ' WHERE booking_id = %d ORDER BY id DESC',
				$booking_id
			)
		);
	}

	/**
	 * @param array{booking_id:int,technician_id:int,customer_id:int,title:string,items:list<array{description:string,qty:int,unit_price_minor:int}>,total_minor:int,currency:string,status?:string,token:string,notes?:?string} $data Quote payload.
	 */
	public function create( array $data ): int {
		$now = $this->now();

		$this->db->insert(
			$this->table(),
			array(
				'booking_id'    => (int) $data['booking_id'],
				'technician_id' => (int) $data['technician_id'],
				'customer_id'   => (int) $data['customer_id'],
				'title'         => (string) $data['title'],
				'items'         => (string) wp_json_encode( $data['items'] ),
				'total_minor'   => (int) $data['total_minor'],
				'currency'      => strtoupper( (string) $data['currency'] ),
				'status'        => (string) ( $data['status'] ?? 'sent' ),
				'token'         => (string) $data['token'],
				'notes'         => $data['notes'] ?? null,
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);

		return (int) $this->db->insert_id;
	}

	public function update_status( int $id, string $status ): void {
		$fields = array(
			'status'     => $status,
			'updated_at' => $this->now(),
		);

		if ( 'approved' === $status ) {
			$fields['approved_at'] = $this->now();
		}

		$this->db->update( $this->table(), $fields, array( 'id' => $id ) );
	}
}
