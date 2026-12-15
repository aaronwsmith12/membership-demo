<?php
// The portal's pages and forms. [client_portal view="files"], plus [client_portal_join] and [client_portal_login].

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function cp_views() {
	return array(
		'home'    => 'Overview',
		'files'   => 'Files',
		'guides'  => 'Guides',
		'chat'    => 'Ask AI',
		'team'    => 'Team',
		'billing' => 'Billing',
	);
}

function cp_url( $view = 'home', $args = array() ) {
	$path = 'home' === $view ? '/portal/' : '/portal/' . $view . '/';
	return $args ? add_query_arg( $args, home_url( $path ) ) : home_url( $path );
}

function cp_notices() {
	return array(
		'welcome'        => 'Your account is ready. Start the yearly plan to open everything up.',
		'joined'         => 'You joined the team.',
		'checkout_done'  => 'Thanks. Your payment went through, and your membership opens as soon as Stripe confirms it. That usually takes a few seconds.',
		'billing_saved'  => 'Billing updated.',
		'invited'        => 'Invite sent.',
		'invite_removed' => 'Invite cancelled.',
		'member_removed' => 'That person no longer has access.',
		'left'           => 'You left the team.',
		'file_deleted'   => 'File deleted.',
		'uploaded'       => 'File uploaded.',
	);
}

// A form's hidden fields: which action it is, and a nonce so other websites can't submit it.
function cp_form_fields( $action ) {
	return '<input type="hidden" name="cp_action" value="' . esc_attr( $action ) . '">' . wp_nonce_field( 'cp_' . $action, 'cp_nonce', false, false );
}

function cp_button_form( $action, $label, $fields = array(), $class = 'cp-link' ) {
	$html = '<form method="post" class="cp-inline">' . cp_form_fields( $action );
	foreach ( $fields as $name => $value ) {
		$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
	}
	return $html . '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
}

function cp_post( $name ) {
	return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) ) : '';
}

// Passwords are passed on exactly as typed.
function cp_post_password() {
	return isset( $_POST['password'] ) && is_string( $_POST['password'] ) ? wp_unslash( $_POST['password'] ) : '';
}

add_action( 'template_redirect', 'cp_handle_forms', 5 );
function cp_handle_forms() {
	global $cp_error;
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['cp_action'] ) ) {
		return;
	}
	nocache_headers();
	$action = sanitize_key( cp_post( 'cp_action' ) );
	if ( ! wp_verify_nonce( cp_post( 'cp_nonce' ), 'cp_' . $action ) ) {
		$cp_error = 'That form expired. Please try again.';
		return;
	}
	$result = cp_run_action( $action );
	if ( is_wp_error( $result ) ) {
		$cp_error = $result->get_error_message(); // Shown above the form when the page loads.
		return;
	}
	// Only the Stripe actions may leave this site, and only to Stripe.
	if ( in_array( $action, array( 'checkout', 'billing_portal' ), true ) && preg_match( '#^https://[a-z]+\.stripe\.com/#', $result ) ) {
		wp_redirect( $result, 303 );
	} else {
		wp_safe_redirect( $result, 303 );
	}
	exit;
}

