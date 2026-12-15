<?php
// Stripe Checkout, the billing portal and webhooks. Uses WordPress's own HTTP functions, no Stripe library.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 'demo' = no keys, 'test' = Stripe test keys, 'broken' = half set up or a live key.
// Keys only come from constants (wp-config.php or keys.local.php), never the database.
function cp_stripe_mode() {
	$key    = defined( 'CP_STRIPE_SECRET_KEY' ) ? CP_STRIPE_SECRET_KEY : '';
	$secret = defined( 'CP_STRIPE_WEBHOOK_SECRET' ) ? CP_STRIPE_WEBHOOK_SECRET : '';
	if ( '' === $key && '' === $secret ) {
		return 'demo';
	}
	// This is a demo, so a live key is refused. It can never take real money.
	if ( preg_match( '/^(sk|rk)_test_/', $key ) && 0 === strpos( $secret, 'whsec_' ) ) {
		return 'test';
	}
	return 'broken';
}

// Calls the Stripe API. Returns the decoded reply, or a WP_Error.
function cp_stripe_request( $method, $path, $params = array() ) {
	$response = wp_remote_request(
		'https://api.stripe.com/v1/' . $path,
		array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization'  => 'Bearer ' . CP_STRIPE_SECRET_KEY,
				'Stripe-Version' => '2025-03-31.basil',
			),
			'body'    => $params,
		)
	);

	// Clients get a plain message. The real reason goes to the error log.
	$failed = new WP_Error( 'cp_stripe', 'Billing is unavailable right now. Please try again in a few minutes.' );
	if ( is_wp_error( $response ) ) {
		error_log( 'Client Portal: ' . $response->get_error_message() );
		return $failed;
	}
	$code = wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 200 !== $code || ! is_array( $data ) ) {
		error_log( 'Client Portal: Stripe error ' . $code . ' ' . ( $data['error']['message'] ?? '' ) );
		return $failed;
	}
	return $data;
}

// True when the team should start a new plan rather than fix the one it has.
function cp_can_start_plan( $team ) {
	if ( 'test' === cp_stripe_mode() && 0 === strpos( $team->subscription_id, 'sub_demo_' ) ) {
		return true; // A sample plan from demo mode can be replaced with a Stripe one.
	}
	return in_array( $team->status, array( 'none', 'canceled', 'incomplete', 'incomplete_expired' ), true );
}

// Returns the address of Stripe's payment page, or a WP_Error.
function cp_start_checkout( $team, $user ) {
	if ( ! cp_can_start_plan( $team ) ) {
		return new WP_Error( 'cp_has_plan', 'Your team already has a plan. Use Manage billing to change it.' );
	}
	if ( 'demo' === cp_stripe_mode() ) {
		return cp_url( 'billing', array( 'demo_checkout' => 1 ) );
	}
	if ( 'test' !== cp_stripe_mode() ) {
		return new WP_Error( 'cp_stripe_setup', 'Billing is not set up correctly. The site owner needs to check the Stripe keys.' );
	}

	$params = array(
		'mode'                => 'subscription',
		'client_reference_id' => $team->id,
		'line_items'          => array(
			array(
				'quantity'   => 1,
				'price_data' => array(
					'currency'     => 'usd',
					'unit_amount'  => CP_PLAN_CENTS,
					'recurring'    => array( 'interval' => 'year' ),
					'product_data' => array( 'name' => CP_PLAN_NAME ),
				),
			),
		),
		// Copied onto the subscription, so later webhooks say which team they're for.
		'subscription_data'   => array( 'metadata' => array( 'team_id' => $team->id ) ),
		'success_url'         => cp_url( 'billing', array( 'notice' => 'checkout_done' ) ),
		'cancel_url'          => cp_url( 'billing' ),
	);
	if ( 0 === strpos( $team->customer_id, 'cus_' ) && 0 !== strpos( $team->customer_id, 'cus_demo_' ) ) {
		$params['customer'] = $team->customer_id;
	} else {
		$params['customer_email'] = $user->user_email;
	}

	$session = cp_stripe_request( 'POST', 'checkout/sessions', $params );
	return is_wp_error( $session ) ? $session : $session['url'];
}

// Stripe's own page for changing the card or cancelling.
function cp_open_billing_portal( $team ) {
	if ( 'test' !== cp_stripe_mode() || 0 !== strpos( $team->customer_id, 'cus_' ) || 0 === strpos( $team->customer_id, 'cus_demo_' ) ) {
		return new WP_Error( 'cp_no_customer', 'There is no Stripe billing account for this team yet.' );
	}
	$session = cp_stripe_request(
		'POST',
		'billing_portal/sessions',
		array(
			'customer'   => $team->customer_id,
			'return_url' => cp_url( 'billing' ),
		)
	);
	return is_wp_error( $session ) ? $session : $session['url'];
}

// POST /wp-json/client-portal/v1/stripe-webhook
add_action( 'rest_api_init', 'cp_register_webhook' );
function cp_register_webhook() {
	register_rest_route(
		'client-portal/v1',
		'/stripe-webhook',
		array(
			'methods'             => 'POST',
			// Stripe isn't logged in. The signature check below is what protects this.
			'permission_callback' => '__return_true',
			'callback'            => function ( WP_REST_Request $request ) {
				$result = cp_handle_webhook( $request->get_body(), (string) $request->get_header( 'stripe-signature' ) );
				return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'result' => $result ) );
			},
		)
	);
}

