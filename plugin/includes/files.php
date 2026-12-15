<?php
// Protected files. They're stored outside the website folder, so no web address points at them.
// The only way to one is the download link below, which checks access every time.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function cp_file_statuses() {
	return array(
		'received'    => 'Received',
		'in_progress' => 'In progress',
		'done'        => 'Done',
	);
}

function cp_file_types() {
	return array( 'pdf', 'png', 'jpg', 'jpeg', 'zip', 'stl' );
}

// The private folder, or a WP_Error. Set CP_PRIVATE_DIR in wp-config.php to choose it.
function cp_private_dir() {
	$dir = defined( 'CP_PRIVATE_DIR' ) ? CP_PRIVATE_DIR : dirname( untrailingslashit( ABSPATH ) ) . '/client-portal-files';
	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
	}
	$real = realpath( $dir );
	$web  = trailingslashit( realpath( ABSPATH ) );
	if ( ! $real || ! is_writable( $real ) ) {
		return new WP_Error( 'cp_storage', 'File storage is not set up.', array( 'status' => 500 ) );
	}
	// Refuse to store client files anywhere the web server could hand them out directly.
	if ( 0 === strpos( trailingslashit( $real ), $web ) ) {
		return new WP_Error( 'cp_storage', 'File storage must be outside the website folder.', array( 'status' => 500 ) );
	}
	return $real;
}

// stored_name is always 64 random hex characters, never anything the client typed.
function cp_file_path( $file ) {
	$dir = cp_private_dir();
	return is_wp_error( $dir ) ? $dir : $dir . '/' . $file->stored_name;
}

function cp_get_file( $file_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . cp_table( 'files' ) . ' WHERE id = %d', $file_id ) );
}

function cp_get_team_files( $team_id ) {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . cp_table( 'files' ) . " WHERE team_id = %d AND status <> 'uploading' ORDER BY id DESC", $team_id ) );
}

// The one rule for files: the studio, or a paid-up member of the team the file belongs to.
function cp_can_read_file( $user_id, $file ) {
	if ( cp_is_studio( $user_id ) ) {
		return true;
	}
	$team = cp_get_user_team( $user_id );
	return $team && (int) $team->id === (int) $file->team_id && cp_team_has_access( $team );
}

function cp_download_url( $file ) {
	return add_query_arg( 'portal_file', $file->id, home_url( '/' ) );
}

add_action( 'template_redirect', 'cp_serve_file', 1 );
function cp_serve_file() {
	if ( ! isset( $_GET['portal_file'] ) ) {
		return;
	}
	nocache_headers();
	$file = cp_get_file( absint( $_GET['portal_file'] ) );
	$path = $file && 'uploading' !== $file->status && cp_can_read_file( get_current_user_id(), $file ) ? cp_file_path( $file ) : '';

	// Missing and not allowed get the same reply, so nobody can work out which file numbers exist.
	if ( ! is_string( $path ) || '' === $path || ! is_file( $path ) ) {
		wp_die( 'File not found.', 'File not found', array( 'response' => 404 ) );
	}

	while ( ob_get_level() ) {
		ob_end_clean();
	}
	// Always a download, never opened in the browser, so an uploaded file can't run as a page on this site.
	header( 'Content-Type: application/octet-stream' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Length: ' . filesize( $path ) );
	header( 'Content-Disposition: attachment; filename="' . preg_replace( '/[^A-Za-z0-9._-]/', '_', $file->name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $file->name ) );
	readfile( $path );
	exit;
}

// Uploads come in 1 MB pieces, so big files work even where the server only allows small uploads.
// 1. POST /uploads with the name and size. 2. POST /uploads/ID/chunk?offset=N until it's all there.
add_action( 'rest_api_init', 'cp_register_upload_routes' );
function cp_register_upload_routes() {
	$signed_in = function () {
		return cp_is_studio( get_current_user_id() ) || cp_user_has_access( get_current_user_id() );
	};
	register_rest_route(
		'client-portal/v1',
		'/uploads',
		array(
			'methods'             => 'POST',
			'permission_callback' => $signed_in,
			'callback'            => 'cp_start_upload',
			'args'                => array(
				'name'    => array( 'type' => 'string', 'required' => true ),
				'size'    => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ),
				'note'    => array( 'type' => 'string', 'default' => '' ),
				'team_id' => array( 'type' => 'integer', 'default' => 0 ),
			),
		)
	);
	register_rest_route(
		'client-portal/v1',
		'/uploads/(?P<id>\d+)/chunk',
		array(
			'methods'             => 'POST',
			'permission_callback' => $signed_in,
			'callback'            => 'cp_receive_chunk',
			'args'                => array(
				'offset' => array( 'type' => 'integer', 'required' => true, 'minimum' => 0 ),
			),
		)
	);
}

