<?php
// Demo mode, used when there are no Stripe keys. It builds the same events Stripe sends, signs them,
// and passes them to the real webhook handler. Only the payment page is a stand-in.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// A random secret made on first use.
function cp_demo_webhook_secret() {
	if ( defined( 'CP_DEMO_WEBHOOK_SECRET' ) ) {
		return CP_DEMO_WEBHOOK_SECRET; // Set by the automated tests.
	}
	$secret = get_option( 'cp_demo_webhook_secret' );
	if ( ! $secret ) {
		$secret = 'whsec_demo_' . bin2hex( random_bytes( 24 ) );
		update_option( 'cp_demo_webhook_secret', $secret, false );
	}
	return $secret;
}

// $change: pay, renew, fail, cancel_later or cancel_now.
function cp_demo_billing_event( $team, $change ) {
	if ( 'demo' !== cp_stripe_mode() ) {
		return new WP_Error( 'cp_not_demo', 'Demo billing is off because Stripe keys are set.' );
	}
	if ( 'pay' === $change ) {
		if ( ! cp_can_start_plan( $team ) ) {
			return new WP_Error( 'cp_has_plan', 'Your team already has a plan.' );
		}
		$team->subscription_id = 'sub_demo_' . wp_generate_password( 14, false );
		$team->customer_id     = $team->customer_id ? $team->customer_id : 'cus_demo_' . wp_generate_password( 14, false );
	} elseif ( cp_can_start_plan( $team ) ) {
		return new WP_Error( 'cp_no_plan', 'Start a plan first.' );
	}

	$status     = $team->status;
	$period_end = (int) $team->period_end;
	$cancel     = (bool) $team->cancel_at_end;
	$type       = 'customer.subscription.updated';

	if ( 'pay' === $change || 'renew' === $change ) {
		$status     = 'active';
		$period_end = time() + YEAR_IN_SECONDS;
		$cancel     = false;
	} elseif ( 'fail' === $change ) {
		$status = 'past_due';
	} elseif ( 'cancel_later' === $change ) {
		$cancel = true;
	} elseif ( 'cancel_now' === $change ) {
		$status = 'canceled';
		$type   = 'customer.subscription.deleted';
	} else {
		return new WP_Error( 'cp_unknown', 'Unknown billing change.' );
	}

	$payload = wp_json_encode(
		array(
			'id'       => 'evt_demo_' . wp_generate_password( 20, false ),
			'type'     => $type,
			'livemode' => false,
			'data'     => array(
				'object' => array(
					'id'                   => $team->subscription_id,
					'customer'             => $team->customer_id,
					'status'               => $status,
					'cancel_at_period_end' => $cancel,
					'metadata'             => array( 'team_id' => $team->id ),
					'items'                => array( 'data' => array( array( 'current_period_end' => $period_end ) ) ),
				),
			),
		)
	);
	$time      = time();
	$signature = hash_hmac( 'sha256', $time . '.' . $payload, cp_demo_webhook_secret() );
	return cp_handle_webhook( $payload, "t=$time,v1=$signature" );
}