function cp_webhook_secret() {
	if ( 'test' === cp_stripe_mode() ) {
		return CP_STRIPE_WEBHOOK_SECRET;
	}
	return 'demo' === cp_stripe_mode() ? cp_demo_webhook_secret() : '';
}

// Checks the Stripe-Signature header: "t=timestamp,v1=signature". The signature covers "timestamp.body".
function cp_signature_valid( $payload, $header, $secret ) {
	if ( '' === $secret ) {
		return false;
	}
	$time       = '';
	$signatures = array();
	foreach ( explode( ',', $header ) as $part ) {
		$pair = explode( '=', trim( $part ), 2 );
		if ( 2 !== count( $pair ) ) {
			continue;
		}
		if ( 't' === $pair[0] ) {
			$time = $pair[1];
		} elseif ( 'v1' === $pair[0] ) {
			$signatures[] = $pair[1]; // There can be two while a secret is being changed.
		}
	}
	// Older than 5 minutes is refused, so a copied request can't be replayed later.
	if ( ! ctype_digit( $time ) || abs( time() - (int) $time ) > 300 ) {
		return false;
	}
	$expected = hash_hmac( 'sha256', $time . '.' . $payload, $secret );
	foreach ( $signatures as $signature ) {
		if ( hash_equals( $expected, $signature ) ) {
			return true;
		}
	}
	return false;
}

// Returns a short result word, or a WP_Error. Stripe retries anything that isn't a 2xx reply.
function cp_handle_webhook( $payload, $header ) {
	global $wpdb;

	if ( ! cp_signature_valid( $payload, $header, cp_webhook_secret() ) ) {
		return new WP_Error( 'cp_bad_signature', 'Bad signature.', array( 'status' => 400 ) );
	}
	$event = json_decode( $payload, true );
	if ( empty( $event['id'] ) || empty( $event['type'] ) || ! isset( $event['data']['object'] ) ) {
		return new WP_Error( 'cp_bad_event', 'Not a Stripe event.', array( 'status' => 400 ) );
	}
	if ( ! empty( $event['livemode'] ) ) {
		return 'ignored'; // Test mode only.
	}

	$events = cp_table( 'events' );
	if ( $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM $events WHERE event_id = %s", $event['id'] ) ) ) {
		return 'duplicate';
	}

	$object = $event['data']['object'];
	$result = 'ignored';
	if ( 'checkout.session.completed' === $event['type'] && ! empty( $object['subscription'] ) ) {
		$result = cp_sync_subscription( array( 'id' => $object['subscription'] ) );
	} elseif ( 0 === strpos( $event['type'], 'customer.subscription.' ) ) {
		$result = cp_sync_subscription( $object );
	}
	if ( is_wp_error( $result ) ) {
		return $result; // Not marked as handled, so Stripe's retry gets another go.
	}

	// Handling an event twice does no harm, so it's fine if two copies arrive at the same moment.
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $events (event_id, type, created_at) VALUES (%s, %s, %d)", $event['id'], $event['type'], time() ) );
	return $result;
}

// Copies a subscription's state onto its team.
function cp_sync_subscription( $sub ) {
	global $wpdb;

	if ( 'test' === cp_stripe_mode() ) {
		// Webhooks can arrive out of order, so ask Stripe for the current state instead of trusting this copy.
		$sub = cp_stripe_request( 'GET', 'subscriptions/' . rawurlencode( $sub['id'] ) );
		if ( is_wp_error( $sub ) ) {
			return new WP_Error( 'cp_stripe', 'Could not read the subscription.', array( 'status' => 500 ) );
		}
	}
	if ( empty( $sub['id'] ) || empty( $sub['status'] ) ) {
		return 'ignored';
	}

	$team = cp_get_team( (int) ( $sub['metadata']['team_id'] ?? 0 ) );
	if ( ! $team ) {
		return 'ignored'; // Not one of ours.
	}
	// News about an old plan must not touch a newer one. Only a paid plan can take over.
	if ( $team->subscription_id && $team->subscription_id !== $sub['id'] && ! in_array( $sub['status'], array( 'active', 'trialing' ), true ) ) {
		return 'ignored';
	}

	// Newer Stripe versions keep the end date on the line item, older ones on the subscription.
	$period_end = $sub['items']['data'][0]['current_period_end'] ?? $sub['current_period_end'] ?? 0;

	$saved = $wpdb->update(
		cp_table( 'teams' ),
		array(
			'customer_id'     => is_array( $sub['customer'] ?? '' ) ? $sub['customer']['id'] : (string) ( $sub['customer'] ?? '' ),
			'subscription_id' => $sub['id'],
			'status'          => $sub['status'],
			'period_end'      => (int) $period_end,
			// Stripe can mark a planned cancellation either way.
			'cancel_at_end'   => ( ! empty( $sub['cancel_at_period_end'] ) || ! empty( $sub['cancel_at'] ) ) ? 1 : 0,
		),
		array( 'id' => $team->id )
	);
	if ( false === $saved ) {
		return new WP_Error( 'cp_db', 'Could not save the subscription.', array( 'status' => 500 ) );
	}
	return 'updated';
}