function cp_start_upload( WP_REST_Request $request ) {
	global $wpdb;
	$user_id = get_current_user_id();
	$studio  = cp_is_studio( $user_id );
	$team    = $studio ? cp_get_team( $request['team_id'] ) : cp_get_user_team( $user_id ); // Clients can't pick a team.
	if ( ! $team ) {
		return new WP_Error( 'cp_team', 'Choose a team for this file.', array( 'status' => 400 ) );
	}

	$name = sanitize_file_name( $request['name'] );
	$type = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
	if ( ! in_array( $type, cp_file_types(), true ) || strlen( $name ) > 190 ) {
		return new WP_Error( 'cp_type', 'That file type is not accepted. Use ' . strtoupper( implode( ', ', cp_file_types() ) ) . '.', array( 'status' => 400 ) );
	}
	if ( $request['size'] > CP_FILE_MAX ) {
		return new WP_Error( 'cp_size', 'Files can be up to ' . size_format( CP_FILE_MAX ) . '.', array( 'status' => 400 ) );
	}
	$used = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(size) FROM ' . cp_table( 'files' ) . ' WHERE team_id = %d', $team->id ) );
	if ( $used + $request['size'] > CP_TEAM_STORAGE ) {
		return new WP_Error( 'cp_storage_full', 'This team\'s storage is full. Delete some files first.', array( 'status' => 400 ) );
	}
	$dir = cp_private_dir();
	if ( is_wp_error( $dir ) ) {
		return $dir;
	}

	$stored = bin2hex( random_bytes( 32 ) );
	if ( false === file_put_contents( $dir . '/' . $stored, '' ) ) {
		return new WP_Error( 'cp_storage', 'The file could not be saved.', array( 'status' => 500 ) );
	}
	$wpdb->insert(
		cp_table( 'files' ),
		array(
			'team_id'     => $team->id,
			'user_id'     => $user_id,
			'name'        => $name,
			'stored_name' => $stored,
			'size'        => $request['size'],
			'note'        => mb_substr( sanitize_textarea_field( $request['note'] ), 0, 2000 ),
			'from_studio' => $studio ? 1 : 0,
			'created_at'  => time(),
		)
	);
	return array( 'id' => (int) $wpdb->insert_id, 'chunk' => CP_CHUNK );
}

function cp_receive_chunk( WP_REST_Request $request ) {
	global $wpdb;
	$file    = cp_get_file( $request['id'] );
	$user_id = get_current_user_id();
	// Only the person who started an upload can add to it, and only while they can still read that team's files.
	if ( ! $file || 'uploading' !== $file->status || (int) $file->user_id !== $user_id || ! cp_can_read_file( $user_id, $file ) ) {
		return new WP_Error( 'cp_upload', 'Upload not found.', array( 'status' => 404 ) );
	}
	$path = cp_file_path( $file );
	if ( is_wp_error( $path ) ) {
		return $path;
	}
	$data   = $request->get_body();
	$length = strlen( $data );
	if ( ! $length || $length > CP_CHUNK || $request['offset'] + $length > (int) $file->size ) {
		return new WP_Error( 'cp_chunk', 'Wrong piece size.', array( 'status' => 400 ) );
	}

	$handle = fopen( $path, 'r+b' );
	if ( ! $handle ) {
		return new WP_Error( 'cp_storage', 'The file could not be saved.', array( 'status' => 500 ) );
	}
	flock( $handle, LOCK_EX );
	fseek( $handle, 0, SEEK_END );
	if ( ftell( $handle ) !== $request['offset'] ) {
		fclose( $handle );
		return new WP_Error( 'cp_offset', 'That piece is out of order.', array( 'status' => 409 ) );
	}
	$written = fwrite( $handle, $data );
	fclose( $handle );
	if ( $written !== $length ) {
		return new WP_Error( 'cp_storage', 'The file could not be saved.', array( 'status' => 500 ) );
	}

	$received = $request['offset'] + $length;
	if ( $received < (int) $file->size ) {
		return array( 'received' => $received, 'done' => false );
	}

	if ( ! cp_contents_match( $path, $file->name ) ) {
		cp_delete_file( $file );
		return new WP_Error( 'cp_contents', 'The file\'s contents don\'t match its type.', array( 'status' => 400 ) );
	}
	$wpdb->update( cp_table( 'files' ), array( 'status' => $file->from_studio ? 'done' : 'received' ), array( 'id' => $file->id ) );
	cp_email_about_file( $file );
	return array( 'received' => $received, 'done' => true );
}

