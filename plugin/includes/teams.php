<?php
// Sign up, team members and invites.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Makes the WordPress account. The email is also the login name.
function cp_create_client( $name, $email, $password ) {
	if ( '' === $name || ! is_email( $email ) ) {
		return new WP_Error( 'cp_fields', 'Please enter your name and a valid email.' );
	}
	if ( strlen( $password ) < 10 ) {
		return new WP_Error( 'cp_password', 'Please use a password with at least 10 characters.' );
	}
	if ( email_exists( $email ) || username_exists( $email ) ) {
		return new WP_Error( 'cp_email', 'That email already has an account. Please log in instead.' );
	}
	return wp_insert_user(
		array(
			'user_login'    => $email,
			'user_email'    => $email,
			'user_pass'     => $password,
			'display_name'  => $name,
			'first_name'    => $name,
			// WordPress would build this public name from the email.
			'user_nicename' => 'client-' . strtolower( wp_generate_password( 12, false ) ),
			'role'          => 'cp_client',
		)
	);
}

function cp_create_team( $name, $owner_id ) {
	global $wpdb;
	if ( '' === $name ) {
		return new WP_Error( 'cp_team_name', 'Please enter a business or team name.' );
	}
	if ( cp_get_user_team( $owner_id ) ) {
		return new WP_Error( 'cp_on_team', 'You are already on a team.' );
	}
	$wpdb->insert( cp_table( 'teams' ), array( 'name' => mb_substr( $name, 0, 190 ), 'created_at' => time() ) );
	$team_id = (int) $wpdb->insert_id;
	$added   = $wpdb->insert( cp_table( 'members' ), array( 'user_id' => $owner_id, 'team_id' => $team_id, 'role' => 'owner' ) );
	if ( ! $added ) {
		$wpdb->delete( cp_table( 'teams' ), array( 'id' => $team_id ) );
		return new WP_Error( 'cp_on_team', 'You are already on a team.' );
	}
	return $team_id;
}

function cp_get_members( $team_id ) {
	global $wpdb;
	return $wpdb->get_results(
		$wpdb->prepare(
			"SELECT m.user_id, m.role, u.display_name, u.user_email FROM " . cp_table( 'members' ) . " m INNER JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE m.team_id = %d ORDER BY m.role DESC, u.display_name",
			$team_id
		)
	);
}

function cp_get_invites( $team_id ) {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . cp_table( 'invites' ) . ' WHERE team_id = %d AND expires_at > %d ORDER BY id', $team_id, time() ) );
}

// Invites that haven't been used yet hold a seat too.
function cp_seats_used( $team_id ) {
	return count( cp_get_members( $team_id ) ) + count( cp_get_invites( $team_id ) );
}

function cp_invite_member( $team, $email ) {
	global $wpdb;
	if ( ! cp_is_owner( $team ) ) {
		return new WP_Error( 'cp_owner_only', 'Only the account owner can invite people.' );
	}
	if ( ! cp_team_has_access( $team ) ) {
		return new WP_Error( 'cp_lapsed', 'Your membership needs to be active to invite people.' );
	}
	$email = strtolower( $email );
	if ( ! is_email( $email ) ) {
		return new WP_Error( 'cp_fields', 'Please enter a valid email.' );
	}
	foreach ( cp_get_members( $team->id ) as $member ) {
		if ( strtolower( $member->user_email ) === $email ) {
			return new WP_Error( 'cp_on_team', 'That person is already on your team.' );
		}
	}
	// Inviting the same person again replaces the old link.
	$wpdb->delete( cp_table( 'invites' ), array( 'team_id' => $team->id, 'email' => $email ) );
	if ( cp_seats_used( $team->id ) >= CP_PLAN_SEATS ) {
		return new WP_Error( 'cp_seats', 'All ' . CP_PLAN_SEATS . ' seats are taken. Remove someone or cancel an invite first.' );
	}

	$token = bin2hex( random_bytes( 32 ) );
	$wpdb->insert(
		cp_table( 'invites' ),
		array(
			'team_id'    => $team->id,
			'email'      => $email,
			'token_hash' => hash( 'sha256', $token ),
			'expires_at' => time() + WEEK_IN_SECONDS,
		)
	);
	$link = add_query_arg( 'invite', $token, home_url( '/join/' ) );
	wp_mail( $email, 'Join ' . $team->name . ' on ' . get_bloginfo( 'name' ), "You've been invited to join {$team->name}.\n\nAccept the invite here:\n$link\n\nThe link works for 7 days." );
	return true;
}

