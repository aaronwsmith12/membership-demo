<?php
// Members-only guides. They're also what the AI chat answers from, once a guide is ticked as approved.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', 'cp_register_guides' );
function cp_register_guides() {
	register_post_type(
		'cp_guide',
		array(
			'labels'       => array(
				'name'          => 'Guides',
				'singular_name' => 'Guide',
				'add_new_item'  => 'Add guide',
				'edit_item'     => 'Edit guide',
			),
			// Not public: no page of its own, no search results, feed, sitemap or REST route that could leak it.
			'public'       => false,
			'show_ui'      => true,
			'show_in_menu' => 'client-portal',
			'show_in_rest' => false,
			'supports'     => array( 'title', 'editor', 'excerpt' ),
		)
	);
}

// Links to a guide (the AI chat's sources use these) go to the portal page, which checks access.
add_filter( 'post_type_link', 'cp_guide_link', 10, 2 );
function cp_guide_link( $link, $post ) {
	return 'cp_guide' === $post->post_type ? cp_url( 'guides', array( 'guide' => $post->ID ) ) : $link;
}

add_action( 'add_meta_boxes_cp_guide', 'cp_add_guide_box' );
function cp_add_guide_box() {
	add_meta_box( 'cp-guide-chat', 'AI chat', 'cp_render_guide_box', 'cp_guide', 'side' );
}

function cp_render_guide_box( $post ) {
	wp_nonce_field( 'cp_guide_chat', 'cp_guide_nonce' );
	echo '<label><input type="checkbox" name="cp_chat_approved" value="1" ' . checked( get_post_meta( $post->ID, '_cp_chat_approved', true ), '1', false ) . '> The AI chat may answer from this guide</label>';
}

add_action( 'save_post_cp_guide', 'cp_save_guide_box' );
function cp_save_guide_box( $post_id ) {
	$nonce = isset( $_POST['cp_guide_nonce'] ) ? sanitize_key( $_POST['cp_guide_nonce'] ) : '';
	if ( ! wp_verify_nonce( $nonce, 'cp_guide_chat' ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	update_post_meta( $post_id, '_cp_chat_approved', empty( $_POST['cp_chat_approved'] ) ? '0' : '1' );
}
