<?php
/**
 * Plugin Name: Client Portal
 * Description: Memberships with yearly Stripe test billing, team invites, protected files and a members-only AI chat. A demo.
 * Version: 0.1.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Aaron Smith
 * License: GPL-2.0-or-later
 * Text Domain: client-portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CP_FILE', __FILE__ );
define( 'CP_VERSION', '0.1.0' );

// The plan. One yearly price, with room for a small team.
define( 'CP_PLAN_NAME', 'Yearly team membership' );
define( 'CP_PLAN_CENTS', 24000 );
define( 'CP_PLAN_SEATS', 5 );

// Chat limits. The AI plugin adds its own per-visitor limit and monthly spending cap on top.
define( 'CP_CHAT_USER_DAILY', 15 );
define( 'CP_CHAT_TEAM_MONTHLY', 200 );

// File limits.
define( 'CP_FILE_MAX', 200 * 1024 * 1024 );
define( 'CP_TEAM_STORAGE', 1024 * 1024 * 1024 );
define( 'CP_CHUNK', 1024 * 1024 );

foreach ( array( 'database', 'access', 'stripe', 'demo-billing', 'teams', 'files', 'guides', 'chat', 'pages', 'admin' ) as $cp_part ) {
	require __DIR__ . '/includes/' . $cp_part . '.php';
}

register_activation_hook( __FILE__, 'cp_activate' );
function cp_activate() {
	cp_create_tables();
	add_role( 'cp_client', 'Portal client', array( 'read' => true ) );
	if ( ! wp_next_scheduled( 'cp_daily_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cp_daily_cleanup' );
	}
}

register_deactivation_hook( __FILE__, 'cp_deactivate' );
function cp_deactivate() {
	wp_clear_scheduled_hook( 'cp_daily_cleanup' );
}