// Does one form action. Returns where to go next, or a WP_Error.
function cp_run_action( $action ) {
	$user  = wp_get_current_user();
	$token = cp_post( 'invite' );

	if ( 'login' === $action ) {
		$signed_in = wp_signon(
			array(
				'user_login'    => cp_post( 'email' ),
				'user_password' => cp_post_password(),
				'remember'      => false,
			)
		);
		if ( is_wp_error( $signed_in ) ) {
			return new WP_Error( 'cp_login', 'That email and password don\'t match.' ); // Doesn't say which one is wrong.
		}
		if ( $token ) {
			return add_query_arg( 'invite', $token, home_url( '/join/' ) );
		}
		return cp_is_studio( $signed_in->ID ) ? admin_url( 'admin.php?page=client-portal' ) : cp_url();
	}

	if ( 'join' === $action ) {
		if ( $user->ID ) {
			return new WP_Error( 'cp_logged_in', 'You are already logged in.' );
		}
		$invite = $token ? cp_find_invite( $token ) : null;
		if ( $token && ! $invite ) {
			return new WP_Error( 'cp_invite', 'This invite link has expired or was already used. Ask for a new one.' );
		}
		if ( ! $invite && '' === cp_post( 'team' ) ) {
			return new WP_Error( 'cp_team_name', 'Please enter a business or team name.' );
		}
		// With an invite, the email comes from the invite, not the form.
		$user_id = cp_create_client( cp_post( 'full_name' ), $invite ? $invite->email : strtolower( cp_post( 'email' ) ), cp_post_password() );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		$result = $invite ? cp_accept_invite( $token, get_userdata( $user_id ) ) : cp_create_team( cp_post( 'team' ), $user_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id );
		return $invite ? cp_url( 'home', array( 'notice' => 'joined' ) ) : cp_url( 'billing', array( 'notice' => 'welcome' ) );
	}

	if ( ! $user->ID ) {
		return new WP_Error( 'cp_login', 'Please log in first.' );
	}
	$team = cp_get_user_team( $user->ID );
	$done = null;
	$next = '';

	switch ( $action ) {
		case 'accept_invite':
			$done = cp_accept_invite( $token, $user );
			$next = cp_url( 'home', array( 'notice' => 'joined' ) );
			break;
		case 'create_team':
			$done = cp_create_team( cp_post( 'team' ), $user->ID );
			$next = cp_url( 'billing' );
			break;
		case 'invite_member':
			$done = cp_invite_member( $team, cp_post( 'email' ) );
			$next = cp_url( 'team', array( 'notice' => 'invited' ) );
			break;
		case 'cancel_invite':
			$done = cp_cancel_invite( $team, (int) cp_post( 'id' ) );
			$next = cp_url( 'team', array( 'notice' => 'invite_removed' ) );
			break;
		case 'remove_member':
			$done = cp_remove_member( $team, $user->ID, (int) cp_post( 'id' ) );
			$next = (int) cp_post( 'id' ) === $user->ID ? cp_url( 'home', array( 'notice' => 'left' ) ) : cp_url( 'team', array( 'notice' => 'member_removed' ) );
			break;
		case 'delete_file':
			$file = cp_get_file( (int) cp_post( 'id' ) );
			if ( ! $file || ! cp_can_delete_file( $user->ID, $file ) ) {
				return new WP_Error( 'cp_file', 'File not found.' );
			}
			cp_delete_file( $file );
			return cp_url( 'files', array( 'notice' => 'file_deleted' ) );
		case 'checkout':
		case 'billing_portal':
		case 'demo_billing':
			if ( ! cp_is_owner( $team ) ) {
				return new WP_Error( 'cp_owner_only', 'Only the account owner can change billing.' );
			}
			if ( 'checkout' === $action ) {
				return cp_start_checkout( $team, $user );
			}
			if ( 'billing_portal' === $action ) {
				return cp_open_billing_portal( $team );
			}
			$done = cp_demo_billing_event( $team, cp_post( 'change' ) );
			$next = cp_url( 'billing', array( 'notice' => 'billing_saved' ) );
			break;
		default:
			return new WP_Error( 'cp_unknown', 'Unknown action.' );
	}
	return is_wp_error( $done ) ? $done : $next;
}

// Portal pages are personal, so they must never be cached. Logged-out visitors go to the login page.
add_action( 'template_redirect', 'cp_protect_pages', 6 );
function cp_protect_pages() {
	$post = get_queried_object();
	if ( ! $post instanceof WP_Post || ! preg_match( '/\[client_portal[\s_\]]/', $post->post_content ) ) {
		return;
	}
	nocache_headers();
	header( 'Referrer-Policy: same-origin' ); // Keeps invite links out of other sites' logs.
	if ( preg_match( '/\[client_portal[\s\]]/', $post->post_content ) && ! is_user_logged_in() ) {
		wp_safe_redirect( home_url( '/login/' ) );
		exit;
	}
}

