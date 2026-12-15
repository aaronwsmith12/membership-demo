<?php
add_action( 'after_setup_theme', 'proofmark_setup' );
function proofmark_setup() {
	add_theme_support( 'title-tag' );
}

add_action( 'wp_enqueue_scripts', 'proofmark_styles' );
function proofmark_styles() {
	wp_enqueue_style( 'proofmark', get_stylesheet_uri(), array(), '0.1.0' );
}

// The round crosshair printers use to line up colors.
function proofmark_mark( $size ) {
	return '<svg width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 32 32" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><circle cx="16" cy="16" r="9"/><path d="M16 1v30M1 16h30"/></svg>';
}
