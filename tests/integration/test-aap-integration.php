<?php
require_once dirname( __DIR__ ) . '/environment.php';
yci_test_environment();

/** @group yoohw-customer-intelligence */
final class YCI_AAP_Integration_Test extends WP_UnitTestCase {
	private function render_panel( array $customer ): string {
		ob_start();
		try { YoOhw_COS_AAP_Integration::render_panel( $customer ); return ob_get_contents(); }
		finally { ob_end_clean(); }
	}

	public function test_milestones_are_private_to_the_linked_profile_and_part_of_privacy_tools(): void {
		global $wpdb;
		delete_option( YoOhw_COS_Reset_Guard::OPTION );
		YoOhw_COS_Reset_Guard::init();
		require_once dirname( __DIR__ ) . '/fixtures/aap-milestone-provider.php';
		$user = self::factory()->user->create( array( 'role' => 'customer' ) );
		$email = get_userdata( $user )->user_email;
		$other = self::factory()->user->create( array( 'role' => 'customer' ) );
		$manager = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		$id = YoOhw_COS_Customers::create_customer( array( 'wp_user_id' => $user, 'email' => 'aap-crm-link@example.test' ) );
		$guest = YoOhw_COS_Customers::create_customer( array( 'email' => get_userdata( $other )->user_email ) );
		$customer = YoOhw_COS_Customers::get_customer( $id );
		add_role( 'aap_gold', 'Gold Membership' );
		$emit = static function ( $uid, $type, $role = '', $ended = false ) {
			do_action( 'wcaap_customer_milestone_v1', $uid, $type, $role, $ended );
		};

		wp_set_current_user( 0 );
		$emit( $other, 'aap_phone_verified' );
		$emit( $user, 'unknown_event' );
		$emit( $user, 'aap_email_verified', 'not-a-role' );
		$emit( $user, 'aap_membership_inactive', 'aap_gold' );
		$emit( $user, 'aap_email_verified' );
		$emit( $user, 'aap_phone_verified' );
		$emit( $user, 'aap_program_submitted' );
		$emit( $user, 'aap_membership_active', 'aap_gold' );
		$emit( $user, 'aap_membership_active', 'aap_gold' );
		$emit( $user, 'aap_membership_inactive', 'aap_gold', true );
		$emit( $user, 'aap_membership_inactive', 'aap_gold' );
		$this->assertSame( array(), YoOhw_COS_AAP_Integration::profile_milestones( $customer, 20 ) );
		$this->assertSame( array(), YoOhw_COS_Events::get_customer_events( $id ) );

		wp_set_current_user( $manager );
		$rows = YoOhw_COS_AAP_Integration::profile_milestones( $customer, 20 );
		$this->assertSame( array( 'aap_membership_inactive', 'aap_membership_active', 'aap_program_submitted', 'aap_phone_verified', 'aap_email_verified' ), array_column( $rows, 'event_type' ) );
		$this->assertSame( 'Gold Membership', $rows[0]['description'] );
		$this->assertSame( array(), YoOhw_COS_AAP_Integration::profile_milestones( YoOhw_COS_Customers::get_customer( $guest ), 20 ) );
		$this->assertNotContains( YoOhw_COS_AAP_Integration::EVENT_SOURCE, array_column( YoOhw_COS_Events::get_grouped_counts( 'event_source' ), 'label' ) );
		ob_start();
		try { YoOhw_COS_Customer_Profile::render( $id ); $profile = ob_get_contents(); }
		finally { ob_end_clean(); }
		$this->assertStringContainsString( 'Program application submitted', $profile );
		$this->assertStringContainsString( 'Email verified', $profile );
		$this->assertStringContainsString( 'AAP Membership inactive', $profile );
		$this->assertStringContainsString( 'Gold Membership', $profile );

		$wpdb->insert( YoOhw_COS_DB::customers_table(), array( 'wp_user_id' => $user, 'email' => 'duplicate-aap-link@example.test', 'created_at' => YoOhw_COS_DB::now(), 'updated_at' => YoOhw_COS_DB::now() ) );
		$duplicate = (int) $wpdb->insert_id;
		$this->assertSame( array(), YoOhw_COS_AAP_Integration::profile_milestones( $customer, 20 ) );
		$emit( $user, 'aap_phone_verified' );
		$this->assertCount( 5, YoOhw_COS_AAP_Integration::export_milestones( $email )['data'], 'Canonical export uses the original profile even when the staff view cannot disambiguate duplicate links.' );
		$wpdb->delete( YoOhw_COS_DB::customers_table(), array( 'id' => $duplicate ) );
		$this->assertCount( 5, YoOhw_COS_AAP_Integration::profile_milestones( $customer, 20 ) );

		// Delete a second subject immediately before the event row is written.
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$deleted_user = self::factory()->user->create( array( 'role' => 'customer' ) );
		$this->assertGreaterThan( 0, YoOhw_COS_Customers::create_customer( array( 'wp_user_id' => $deleted_user, 'email' => get_userdata( $deleted_user )->user_email ) ) );
		$delete_subject = static function ( $query ) use ( $deleted_user, &$delete_subject ) {
			if ( 0 === strpos( $query, 'INSERT INTO `' . $GLOBALS['wpdb']->usermeta . '`' ) && false !== strpos( $query, YoOhw_COS_AAP_Integration::MILESTONE_META ) ) {
				remove_filter( 'query', $delete_subject );
				wp_delete_user( $deleted_user );
			}
			return $query;
		};
		add_filter( 'query', $delete_subject );
		try { $emit( $deleted_user, 'aap_phone_verified' ); }
		finally { remove_filter( 'query', $delete_subject ); }
		$this->assertFalse( get_userdata( $deleted_user ) );
		$this->assertFalse( metadata_exists( 'user', $deleted_user, YoOhw_COS_AAP_Integration::MILESTONE_META ) );

		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$export = $exporters['yoohw-cos-aap-milestones']['callback']( $email );
		$this->assertIsArray( $export );
		$this->assertStringContainsString( 'Program application submitted', wp_json_encode( $export ) );
		update_option( YoOhw_COS_Reset_Guard::OPTION, array( 'status' => 'pending', 'epoch' => wp_generate_uuid4() ) );
		$this->assertWPError( $exporters['yoohw-cos-aap-milestones']['callback']( $email ) );
		update_option( YoOhw_COS_Reset_Guard::OPTION, array( 'status' => 'ready', 'epoch' => wp_generate_uuid4() ) );
		$this->assertSame( array(), YoOhw_COS_AAP_Integration::profile_milestones( $customer, 20 ), 'A Reset by older CIT invalidates retained milestones.' );
		$this->assertSame( array(), $exporters['yoohw-cos-aap-milestones']['callback']( $email )['data'] );
		delete_option( YoOhw_COS_Reset_Guard::OPTION );
		$subject_sql = $wpdb->prepare( 'SELECT ID FROM %i WHERE ID = %d', $wpdb->users, $user );
		$fail_subject_read = static function ( $query ) use ( $subject_sql ) {
			return $subject_sql === $query ? 'SELECT nonexistent_subject_probe_column' : $query;
		};
		add_filter( 'query', $fail_subject_read );
		try { $emit( $user, 'aap_phone_verified' ); }
		finally { remove_filter( 'query', $fail_subject_read ); }
		$this->assertCount( 6, YoOhw_COS_AAP_Integration::profile_milestones( $customer, 20 ), 'A SQL read error must not erase a valid timeline.' );

		// Aging out the visible Membership entry does not make a repeated state a transition.
		for ( $index = 0; $index < 50; ++$index ) { $emit( $user, 'aap_program_submitted' ); }
		$emit( $user, 'aap_membership_inactive', 'aap_gold', true );
		$this->assertSame( array_fill( 0, 50, 'aap_program_submitted' ), array_column( YoOhw_COS_AAP_Integration::profile_milestones( $customer, 100 ), 'event_type' ) );
		for ( $page = 1; $page <= 5; ++$page ) {
			$erased = YoOhw_COS_Privacy_Erasure::erase( $customer['email'], $page );
			$this->assertSame( array(), $exporters['yoohw-cos-aap-milestones']['callback']( $email )['data'] );
			if ( $erased['done'] ) { break; }
		}
		$this->assertTrue( $erased['done'] );
		$this->assertFalse( metadata_exists( 'user', $user, YoOhw_COS_AAP_Integration::MILESTONE_META ) );

		$unlinked = self::factory()->user->create( array( 'role' => 'customer' ) );
		$unlinked_email = get_userdata( $unlinked )->user_email;
		$unlinked_id = YoOhw_COS_Customers::create_customer( array( 'wp_user_id' => $unlinked, 'email' => $unlinked_email ) );
		$emit( $unlinked, 'aap_email_verified' );
		$this->assertTrue( metadata_exists( 'user', $unlinked, YoOhw_COS_AAP_Integration::MILESTONE_META ) );
		$wpdb->update( YoOhw_COS_DB::customers_table(), array( 'wp_user_id' => $other ), array( 'id' => $unlinked_id ) );
		$this->assertSame( array( 'data' => array(), 'done' => true ), YoOhw_COS_AAP_Integration::export_milestones( $unlinked_email ), 'A profile reassigned to another account invalidates its old timeline.' );
		$wpdb->delete( YoOhw_COS_DB::customers_table(), array( 'id' => $unlinked_id ) );
		$this->assertSame( array( 'data' => array(), 'done' => true ), YoOhw_COS_AAP_Integration::export_milestones( $unlinked_email ), 'A permanently missing profile does not stall other privacy exporters.' );
		$broken_meta_query = static function ( $query ) use ( $unlinked ) {
			return 0 === strpos( $query, 'SELECT user_id, meta_key, meta_value FROM ' ) && false !== strpos( $query, 'user_id IN (' . $unlinked . ')' )
				? 'SELECT nonexistent_user_meta_probe' : $query;
		};
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', $broken_meta_query );
		try { $failed_erase = YoOhw_COS_Privacy_Erasure::erase( $unlinked_email ); }
		finally {
			remove_filter( 'query', $broken_meta_query );
			$wpdb->suppress_errors( $suppress );
		}
		$this->assertFalse( $failed_erase['done'] );
		wp_cache_delete( $unlinked, 'user_meta' );
		$this->assertTrue( metadata_exists( 'user', $unlinked, YoOhw_COS_AAP_Integration::MILESTONE_META ) );
		YoOhw_COS_Privacy_Erasure::erase( $unlinked_email );
		$this->assertFalse( metadata_exists( 'user', $unlinked, YoOhw_COS_AAP_Integration::MILESTONE_META ) );
		remove_role( 'aap_gold' );
	}