add_action( 'wp_enqueue_scripts', 'cp_register_assets' );
add_action( 'admin_enqueue_scripts', 'cp_register_assets' );
function cp_register_assets() {
	$url = plugin_dir_url( CP_FILE ) . 'assets/';
	wp_register_style( 'cp-portal', $url . 'portal.css', array(), CP_VERSION );
	wp_register_script( 'cp-upload', $url . 'upload.js', array(), CP_VERSION, true );
	wp_add_inline_script(
		'cp-upload',
		'window.cpUpload = ' . wp_json_encode( array( 'url' => rest_url( 'client-portal/v1/uploads' ), 'nonce' => wp_create_nonce( 'wp_rest' ), 'max' => CP_FILE_MAX ) ) . ';',
		'before'
	);
}

// The message at the top of a page: an error from the form just sent, or a "saved" note.
function cp_messages() {
	global $cp_error;
	if ( $cp_error ) {
		return '<p class="cp-message cp-message--error" role="alert">' . esc_html( $cp_error ) . '</p>';
	}
	$code    = isset( $_GET['notice'] ) ? sanitize_key( $_GET['notice'] ) : '';
	$notices = cp_notices();
	return isset( $notices[ $code ] ) ? '<p class="cp-message" role="status">' . esc_html( $notices[ $code ] ) . '</p>' : '';
}

function cp_field( $name, $label, $type = 'text', $attrs = '', $hint = '' ) {
	$value = 'password' === $type ? '' : cp_post( $name );
	$html  = '<p class="cp-field"><label for="cp-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>';
	$html .= '<input type="' . esc_attr( $type ) . '" id="cp-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" ' . $attrs . ( $hint ? ' aria-describedby="cp-' . esc_attr( $name ) . '-hint"' : '' ) . ' required>';
	if ( $hint ) {
		$html .= '<span class="cp-hint" id="cp-' . esc_attr( $name ) . '-hint">' . esc_html( $hint ) . '</span>';
	}
	return $html . '</p>';
}

add_shortcode( 'client_portal_login', 'cp_render_login' );
function cp_render_login() {
	wp_enqueue_style( 'cp-portal' );
	if ( is_user_logged_in() ) {
		return '<div class="cp"><p>You\'re logged in. <a href="' . esc_url( cp_url() ) . '">Go to your portal</a></p></div>';
	}
	$token = isset( $_GET['invite'] ) ? sanitize_key( $_GET['invite'] ) : '';
	return '<div class="cp cp--narrow">' . cp_messages() . '<form method="post" class="cp-card">' . cp_form_fields( 'login' )
		. ( $token ? '<input type="hidden" name="invite" value="' . esc_attr( $token ) . '">' : '' )
		. cp_field( 'email', 'Email', 'text', 'autocomplete="username"' )
		. cp_field( 'password', 'Password', 'password', 'autocomplete="current-password"' )
		. '<button type="submit" class="cp-button">Log in</button></form>'
		. '<p><a href="' . esc_url( wp_lostpassword_url() ) . '">Forgot your password?</a> <a href="' . esc_url( home_url( '/join/' ) ) . '">Create an account</a></p></div>';
}

