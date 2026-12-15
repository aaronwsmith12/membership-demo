<?php
// The studio's side: every client's files, teams and setup status, under "Client Portal" in wp-admin.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_menu', 'cp_add_admin_page' );
function cp_add_admin_page() {
	add_menu_page( 'Client Portal', 'Client Portal', 'manage_options', 'client-portal', 'cp_render_admin_page', 'dashicons-portfolio', 26 );
	add_submenu_page( 'client-portal', 'Client files', 'Client files', 'manage_options', 'client-portal', 'cp_render_admin_page' );
}

function cp_render_admin_page() {
	global $wpdb;
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$teams    = $wpdb->get_results( 'SELECT * FROM ' . cp_table( 'teams' ) . ' ORDER BY name' );
	$names    = wp_list_pluck( $teams, 'name', 'id' );
	$files    = $wpdb->get_results( 'SELECT * FROM ' . cp_table( 'files' ) . " WHERE status <> 'uploading' ORDER BY id DESC LIMIT 200" );
	$billing  = array(
		'demo'   => 'Demo mode. No Stripe keys, so payments are simulated.',
		'test'   => 'Connected with Stripe test keys.',
		'broken' => 'Not working. Both a test secret key (sk_test_ or rk_test_) and a webhook secret (whsec_) are needed. Live keys are refused.',
	);
	$storage  = cp_private_dir();
	wp_enqueue_style( 'cp-portal' );
	?>
	<div class="wrap">
		<h1>Client Portal</h1>
		<table class="widefat striped" style="max-width:800px">
			<tbody>
				<tr><th scope="row">Stripe</th><td><?php echo esc_html( $billing[ cp_stripe_mode() ] ); ?></td></tr>
				<tr><th scope="row">Webhook address</th><td><code><?php echo esc_html( rest_url( 'client-portal/v1/stripe-webhook' ) ); ?></code></td></tr>
				<tr><th scope="row">File storage</th><td><?php echo esc_html( is_wp_error( $storage ) ? $storage->get_error_message() : 'Ready, outside the website folder.' ); ?></td></tr>
				<tr><th scope="row">AI chat</th><td><?php echo esc_html( ! cp_chat_ready() ? 'Off. The Ask This Site plugin is not active.' : ( ats_api_key() ? 'On, with a Claude API key.' : 'Demo mode. No Claude API key.' ) ); ?></td></tr>
			</tbody>
		</table>

		<h2>Client files</h2>
		<table class="widefat striped">
			<thead><tr><th scope="col">File</th><th scope="col">Team</th><th scope="col">From</th><th scope="col">Instructions</th><th scope="col">Added</th><th scope="col">Status</th></tr></thead>
			<tbody>
			<?php if ( ! $files ) : ?>
				<tr><td colspan="6">No files yet.</td></tr>
			<?php endif; ?>
			<?php foreach ( $files as $file ) : ?>
				<?php $sender = get_userdata( $file->user_id ); ?>
				<tr>
					<td><a href="<?php echo esc_url( cp_download_url( $file ) ); ?>"><?php echo esc_html( $file->name ); ?></a> (<?php echo esc_html( size_format( $file->size ) ); ?>)</td>
					<td><?php echo esc_html( $names[ $file->team_id ] ?? '' ); ?></td>
					<td><?php echo esc_html( $file->from_studio ? 'Us' : ( $sender ? $sender->display_name : 'Former member' ) ); ?></td>
					<td><?php echo nl2br( esc_html( $file->note ) ); ?></td>
					<td><?php echo esc_html( cp_date( $file->created_at ) ); ?></td>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="cp_file_status">
							<input type="hidden" name="id" value="<?php echo (int) $file->id; ?>">
							<?php wp_nonce_field( 'cp_file_status_' . $file->id ); ?>
							<select name="status" aria-label="Status of <?php echo esc_attr( $file->name ); ?>">
								<?php foreach ( cp_file_statuses() as $id => $label ) : ?>
									<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $file->status, $id ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<button type="submit" class="button">Save</button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h2>Send a file to a client</h2>
		<?php echo $teams ? cp_upload_form( admin_url( 'admin.php?page=client-portal' ), $teams ) : '<p>No teams yet.</p>'; ?>

		<h2>Teams</h2>
		<table class="widefat striped">
			<thead><tr><th scope="col">Team</th><th scope="col">People</th><th scope="col">Plan</th><th scope="col">Access</th><th scope="col">Paid until</th></tr></thead>
			<tbody>
			<?php foreach ( $teams as $team ) : ?>
				<tr>
					<td><?php echo esc_html( $team->name ); ?></td>
					<td><?php echo esc_html( implode( ', ', wp_list_pluck( cp_get_members( $team->id ), 'display_name' ) ) ); ?></td>
					<td><?php echo esc_html( $team->status . ( $team->cancel_at_end ? ', ends at period end' : '' ) ); ?></td>
					<td><?php echo cp_team_has_access( $team ) ? 'Open' : 'Closed'; ?></td>
					<td><?php echo $team->period_end ? esc_html( cp_date( $team->period_end ) ) : ''; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
}

add_action( 'admin_post_cp_file_status', 'cp_save_file_status' );
function cp_save_file_status() {
	global $wpdb;
	$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	$status = isset( $_POST['status'] ) ? sanitize_key( $_POST['status'] ) : '';
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'cp_file_status_' . $id );
	$file = cp_get_file( $id );
	if ( $file && 'uploading' !== $file->status && isset( cp_file_statuses()[ $status ] ) ) {
		$wpdb->update( cp_table( 'files' ), array( 'status' => $status ), array( 'id' => $id ) );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=client-portal' ) );
	exit;
}
