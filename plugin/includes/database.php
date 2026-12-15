<?php
// The plugin's own tables. All times are Unix timestamps.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// cp_table( 'teams' ) gives "wp_cp_teams".
function cp_table( $name ) {
	global $wpdb;
	return $wpdb->prefix . 'cp_' . $name;
}

function cp_create_tables() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset = $wpdb->get_charset_collate();

	// One row per paying account.
	dbDelta( 'CREATE TABLE ' . cp_table( 'teams' ) . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		name varchar(190) NOT NULL,
		customer_id varchar(100) NOT NULL DEFAULT '',
		subscription_id varchar(100) NOT NULL DEFAULT '',
		status varchar(40) NOT NULL DEFAULT 'none',
		period_end bigint(20) NOT NULL DEFAULT 0,
		cancel_at_end tinyint(1) NOT NULL DEFAULT 0,
		created_at bigint(20) NOT NULL,
		PRIMARY KEY  (id),
		KEY subscription_id (subscription_id)
	) $charset;" );

	// user_id is the primary key, so the database itself stops anyone being on two teams.
	dbDelta( 'CREATE TABLE ' . cp_table( 'members' ) . " (
		user_id bigint(20) unsigned NOT NULL,
		team_id bigint(20) unsigned NOT NULL,
		role varchar(20) NOT NULL DEFAULT 'member',
		PRIMARY KEY  (user_id),
		KEY team_id (team_id)
	) $charset;" );

	// Only a hash of the invite token is kept, so a leaked database can't be used to join a team.
	dbDelta( 'CREATE TABLE ' . cp_table( 'invites' ) . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		team_id bigint(20) unsigned NOT NULL,
		email varchar(190) NOT NULL,
		token_hash char(64) NOT NULL,
		expires_at bigint(20) NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY token_hash (token_hash),
		KEY team_id (team_id)
	) $charset;" );

	dbDelta( 'CREATE TABLE ' . cp_table( 'files' ) . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		team_id bigint(20) unsigned NOT NULL,
		user_id bigint(20) unsigned NOT NULL,
		name varchar(190) NOT NULL,
		stored_name char(64) NOT NULL,
		size bigint(20) NOT NULL,
		note text NOT NULL,
		from_studio tinyint(1) NOT NULL DEFAULT 0,
		status varchar(20) NOT NULL DEFAULT 'uploading',
		created_at bigint(20) NOT NULL,
		PRIMARY KEY  (id),
		KEY team_id (team_id)
	) $charset;" );

	// Stripe can send the same event twice. Handled event ids are kept here.
	dbDelta( 'CREATE TABLE ' . cp_table( 'events' ) . " (
		event_id varchar(100) NOT NULL,
		type varchar(100) NOT NULL,
		created_at bigint(20) NOT NULL,
		PRIMARY KEY  (event_id)
	) $charset;" );

	// Chat counters, like "user:5:2026-12-13" or "team:2:2026-12".
	dbDelta( 'CREATE TABLE ' . cp_table( 'usage' ) . " (
		usage_key varchar(100) NOT NULL,
		used int(11) NOT NULL DEFAULT 0,
		PRIMARY KEY  (usage_key)
	) $charset;" );
}