	public function test_optional_provider_identity_permissions_rendering_and_failure(): void {
		global $wpdb;
		delete_option( YoOhw_COS_Reset_Guard::OPTION );
		YoOhw_COS_Reset_Guard::init();
		$manager = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user = self::factory()->user->create( array( 'role' => 'customer', 'user_email' => 'aap-linked@example.test' ) );
		$other = self::factory()->user->create( array( 'role' => 'customer' ) );
		get_user_by( 'id', $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );
		$this->assertTrue( current_user_can( 'manage_woocommerce' ) );
		$id = YoOhw_COS_Customers::create_customer( array( 'wp_user_id' => $user, 'email' => 'different-contact@example.test' ) );
		$customer = YoOhw_COS_Customers::get_customer( $id );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( '', $this->render_panel( $customer ), 'Absent AAP must not add a broken panel.' );
		// An installed older AAP without availability support must stay hidden.
		if ( ! class_exists( 'YOAA_WC_Advanced_Accounts_Premium' ) ) { eval( 'class YOAA_WC_Advanced_Accounts_Premium {}' ); }
		$this->assertSame( '', $this->render_panel( $customer ) );
		require_once dirname( __DIR__ ) . '/fixtures/aap-summary-provider.php';
		$summary = array(
			'version' => 2, 'wp_user_id' => $user,
			'features' => array( 'email_verification' => true, 'phone_verification' => true, 'membership' => true, 'program' => true ),
			'verification' => array( 'email' => 'verified', 'phone' => 'unknown' ),
			'memberships' => array(
				array( 'role' => 'gold', 'label' => 'Gold <script>alert(1)</script>', 'effective' => true, 'unknown' => false, 'loyalty' => false,
					'sources' => array(
						array( 'type' => 'order', 'status' => 'active', 'effective' => true, 'end' => '2030-01-01 00:00:00', 'duration_type' => 'period' ),
						array( 'type' => 'order', 'status' => 'active', 'effective' => true, 'end' => '2020-01-01 00:00:00', 'duration_type' => 'unlimited' ),
						array( 'type' => 'subscription', 'status' => 'active', 'effective' => true, 'end' => '2021-01-01 00:00:00', 'duration_type' => 'period' ),
					) ),
				array( 'role' => 'expired', 'label' => 'Expired membership', 'effective' => false, 'unknown' => false, 'loyalty' => false, 'sources' => array() ),
				array( 'role' => 'legacy', 'label' => 'Legacy membership', 'effective' => false, 'unknown' => true, 'loyalty' => true, 'sources' => array() ),
			),
			'program' => array( 'status' => 'approved', 'title' => 'Trade <b>program</b>' ),
			'links' => array( 'account' => get_edit_user_link( $user ), 'program' => admin_url( 'users.php?page=aap-program-applications&customer=' . $user ) ),
			'internal_note' => 'DO-NOT-DISPLAY-PRIVATE-NOTE', 'otp' => 'DO-NOT-DISPLAY-SECRET',
		);
		WCAAP_Customer_Summary::$response = $summary;
		WCAAP_Customer_Summary::$calls = array();
		$before_customer = YoOhw_COS_Customers::get_customer( $id );
		$before_meta = get_user_meta( $user );
		$before_cron = get_option( 'cron' );
		$html = $this->render_panel( $customer );
		$this->assertSame( array( $user ), WCAAP_Customer_Summary::$calls );
		$this->assertStringContainsString( 'Verification', $html );
		$this->assertStringContainsString( 'Unknown', $html );
		$this->assertStringContainsString( 'Profile approved', $html );
		$this->assertStringContainsString( 'Ends: 2030-01-01', $html );
		$this->assertStringContainsString( 'No fixed end', $html );
		$this->assertStringContainsString( 'Term and renewal managed by subscription', $html );
		$this->assertStringNotContainsString( 'Ends: 2020', $html );
		$this->assertStringNotContainsString( 'Ends: 2021', $html );
		$this->assertStringContainsString( 'Inactive', $html );
		$this->assertStringContainsString( 'Unconfirmed', $html );
		$this->assertStringContainsString( 'Includes Loyalty access', $html );
		$this->assertStringContainsString( 'Manage account', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( 'DO-NOT-DISPLAY', $html );
		$this->assertSame( $before_customer, YoOhw_COS_Customers::get_customer( $id ) );
		$this->assertSame( $before_meta, get_user_meta( $user ) );
		$this->assertSame( $before_cron, get_option( 'cron' ) );

		// The real profile surface includes the panel in the existing side column.
		ob_start();
		try { YoOhw_COS_Customer_Profile::render( $id ); $profile = ob_get_contents(); }
		finally { ob_end_clean(); }
		$this->assertStringContainsString( 'yoohw-cos-profile-aap', $profile );
		$this->assertStringContainsString( 'Profile approved', $profile );

		// Guest/contact matches, nonexistent users, malformed IDs and stale/duplicate links never query AAP.
		$unlinked = $customer;
		$unlinked['wp_user_id'] = 0;
		$unlinked['email'] = 'aap-linked@example.test';
		$before_calls = WCAAP_Customer_Summary::$calls;
		foreach ( array( $unlinked, array_merge( $customer, array( 'wp_user_id' => 99999999 ) ), array_merge( $customer, array( 'wp_user_id' => $other ) ), array_merge( $customer, array( 'wp_user_id' => $user . 'bad' ) ) ) as $bad_link ) {
			$this->assertSame( '', $this->render_panel( $bad_link ) );
		}
		$wpdb->insert( YoOhw_COS_DB::customers_table(), array( 'wp_user_id' => $user, 'email' => 'aap-duplicate@example.test', 'created_at' => YoOhw_COS_DB::now(), 'updated_at' => YoOhw_COS_DB::now() ) );
		$duplicate = (int) $wpdb->insert_id;
		$this->assertGreaterThan( 0, $duplicate );
		$this->assertSame( '', $this->render_panel( $customer ) );
		$this->assertSame( $before_calls, WCAAP_Customer_Summary::$calls );
		$wpdb->delete( YoOhw_COS_DB::customers_table(), array( 'id' => $duplicate ) );

		$staff = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $staff );
		$this->assertSame( '', $this->render_panel( $customer ) );
		$crm_only = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $crm_only )->add_cap( 'manage_options' );
		wp_set_current_user( $crm_only );
		$this->assertSame( '', $this->render_panel( $customer ) );
		wp_get_current_user()->add_cap( 'manage_woocommerce' );
		$this->assertSame( '', $this->render_panel( $customer ) );
		$this->assertSame( $before_calls, WCAAP_Customer_Summary::$calls );
		wp_set_current_user( 0 );
		$this->assertSame( '', $this->render_panel( $customer ) );
		wp_set_current_user( $manager );

