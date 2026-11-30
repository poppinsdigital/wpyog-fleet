<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the Vehicle Finance view to the fleet frontend panel (the
 * [wpyog_fleet] shortcode app). The script injects a "Vehicle Finance"
 * sidebar item and view that reuse the panel's own theme classes, and talks
 * to the finance REST API with the logged-in user's cookie + REST nonce.
 */
class JFF_Panel {

	public function init() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'admin_menu', array( $this, 'admin_menu' ), 20 );
	}

	/**
	 * The finance screens live in the frontend panel, so the admin entry is a
	 * signpost: it sits with the rest of the Fleet menu and hands over to the
	 * panel with the Vehicle Finance view already open.
	 */
	public function admin_menu() {
		$hook = add_submenu_page(
			'wpyogfleet-dashboard',
			__( 'Vehicle Finance', 'wpyog-fleet' ),
			__( 'Vehicle Finance', 'wpyog-fleet' ),
			'wpyogfleet_manage',
			'wpyogfleet-finance',
			array( $this, 'render_admin_page' ),
			6 // just after Reports
		);
		if ( $hook ) {
			// Redirect from load-{hook}, which runs before any output.
			add_action( 'load-' . $hook, array( $this, 'maybe_redirect' ) );
		}
	}

	public function maybe_redirect() {
		$url = self::panel_page_url();
		if ( $url ) {
			wp_safe_redirect( $url . '#finance' );
			exit;
		}
	}

	/** Falls back to instructions when no page carries the panel shortcode. */
	public function render_admin_page() {
		echo '<div class="wrap"><h1>' . esc_html__( 'Vehicle Finance', 'wpyog-fleet' ) . '</h1>';
		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'Vehicle Finance runs inside the fleet panel. Add the [wpyog_fleet] shortcode to a published page, then open this menu item again.', 'wpyog-fleet' );
		echo '</p></div></div>';
	}

	/**
	 * The published page that renders the panel. Cached, and re-resolved
	 * whenever the cached page is gone or no longer published.
	 */
	public static function panel_page_url() {
		$cached = (int) get_option( 'wpyogfleet_panel_page_id' );
		if ( $cached && 'publish' === get_post_status( $cached ) ) {
			return get_permalink( $cached );
		}
		global $wpdb;
		$id = (int) $wpdb->get_var(
			"SELECT ID FROM {$wpdb->posts}
			 WHERE post_status = 'publish' AND post_type IN ('page','post')
			   AND post_content LIKE '%[wpyog_fleet%'
			 ORDER BY ID ASC LIMIT 1"
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $id ) {
			return '';
		}
		update_option( 'wpyogfleet_panel_page_id', $id, false );
		return get_permalink( $id );
	}

	public function enqueue() {
		if ( ! is_singular() ) {
			return;
		}
		global $post;
		if ( ! $post || strpos( $post->post_content, 'wpyog_fleet' ) === false ) {
			return;
		}
		if ( ! is_user_logged_in() || ! current_user_can( 'wpyogfleet_manage' ) ) {
			return;
		}

		// Version by file modified-time so every change busts the browser cache
		// (a fixed version string leaves stale CSS/JS cached after an update).
		$css = WPYOGFLEET_PLUGIN_DIR . 'public/css/jff-panel.css';
		$js  = WPYOGFLEET_PLUGIN_DIR . 'public/js/jff-panel.js';
		$cssv = file_exists( $css ) ? (string) filemtime( $css ) : WPYOGFLEET_VERSION;
		$jsv  = file_exists( $js ) ? (string) filemtime( $js ) : WPYOGFLEET_VERSION;

		wp_enqueue_style(
			'jff-panel',
			WPYOGFLEET_PLUGIN_URL . 'public/css/jff-panel.css',
			array( 'wpyogfleet-frontend' ),
			$cssv
		);
		wp_enqueue_script(
			'jff-panel',
			WPYOGFLEET_PLUGIN_URL . 'public/js/jff-panel.js',
			array( 'jquery', 'wpyogfleet-frontend' ),
			$jsv,
			true
		);

		$vehicles = array();
		foreach ( WPYOGFLEET_DB::get_vehicles() as $v ) {
			if ( isset( $v->owner_type ) && $v->owner_type === 'own' ) {
				$vehicles[] = array(
					'id'   => (int) $v->id,
					'name' => $v->vehicle_name . ( $v->registration_number ? ' · ' . $v->registration_number : '' ),
				);
			}
		}

		wp_localize_script( 'jff-panel', 'JFFPANEL', array(
			'rest'     => esc_url_raw( rest_url( JFF_REST::NS ) ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'currency' => '₹',
			'vehicles' => $vehicles,
			'caps'     => array(
				'entry'    => current_user_can( 'wpyogfleet_finance_entry' ),
				'withdraw' => current_user_can( 'wpyogfleet_finance_withdraw' ),
				'admin'    => current_user_can( 'wpyogfleet_finance_admin' ),
			),
		) );
	}
}
