<?php
// Who can see what. Every page, file and chat question goes through these functions.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The business running the portal (site administrators).
function cp_is_studio( $user_id ) {
	return $user_id && user_can( $user_id, 'manage_options' );
}

function cp_get_team( $team_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . cp_table( 'teams' ) . ' WHERE id = %d', $team_id ) );
}

// The user's team, with their role on it, or null.
function cp_get_user_team( $user_id ) {
	global $wpdb;
	if ( ! $user_id ) {
		return null;
	}
	return $wpdb->get_row(
		$wpdb->prepare(
			'SELECT t.*, m.role FROM ' . cp_table( 'teams' ) . ' t INNER JOIN ' . cp_table( 'members' ) . ' m ON m.team_id = t.id WHERE m.user_id = %d',
			$user_id
		)
	);
}

// Paid up? Only "active" and "trialing" count, so a failed payment or a cancelled plan closes access.
function cp_team_has_access( $team ) {
	if ( ! $team || ! in_array( $team->status, array( 'active', 'trialing' ), true ) ) {
		return false;
	}
	// The end date is checked too, in case a webhook never arrives. A renewing plan gets one extra day for it.
	$extra = $team->cancel_at_end ? 0 : DAY_IN_SECONDS;
	return (int) $team->period_end + $extra > time();
}

function cp_user_has_access( $user_id ) {
	return cp_team_has_access( cp_get_user_team( $user_id ) );
}

function cp_is_owner( $team ) {
	return $team && 'owner' === $team->role;
}

// Clients use the portal pages, not wp-admin.
add_action( 'admin_init', 'cp_keep_clients_out_of_admin' );
function cp_keep_clients_out_of_admin() {
	if ( wp_doing_ajax() || current_user_can( 'edit_posts' ) || 'admin-post.php' === $GLOBALS['pagenow'] ) {
		return;
	}
	wp_safe_redirect( cp_url() );
	exit;
}

add_filter( 'show_admin_bar', 'cp_hide_admin_bar' );
function cp_hide_admin_bar( $show ) {
	return current_user_can( 'edit_posts' ) ? $show : false;
}