add_shortcode( 'client_portal_join', 'cp_render_join' );
function cp_render_join() {
	wp_enqueue_style( 'cp-portal' );
	$token  = isset( $_GET['invite'] ) ? sanitize_key( $_GET['invite'] ) : '';
	$invite = $token ? cp_find_invite( $token ) : null;
	$html   = '<div class="cp cp--narrow">' . cp_messages();

	if ( $token && ! $invite ) {
		return $html . '<p>This invite link has expired or was already used. Ask the person who invited you for a new one.</p></div>';
	}
	if ( $invite ) {
		$team  = cp_get_team( $invite->team_id );
		$html .= '<p class="cp-lead">You\'ve been invited to join <strong>' . esc_html( $team->name ) . '</strong>.</p>';
	}
	if ( is_user_logged_in() ) {
		if ( $invite ) {
			return $html . cp_button_form( 'accept_invite', 'Join this team', array( 'invite' => $token ), 'cp-button' ) . '</div>';
		}
		return $html . '<p>You\'re logged in. <a href="' . esc_url( cp_url() ) . '">Go to your portal</a></p></div>';
	}

	$html .= '<form method="post" class="cp-card">' . cp_form_fields( 'join' );
	// Not called "name", because WordPress reads that as a page to look up and answers 404.
	$html .= cp_field( 'full_name', 'Your name', 'text', 'autocomplete="name" maxlength="100"' );
	if ( $invite ) {
		$html .= '<input type="hidden" name="invite" value="' . esc_attr( $token ) . '"><p class="cp-field"><span class="cp-label">Email</span>' . esc_html( $invite->email ) . '</p>';
	} else {
		$html .= cp_field( 'email', 'Email', 'email', 'autocomplete="email"' ) . cp_field( 'team', 'Business or team name', 'text', 'autocomplete="organization" maxlength="100"' );
	}
	$html .= cp_field( 'password', 'Password', 'password', 'autocomplete="new-password" minlength="10"', 'At least 10 characters.' );
	$html .= '<button type="submit" class="cp-button">' . ( $invite ? 'Create account and join' : 'Create account' ) . '</button></form>';

	$login = $invite ? add_query_arg( 'invite', $token, home_url( '/login/' ) ) : home_url( '/login/' );
	return $html . '<p>Already have an account? <a href="' . esc_url( $login ) . '">Log in</a></p></div>';
}

