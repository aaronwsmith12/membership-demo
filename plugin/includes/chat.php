<?php
// Puts the Ask This Site plugin (a separate plugin, not changed) inside the portal.
// On its own its chat is open to every visitor and answers from public pages. Here it's for paid-up
// members only, answers only from approved guides, and has limits per person and per team.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function cp_chat_ready() {
	return function_exists( 'ats_render_chat' ) && function_exists( 'ats_handle_question' );
}

function cp_chat_keys( $user_id, $team_id ) {
	return array(
		'user' => 'user:' . $user_id . ':' . wp_date( 'Y-m-d' ),
		'team' => 'team:' . $team_id . ':' . wp_date( 'Y-m' ),
	);
}

function cp_usage( $key ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT used FROM ' . cp_table( 'usage' ) . ' WHERE usage_key = %s', $key ) );
}

// Takes one from the limit. The check and the count happen in a single query, so several questions
// sent at the same moment can't slip past it.
function cp_usage_take( $key, $limit ) {
	global $wpdb;
	$table = cp_table( 'usage' );
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (usage_key, used) VALUES (%s, 0)", $key ) );
	return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE $table SET used = used + 1 WHERE usage_key = %s AND used < %d", $key, $limit ) );
}

function cp_usage_give_back( $key ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . cp_table( 'usage' ) . ' SET used = used - 1 WHERE usage_key = %s AND used > 0', $key ) );
}

// Matched on the function that answers, so it holds however the route is reached.
function cp_is_chat_request( $handler ) {
	return isset( $handler['callback'] ) && 'ats_handle_question' === $handler['callback'];
}

// Runs before the chat plugin sees the question. Returning an error stops it there.
add_filter( 'rest_request_before_callbacks', 'cp_guard_chat', 10, 2 );
function cp_guard_chat( $response, $handler ) {
	if ( ! cp_is_chat_request( $handler ) || is_wp_error( $response ) ) {
		return $response;
	}
	$user_id = get_current_user_id();
	$team    = cp_get_user_team( $user_id );
	if ( ! cp_team_has_access( $team ) ) {
		return new WP_Error( 'cp_members_only', 'The chat is for active members.', array( 'status' => $user_id ? 403 : 401 ) );
	}
	$keys = cp_chat_keys( $user_id, $team->id );
	if ( ! cp_usage_take( $keys['user'], CP_CHAT_USER_DAILY ) ) {
		return new WP_Error( 'cp_chat_limit', 'You have used your ' . CP_CHAT_USER_DAILY . ' questions for today. Please come back tomorrow.', array( 'status' => 429 ) );
	}
	if ( ! cp_usage_take( $keys['team'], CP_CHAT_TEAM_MONTHLY ) ) {
		cp_usage_give_back( $keys['user'] );
		return new WP_Error( 'cp_chat_limit', 'Your team has used its questions for this month.', array( 'status' => 429 ) );
	}
	add_action( 'pre_get_posts', 'cp_search_guides_only' );
	return $response;
}

// Questions that fail don't count against the limit.
add_filter( 'rest_request_after_callbacks', 'cp_after_chat', 10, 2 );
function cp_after_chat( $response, $handler ) {
	// The search filter is only on when the question got past the checks above.
	if ( cp_is_chat_request( $handler ) && remove_action( 'pre_get_posts', 'cp_search_guides_only' ) && is_wp_error( $response ) ) {
		$keys = cp_chat_keys( get_current_user_id(), cp_get_user_team( get_current_user_id() )->id );
		cp_usage_give_back( $keys['user'] );
		cp_usage_give_back( $keys['team'] );
	}
	return $response;
}

// Points the chat plugin's page search at approved guides instead of posts and pages.
function cp_search_guides_only( $query ) {
	if ( '' === (string) $query->get( 's' ) ) {
		return;
	}
	$query->set( 'post_type', 'cp_guide' );
	$query->set( 'post_status', 'publish' );
	$query->set( 'meta_key', '_cp_chat_approved' );
	$query->set( 'meta_value', '1' );
}

// The chat box, with the login check WordPress needs added to its address.
function cp_chat_box() {
	$box = ats_render_chat(
		array(
			'title'       => 'Ask the guides',
			'placeholder' => 'What would you like to know?',
		)
	);
	wp_add_inline_script(
		'ats-chat',
		'( function () { var url = new URL( window.atsChat.url ); url.searchParams.set( "_wpnonce", ' . wp_json_encode( wp_create_nonce( 'wp_rest' ) ) . ' ); window.atsChat.url = url.toString(); } )();',
		'before'
	);
	return $box;
}
