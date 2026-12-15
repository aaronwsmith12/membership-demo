<?php
// Demo glue, only for the local site. Not part of the plugin.

if ( is_file( '/portal-config/keys.local.php' ) ) {
	require '/portal-config/keys.local.php';
}
define( 'CP_PRIVATE_DIR', '/portal-files' );

// The demo can't send email, so messages are kept for Client Portal > Demo mailbox instead.
add_filter( 'pre_wp_mail', 'cp_demo_catch_mail', 10, 2 );
function cp_demo_catch_mail( $sent, $mail ) {
	$box = get_option( 'cp_demo_mailbox', array() );
	array_unshift( $box, array( 'to' => $mail['to'], 'subject' => $mail['subject'], 'message' => $mail['message'], 'time' => time() ) );
	update_option( 'cp_demo_mailbox', array_slice( $box, 0, 50 ), false );
	return true;
}

add_action( 'admin_menu', 'cp_demo_mailbox_menu', 20 );
function cp_demo_mailbox_menu() {
	add_submenu_page( 'client-portal', 'Demo mailbox', 'Demo mailbox', 'manage_options', 'cp-demo-mailbox', 'cp_demo_mailbox_page' );
}

function cp_demo_mailbox_page() {
	echo '<div class="wrap"><h1>Demo mailbox</h1><p>Emails the site would have sent, newest first.</p>';
	foreach ( get_option( 'cp_demo_mailbox', array() ) as $mail ) {
		echo '<div class="card" style="max-width:800px"><p><strong>' . esc_html( $mail['subject'] ) . '</strong><br>To ' . esc_html( implode( ', ', (array) $mail['to'] ) ) . ', ' . esc_html( wp_date( 'M j, g:i a', $mail['time'] ) ) . '</p><div>' . wp_kses_post( make_clickable( nl2br( esc_html( $mail['message'] ) ) ) ) . '</div></div>';
	}
	echo '</div>';
}