add_shortcode( 'client_portal', 'cp_render_portal' );
function cp_render_portal( $atts ) {
	$atts = shortcode_atts( array( 'view' => 'home' ), $atts, 'client_portal' );
	$view = isset( cp_views()[ $atts['view'] ] ) ? $atts['view'] : 'home';
	$user = wp_get_current_user();
	if ( ! $user->ID ) {
		return '';
	}
	wp_enqueue_style( 'cp-portal' );
	$team = cp_get_user_team( $user->ID );

	$html = '<div class="cp">';
	if ( ! $team ) {
		$html .= cp_messages();
		if ( cp_is_studio( $user->ID ) ) {
			return $html . '<p>You run this portal. <a href="' . esc_url( admin_url( 'admin.php?page=client-portal' ) ) . '">Open the admin page</a></p></div>';
		}
		return $html . '<p>You\'re not on a team. Start your own, or open an invite link someone sent you.</p><form method="post" class="cp-card cp--narrow">' . cp_form_fields( 'create_team' ) . cp_field( 'team', 'Business or team name', 'text', 'maxlength="100"' ) . '<button type="submit" class="cp-button">Start a team</button></form></div>';
	}

	$html .= '<nav class="cp-tabs" aria-label="Portal"><ul>';
	foreach ( cp_views() as $id => $label ) {
		$html .= '<li><a href="' . esc_url( cp_url( $id ) ) . '"' . ( $id === $view ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
	}
	$html .= '</ul></nav>' . cp_messages();

	// Billing and the team list stay open to lapsed members, so they can renew. Everything else closes.
	if ( ! cp_team_has_access( $team ) && ! in_array( $view, array( 'billing', 'team' ), true ) ) {
		$html .= '<div class="cp-card"><h2>Your membership isn\'t active</h2><p>Files, guides and the chat open again once the plan is paid. Nothing has been deleted.</p>';
		$html .= cp_is_owner( $team ) ? '<p><a class="cp-button" href="' . esc_url( cp_url( 'billing' ) ) . '">Go to billing</a></p>' : '<p>The account owner can renew it from the Billing page.</p>';
		return $html . '</div></div>';
	}
	return $html . call_user_func( 'cp_view_' . $view, $team, $user ) . '</div>';
}

function cp_date( $time ) {
	return wp_date( 'F j, Y', (int) $time );
}

function cp_view_home( $team, $user ) {
	$files = cp_get_team_files( $team->id );
	$keys  = cp_chat_keys( $user->ID, $team->id );
	$html  = '<h2>Hello, ' . esc_html( $user->display_name ) . '</h2><dl class="cp-facts">';
	$html .= '<div><dt>Team</dt><dd>' . esc_html( $team->name ) . '</dd></div>';
	$html .= '<div><dt>' . ( $team->cancel_at_end ? 'Access ends' : 'Renews' ) . '</dt><dd>' . esc_html( cp_date( $team->period_end ) ) . '</dd></div>';
	$html .= '<div><dt>Seats used</dt><dd>' . cp_seats_used( $team->id ) . ' of ' . CP_PLAN_SEATS . '</dd></div>';
	$html .= '<div><dt>Chat questions today</dt><dd>' . cp_usage( $keys['user'] ) . ' of ' . CP_CHAT_USER_DAILY . '</dd></div></dl>';
	$html .= '<h3>Latest files</h3>' . cp_file_table( array_slice( $files, 0, 5 ), $user->ID, false );
	return $html;
}

function cp_file_table( $files, $user_id, $actions = true ) {
	if ( ! $files ) {
		return '<p>No files yet.</p>';
	}
	$statuses = cp_file_statuses();
	$html     = '<div class="cp-scroll"><table class="cp-table"><thead><tr><th scope="col">File</th><th scope="col">From</th><th scope="col">Added</th><th scope="col">Status</th>' . ( $actions ? '<th scope="col"><span class="cp-hidden">Actions</span></th>' : '' ) . '</tr></thead><tbody>';
	foreach ( $files as $file ) {
		$sender = get_userdata( $file->user_id );
		$from   = $file->from_studio ? get_bloginfo( 'name' ) : ( $sender ? $sender->display_name : 'Former member' );
		$html  .= '<tr><td><a href="' . esc_url( cp_download_url( $file ) ) . '">' . esc_html( $file->name ) . '</a> <span class="cp-hint">' . esc_html( size_format( $file->size ) ) . '</span>' . ( $file->note ? '<div class="cp-hint">' . nl2br( esc_html( $file->note ) ) . '</div>' : '' ) . '</td>';
		$html  .= '<td>' . esc_html( $from ) . '</td><td>' . esc_html( cp_date( $file->created_at ) ) . '</td><td><span class="cp-status cp-status--' . esc_attr( $file->status ) . '">' . esc_html( $statuses[ $file->status ] ?? $file->status ) . '</span></td>';
		if ( $actions ) {
			$html .= '<td>' . ( cp_can_delete_file( $user_id, $file ) ? cp_button_form( 'delete_file', 'Delete', array( 'id' => $file->id ) ) : '' ) . '</td>';
		}
		$html .= '</tr>';
	}
	return $html . '</tbody></table></div>';
}

// Used here and on the admin page. $teams adds a "send to" list for the studio.
function cp_upload_form( $done_url, $teams = array() ) {
	wp_enqueue_script( 'cp-upload' );
	$types = cp_file_types();
	$html  = '<form class="cp-card cp-upload" data-done="' . esc_url( $done_url ) . '">';
	if ( $teams ) {
		$html .= '<p class="cp-field"><label for="cp-upload-team">Send to</label><select id="cp-upload-team" name="team_id">';
		foreach ( $teams as $team ) {
			$html .= '<option value="' . (int) $team->id . '">' . esc_html( $team->name ) . '</option>';
		}
		$html .= '</select></p>';
	}
	$html .= '<p class="cp-field"><label for="cp-upload-file">File</label><input type="file" id="cp-upload-file" name="file" accept=".' . esc_attr( implode( ',.', $types ) ) . '" aria-describedby="cp-upload-hint" required><span class="cp-hint" id="cp-upload-hint">' . esc_html( strtoupper( implode( ', ', $types ) ) . ', up to ' . size_format( CP_FILE_MAX ) ) . '</span></p>';
	$html .= '<p class="cp-field"><label for="cp-upload-note">Instructions (optional)</label><textarea id="cp-upload-note" name="note" rows="3" maxlength="2000"></textarea></p>';
	return $html . '<button type="submit" class="cp-button button button-primary">Upload file</button> <progress max="100" value="0" aria-label="Upload progress" hidden></progress><p class="cp-upload__status" role="status"></p></form>';
}

function cp_view_files( $team, $user ) {
	return '<p>Only your team and ' . esc_html( get_bloginfo( 'name' ) ) . ' can open these.</p>' . cp_upload_form( cp_url( 'files', array( 'notice' => 'uploaded' ) ) ) . cp_file_table( cp_get_team_files( $team->id ), $user->ID );
}

function cp_view_guides() {
	$id = isset( $_GET['guide'] ) ? absint( $_GET['guide'] ) : 0;
	if ( $id ) {
		$guide = get_post( $id );
		if ( ! $guide || 'cp_guide' !== $guide->post_type || 'publish' !== $guide->post_status ) {
			return '<p>Guide not found. <a href="' . esc_url( cp_url( 'guides' ) ) . '">See all guides</a></p>';
		}
		return '<article><h2>' . esc_html( $guide->post_title ) . '</h2>' . wp_kses_post( wpautop( do_blocks( $guide->post_content ) ) ) . '</article><p><a href="' . esc_url( cp_url( 'guides' ) ) . '">All guides</a></p>';
	}
	$html = '<ul class="cp-guides">';
	foreach ( get_posts( array( 'post_type' => 'cp_guide', 'numberposts' => 100, 'orderby' => 'title', 'order' => 'ASC' ) ) as $guide ) {
		$html .= '<li><a href="' . esc_url( get_permalink( $guide ) ) . '">' . esc_html( $guide->post_title ) . '</a><br>' . esc_html( get_the_excerpt( $guide ) ) . '</li>';
	}
	return $html . '</ul>';
}

function cp_view_chat( $team, $user ) {
	if ( ! cp_chat_ready() ) {
		return '<p>The chat is off because the Ask This Site plugin isn\'t active.</p>';
	}
	$keys = cp_chat_keys( $user->ID, $team->id );
	$html = '<p>Answers come only from the approved member guides, with links to the ones used.</p>';
	if ( '' === ats_api_key() ) {
		$html .= '<p class="cp-message">Demo mode: there\'s no AI key yet, so you\'ll get a labeled sample taken from the best matching guide.</p>';
	}
	$html .= '<p class="cp-hint">Used so far: ' . cp_usage( $keys['user'] ) . ' of your ' . CP_CHAT_USER_DAILY . ' questions today, ' . cp_usage( $keys['team'] ) . ' of your team\'s ' . CP_CHAT_TEAM_MONTHLY . ' this month.</p>';
	return $html . cp_chat_box();
}

function cp_view_team( $team, $user ) {
	$owner = cp_is_owner( $team );
	$html  = '<h2>' . esc_html( $team->name ) . '</h2><p>' . cp_seats_used( $team->id ) . ' of ' . CP_PLAN_SEATS . ' seats used.</p>';
	$html .= '<div class="cp-scroll"><table class="cp-table"><thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col"><span class="cp-hidden">Actions</span></th></tr></thead><tbody>';
	foreach ( cp_get_members( $team->id ) as $member ) {
		$self   = (int) $member->user_id === $user->ID;
		$button = '';
		if ( 'owner' !== $member->role && ( $owner || $self ) ) {
			$button = cp_button_form( 'remove_member', $self ? 'Leave team' : 'Remove', array( 'id' => $member->user_id ) );
		}
		$html .= '<tr><td>' . esc_html( $member->display_name ) . '</td><td>' . esc_html( $member->user_email ) . '</td><td>' . ( 'owner' === $member->role ? 'Owner' : 'Member' ) . '</td><td>' . $button . '</td></tr>';
	}
	foreach ( cp_get_invites( $team->id ) as $invite ) {
		$html .= '<tr><td>Invited</td><td>' . esc_html( $invite->email ) . '</td><td>Until ' . esc_html( cp_date( $invite->expires_at ) ) . '</td><td>' . ( $owner ? cp_button_form( 'cancel_invite', 'Cancel invite', array( 'id' => $invite->id ) ) : '' ) . '</td></tr>';
	}
	$html .= '</tbody></table></div>';
	if ( $owner && cp_team_has_access( $team ) ) {
		$html .= '<form method="post" class="cp-card cp--narrow"><h3>Invite someone</h3>' . cp_form_fields( 'invite_member' ) . cp_field( 'email', 'Their email', 'email' ) . '<button type="submit" class="cp-button">Send invite</button></form>';
	}
	return $html;
}

function cp_view_billing( $team, $user ) {
	$mode   = cp_stripe_mode();
	$owner  = cp_is_owner( $team );
	$price  = '$' . number_format( CP_PLAN_CENTS / 100 );
	$access = cp_team_has_access( $team );

	if ( $owner && 'demo' === $mode && isset( $_GET['demo_checkout'] ) && cp_can_start_plan( $team ) ) {
		return '<div class="cp-card cp--narrow"><h2>Demo checkout</h2><p>With Stripe test keys, this step is Stripe\'s own payment page. No card is needed here and nothing is charged.</p><p><strong>' . esc_html( CP_PLAN_NAME ) . '</strong><br>' . esc_html( $price ) . ' a year</p>' . cp_button_form( 'demo_billing', 'Pay ' . $price . ' (demo)', array( 'change' => 'pay' ), 'cp-button' ) . ' <a href="' . esc_url( cp_url( 'billing' ) ) . '">Go back</a></div>';
	}

	if ( $access ) {
		$state = $team->cancel_at_end ? 'Cancelled. You keep access until ' . cp_date( $team->period_end ) . '.' : 'Active. Renews on ' . cp_date( $team->period_end ) . '.';
	} elseif ( in_array( $team->status, array( 'past_due', 'unpaid' ), true ) ) {
		$state = 'The last payment failed. Update your card to open the portal again.';
	} elseif ( 'none' === $team->status ) {
		$state = 'No plan yet.';
	} else {
		$state = 'Your plan has ended.';
	}

	$html = '<div class="cp-card"><h3>' . esc_html( CP_PLAN_NAME ) . '</h3><p>' . esc_html( $price ) . ' a year for up to ' . CP_PLAN_SEATS . ' people.</p><p><strong>' . esc_html( $state ) . '</strong></p>';
	if ( ! $owner ) {
		return $html . '<p>Only the account owner can change billing.</p></div>';
	}
	if ( 'broken' === $mode ) {
		return $html . '<p>Billing is not set up correctly. The site owner needs to check the Stripe keys.</p></div>';
	}
	if ( cp_can_start_plan( $team ) ) {
		$html .= cp_button_form( 'checkout', 'Start yearly plan', array(), 'cp-button' );
	} elseif ( 'test' === $mode ) {
		$html .= cp_button_form( 'billing_portal', 'Manage billing', array(), 'cp-button' );
	}
	$html .= '</div>';

	if ( 'demo' === $mode && ! cp_can_start_plan( $team ) ) {
		$html .= '<div class="cp-card"><h3>Demo controls</h3><p>These stand in for Stripe. Each one sends a signed webhook event through the same code a real one uses.</p><div class="cp-row">';
		foreach ( array( 'renew' => 'Payment goes through', 'fail' => 'Payment fails', 'cancel_later' => 'Cancel at year end', 'cancel_now' => 'Plan ends now' ) as $change => $label ) {
			$html .= cp_button_form( 'demo_billing', $label, array( 'change' => $change ), 'cp-button cp-button--plain' );
		}
		$html .= '</div></div>';
	}
	return $html;
}
