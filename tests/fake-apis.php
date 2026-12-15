<?php
// Tests only. Answers calls to Stripe and Claude, so nothing leaves this computer.
// Scenario switches are read from options, set through /?fake_set=name&value=... on the test site.

add_action( 'init', function () {
	if ( isset( $_GET['fake_set'] ) ) {
		update_option( 'fake_' . sanitize_key( $_GET['fake_set'] ), json_decode( wp_unslash( $_GET['value'] ), true ) );
		wp_die( 'ok', '', array( 'response' => 200 ) );
	}
	if ( isset( $_GET['fake_calls'] ) ) {
		wp_send_json( get_option( 'fake_calls', array() ) );
	}
}, 1 );

add_filter( 'pre_http_request', function ( $reply, $args, $url ) {
	if ( false === strpos( $url, 'api.stripe.com' ) && false === strpos( $url, 'api.anthropic.com' ) ) {
		return new WP_Error( 'offline', 'Tests run offline.' );
	}
	$calls   = get_option( 'fake_calls', array() );
	$calls[] = array( 'method' => $args['method'], 'url' => $url, 'body' => is_string( $args['body'] ) ? json_decode( $args['body'], true ) : $args['body'], 'version' => $args['headers']['Stripe-Version'] ?? '' );
	update_option( 'fake_calls', $calls );
	$send = function ( $code, $data ) {
		return array( 'headers' => array(), 'body' => wp_json_encode( $data ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	};

	if ( false !== strpos( $url, 'api.anthropic.com' ) ) {
		if ( get_option( 'fake_claude_down' ) ) {
			return $send( 529, array( 'error' => array( 'message' => 'Overloaded' ) ) );
		}
		return $send( 200, array( 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'text', 'text' => 'Fake Claude answer.' ) ), 'usage' => array( 'input_tokens' => 100, 'output_tokens' => 10 ) ) );
	}
	if ( get_option( 'fake_stripe_down' ) ) {
		return $send( 500, array( 'error' => array( 'message' => 'Down' ) ) );
	}
	if ( false !== strpos( $url, 'checkout/sessions' ) ) {
		return $send( 200, array( 'url' => 'https://checkout.stripe.com/c/pay/cs_test_fake' ) );
	}
	if ( false !== strpos( $url, 'billing_portal/sessions' ) ) {
		return $send( 200, array( 'url' => 'https://billing.stripe.com/p/session/test_fake' ) );
	}
	if ( false !== strpos( $url, '/subscriptions/' ) ) {
		return $send( 200, get_option( 'fake_subscription' ) );
	}
	return $send( 404, array() );
}, 10, 3 );

// Turns off the AI plugin's own per-address limit, so the portal's limits can be tested alone.
if ( get_option( 'fake_no_address_limit' ) ) {
	add_filter( 'pre_transient_ats_rl_' . md5( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ), function () {
		return '0';
	} );
}