// The invite for a link's token, or null when it's wrong, used or expired.
function cp_find_invite( $token ) {
	global $wpdb;
	if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
		return null;
	}
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . cp_table( 'invites' ) . ' WHERE token_hash = %s AND expires_at > %d', hash( 'sha256', $token ), time() ) );
}

function cp_accept_invite( $token, $user ) {
	global $wpdb;
	$invite = cp_find_invite( $token );
	if ( ! $invite ) {
		return new WP_Error( 'cp_invite', 'This invite link has expired or was already used. Ask for a new one.' );
	}
	// A forwarded link doesn't work for anyone else.
	if ( strtolower( $user->user_email ) !== $invite->email ) {
		return new WP_Error( 'cp_invite_email', 'This invite was sent to a different email address.' );
	}

	$current = cp_get_user_team( $user->ID );
	if ( $current ) {
		// Someone who signed up but never paid can still join. Their unused team is removed.
		$unused = 'owner' === $current->role && 'none' === $current->status && 1 === count( cp_get_members( $current->id ) ) && ! cp_get_team_files( $current->id );
		if ( ! $unused ) {
			return new WP_Error( 'cp_on_team', 'You are already on a team. Leave it before joining another one.' );
		}
		$wpdb->delete( cp_table( 'members' ), array( 'user_id' => $user->ID ) );
		$wpdb->delete( cp_table( 'teams' ), array( 'id' => $current->id ) );
	}

	// Deleting first means the link works once, even if it's clicked twice at the same moment.
	if ( ! $wpdb->delete( cp_table( 'invites' ), array( 'id' => $invite->id ) ) ) {
		return new WP_Error( 'cp_invite', 'This invite link was already used.' );
	}
	$wpdb->insert( cp_table( 'members' ), array( 'user_id' => $user->ID, 'team_id' => $invite->team_id, 'role' => 'member' ) );
	return true;
}

function cp_cancel_invite( $team, $invite_id ) {
	global $wpdb;
	if ( ! cp_is_owner( $team ) ) {
		return new WP_Error( 'cp_owner_only', 'Only the account owner can cancel invites.' );
	}
	// team_id is part of the match, so an id from another team does nothing.
	$wpdb->delete( cp_table( 'invites' ), array( 'id' => $invite_id, 'team_id' => $team->id ) );
	return true;
}

// The owner can remove anyone else. A member can remove themselves (leave).
function cp_remove_member( $team, $actor_id, $user_id ) {
	global $wpdb;
	if ( ! $team || ( ! cp_is_owner( $team ) && $actor_id !== $user_id ) ) {
		return new WP_Error( 'cp_owner_only', 'Only the account owner can remove people.' );
	}
	if ( cp_is_owner( $team ) && $actor_id === $user_id ) {
		return new WP_Error( 'cp_owner_stays', 'The account owner can\'t be removed.' );
	}
	$wpdb->delete( cp_table( 'members' ), array( 'user_id' => $user_id, 'team_id' => $team->id, 'role' => 'member' ) );
	return true;
}

// Deleting a WordPress user also takes them off their team.
add_action( 'deleted_user', 'cp_forget_user' );
function cp_forget_user( $user_id ) {
	global $wpdb;
	$wpdb->delete( cp_table( 'members' ), array( 'user_id' => $user_id ) );
}