// Checks the first bytes, so a renamed program isn't accepted as a PDF. STL has no fixed marker.
function cp_contents_match( $path, $name ) {
	$marks = array(
		'pdf'  => '%PDF-',
		'png'  => "\x89PNG",
		'jpg'  => "\xFF\xD8\xFF",
		'jpeg' => "\xFF\xD8\xFF",
		'zip'  => 'PK',
	);
	$type  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
	$start = (string) file_get_contents( $path, false, null, 0, 8 );
	return ! isset( $marks[ $type ] ) || 0 === strpos( $start, $marks[ $type ] );
}

// Tells both sides. The email has the file's name but never the file or a link that works without logging in.
function cp_email_about_file( $file ) {
	$team   = cp_get_team( $file->team_id );
	$sender = get_userdata( $file->user_id );
	$site   = get_bloginfo( 'name' );
	if ( $file->from_studio ) {
		$to = wp_list_pluck( cp_get_members( $team->id ), 'user_email' );
		foreach ( $to as $email ) {
			wp_mail( $email, "New file from $site", "{$file->name} is ready for {$team->name}.\n\nLog in to download it:\n" . cp_url( 'files' ) );
		}
		return;
	}
	wp_mail( $sender->user_email, "We received {$file->name}", "Thanks. Your file {$file->name} reached $site.\n\nFollow its progress here:\n" . cp_url( 'files' ) );
	wp_mail( get_option( 'admin_email' ), "New file from {$team->name}", "{$sender->display_name} uploaded {$file->name}.\n\nInstructions:\n" . ( $file->note ? $file->note : 'None' ) . "\n\n" . admin_url( 'admin.php?page=client-portal' ) );
}

function cp_delete_file( $file ) {
	global $wpdb;
	$path = cp_file_path( $file );
	if ( is_string( $path ) && is_file( $path ) ) {
		unlink( $path );
	}
	$wpdb->delete( cp_table( 'files' ), array( 'id' => $file->id ) );
}

// Clients can delete what they uploaded. The account owner can delete anything on the team.
function cp_can_delete_file( $user_id, $file ) {
	if ( ! cp_can_read_file( $user_id, $file ) ) {
		return false;
	}
	return cp_is_studio( $user_id ) || (int) $file->user_id === (int) $user_id || cp_is_owner( cp_get_user_team( $user_id ) );
}

// Once a day: remove uploads that were never finished, expired invites and old counters.
add_action( 'cp_daily_cleanup', 'cp_cleanup' );
function cp_cleanup() {
	global $wpdb;
	$stale = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . cp_table( 'files' ) . " WHERE status = 'uploading' AND created_at < %d", time() - DAY_IN_SECONDS ) );
	foreach ( $stale as $file ) {
		cp_delete_file( $file );
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . cp_table( 'invites' ) . ' WHERE expires_at < %d', time() ) );
	// Stripe stops retrying after a few days, so 60 days of event ids is plenty.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . cp_table( 'events' ) . ' WHERE created_at < %d', time() - 60 * DAY_IN_SECONDS ) );
}
