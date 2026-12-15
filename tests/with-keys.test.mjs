// The code paths that need keys, with made-up keys and stand-ins for Stripe and Claude.
// This checks what we send and how we handle replies. It doesn't prove the real services accept it.
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { startSite, visitor, Visitor, webhook, subscription, PASSWORD } from './helpers.mjs';

const SECRET = 'whsec_made_up_for_tests';
let site;
before( async () => {
	site = await startSite( {
		port: 9422,
		muPlugin: 'tests/fake-apis.php',
		keys: `define( 'CP_STRIPE_SECRET_KEY', 'sk_test_made_up' );\ndefine( 'CP_STRIPE_WEBHOOK_SECRET', '${ SECRET }' );\ndefine( 'ATS_API_KEY', 'made-up' );`,
	} );
}, { timeout: 200000 } );
after( () => site?.stop() );

const set = ( name, value ) => fetch( `${ site.url }/?fake_set=${ name }&value=${ encodeURIComponent( JSON.stringify( value ) ) }` );
const calls = async () => ( await fetch( site.url + '/?fake_calls=1' ) ).json();

test( 'checkout goes to Stripe, and access opens only after the webhook', async () => {
	const v = new Visitor( site.url );
	await v.submit( '/join/', 'join', { full_name: 'Dana', email: 'dana@dunes.example', team: 'Dunes Studio', password: PASSWORD } );
	const go = await v.submit( '/portal/billing/', 'checkout' );
	assert.equal( go.headers.get( 'location' ), 'https://checkout.stripe.com/c/pay/cs_test_fake' );
	const sent = ( await calls() ).at( -1 );
	const teamId = sent.body.client_reference_id;
	assert.equal( sent.body.mode, 'subscription' );
	assert.equal( sent.body.line_items[ 0 ].price_data.recurring.interval, 'year' );
	assert.equal( sent.body.line_items[ 0 ].price_data.unit_amount, 24000 );
	assert.equal( sent.body.subscription_data.metadata.team_id, teamId );
	assert.equal( sent.version, '2025-03-31.basil' );

	// Coming back from the payment page isn't proof of payment.
	assert.match( ( await v.page( '/portal/billing/?notice=checkout_done' ) ).html, /No plan yet/ );
	assert.match( ( await v.page( '/portal/files/' ) ).html, /membership isn't active/ );

	await set( 'subscription', subscription( teamId, 'sub_real', 'active' ) );
	assert.equal( ( await webhook( site, SECRET, { type: 'checkout.session.completed', data: { object: { subscription: 'sub_real' } } } ) ).data.result, 'updated' );
	assert.match( ( await v.page( '/portal/files/' ) ).html, /Upload file/ );

	// A late, out-of-date event: Stripe says the plan is active, so it stays active.
	await webhook( site, SECRET, { type: 'customer.subscription.created', data: { object: subscription( teamId, 'sub_real', 'incomplete' ) } } );
	assert.match( ( await v.page( '/portal/files/' ) ).html, /Upload file/ );

	// If Stripe can't be reached, reply with an error so it retries, then the retry works.
	const ended = { id: 'evt_ended', type: 'customer.subscription.deleted', data: { object: subscription( teamId, 'sub_real', 'canceled' ) } };
	await set( 'stripe_down', true );
	assert.equal( ( await webhook( site, SECRET, ended ) ).status, 500 );
	await set( 'stripe_down', false );
	await set( 'subscription', subscription( teamId, 'sub_real', 'canceled' ) );
	assert.equal( ( await webhook( site, SECRET, ended ) ).data.result, 'updated' );
	assert.match( ( await v.page( '/portal/files/' ) ).html, /membership isn't active/ );
} );

test( 'demo billing is off when keys are set', async () => {
	const a = await visitor( site, 'maya@aldercafe.example' );
	const { html } = await a.page( '/portal/billing/' );
	assert.doesNotMatch( html, /Demo controls/ );
	assert.equal( ( await webhook( site, 'whsec_wrong', { type: 'customer.subscription.updated', data: { object: subscription( 1, 'sub_x', 'active' ) } } ) ).status, 400 );
} );

test( 'chat: only guide text goes to Claude, and failed questions aren\'t counted', async () => {
	const a = await visitor( site, 'maya@aldercafe.example' ), nonce = await a.restNonce();
	const ask = () => a.json( '/wp-json/ask-this-site/v1/ask', { question: 'booklets discounts turnaround' }, nonce );
	const used = async () => Number( ( await a.page( '/portal/chat/' ) ).html.match( /(\d+) of your 15 questions/ )[ 1 ] );
	const good = await ask();
	assert.equal( good.data.answer, 'Fake Claude answer.' );
	const sent = JSON.stringify( ( await calls() ).at( -1 ).body );
	assert.match( sent, /Booklets take 6 working days/ );
	assert.doesNotMatch( sent, /12 percent off/, 'the unapproved guide stays out' );
	assert.equal( await used(), 1 );
	await set( 'claude_down', true );
	assert.equal( ( await ask() ).status, 502 );
	assert.equal( await used(), 1 );
} );

test( 'chat: exactly 15 questions a day, even when 25 are sent together', async () => {
	await set( 'claude_down', false );
	await set( 'no_address_limit', true );
	const t = await visitor( site, 'theo@aldercafe.example' ), nonce = await t.restNonce();
	const results = await Promise.all( Array.from( { length: 25 }, () => t.json( '/wp-json/ask-this-site/v1/ask', { question: 'paper for flyers' }, nonce ) ) );
	assert.equal( results.filter( ( r ) => r.status === 200 ).length, 15 );
	assert.equal( results.filter( ( r ) => r.status === 429 ).length, 10 );
	assert.match( results.find( ( r ) => r.status === 429 ).data.message, /15 questions for today/ );
	// The limit is per person, so a teammate can still ask.
	const a = await visitor( site, 'maya@aldercafe.example' );
	assert.equal( ( await a.json( '/wp-json/ask-this-site/v1/ask', { question: 'paper for flyers' }, await a.restNonce() ) ).status, 200 );
} );
