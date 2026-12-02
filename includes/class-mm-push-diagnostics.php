<?php
/**
 * Aggregate, non-sensitive push diagnostics for the Mediamack mobile companion plugin.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Push_Diagnostics {

	const OPTION    = 'mediamack_mobile_push_diagnostics';
	const MAX_CODES = 60;

	/**
	 * Returns the default aggregate shape.
	 *
	 * @return array
	 */
	private static function defaults() {
		return array(
			'events'       => array(),
			'expo'         => array(
				'batchesAttempted' => 0,
				'batchesAccepted'  => 0,
				'batchesRejected'  => 0,
				'messagesAccepted' => 0,
				'messagesRejected' => 0,
				'ticketsWithReceiptId' => 0,
				'ticketsMissingReceiptId' => 0,
				'receiptSchedulesAttempted' => 0,
				'receiptSchedulesFailed' => 0,
				'invalidTokensRemoved' => 0,
			),
			'relay'        => array(
				'attempts'           => 0,
				'accepted'           => 0,
				'rejected'           => 0,
				'broadcastAccepted' => 0,
			),
			'receipts'     => array(
				'batchesAttempted' => 0,
				'handedOff'        => 0,
				'rejected'         => 0,
				'pending'          => 0,
				'invalidTokensRemoved' => 0,
			),
			'pushCodes'    => array(),
			'lastExpo'     => array(
				'status' => 0,
				'code'   => '',
			),
			'lastReceipt'  => array(
				'status' => 0,
				'code'   => '',
			),
			'updatedAt'    => '',
		);
	}

	/**
	 * Reads aggregate counters.
	 *
	 * @return array
	 */
	public static function read() {
		$defaults = self::defaults();
		$stored   = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return $defaults;
		}

		foreach ( array( 'events', 'pushCodes' ) as $group ) {
			$defaults[ $group ] = array();
			if ( isset( $stored[ $group ] ) && is_array( $stored[ $group ] ) ) {
				foreach ( $stored[ $group ] as $key => $value ) {
					$key = self::clean_key( $key );
					if ( '' !== $key ) {
						$defaults[ $group ][ $key ] = absint( $value );
					}
				}
			}
			arsort( $defaults[ $group ] );
			$defaults[ $group ] = array_slice( $defaults[ $group ], 0, self::MAX_CODES, true );
		}

		foreach ( array( 'expo', 'relay', 'receipts' ) as $group ) {
			if ( ! isset( $stored[ $group ] ) || ! is_array( $stored[ $group ] ) ) {
				continue;
			}
			foreach ( $defaults[ $group ] as $key => $ignored ) {
				if ( array_key_exists( $key, $stored[ $group ] ) ) {
					$defaults[ $group ][ $key ] = absint( $stored[ $group ][ $key ] );
				}
			}
		}

		if ( isset( $stored['lastExpo'] ) && is_array( $stored['lastExpo'] ) ) {
			$defaults['lastExpo']['status'] = absint( $stored['lastExpo']['status'] ?? 0 );
			$defaults['lastExpo']['code']   = self::clean_key( $stored['lastExpo']['code'] ?? '' );
		}
		if ( isset( $stored['lastReceipt'] ) && is_array( $stored['lastReceipt'] ) ) {
			$defaults['lastReceipt']['status'] = absint( $stored['lastReceipt']['status'] ?? 0 );
			$defaults['lastReceipt']['code']   = self::clean_key( $stored['lastReceipt']['code'] ?? '' );
		}
		$defaults['updatedAt'] = substr( (string) ( $stored['updatedAt'] ?? '' ), 0, 32 );

		return $defaults;
	}

	/**
	 * Persists aggregate counters.
	 *
	 * @param array $data Counters.
	 * @return void
	 */
	private static function write( $data ) {
		$data['updatedAt'] = gmdate( 'c' );
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Increments a named event counter.
	 *
	 * @param string $event Event name.
	 * @return void
	 */
	public static function record_event( $event ) {
		$event = self::clean_key( $event );
		if ( '' === $event ) {
			return;
		}
		$data = self::read();
		$data['events'][ $event ] = absint( $data['events'][ $event ] ?? 0 ) + 1;
		self::write( $data );
	}

	/**
	 * Records Expo batch and message outcomes without storing tokens or payloads.
	 *
	 * @param int $accepted Batches accepted.
	 * @param int $rejected Batches rejected.
	 * @param int $messages_accepted Accepted messages.
	 * @param int $messages_rejected Rejected messages.
	 * @param int $invalid_removed Invalid tokens removed.
	 * @param string $error_code Short error code.
	 * @return void
	 */
	public static function record_expo_result( $accepted, $rejected, $messages_accepted, $messages_rejected, $invalid_removed, $error_code, $tickets_with_receipt_id = 0, $tickets_missing_receipt_id = 0, $receipt_schedules_attempted = 0, $receipt_schedules_failed = 0 ) {
		$data            = self::read();
		$data['expo']['batchesAttempted'] += 1;
		$data['expo']['batchesAccepted']  += max( 0, absint( $accepted ) );
		$data['expo']['batchesRejected']  += max( 0, absint( $rejected ) );
		$data['expo']['messagesAccepted'] += max( 0, absint( $messages_accepted ) );
		$data['expo']['messagesRejected'] += max( 0, absint( $messages_rejected ) );
		$data['expo']['ticketsWithReceiptId'] += max( 0, absint( $tickets_with_receipt_id ) );
		$data['expo']['ticketsMissingReceiptId'] += max( 0, absint( $tickets_missing_receipt_id ) );
		$data['expo']['receiptSchedulesAttempted'] += max( 0, absint( $receipt_schedules_attempted ) );
		$data['expo']['receiptSchedulesFailed'] += max( 0, absint( $receipt_schedules_failed ) );
		$data['expo']['invalidTokensRemoved'] += max( 0, absint( $invalid_removed ) );
		if ( '' !== $error_code ) {
			$key             = 'expo_' . $error_code;
			$data['pushCodes'][ $key ] = absint( $data['pushCodes'][ $key ] ?? 0 ) + 1;
		}
		$data['lastExpo']['status'] = (int) ( $accepted > 0 ? 200 : 502 );
		$data['lastExpo']['code']   = self::clean_key( $error_code );
		self::write( $data );
	}

	/**
	 * Records Expo receipt outcomes without storing receipt IDs or device tokens.
	 *
	 * @param int    $status HTTP status from Expo.
	 * @param int    $handed_off Successful handoffs to FCM/APNs.
	 * @param int    $rejected Receipt errors.
	 * @param int    $pending Receipts not ready yet.
	 * @param int    $invalid_removed Invalid device tokens removed.
	 * @param string $error_code Short Expo error code.
	 * @return void
	 */
	public static function record_receipt_result( $status, $handed_off, $rejected, $pending, $invalid_removed, $error_code ) {
		$data = self::read();
		++$data['receipts']['batchesAttempted'];
		$data['receipts']['handedOff'] += max( 0, absint( $handed_off ) );
		$data['receipts']['rejected'] += max( 0, absint( $rejected ) );
		$data['receipts']['pending'] += max( 0, absint( $pending ) );
		$data['receipts']['invalidTokensRemoved'] += max( 0, absint( $invalid_removed ) );
		if ( '' !== $error_code ) {
			$key = 'expo_receipt_' . self::clean_key( $error_code );
			$data['pushCodes'][ $key ] = absint( $data['pushCodes'][ $key ] ?? 0 ) + 1;
		}
		$data['lastReceipt'] = array(
			'status' => absint( $status ),
			'code'   => self::clean_key( $error_code ),
		);
		self::write( $data );
	}

	/**
	 * Records the outcome of one signed relay POST.
	 *
	 * @param int    $status HTTP status.
	 * @param string $code Short error code.
	 * @param bool   $accepted Whether delivery was accepted.
	 * @param bool   $broadcast Whether this was a broadcast push.
	 * @return void
	 */
	public static function record_relay_result( $status, $code, $accepted, $broadcast = false ) {
		$data             = self::read();
		$data['relay']['attempts'] += 1;
		if ( $accepted ) {
			++$data['relay']['accepted'];
			if ( $broadcast ) {
				++$data['relay']['broadcastAccepted'];
			}
		} else {
			++$data['relay']['rejected'];
		}
		if ( ! $accepted && '' !== $code ) {
			$key             = 'relay_' . $code;
			$data['pushCodes'][ $key ] = absint( $data['pushCodes'][ $key ] ?? 0 ) + 1;
		}
		self::write( $data );
	}

	/**
	 * Returns the public aggregate summary.
	 *
	 * @return array
	 */
	public static function summary() {
		$data = self::read();
		$next_receipt_check = false;
		if ( function_exists( '_get_cron_array' ) ) {
			$cron = _get_cron_array();
			if ( is_array( $cron ) ) {
				foreach ( $cron as $timestamp => $hooks ) {
					if ( isset( $hooks['mm_process_push_receipts'] ) && ( false === $next_receipt_check || (int) $timestamp < $next_receipt_check ) ) {
						$next_receipt_check = (int) $timestamp;
					}
				}
			}
		}
		return array(
			'pluginVersion' => defined( 'MEDIAMACK_MOBILE_VERSION' ) ? MEDIAMACK_MOBILE_VERSION : '',
			'events' => $data['events'],
			'expo'   => $data['expo'],
			'receipts' => $data['receipts'],
			'receiptChecks' => array(
				'wpCronDisabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'nextScheduledAt' => $next_receipt_check ? gmdate( 'c', $next_receipt_check ) : '',
			),
			'relay'  => array(
				'attempts'           => $data['relay']['attempts'],
				'accepted'           => $data['relay']['accepted'],
				'rejected'           => $data['relay']['rejected'],
				'broadcastAccepted' => $data['relay']['broadcastAccepted'],
			),
			'lastExpo' => $data['lastExpo'],
			'lastReceipt' => $data['lastReceipt'],
		);
	}

	/**
	 * Cleans diagnostic keys without exposing identifiers or secrets.
	 *
	 * @param mixed $value Raw key.
	 * @return string
	 */
	private static function clean_key( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$key = strtolower( trim( (string) $value ) );
		$key = preg_replace( '/[^a-z0-9_.-]+/', '_', $key );
		$key = trim( (string) $key, '_-.' );
		return substr( $key, 0, 80 );
	}
}
