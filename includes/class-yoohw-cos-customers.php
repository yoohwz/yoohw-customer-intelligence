<?php
defined( 'ABSPATH' ) || exit;

final class YoOhw_COS_Customers {

	public const SYNC_ORDER = 'oldest_first';
	public const ORDER_CUSTOMER_META_KEY = '_yoohw_cos_customer_id';
	public const RISK_SCORE_REFRESH_HOOK = 'yoohw_cos_refresh_risk_score_cache';
	public const ORDER_SYNC_RETRY_HOOK = 'yoohw_cos_retry_order_sync';
	private const RISK_SCORE_REFRESH_BATCH_SIZE = 250;
	private static $updating_orders = array();
	private static $persisting_order_links = array();

	public static function init(): void {
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'sync_from_order_id' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'sync_from_order_id' ), 20 );
		add_action( 'woocommerce_update_order', array( __CLASS__, 'sync_persisted_order_update' ), 20 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'sync_from_order_id' ), 20, 1 );
		add_action( 'woocommerce_refund_deleted', array( __CLASS__, 'sync_after_refund_deleted' ), 20, 2 );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'remove_deleted_order_contribution' ), 20, 2 );
		add_action( 'yoohw_cos_commerce_aggregate_error', array( __CLASS__, 'schedule_failed_order_sync' ), 10, 3 );
		add_action( self::ORDER_SYNC_RETRY_HOOK, array( __CLASS__, 'sync_from_order_id' ), 10, 1 );
		add_action( 'yoohw_cos_recalculate_activity_semantics', array( __CLASS__, 'process_activity_semantics_recalculation' ) );
		add_action( self::RISK_SCORE_REFRESH_HOOK, array( __CLASS__, 'process_risk_score_cache_refresh' ), 10, 1 );
		self::maybe_schedule_activity_semantics_recalculation();
		self::maybe_schedule_risk_score_cache_refresh();
	}

	/** Observe persisted CRUD updates in both WooCommerce stores; never consume the saving object. */
	public static function sync_persisted_order_update( int $order_id ): void {
		// HPOS may perform a full save between our link/epoch metadata writes.
		if ( isset( self::$persisting_order_links[ $order_id ] ) ) {
			return;
		}
		if ( isset( self::$updating_orders[ $order_id ] ) ) {
			// A nested save may contain new state. Coalesce it onto the existing bounded retry.
			self::schedule_failed_order_sync( new RuntimeException( 'Nested order update deferred.' ), $order_id, 0 );
			return;
		}
		self::$updating_orders[ $order_id ] = true;
		try {
			self::invalidate_order_object_cache( $order_id );
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() ) {
				self::sync_from_order( $order );
			}
		} catch ( Throwable $exception ) {
			self::schedule_failed_order_sync( $exception, $order_id, 0 );
		} finally {
			unset( self::$updating_orders[ $order_id ] );
		}
	}

	public static function sync_from_order_id( int $order_id ): int {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return 0;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order || ! $order instanceof WC_Order ) {
			// The existing retry hook also finishes cleanup after a contended delete.
			if ( false === $order ) {
				self::remove_deleted_order_contribution( $order_id, null );
			}
			return 0;
		}

		if ( $order instanceof WC_Order_Refund ) {
			return 0;
		}

		return self::sync_from_order( $order );
	}

	public static function sync_after_refund_deleted( int $refund_id, int $order_id ): int {
		unset( $refund_id );

		return self::sync_from_order_id( $order_id );
	}

	public static function remove_deleted_order_contribution( int $order_id, $order ): void {
		if ( $order instanceof WC_Order_Refund ) {
			return;
		}

		if ( ! YoOhw_COS_Reset_Guard::enter( false ) ) {
			self::schedule_failed_order_sync( new RuntimeException( 'Order deletion cleanup deferred by Reset boundary.' ), $order_id, 0 );
			return;
		}
		try {
			$customer_id = YoOhw_COS_Commerce_Aggregates::remove_order( $order_id );
			if ( $customer_id > 0 ) {
				self::mark_customer_data_updated();
			}
		} finally {
			YoOhw_COS_Reset_Guard::leave();
		}
	}

	public static function schedule_failed_order_sync( Throwable $exception, int $order_id, int $customer_id ): void {
		unset( $exception, $customer_id );

		$args = array( absint( $order_id ) );

		if ( $args[0] > 0 && ! wp_next_scheduled( self::ORDER_SYNC_RETRY_HOOK, $args ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::ORDER_SYNC_RETRY_HOOK, $args );
		}
	}

	public static function sync_from_order( WC_Order $order ): int {
		if ( ! YoOhw_COS_Reset_Guard::enter( false ) ) {
			self::schedule_failed_order_sync( new RuntimeException( 'Reset boundary busy or changed.' ), $order->get_id(), 0 );
			return 0;
		}
		try {
			return self::sync_from_order_guarded( $order );
		} finally {
			YoOhw_COS_Reset_Guard::leave();
		}
	}

	private static function sync_from_order_guarded( WC_Order $order ): int {
		$source_order = $order;
		$order_id = absint( $order->get_id() );
		self::invalidate_order_object_cache( $order_id );
		$canonical_order = $order_id > 0 ? wc_get_order( $order_id ) : false;

		if ( $canonical_order instanceof WC_Order && ! $canonical_order instanceof WC_Order_Refund ) {
			$order = $canonical_order;
		}

		$identity   = YoOhw_COS_Customer_Identity::from_order( $order );
		$wp_user_id = absint( $identity['wp_user_id'] );
		$email      = (string) $identity['email'];
		$phone      = (string) $identity['phone'];
		$suppressed = YoOhw_COS_Privacy_Erasure::is_suppressed( $identity );
		if ( null !== $suppressed && $suppressed ) {
			// Terminal skip: the source order remains, with no CRM target or retry.
			wp_clear_scheduled_hook( self::ORDER_SYNC_RETRY_HOOK, array( $order_id ) );
			return 0;
		}
		if ( null === $suppressed ) {
			self::schedule_failed_order_sync( new RuntimeException( 'Privacy suppression state unavailable.' ), $order_id, 0 );
			return 0;
		}

		$order_date = $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d H:i:s' ) : YoOhw_COS_DB::now();
		$resolution = YoOhw_COS_Customer_Identity::resolve( $identity );
		$customer_id = absint( $resolution['customer_id'] ?? 0 );
		$identity_lock = '';

		try {
			if ( $customer_id <= 0 && empty( $resolution['conflicts'] ) ) {
				$identity_lock = YoOhw_COS_Customer_Identity::acquire_creation_lock( $identity );

				if ( '' === $identity_lock ) {
					if ( $wp_user_id > 0 || '' !== $email || '' !== $phone ) {
						self::schedule_failed_order_sync( new RuntimeException( 'Customer identity creation is busy.' ), $order_id, 0 );
					}
					return 0;
				}

				$resolution  = YoOhw_COS_Customer_Identity::resolve( $identity );
				$customer_id = absint( $resolution['customer_id'] ?? 0 );

		}

			$existing     = $customer_id > 0 ? self::get_customer( $customer_id ) : array();
			$last_activity_date = self::get_last_activity_date_for_sync( $customer_id, $order_date );

			if ( $customer_id <= 0 && ! empty( $resolution['conflicts'] ) ) {
				self::record_identity_conflict( $resolution, $order_id );
				return 0;
			}

			$data = array(
				'first_name'          => sanitize_text_field( $order->get_billing_first_name() ),
				'last_name'           => sanitize_text_field( $order->get_billing_last_name() ),
				'display_name'        => trim( $order->get_formatted_billing_full_name() ),
				'last_activity_date'  => $last_activity_date,
				'updated_at'          => YoOhw_COS_DB::now(),
			);

			$data = array_merge( $data, self::get_identity_updates_for_sync( $existing, $identity, (string) ( $resolution['matched_by'] ?? '' ) ) );

			$data = apply_filters( 'yoohw_cos_customer_sync_data', $data, $order, $customer_id );
			$data = is_array( $data ) ? $data : array();

			$stored_suppression = $customer_id > 0 ? YoOhw_COS_Privacy_Erasure::is_suppressed( $existing ) : false;
			$next_suppression = YoOhw_COS_Privacy_Erasure::is_suppressed( array_merge( $existing, $data ) );
			if ( true === $stored_suppression || true === $next_suppression ) {
				wp_clear_scheduled_hook( self::ORDER_SYNC_RETRY_HOOK, array( $order_id ) );
				return 0; // Terminal: a phone or stale link must not adopt an erased identity.
			}
			if ( null === $stored_suppression || null === $next_suppression ) {
				self::schedule_failed_order_sync( new RuntimeException( 'Privacy suppression state unavailable.' ), $order_id, $customer_id );
				return 0;
			}
			if ( ! empty( $resolution['conflicts'] ) ) {
				self::record_identity_conflict( $resolution, $order_id );
			}
			if ( $customer_id > 0 ) {
				if ( ! self::update_customer( $customer_id, $data ) ) {
					self::schedule_failed_order_sync( new RuntimeException( 'Customer update failed.' ), $order_id, $customer_id );
					return 0;
				}
			} else {
				$customer_id = self::create_customer( $data );
			}

		} finally {
			YoOhw_COS_Customer_Identity::release_creation_lock( $identity_lock );
		}

		if ( $customer_id <= 0 ) {
			return 0;
		}

		$metrics = YoOhw_COS_Commerce_Aggregates::sync_order( $order, $customer_id );

		if ( empty( $metrics ) ) {
			return 0;
		}

		$affected_customer_ids = array_map( 'absint', (array) ( $metrics['_affected_customer_ids'] ?? array( $customer_id ) ) );
		unset( $metrics['_affected_customer_ids'] );

		$refresh_failed = false;
		foreach ( array_values( array_unique( array_filter( $affected_customer_ids ) ) ) as $affected_customer_id ) {
			if ( ! self::refresh_derived_intelligence( $affected_customer_id, $affected_customer_id === $customer_id ? $order : null ) ) {
				$refresh_failed = true;
			}
		}
		if ( $refresh_failed ) {
			YoOhw_COS_Intelligence::invalidate_monetary_decisions();
			self::schedule_failed_order_sync( new RuntimeException( 'Derived intelligence refresh failed.' ), $order_id, $customer_id );
		}

		if ( ! self::maybe_link_order_to_customer( $order, $customer_id ) ) {
			self::schedule_failed_order_sync( new RuntimeException( 'CRM link persistence failed.' ), $order_id, $customer_id );
			return 0;
		}

		if ( $source_order !== $order ) {
			$source_order->read_meta_data( true );
		}

		self::invalidate_order_object_cache( $order_id );

		if ( $customer_id ) {
			YoOhw_COS_Events::record( array(
				'event_key'    => YoOhw_COS_Events::make_event_key( 'woocommerce', 'order_synced', 'order', $order_id, $customer_id ),
				'customer_id'  => $customer_id,
				'wp_user_id'   => $wp_user_id,
				'event_type'   => 'order_synced',
				'event_source' => 'woocommerce',
				'severity'     => 'info',
				'object_type'  => 'order',
				'object_id'    => $order_id,
				'description'  => sprintf(
					/* translators: %s: order number */
					__( 'Order #%s synced to customer profile.', 'yoohw-customer-intelligence' ),
					$order->get_order_number()
				),
				'metadata'     => array(
					'order_status' => $order->get_status(),
					'order_total'  => $order->get_total(),
					'currency'     => $order->get_currency(),
				),
			) );
		}

		if ( $customer_id > 0 ) {
			self::mark_customer_data_updated();
		}

		return $customer_id;
	}

	private static function get_identity_updates_for_sync( array $existing, array $identity, string $matched_by ): array {
		$updates = array();
		$current_user_id = absint( $existing['wp_user_id'] ?? 0 );
		$current_email   = YoOhw_COS_Customer_Identity::normalize_email( (string) ( $existing['email'] ?? '' ) );
		$current_phone   = YoOhw_COS_Customer_Identity::normalize_phone( (string) ( $existing['phone'] ?? '' ) );

		$customer_id = absint( $existing['id'] ?? 0 );
		$incoming_user_id = absint( $identity['wp_user_id'] ?? 0 );
		$incoming_email   = (string) ( $identity['email'] ?? '' );
		$incoming_phone   = (string) ( $identity['phone'] ?? '' );

		if (
			$incoming_user_id > 0
			&& ( 0 === $current_user_id || $current_user_id === $incoming_user_id )
			&& YoOhw_COS_Customer_Identity::can_assign( 'wp_user_id', $incoming_user_id, $customer_id )
		) {
			$updates['wp_user_id'] = $incoming_user_id;
		} elseif ( empty( $existing ) ) {
			$updates['wp_user_id'] = null;
		}

		if (
			'' !== $incoming_email
			&& ( '' === $current_email || $current_email !== $incoming_email || 'email' === $matched_by )
			&& YoOhw_COS_Customer_Identity::can_assign( 'email', $incoming_email, $customer_id )
		) {
			$updates['email'] = $incoming_email;
		} elseif ( empty( $existing ) ) {
			$updates['email'] = null;
		}

		if (
			'' !== $incoming_phone
			&& ( '' === $current_phone || $current_phone !== $incoming_phone || 'phone' === $matched_by )
			&& YoOhw_COS_Customer_Identity::can_assign( 'phone', $incoming_phone, $customer_id )
		) {
			$updates['phone'] = $incoming_phone;
		} elseif ( empty( $existing ) ) {
			$updates['phone'] = null;
		}

		return $updates;
	}

	private static function record_identity_conflict( array $resolution, int $order_id ): void {
		$conflicts = array();

		foreach ( (array) ( $resolution['conflicts'] ?? array() ) as $kind => $ids ) {
			$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );

			if ( ! empty( $ids ) ) {
				$conflicts[ sanitize_key( (string) $kind ) ] = $ids;
			}
		}

		if ( empty( $conflicts ) ) {
			return;
		}

		ksort( $conflicts );
		$customer_id = absint( $resolution['customer_id'] ?? 0 );
		YoOhw_COS_Events::record(
			array(
				'event_key'    => YoOhw_COS_Events::make_event_key(
					'customer_os',
					'customer_identity_conflict',
					'order',
					absint( $order_id ),
					$customer_id,
					hash( 'sha256', wp_json_encode( $conflicts ) )
				),
				'customer_id'  => $customer_id ?: null,
				'event_type'   => 'customer_identity_conflict',
				'event_source' => 'customer_os',
				'severity'     => 'warning',
				'object_type'  => 'order',
				'object_id'    => absint( $order_id ),
				'description'  => __( 'Conflicting customer identities were detected while synchronizing an order.', 'yoohw-customer-intelligence' ),
				'metadata'     => array( 'conflicts' => $conflicts ),
			)
		);
	}

	/** Recalculate all persisted intelligence derived from customer commerce/activity. */
	public static function refresh_derived_intelligence( int $customer_id, ?WC_Order $order = null ): bool {
		if ( ! YoOhw_COS_Reset_Guard::enter() ) {
			return false;
		}
		try {
			return self::refresh_derived_intelligence_guarded( $customer_id, $order );
		} finally {
			YoOhw_COS_Reset_Guard::leave();
		}
	}

	private static function refresh_derived_intelligence_guarded( int $customer_id, ?WC_Order $order = null ): bool {
		global $wpdb;

		$customer_id = absint( $customer_id );
		$previous    = self::get_customer( $customer_id );

		if ( $customer_id <= 0 || empty( $previous ) ) {
			return false;
		}

		$order_activity = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				'SELECT MAX(order_date) FROM %i WHERE customer_id = %d',
				YoOhw_COS_DB::order_facts_table(),
				$customer_id
			)
		);
		$loyalty_activity = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				'SELECT MAX(created_at) FROM %i WHERE customer_id = %d AND event_source = %s',
				YoOhw_COS_DB::events_table(),
				$customer_id,
				'wc_loyalty'
			)
		);
		$last_activity = YoOhw_COS_DB::date_timestamp( (string) $loyalty_activity ) > YoOhw_COS_DB::date_timestamp( (string) $order_activity )
			? (string) $loyalty_activity
			: (string) $order_activity;
		$customer = array_merge( $previous, array( 'last_activity_date' => $last_activity ?: null ) );
		$customer = apply_filters( 'yoohw_cos_customer_recalculate_intelligence_data', $customer, $customer_id );
		$customer = apply_filters( 'yoohw_cos_customer_intelligence_data', $customer, $order, $customer_id, $customer );

		$data = array(
			'last_activity_date' => $last_activity ?: null,
			'intelligence_currency_ready' => 1,
			'intelligence_generation' => YoOhw_COS_Intelligence::get_scoring_generation(),
			'customer_status'    => YoOhw_COS_Intelligence::calculate_customer_status( $customer ),
			'lifecycle_stage'    => YoOhw_COS_Intelligence::calculate_lifecycle_stage( $customer ),
			'vip_status'         => YoOhw_COS_Intelligence::calculate_vip_status( $customer ),
			'trust_score'        => YoOhw_COS_Intelligence::calculate_trust_score( $customer ),
			'risk_score'         => YoOhw_COS_Intelligence::calculate_risk_score( $customer ),
			'loyalty_score'      => self::normalize_score( $customer['loyalty_score'] ?? 0 ),
			'loyalty_level'      => sanitize_key( (string) ( $customer['loyalty_level'] ?? '' ) ),
			'available_points'   => (int) ( $customer['available_points'] ?? 0 ),
			'earned_points'      => (int) ( $customer['earned_points'] ?? 0 ),
		);
		$updated = self::update_customer( $customer_id, $data );

		do_action(
			'yoohw_cos_customer_intelligence_recalculated',
			$customer_id,
			array_merge( $customer, $data ),
			$previous,
			$updated
		);

		return $updated;
	}

	private static function maybe_link_order_to_customer( WC_Order $order, int $customer_id ): bool {
		$customer_id = absint( $customer_id );

		if ( $customer_id <= 0 ) {
			return false;
		}

		$persisted_customer_ids = YoOhw_COS_Customer_Identity::get_persisted_order_customer_ids( $order );

		if ( 1 === count( $persisted_customer_ids ) && $customer_id === absint( $persisted_customer_ids[0] ) ) {
			return true;
		}

		self::invalidate_order_object_cache( $order->get_id() );
		$canonical_order = wc_get_order( $order->get_id() );

		if ( ! $canonical_order instanceof WC_Order ) {
			$canonical_order = $order;
		}

		$canonical_order->delete_meta_data( self::ORDER_CUSTOMER_META_KEY );
		$canonical_order->add_meta_data( self::ORDER_CUSTOMER_META_KEY, $customer_id, true );
		$canonical_order->update_meta_data( YoOhw_COS_Reset_Guard::META_KEY, YoOhw_COS_Reset_Guard::epoch() . ':' . $customer_id );
		$order_id = $canonical_order->get_id();
		$already_writing = isset( self::$persisting_order_links[ $order_id ] );
		self::$persisting_order_links[ $order_id ] = true;
		try {
			$canonical_order->save_meta_data();
		} finally {
			if ( ! $already_writing ) { unset( self::$persisting_order_links[ $order_id ] ); }
		}
		return array( $customer_id ) === YoOhw_COS_Customer_Identity::get_persisted_order_customer_ids( $canonical_order );
	}

	/** Read only the two plugin-owned link keys through the active Woo data store. */
	public static function order_link_state_for_erasure( int $order_id ): ?array {
		if ( ! function_exists( 'wc_get_order' ) ) { return null; }
		self::invalidate_order_object_cache( $order_id );
		$order = wc_get_order( $order_id );
		if ( false === $order ) { return array( 'missing' => true, 'has_link' => false, 'customer_ids' => array(), 'fingerprint' => '' ); }
		if ( ! $order instanceof WC_Order ) { return null; }
		$raw_metadata = $order->get_data_store()->read_meta( $order );
		if ( ! is_array( $raw_metadata ) ) { return null; }
		$customer_ids = array();
		$epochs = array();
		foreach ( $raw_metadata as $meta ) {
			$value = is_object( $meta ) && method_exists( $meta, 'get_data' ) ? $meta->get_data() : $meta;
			$key = is_array( $value ) ? (string) ( $value['meta_key'] ?? $value['key'] ?? '' ) : (string) ( $value->meta_key ?? $value->key ?? '' );
			$raw = is_array( $value ) ? ( $value['meta_value'] ?? $value['value'] ?? null ) : ( $value->meta_value ?? $value->value ?? null );
			if ( self::ORDER_CUSTOMER_META_KEY === $key ) {
				$raw_link = maybe_unserialize( $raw );
				if ( ! ( is_int( $raw_link ) || ( is_string( $raw_link ) && preg_match( '/^[1-9][0-9]*$/D', $raw_link ) ) ) || (int) $raw_link <= 0 ) { return null; }
				$customer_ids[] = (int) $raw_link;
			} elseif ( YoOhw_COS_Reset_Guard::META_KEY === $key ) {
				$epoch = maybe_unserialize( $raw );
				if ( ! is_string( $epoch ) ) { return null; }
				$epochs[] = $epoch;
			}
		}
		sort( $customer_ids, SORT_NUMERIC );
		sort( $epochs, SORT_STRING );
		return array( 'missing' => false, 'has_link' => (bool) ( $customer_ids || $epochs ), 'customer_ids' => $customer_ids, 'fingerprint' => hash( 'sha256', wp_json_encode( array( $customer_ids, $epochs ) ) ) );
	}

	/** Remove only the CRM link for this subject, using the active Woo data store. */
	public static function unlink_order_for_erasure( int $order_id, int $customer_id, string $expected_fingerprint = '' ): bool {
		$state = self::order_link_state_for_erasure( $order_id );
		if ( null === $state ) { return false; }
		if ( $state['missing'] ) { return true; }
		if ( '' !== $expected_fingerprint && $expected_fingerprint !== $state['fingerprint'] ) { return false; }
		foreach ( $state['customer_ids'] as $linked_id ) {
			if ( $linked_id !== $customer_id ) { return false; }
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) { return false; }
		$order->delete_meta_data( self::ORDER_CUSTOMER_META_KEY );
		$order->delete_meta_data( YoOhw_COS_Reset_Guard::META_KEY );
		self::$persisting_order_links[ $order_id ] = true;
		try { $order->save_meta_data(); }
		catch ( Throwable $exception ) { return false; }
		finally { unset( self::$persisting_order_links[ $order_id ] ); }
		self::invalidate_order_object_cache( $order_id );
		$fresh = wc_get_order( $order_id );
		if ( ! $fresh instanceof WC_Order ) { return false; }
		$metadata = $fresh->get_data_store()->read_meta( $fresh );
		if ( ! is_array( $metadata ) ) { return false; }
		foreach ( $metadata as $meta ) {
			$value = is_object( $meta ) && method_exists( $meta, 'get_data' ) ? $meta->get_data() : $meta;
			$key = is_array( $value ) ? (string) ( $value['meta_key'] ?? $value['key'] ?? '' ) : (string) ( $value->meta_key ?? $value->key ?? '' );
			if ( in_array( $key, array( self::ORDER_CUSTOMER_META_KEY, YoOhw_COS_Reset_Guard::META_KEY ), true ) ) { return false; }
		}
		return true;
	}

	private static function invalidate_order_object_cache( int $order_id ): void {
		$order_id = absint( $order_id );

		if ( $order_id <= 0 ) {
			return;
		}

		clean_post_cache( $order_id );

		if ( ! function_exists( 'wc_get_container' ) ) {
			return;
		}

		$cache_class = '\\Automattic\\WooCommerce\\Caches\\OrderCache';

		if ( ! class_exists( $cache_class ) ) {
			return;
		}

		try {
			$order_cache = wc_get_container()->get( $cache_class );

			if ( is_object( $order_cache ) && method_exists( $order_cache, 'remove' ) ) {
				$order_cache->remove( $order_id );
			}
		} catch ( Throwable $exception ) {
			do_action( 'yoohw_cos_order_cache_invalidation_error', $exception, $order_id );
		}
	}

	private static function get_last_activity_date_for_sync( int $customer_id, string $last_order_date ): string {
		$last_activity_date = $last_order_date;

		if ( $customer_id > 0 ) {
			$customer          = self::get_customer( $customer_id );
			$existing_activity = sanitize_text_field( (string) ( $customer['last_activity_date'] ?? '' ) );

			if (
				YoOhw_COS_DB::date_timestamp( $existing_activity )
				> YoOhw_COS_DB::date_timestamp( $last_activity_date )
			) {
				$last_activity_date = $existing_activity;
			}
		}

		return sanitize_text_field(
			(string) apply_filters(
				'yoohw_cos_customer_last_activity_date',
				$last_activity_date,
				$customer_id,
				$last_order_date
			)
		);
	}

	public static function find_customer_id_from_order( WC_Order $order, int $wp_user_id = 0, string $email = '', string $phone = '' ): int {
		$identity = YoOhw_COS_Customer_Identity::from_order( $order );

		if ( $wp_user_id > 0 ) {
			$identity['wp_user_id'] = $wp_user_id;
		}
		if ( '' !== $email ) {
			$identity['email'] = $email;
		}
		if ( '' !== $phone ) {
			$identity['phone'] = $phone;
		}

		$result = YoOhw_COS_Customer_Identity::resolve( $identity );

		return absint( $result['customer_id'] ?? 0 );
	}

	public static function find_customer_id( array $args ): int {
		$result = YoOhw_COS_Customer_Identity::resolve( $args );

		return absint( $result['customer_id'] ?? 0 );
	}

	public static function create_customer( array $data ): int {
		if ( ! YoOhw_COS_Reset_Guard::enter() ) {
			return 0;
		}
		try {
			return self::create_customer_guarded( $data );
		} finally {
			YoOhw_COS_Reset_Guard::leave();
		}
	}

	private static function create_customer_guarded( array $data ): int {
		global $wpdb;

		$table = YoOhw_COS_DB::customers_table();

		$data['created_at'] = $data['created_at'] ?? YoOhw_COS_DB::now();
		$data['updated_at'] = $data['updated_at'] ?? YoOhw_COS_DB::now();
		$prepared           = self::prepare_customer_data( $data );
		if ( false !== YoOhw_COS_Privacy_Erasure::is_suppressed( $prepared ) ) { return 0; }

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$table,
			$prepared,
			self::customer_data_formats( $prepared )
		);

		return $inserted ? absint( $wpdb->insert_id ) : 0;
	}

	public static function update_customer( int $customer_id, array $data ): bool {
		if ( ! YoOhw_COS_Reset_Guard::enter() ) {
			return false;
		}
		try {
			return self::update_customer_guarded( $customer_id, $data );
		} finally {
			YoOhw_COS_Reset_Guard::leave();
		}
	}

	private static function update_customer_guarded( int $customer_id, array $data ): bool {
		global $wpdb;

		$table = YoOhw_COS_DB::customers_table();

		$data['updated_at'] = YoOhw_COS_DB::now();
		$prepared           = self::prepare_customer_data( $data );
		$existing = self::get_customer( $customer_id );
		if ( empty( $existing ) || false !== YoOhw_COS_Privacy_Erasure::is_suppressed( $existing ) || false !== YoOhw_COS_Privacy_Erasure::is_suppressed( array_merge( $existing, $prepared ) ) ) { return false; }

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$table,
			$prepared,
			array( 'id' => absint( $customer_id ) ),
			self::customer_data_formats( $prepared ),
			array( '%d' )
		);

		return false !== $updated;
	}

	private static function prepare_customer_data( array $data ): array {
		if ( array_key_exists( 'email', $data ) && null !== $data['email'] ) {
			$data['email'] = YoOhw_COS_Customer_Identity::normalize_email( (string) $data['email'] ) ?: null;
		}

		if ( array_key_exists( 'phone', $data ) && null !== $data['phone'] ) {
			$data['phone'] = YoOhw_COS_Customer_Identity::normalize_phone( (string) $data['phone'] ) ?: null;
		}

		$prepared = array();

		foreach ( self::customer_data_format_map() as $key => $format ) {
			if ( array_key_exists( $key, $data ) ) {
				$prepared[ $key ] = $data[ $key ];
			}
		}

		return $prepared;
	}

	private static function customer_data_formats( array $prepared_data ): array {
		$formats    = array();
		$format_map = self::customer_data_format_map();

		foreach ( array_keys( $prepared_data ) as $key ) {
			if ( isset( $format_map[ $key ] ) ) {
				$formats[] = $format_map[ $key ];
			}
		}

		return $formats;
	}

	private static function customer_data_format_map(): array {
		return array(
			'wp_user_id'          => '%d',
			'email'               => '%s',
			'phone'               => '%s',
			'first_name'          => '%s',
			'last_name'           => '%s',
			'display_name'        => '%s',
			'total_orders'        => '%d',
			'total_spent'         => '%f',
			'average_order_value' => '%f',
			'money_state'       => '%s',
			'money_currency'    => '%s',
			'commerce_metrics_version' => '%d',
			'intelligence_currency_ready' => '%d',
			'intelligence_generation' => '%s',
			'risk_score'          => '%f',
			'trust_score'         => '%f',
			'loyalty_score'       => '%f',
			'loyalty_level'       => '%s',
			'available_points'    => '%d',
			'earned_points'       => '%d',
			'customer_status'     => '%s',
			'vip_status'          => '%s',
			'first_order_id'      => '%d',
			'first_order_date'    => '%s',
			'last_order_id'       => '%d',
			'last_order_date'     => '%s',
			'last_activity_date'  => '%s',
			'lifecycle_stage'     => '%s',
			'archived_at'         => '%s',
			'archived_by'         => '%d',
			'archive_reason'      => '%s',
			'created_at'          => '%s',
			'updated_at'          => '%s',
		);
	}

	private static function normalize_score( $score ): float {
		return max( 0.0, min( 100.0, (float) $score ) );
	}

	public static function archive_customer( int $customer_id, int $archived_by = 0, string $reason = '' ): bool {
		$customer_id = absint( $customer_id );
		$customer    = self::get_customer( $customer_id );

		if ( empty( $customer ) || self::is_archived( $customer ) ) {
			return false;
		}

		$updated = self::update_customer(
			$customer_id,
			array(
				'archived_at'    => YoOhw_COS_DB::now(),
				'archived_by'    => absint( $archived_by ?: get_current_user_id() ),
				'archive_reason' => sanitize_textarea_field( $reason ),
			)
		);

		if ( $updated ) {
			YoOhw_COS_Events::record(
				array(
					'customer_id'  => $customer_id,
					'event_type'   => 'customer_archived',
					'event_source' => 'customer_os',
					'severity'     => 'warning',
					'description'  => __( 'Customer archived.', 'yoohw-customer-intelligence' ),
				)
			);
		}

		return $updated;
	}

	public static function restore_customer( int $customer_id ): bool {
		$customer_id = absint( $customer_id );
		$customer    = self::get_customer( $customer_id );

		if ( empty( $customer ) || ! self::is_archived( $customer ) ) {
			return false;
		}

		$updated = self::update_customer(
			$customer_id,
			array(
				'archived_at'    => null,
				'archived_by'    => null,
				'archive_reason' => null,
			)
		);

		if ( $updated ) {
			YoOhw_COS_Events::record(
				array(
					'customer_id'  => $customer_id,
					'event_type'   => 'customer_restored',
					'event_source' => 'customer_os',
					'severity'     => 'success',
					'description'  => __( 'Customer restored from archive.', 'yoohw-customer-intelligence' ),
				)
			);
		}

		return $updated;
	}

	public static function is_archived( array $customer ): bool {
		return ! empty( $customer['archived_at'] );
	}

	public static function get_archived_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE archived_at IS NOT NULL',
				YoOhw_COS_DB::customers_table()
			)
		);
	}

	public static function get_customer( int $customer_id, bool $current = false ): array {
		global $wpdb;

		$table = YoOhw_COS_DB::customers_table();

		$customer = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d LIMIT 1' . ( $current ? ' FOR UPDATE' : '' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The optional lock clause is a fixed SQL literal. The table and ID are prepared.
				$table,
				absint( $customer_id )
			),
			ARRAY_A
		);

		if ( ! is_array( $customer ) ) {
			return array();
		}
		if ( $current ) {
			$context = YoOhw_COS_Commerce_Metrics_Policy::read_context( true );
			return YoOhw_COS_Intelligence::safe_customer_decisions( $customer, $context['generation'], false ) + array( '_commerce_context' => $context );
		}
		return YoOhw_COS_Intelligence::safe_customer_decisions( $customer );
	}

	public static function customer_exists( int $customer_id ): bool {
		return ! empty( self::get_customer( $customer_id ) );
	}

	public static function sync_existing_orders( int $limit = 200, int $page = 1 ): array {
		$result = self::sync_existing_orders_with_outcomes( $limit, $page );

		return array(
			'processed' => absint( $result['processed'] ?? 0 ),
			'scanned'   => absint( $result['scanned'] ?? 0 ),
			'has_more'  => ! empty( $result['has_more'] ),
			'next_page' => absint( $result['next_page'] ?? $page ),
		);
	}

	/**
	 * Bounded order synchronization with explicit per-order outcomes for
	 * migration retry and unresolved accounting.
	 */
	public static function sync_existing_orders_with_outcomes( int $limit = 200, int $page = 1 ): array {
		if ( ! YoOhw_COS_Reset_Guard::enter() ) {
			return array( 'processed' => 0, 'scanned' => 0, 'has_more' => true, 'next_page' => $page, 'outcomes' => array() );
		}
		try {
			return self::sync_existing_orders_with_outcomes_guarded( $limit, $page );
		} finally {
			YoOhw_COS_Reset_Guard::leave();
		}
	}

	private static function sync_existing_orders_with_outcomes_guarded( int $limit = 200, int $page = 1 ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array(
				'processed' => 0,
				'scanned'   => 0,
				'has_more'  => false,
				'next_page' => 1,
				'outcomes'  => array(),
			);
		}

		$limit = max( 1, absint( $limit ) );
		$page  = max( 1, absint( $page ) );

		// Process oldest orders first so newer order data wins at the end of a full sync.
		$order_ids = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'limit'   => $limit,
				'page'    => $page,
				'paginate' => false,
				'orderby' => 'date',
				'order'   => 'ASC',
				'return'  => 'ids',
				'status'  => array_keys( wc_get_order_statuses() ),
			)
		);

		if ( empty( $order_ids ) || ! is_array( $order_ids ) ) {
			return array(
				'processed' => 0,
				'scanned'   => 0,
				'has_more'  => false,
				'next_page' => $page,
				'outcomes'  => array(),
			);
		}

		$processed = 0;
		$outcomes  = array();

		foreach ( $order_ids as $order_id ) {
			$order_id = absint( $order_id );
			$outcome  = self::sync_order_for_migration( $order_id );
			$outcomes[ $order_id ] = $outcome;

			if ( 'success' === (string) ( $outcome['status'] ?? '' ) ) {
				$processed++;
			}
		}

		return array(
			'processed' => $processed,
			'scanned'   => count( $order_ids ),
			'has_more'  => count( $order_ids ) >= $limit,
			'next_page' => $page + 1,
			'outcomes'  => $outcomes,
		);
	}

	public static function sync_order_for_migration( int $order_id ): array {
		$order_id = absint( $order_id );
		$order    = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			$outcome = array( 'status' => 'unresolved', 'code' => 'order_unavailable' );
		} else {
			$identity = YoOhw_COS_Customer_Identity::from_order( $order );
			$suppressed = YoOhw_COS_Privacy_Erasure::is_suppressed( $identity );
			if ( true === $suppressed ) {
				$outcome = array( 'status' => 'suppressed', 'code' => 'privacy_suppressed' );
			} elseif ( null === $suppressed ) {
				$outcome = array( 'status' => 'retry', 'code' => 'privacy_state_unavailable' );
			} elseif ( ! array_filter( $identity ) ) {
				global $wpdb;
				$fact = $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
					'SELECT 1 FROM %i WHERE order_id = %d LIMIT 1', YoOhw_COS_DB::order_facts_table(), $order_id
				) );
				$outcome = $wpdb->last_error ? array( 'status' => 'retry', 'code' => 'fact_lookup_failed' )
					: ( $fact ? array( 'status' => 'retry', 'code' => 'linked_order_missing_identity' )
						: array( 'status' => 'skipped', 'code' => 'no_customer_identity' ) );
			} else {
				$resolution = YoOhw_COS_Customer_Identity::resolve( $identity );
				$resolved_customer_id = absint( $resolution['customer_id'] ?? 0 );
				$resolved_suppression = $resolved_customer_id > 0
					? YoOhw_COS_Privacy_Erasure::is_suppressed( self::get_customer( $resolved_customer_id ) )
					: false;

				if ( true === $resolved_suppression ) {
					$outcome = array( 'status' => 'suppressed', 'code' => 'privacy_suppressed' );
				} elseif ( null === $resolved_suppression ) {
					$outcome = array( 'status' => 'retry', 'code' => 'privacy_state_unavailable' );
				} elseif ( empty( $resolution['customer_id'] ) && ! empty( $resolution['conflicts'] ) ) {
					$outcome = array( 'status' => 'unresolved', 'code' => 'identity_conflict' );
				} else {
					$customer_id = self::sync_from_order( $order );
					$outcome = $customer_id > 0
						? array( 'status' => 'success', 'customer_id' => $customer_id, 'code' => '' )
						: array( 'status' => 'retry', 'code' => 'sync_failed' );
				}
			}
		}

		$outcome = apply_filters( 'yoohw_cos_migration_order_sync_outcome', $outcome, $order_id, $order );

		return is_array( $outcome ) ? $outcome : array( 'status' => 'retry', 'code' => 'invalid_outcome' );
	}

	public static function get_sync_order_count(): int {
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order_statuses' ) ) {
			return 0;
		}

		$result = wc_get_orders(
			array(
				'type'     => 'shop_order',
				'limit'    => 1,
				'page'     => 1,
				'paginate' => true,
				'orderby'  => 'date',
				'order'    => 'DESC',
				'return'   => 'ids',
				'status'   => array_keys( wc_get_order_statuses() ),
			)
		);

		if ( is_object( $result ) && isset( $result->total ) ) {
			return absint( $result->total );
		}

		return is_array( $result ) ? count( $result ) : 0;
	}

	public static function get_stats(): array {
		$summary = YoOhw_COS_Overview::get_summary();
		return array(
			'total_customers' => $summary['total_customers'],
			'total_orders'    => $summary['total_orders'],
			'total_spent'     => $summary['total_spent'],
			'money_state'     => $summary['money_state'],
			'money_currency'  => $summary['money_currency'],
		);
	}

	public static function reset_data( ?string $expected_epoch = null ): bool {
		return YoOhw_COS_Reset_Guard::reset( static function(): void { self::clear_reset_tables(); }, $expected_epoch );
	}

	private static function clear_reset_tables(): void {
		global $wpdb;

		$tables = array(
			YoOhw_COS_DB::customers_table(),
			YoOhw_COS_DB::events_table(),
			YoOhw_COS_DB::notes_table(),
			YoOhw_COS_DB::tasks_table(),
			YoOhw_COS_DB::customer_tags_table(),
			YoOhw_COS_DB::customer_segments_table(),
			YoOhw_COS_DB::order_facts_table(),
			YoOhw_COS_DB::notification_log_table(),
			YoOhw_COS_DB::migration_issues_table(),
		);
		YoOhw_COS_Dependent_Data::reset();
		YoOhw_COS_AAP_Integration::clear_milestones();

		foreach ( $tables as $table ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) ) || '0' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
				throw new RuntimeException( 'Reset recovery required: customer tables were not fully cleared. Retry Reset.' );
			}
		}

		$options = array(
			'yoohw_cos_last_sync_page',
			'yoohw_cos_last_sync_at',
			'yoohw_cos_sync_state',
			'yoohw_cos_operation_sync_state_recalculate_intelligence',
			'yoohw_cos_operation_sync_state_backfill_first_orders',
			'yoohw_cos_operation_sync_state_blacklist_signals',
			'yoohw_cos_activity_semantics_recalculation',
			'yoohw_cos_intelligence_freshness',
			'yoohw_cos_customer_data_updated_at',
			'yoohw_cos_loyalty_backfill_state',
			'yoohw_cos_premium_reassociation_state',
			'yoohw_cos_data_migrations',
			'yoohw_cos_data_migration_lock',
		);
		foreach ( $options as $option ) {
			delete_option( $option );
			if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT option_id FROM %i WHERE option_name = %s', $wpdb->options, $option ) ) || '' !== $wpdb->last_error ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
				throw new RuntimeException( 'Reset recovery required: worker state was not cleared.' );
			}
		}

		$hooks = array(
			YoOhw_COS_Migration_Runner::HOOK,
			self::ORDER_SYNC_RETRY_HOOK,
			'yoohw_cos_recalculate_activity_semantics',
			'yoohw_cos_backfill_loyalty_history',
			'yoohw_cos_reassociate_premium_checkout_events',
		);
		foreach ( $hooks as $hook ) {
			if ( false === wp_clear_scheduled_hook( $hook ) ) {
				throw new RuntimeException( 'Reset recovery required: scheduled work was not cleared.' );
			}
		}
	}

	public static function recalculate_intelligence( int $limit = 500, int $page = 1 ): array {
		if ( ! YoOhw_COS_Reset_Guard::enter() ) {
			return array( 'processed' => 0, 'has_more' => true, 'next_page' => $page );
		}
		try {
			return self::recalculate_intelligence_guarded( $limit, $page );
		} finally {
			YoOhw_COS_Reset_Guard::leave();
		}
	}

	private static function recalculate_intelligence_guarded( int $limit = 500, int $page = 1 ): array {
		global $wpdb;

		$table  = YoOhw_COS_DB::customers_table();
		$limit  = max( 1, absint( $limit ) );
		$page   = max( 1, absint( $page ) );
		$offset = ( $page - 1 ) * $limit;

		$customers = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				"SELECT *
				FROM %i
				ORDER BY id ASC
				LIMIT %d OFFSET %d",
				$table,
				$limit,
				$offset
			),
			ARRAY_A
		);

		if ( empty( $customers ) ) {
			return array(
				'updated'   => 0,
				'scanned'   => 0,
				'has_more'  => false,
				'next_page' => $page,
			);
		}

		$updated_count = 0;

		foreach ( $customers as $customer ) {
			$customer_id = absint( $customer['id'] );

			if ( self::refresh_derived_intelligence( $customer_id ) ) {
				$updated_count++;
			}
		}

		return array(
			'updated'   => $updated_count,
			'scanned'   => count( $customers ),
			'has_more'  => count( $customers ) >= $limit,
			'next_page' => $page + 1,
		);
	}

	public static function refresh_risk_score_cache_batch( int $after_customer_id = 0, int $limit = self::RISK_SCORE_REFRESH_BATCH_SIZE ): array {
		if ( ! YoOhw_COS_Reset_Guard::enter() ) {
			return array( 'processed' => 0, 'has_more' => true, 'last_customer_id' => $after_customer_id );
		}
		try {
			return self::refresh_risk_score_cache_batch_guarded( $after_customer_id, $limit );
		} finally {
			YoOhw_COS_Reset_Guard::leave();
		}
	}

	private static function refresh_risk_score_cache_batch_guarded( int $after_customer_id = 0, int $limit = self::RISK_SCORE_REFRESH_BATCH_SIZE ): array {
		global $wpdb;

		$table = YoOhw_COS_DB::customers_table();
		$limit = min( 1000, max( 1, absint( $limit ) ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				"SELECT *
				FROM %i
				WHERE id > %d
					AND archived_at IS NULL
				ORDER BY id ASC
				LIMIT %d",
				$table,
				absint( $after_customer_id ),
				$limit
			),
			ARRAY_A
		);

		$updated = 0;
		$last_id = absint( $after_customer_id );

		foreach ( is_array( $rows ) ? $rows : array() as $customer ) {
			$customer_id = absint( $customer['id'] ?? 0 );
			$last_id     = max( $last_id, $customer_id );
			$current     = YoOhw_COS_Intelligence::calculate_risk_score( $customer );
			$cached      = (float) ( $customer['risk_score'] ?? 0 );

			if ( abs( $current - $cached ) < 0.01 ) {
				continue;
			}

			if ( self::update_customer( $customer_id, array( 'risk_score' => $current ) ) ) {
				$updated++;
			}
		}

		return array(
			'scanned'          => count( $rows ),
			'updated'          => $updated,
			'last_customer_id' => $last_id,
			'has_more'         => count( $rows ) >= $limit,
		);
	}

	/** Wake the existing hook without replacing its daily recurrence. */
	public static function request_intelligence_refresh( bool $daily = false ): void {
		$args = array( $daily ? 0 : -1 );
		if ( ! wp_next_scheduled( self::RISK_SCORE_REFRESH_HOOK, $args ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::RISK_SCORE_REFRESH_HOOK, $args );
		}
	}

	/** Legacy cursor arguments are wakeups only; persisted state owns the cursor. */
	public static function process_risk_score_cache_refresh( int $after_customer_id = 0 ): void {
		if ( ! YoOhw_COS_Reset_Guard::enter( false ) ) {
			self::request_intelligence_refresh( 0 === $after_customer_id );
			return;
		}
		try {
			self::process_intelligence_freshness_guarded( 0 === $after_customer_id );
		} catch ( Throwable $exception ) {
			// Leave the last acknowledged cursor unfinished and retry the bounded batch.
			self::request_intelligence_refresh( 0 === $after_customer_id );
		} finally {
			YoOhw_COS_Reset_Guard::leave();
		}
	}

	private static function process_intelligence_freshness_guarded( bool $daily ): void {
		global $wpdb;
		$option = 'yoohw_cos_intelligence_freshness';
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( $option, 'options' );
		$state = get_option( $option, array() );
		$state = is_array( $state ) ? $state : array();
		$generation = YoOhw_COS_Intelligence::get_scoring_generation();
		if ( empty( $state ) || ( $state['generation'] ?? null ) !== $generation || ( $daily && 'completed' === ( $state['status'] ?? '' ) ) ) {
			$state = array( 'generation' => $generation, 'cursor' => 0, 'status' => 'pending' );
		}
		if ( 'completed' === ( $state['status'] ?? '' ) ) {
			return;
		}
		$state['status'] = 'in_progress';
		self::save_intelligence_freshness_state( $state );
		// Settings may have been read before a concurrent request saved new values.
		wp_cache_delete( 'yoohw_cos_scoring_settings', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$ids = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			'SELECT id FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d',
			YoOhw_COS_DB::customers_table(), absint( $state['cursor'] ), self::RISK_SCORE_REFRESH_BATCH_SIZE
		) );
		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'Intelligence refresh read failed.' );
		}
		foreach ( $ids as $id ) {
			if ( ! self::refresh_derived_intelligence( absint( $id ) ) ) {
				throw new RuntimeException( 'Intelligence refresh write failed.' );
			}
			$state['cursor'] = absint( $id );
		}
		$latest = YoOhw_COS_Intelligence::get_scoring_generation();
		if ( $generation !== $latest ) {
			$state = array( 'generation' => $latest, 'cursor' => 0, 'status' => 'pending' );
		} else {
			$state['status'] = count( $ids ) < self::RISK_SCORE_REFRESH_BATCH_SIZE ? 'completed' : 'in_progress';
		}
		self::save_intelligence_freshness_state( $state );
		if ( 'completed' !== $state['status'] ) {
			self::request_intelligence_refresh();
		}
	}

	private static function save_intelligence_freshness_state( array $state ): void {
		global $wpdb;
		$option = 'yoohw_cos_intelligence_freshness';
		update_option( $option, $state, false );
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
		if ( '' !== $wpdb->last_error || $state !== maybe_unserialize( $stored ) ) {
			throw new RuntimeException( 'Intelligence refresh checkpoint was not persisted.' );
		}
	}

	private static function maybe_schedule_risk_score_cache_refresh(): void {
		if ( ! wp_next_scheduled( self::RISK_SCORE_REFRESH_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::RISK_SCORE_REFRESH_HOOK );
		}
		$state = get_option( 'yoohw_cos_intelligence_freshness', array() );
		if ( ! is_array( $state ) || 'completed' !== ( $state['status'] ?? '' ) || ( $state['generation'] ?? null ) !== YoOhw_COS_Intelligence::get_scoring_generation() ) {
			self::request_intelligence_refresh();
		}
	}

	public static function process_activity_semantics_recalculation(): void {
		if ( ! YoOhw_COS_Reset_Guard::enter( false ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'yoohw_cos_recalculate_activity_semantics' );
			return;
		}
		try {
			self::process_activity_semantics_recalculation_guarded(  );
		} finally {
			YoOhw_COS_Reset_Guard::leave();
		}
	}

	private static function process_activity_semantics_recalculation_guarded(  ): void {
		$state = get_option( 'yoohw_cos_activity_semantics_recalculation', array() );
		$state = is_array( $state ) ? $state : array();

		if ( empty( $state ) || 'completed' === (string) ( $state['status'] ?? '' ) ) {
			return;
		}

		$page   = max( 1, absint( $state['next_page'] ?? 1 ) );
		$result = self::recalculate_intelligence( 250, $page );

		$state['total_scanned'] = absint( $state['total_scanned'] ?? 0 ) + absint( $result['scanned'] ?? 0 );
		$state['total_updated'] = absint( $state['total_updated'] ?? 0 ) + absint( $result['updated'] ?? 0 );

		if ( ! empty( $result['has_more'] ) ) {
			$state['status']        = 'in_progress';
			$state['next_page']     = max( $page + 1, absint( $result['next_page'] ?? 0 ) );
			$state['last_batch_at'] = YoOhw_COS_DB::now();

			update_option( 'yoohw_cos_activity_semantics_recalculation', $state, false );

			if ( ! wp_next_scheduled( 'yoohw_cos_recalculate_activity_semantics' ) ) {
				wp_schedule_single_event( time() + 5, 'yoohw_cos_recalculate_activity_semantics' );
			}

			return;
		}

		$state['status']       = 'completed';
		$state['next_page']    = $page;
		$state['completed_at'] = YoOhw_COS_DB::now();

		update_option( 'yoohw_cos_activity_semantics_recalculation', $state, false );
		self::mark_customer_data_updated( true );
	}

	private static function maybe_schedule_activity_semantics_recalculation(): void {
		$state  = get_option( 'yoohw_cos_activity_semantics_recalculation', array() );
		$status = is_array( $state ) ? sanitize_key( (string) ( $state['status'] ?? '' ) ) : '';

		if (
			in_array( $status, array( 'pending', 'in_progress' ), true )
			&& ! wp_next_scheduled( 'yoohw_cos_recalculate_activity_semantics' )
		) {
			wp_schedule_single_event( time() + 5, 'yoohw_cos_recalculate_activity_semantics' );
		}
	}

	private static function mark_customer_data_updated( bool $force = false ): void {
		$last_updated = sanitize_text_field( (string) get_option( 'yoohw_cos_customer_data_updated_at', '' ) );
		$last_time    = YoOhw_COS_DB::date_timestamp( $last_updated );

		if ( ! $force && $last_time > 0 && abs( current_time( 'timestamp' ) - $last_time ) < MINUTE_IN_SECONDS ) {
			return;
		}

		update_option( 'yoohw_cos_customer_data_updated_at', YoOhw_COS_DB::now(), false );
	}

	public static function get_status_counts(): array {
		global $wpdb;

		$table = YoOhw_COS_DB::customers_table();
		$generation = YoOhw_COS_Intelligence::get_scoring_generation();

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				"SELECT CASE WHEN intelligence_currency_ready = 1 AND intelligence_generation = %s THEN customer_status ELSE 'unavailable' END AS safe_status, COUNT(*) as total
				FROM %i
				WHERE archived_at IS NULL
				GROUP BY safe_status",
				$generation,
				$table
			),
			ARRAY_A
		);

		$counts = array(
			'new'      => 0,
			'active'   => 0,
			'at_risk'  => 0,
			'inactive' => 0,
			'vip'      => 0,
			'unavailable' => 0,
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$status = sanitize_key( $row['safe_status'] ?? '' );

				if ( isset( $counts[ $status ] ) ) {
					$counts[ $status ] = absint( $row['total'] ?? 0 );
				}
			}
		}

		return $counts;
	}

	public static function get_vip_counts(): array {
		global $wpdb;

		$table = YoOhw_COS_DB::customers_table();
		$generation = YoOhw_COS_Intelligence::get_scoring_generation();

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				"SELECT vip_status, COUNT(*) as total
				FROM %i
				WHERE archived_at IS NULL AND ( intelligence_currency_ready = 1 AND intelligence_generation = %s )
				GROUP BY vip_status",
				$table,
				$generation
			),
			ARRAY_A
		);

		$counts = array(
			'none'     => 0,
			'silver'   => 0,
			'gold'     => 0,
			'platinum' => 0,
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$status = sanitize_key( $row['vip_status'] ?? 'none' );

				if ( isset( $counts[ $status ] ) ) {
					$counts[ $status ] = absint( $row['total'] ?? 0 );
				}
			}
		}

		return $counts;
	}

	public static function get_risk_counts(): array {
		global $wpdb;

		$table = YoOhw_COS_DB::customers_table();
		$generation = YoOhw_COS_Intelligence::get_scoring_generation();

		$counts = array(
			'none'   => 0,
			'low'    => 0,
			'medium' => 0,
			'high'   => 0,
		);

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				"SELECT
				SUM(CASE WHEN risk_score < 15 THEN 1 ELSE 0 END) AS none_count,
				SUM(CASE WHEN risk_score >= 15 AND risk_score < 40 THEN 1 ELSE 0 END) AS low_count,
				SUM(CASE WHEN risk_score >= 40 AND risk_score < 70 THEN 1 ELSE 0 END) AS medium_count,
				SUM(CASE WHEN risk_score >= 70 THEN 1 ELSE 0 END) AS high_count
				FROM %i
				WHERE archived_at IS NULL AND ( intelligence_currency_ready = 1 AND intelligence_generation = %s )",
				$table,
				$generation
			),
			ARRAY_A
		);

		if ( empty( $row ) ) {
			return $counts;
		}

		$counts['none']   = absint( $row['none_count'] ?? 0 );
		$counts['low']    = absint( $row['low_count'] ?? 0 );
		$counts['medium'] = absint( $row['medium_count'] ?? 0 );
		$counts['high']   = absint( $row['high_count'] ?? 0 );

		return $counts;
	}

	public static function get_customer_orders( array $customer, int $limit = 10 ): array {
		global $wpdb;

		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$customer_id = absint( $customer['id'] ?? 0 );
		$limit       = min( 100, max( 1, absint( $limit ) ) );

		if ( $customer_id <= 0 ) {
			return array();
		}

		$order_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				'SELECT order_id FROM %i WHERE customer_id = %d ORDER BY order_date DESC, order_id DESC LIMIT %d',
				YoOhw_COS_DB::order_facts_table(),
				$customer_id,
				$limit
			)
		);

		if ( empty( $order_ids ) ) {
			return array();
		}

		$orders = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'limit'   => $limit,
				'include' => array_map( 'absint', $order_ids ),
				'return'  => 'objects',
				'status'  => array_keys( wc_get_order_statuses() ),
			)
		);

		$orders_by_id = array();

		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( $order instanceof WC_Order ) {
				$orders_by_id[ $order->get_id() ] = $order;
			}
		}

		$ordered = array();

		foreach ( $order_ids as $order_id ) {
			$order_id = absint( $order_id );

			if ( isset( $orders_by_id[ $order_id ] ) ) {
				$ordered[] = $orders_by_id[ $order_id ];
			}
		}

		return $ordered;
	}

	public static function find_customer_id_by_search( string $search ): int {
		global $wpdb;

		$search = trim( $search );

		if ( '' === $search ) {
			return 0;
		}

		$table = YoOhw_COS_DB::customers_table();

		$normalized_id = 0;

		if ( preg_match( '/^#?(\d+)$/', $search, $matches ) ) {
			$normalized_id = absint( $matches[1] );
		} elseif ( preg_match( '/^order[:\s#-]*(\d+)$/i', $search, $matches ) ) {
			$normalized_id = absint( $matches[1] );
		} elseif ( preg_match( '/^customer[:\s#-]*(\d+)$/i', $search, $matches ) ) {
			$normalized_id = absint( $matches[1] );
		} elseif ( preg_match( '/^user[:\s#-]*(\d+)$/i', $search, $matches ) ) {
			$normalized_id = absint( $matches[1] );
		}

		$where  = 'WHERE 1=1';
		$params = array();

		$like = '%' . $wpdb->esc_like( $search ) . '%';

		$where .= ' AND (
			display_name LIKE %s
			OR first_name LIKE %s
			OR last_name LIKE %s
			OR email LIKE %s
			OR phone LIKE %s
		';

		$params[] = $like;
		$params[] = $like;
		$params[] = $like;
		$params[] = $like;
		$params[] = $like;

		if ( $normalized_id > 0 ) {
			$where .= '
				OR id = %d
				OR wp_user_id = %d
				OR last_order_id = %d
			';

			$params[] = $normalized_id;
			$params[] = $normalized_id;
			$params[] = $normalized_id;

			if ( function_exists( 'wc_get_order' ) ) {
				$order = wc_get_order( $normalized_id );

				if ( $order instanceof WC_Order ) {
					$order_customer_id = absint( $order->get_customer_id() );
					$order_email       = sanitize_email( $order->get_billing_email() );

					if ( $order_customer_id > 0 ) {
						$where .= ' OR wp_user_id = %d';
						$params[] = $order_customer_id;
					}

					if ( $order_email ) {
						$where .= ' OR email = %s';
						$params[] = $order_email;
					}
				}
			}
		}

		$where .= ')';
		$where .= ' AND archived_at IS NULL';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Search SQL fragments are hardcoded; values are passed through placeholders.
		$matches = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				"SELECT id FROM %i {$where} LIMIT 2",
				...array_merge( array( $table ), $params )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( is_array( $matches ) && 1 === count( $matches ) ) {
			return absint( $matches[0] );
		}

		return 0;
	}

	public static function get_customer_first_order_data( int $wp_user_id, string $email ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array(
				'first_order_id'   => null,
				'first_order_date' => null,
			);
		}

		$args = array(
			'type'    => 'shop_order',
			'limit'   => 1,
			'orderby' => 'date',
			'order'   => 'ASC',
			'return'  => 'objects',
			'status'  => array_keys( wc_get_order_statuses() ),
		);

		if ( $wp_user_id ) {
			$args['customer_id'] = $wp_user_id;
		} elseif ( $email ) {
			$args['billing_email'] = $email;
		} else {
			return array(
				'first_order_id'   => null,
				'first_order_date' => null,
			);
		}

		$orders = wc_get_orders( $args );

		if ( empty( $orders ) || ! $orders[0] instanceof WC_Order ) {
			return array(
				'first_order_id'   => null,
				'first_order_date' => null,
			);
		}

		$order = $orders[0];

		return array(
			'first_order_id'   => absint( $order->get_id() ),
			'first_order_date' => $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d H:i:s' ) : null,
		);
	}

	public static function backfill_first_order_data( int $limit = 500, int $page = 1 ): array {
		if ( ! YoOhw_COS_Reset_Guard::enter() ) {
			return array( 'processed' => 0, 'has_more' => true, 'next_page' => $page );
		}
		try {
			return self::backfill_first_order_data_guarded( $limit, $page );
		} finally {
			YoOhw_COS_Reset_Guard::leave();
		}
	}

	private static function backfill_first_order_data_guarded( int $limit = 500, int $page = 1 ): array {
		global $wpdb;

		$table  = YoOhw_COS_DB::customers_table();
		$limit  = max( 1, absint( $limit ) );
		$page   = max( 1, absint( $page ) );
		$offset = ( $page - 1 ) * $limit;

		$customers = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				"SELECT id, wp_user_id, email
				FROM %i
				ORDER BY id ASC
				LIMIT %d OFFSET %d",
				$table,
				$limit,
				$offset
			),
			ARRAY_A
		);

		if ( empty( $customers ) ) {
			return array(
				'updated'   => 0,
				'scanned'   => 0,
				'has_more'  => false,
				'next_page' => $page,
			);
		}

		$updated_count = 0;

		foreach ( $customers as $customer ) {
			$first_order = self::get_customer_first_order_data(
				absint( $customer['wp_user_id'] ?? 0 ),
				sanitize_email( $customer['email'] ?? '' )
			);

			$updated = self::update_customer(
				absint( $customer['id'] ),
				array(
					'first_order_id'   => $first_order['first_order_id'],
					'first_order_date' => $first_order['first_order_date'],
				)
			);

			if ( $updated ) {
				$updated_count++;
			}
		}

		return array(
			'updated'   => $updated_count,
			'scanned'   => count( $customers ),
			'has_more'  => count( $customers ) >= $limit,
			'next_page' => $page + 1,
		);
	}

	public static function get_lifecycle_counts(): array {
		global $wpdb;

		$table = YoOhw_COS_DB::customers_table();
		$generation = YoOhw_COS_Intelligence::get_scoring_generation();

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom CRM/integration tables have no WordPress object API; operate on current persisted state.
			$wpdb->prepare(
				"SELECT lifecycle_stage, COUNT(*) as total
				FROM %i
				WHERE archived_at IS NULL AND ( intelligence_currency_ready = 1 AND intelligence_generation = %s )
				GROUP BY lifecycle_stage",
				$table,
				$generation
			),
			ARRAY_A
		);

		$counts = array(
			'new'     => 0,
			'repeat'  => 0,
			'loyal'   => 0,
			'vip'     => 0,
			'dormant' => 0,
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$stage = sanitize_key( $row['lifecycle_stage'] ?? 'new' );

				if ( isset( $counts[ $stage ] ) ) {
					$counts[ $stage ] = absint( $row['total'] ?? 0 );
				}
			}
		}

		return $counts;
	}
}