		$bad_summaries = array( null, new WP_Error( 'unavailable', 'PRIVATE-PROVIDER-ERROR' ), new RuntimeException( 'PRIVATE-PROVIDER-ERROR' ), array_merge( $summary, array( 'version' => 1 ) ), array_merge( $summary, array( 'wp_user_id' => $other ) ), array_merge( $summary, array( 'verification' => array( 'email' => true, 'phone' => 'verified' ) ) ), array_merge( $summary, array( 'memberships' => array( array( 'effective' => 'yes' ) ) ) ) );
		foreach ( $bad_summaries as $bad ) {
			WCAAP_Customer_Summary::$response = $bad;
			$html = $this->render_panel( $customer );
			$this->assertSame( '', $html );
			$this->assertStringNotContainsString( 'PRIVATE-PROVIDER-ERROR', $html );
			$this->assertStringNotContainsString( 'Profile approved', $html );
		}
		// Availability is authoritative even if a response contains retained legacy data.
		foreach ( array(
			array( 'email_verification' => true, 'phone_verification' => false, 'membership' => false, 'program' => false ),
			array( 'email_verification' => false, 'phone_verification' => true, 'membership' => false, 'program' => false ),
			array( 'email_verification' => false, 'phone_verification' => false, 'membership' => true, 'program' => false ),
			array( 'email_verification' => false, 'phone_verification' => false, 'membership' => false, 'program' => true ),
		) as $features ) {
			WCAAP_Customer_Summary::$response = array_merge( $summary, array( 'features' => $features ) );
			$html = $this->render_panel( $customer );
			$this->assertStringContainsString( 'yoohw-cos-profile-aap', $html );
			$this->assertSame( $features['email_verification'], false !== strpos( $html, '<dt>Email</dt>' ) );
			$this->assertSame( $features['phone_verification'], false !== strpos( $html, '<dt>Phone</dt>' ) );
			$this->assertSame( $features['membership'], false !== strpos( $html, 'Gold &lt;script&gt;' ) );
			$this->assertSame( $features['program'], false !== strpos( $html, 'Profile approved' ) );
			$this->assertSame( $features['program'], false !== strpos( $html, 'Review application' ) );
		}
		$off = array_fill_keys( array_keys( $summary['features'] ), false );
		WCAAP_Customer_Summary::$response = array_merge( $summary, array( 'features' => $off ) );
		$this->assertSame( '', $this->render_panel( $customer ), 'All-off response must not render any card or links.' );
		foreach ( array( array(), array( 'membership' => true ), array_merge( $off, array( 'program' => 'yes' ) ), $off + array( 'extra' => true ) ) as $invalid_features ) {
			WCAAP_Customer_Summary::$response = array_merge( $summary, array( 'features' => $invalid_features ) );
			$this->assertSame( '', $this->render_panel( $customer ) );
		}
		$summary['links'] = array( 'account' => 'https://attacker.example/wp-admin/user-edit.php', 'program' => admin_url( '../secret' ) );
		$summary['verification'] = array( 'email' => 'unverified', 'phone' => 'unknown' );
		$summary['memberships'] = array();
		$summary['program'] = array( 'status' => 'none', 'title' => '' );
		WCAAP_Customer_Summary::$response = $summary;
		$html = $this->render_panel( $customer );
		$this->assertStringContainsString( 'Not verified', $html );
		$this->assertStringContainsString( 'No Membership recorded', $html );
		$this->assertStringContainsString( 'Not submitted', $html );
		$this->assertStringNotContainsString( 'Manage account', $html );
		$this->assertStringNotContainsString( 'Review application', $html );
		WCAAP_Customer_Summary::$response = null;
		wp_set_current_user( 0 );
	}
}
