<?php
defined( 'ABSPATH' ) || exit;

final class YoOhw_COS_Loader {

	public static function activate(): void {
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-install.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-db.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-migration-runner.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-email-notifications.php';
		YoOhw_COS_Install::install();
		YoOhw_COS_Email_Notifications::activate();
	}

	public static function deactivate(): void {
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-email-notifications.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-migration-runner.php';
		YoOhw_COS_Email_Notifications::deactivate();
		wp_clear_scheduled_hook( YoOhw_COS_Migration_Runner::HOOK );
		wp_clear_scheduled_hook( 'yoohw_cos_retry_order_sync' );
		wp_clear_scheduled_hook( 'yoohw_cos_refresh_risk_score_cache' );
		wp_clear_scheduled_hook( 'yoohw_cos_backfill_loyalty_history' );
		wp_clear_scheduled_hook( 'yoohw_cos_reassociate_premium_checkout_events' );
	}

	public static function init(): void {
		self::includes();
		YoOhw_COS_Reset_Guard::init();
		if ( is_admin() ) {
			YoOhw_COS_Flash_Notices::init();
			YoOhw_COS_Notice_Preferences::init();
		}
		YoOhw_COS_Privacy_Exporter::init();
		YoOhw_COS_Privacy_Erasure::init();
		add_action( 'deleted_user', array( 'YoOhw_COS_AAP_Integration', 'delete_milestones' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( 'YoOhw_COS_AAP_Integration', 'register_milestone_exporter' ) );

		YoOhw_COS_Intelligence::init();
		YoOhw_COS_Install::maybe_update();
		YoOhw_COS_Migration_Runner::init();

		if ( ! self::is_woocommerce_active() ) {
			if ( is_admin() ) {
				add_action( 'admin_notices', array( __CLASS__, 'render_woocommerce_missing_notice' ) );
			}

			return;
		}

		YoOhw_COS_Events::init();
		YoOhw_COS_AAP_Integration::init();
		YoOhw_COS_Customers::init();
		YoOhw_COS_Tags::init();
		YoOhw_COS_Notes::init();
		YoOhw_COS_Tasks::init();
		YoOhw_COS_Email_Notifications::init();
		YoOhw_COS_Blacklist_Manager_Integration::init();
		YoOhw_COS_Blacklist_Manager_Premium_Integration::init();
		YoOhw_COS_Segments::init();
		YoOhw_COS_Loyalty_Integration::init();

		if ( is_admin() ) {
			YoOhw_COS_Admin_Menu::init();
			YoOhw_COS_Admin_Tools::init();
			YoOhw_COS_Order_Admin::init();
		}
	}

	private static function includes(): void {
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-install.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-db.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-commerce-metrics-policy.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-rfm.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-extensions.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-customer-facts.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-attention.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-reset-guard.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-customer-identity.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-commerce-aggregates.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-migration-runner.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-notification-ledger.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-integrations.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-aap-integration.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-customer-query.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-saved-views.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-privacy-exporter.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-dependent-data.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-privacy-erasure.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-events.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-customers.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-tags.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-notes.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-tasks.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-overview.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-diagnostics.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-email-notifications.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-intelligence.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-blacklist-manager-integration.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-blacklist-manager-premium-integration.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-segments.php';
		require_once YOOHW_COS_PATH . 'includes/class-yoohw-cos-loyalty-integration.php';

		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-admin-ui.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-flash-notices.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-notice-preferences.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-customers-list.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-customer-exporter.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-customer-profile.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-tags-list.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-segments-list.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-activity-list.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-tasks-list.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-admin-menu.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-admin-tools.php';
		require_once YOOHW_COS_PATH . 'admin/class-yoohw-cos-order-admin.php';
	}

	private static function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce' ) || function_exists( 'WC' );
	}

	public static function render_woocommerce_missing_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'YoOhw Customer Intelligence for WooCommerce requires WooCommerce to be active.', 'yoohw-customer-intelligence' );
		echo '</p></div>';
	}
}
