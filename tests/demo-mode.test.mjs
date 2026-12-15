// Demo mode, with no Stripe or Claude keys. Team ids from demo/seed.php: 1 Alder, 2 Birch, 3 Cedar (lapsed).
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { startSite, visitor, Visitor, webhook, subscription, PASSWORD } from './helpers.mjs';

const SECRET = 'whsec_only_for_tests';
let site, admin;
const maya = 'maya@aldercafe.example', theo = 'theo@aldercafe.example', priya = 'priya@birchbooks.example', sam = 'sam@cedarcycles.example';

before( async () => {
	site = await startSite( { port: 9421, keys: `define( 'CP_DEMO_WEBHOOK_SECRET', '${ SECRET }' );` } );
	admin = new Visitor( site.url );
	await admin.request( '/wp-login.php' );
	await admin.request( '/wp-login.php', { method: 'POST', body: new URLSearchParams( { log: 'admin', pwd: 'password' } ) } );
}, { timeout: 200000 } );
after( () => site?.stop() );

const setStatus = ( team, status, extra ) => webhook( site, SECRET, { type: 'customer.subscription.updated', data: { object: subscription( team, 'sub_demo_' + team, status, extra ) } } );
async function firstFileId( v ) {
	return ( await v.page( '/portal/files/' ) ).html.match( /portal_file=(\d+)/ )[ 1 ];
}
async function latestInviteToken() {
	return ( await admin.page( '/wp-admin/admin.php?page=cp-demo-mailbox' ) ).html.match( /invite=([a-f0-9]{64})/ )[ 1 ];
}

test( 'logged-out visitors are sent to log in and get no files', async () => {
	const v = new Visitor( site.url );
	for ( const path of [ '/portal/', '/portal/files/', '/portal/guides/', '/portal/chat/', '/portal/team/', '/portal/billing/' ] ) {
		const response = await v.request( path );
		assert.equal( response.status, 302, path );
		assert.match( response.headers.get( 'location' ), /\/login\/$/ );
	}
	for ( let id = 1; id <= 4; id++ ) {
		assert.equal( ( await v.request( '/?portal_file=' + id ) ).status, 404 );
	}
} );

test( 'a team reads its own files and never another team\'s', async () => {
	const a = await visitor( site, maya ), t = await visitor( site, theo ), b = await visitor( site, priya );
	const alderFile = await firstFileId( a ), birchFile = await firstFileId( b );
	for ( const v of [ a, t ] ) {
		const own = await v.request( '/?portal_file=' + alderFile );
		assert.equal( own.status, 200 );
		assert.match( own.headers.get( 'content-disposition' ), /^attachment/ );
		assert.match( own.headers.get( 'cache-control' ), /no-store|private/ );
		assert.match( await own.text(), /Alder Cafe|summer menu/ );
		assert.equal( ( await v.request( '/?portal_file=' + birchFile ) ).status, 404 );
	}
	assert.equal( ( await b.request( '/?portal_file=' + alderFile ) ).status, 404 );
	assert.equal( ( await b.request( '/?portal_file=99999' ) ).status, 404 );
	assert.equal( ( await admin.request( '/?portal_file=' + birchFile ) ).status, 200 );
	assert.doesNotMatch( ( await b.page( '/portal/files/' ) ).html, /summer-menu/ );
} );

test( 'a team can\'t delete another team\'s file, and members can\'t delete each other\'s', async () => {
	const a = await visitor( site, maya ), t = await visitor( site, theo ), b = await visitor( site, priya );
	const birchFile = await firstFileId( b );
	// A real nonce from her own delete button, with someone else's file id.
	await a.submit( '/portal/files/', 'delete_file', { id: birchFile } );
	assert.equal( ( await b.request( '/?portal_file=' + birchFile ) ).status, 200 );
	const nonce = await t.restNonce();
	const mine = await t.upload( 'theo.pdf', Buffer.from( '%PDF-1.4 theo' ), nonce );
	assert.equal( mine.data.done, true );
	const alder = ( await a.page( '/portal/files/' ) ).html.match( /portal_file=(\d+)[^>]*>summer-menu\.pdf/ )[ 1 ];
	await t.submit( '/portal/files/', 'delete_file', { id: alder } );
	assert.equal( ( await a.request( '/?portal_file=' + alder ) ).status, 200 );
	assert.equal( ( await t.submit( '/portal/files/', 'delete_file', { id: mine.id } ) ).status, 303 );
	assert.equal( ( await a.request( '/?portal_file=' + mine.id ) ).status, 404 );
} );

test( 'forms need a valid nonce', async () => {
	const a = await visitor( site, maya );
	const id = await firstFileId( a );
	assert.equal( ( await a.post( '/portal/files/', 'delete_file', 'bad', { id } ) ).status, 200 );
	assert.equal( ( await a.request( '/?portal_file=' + id ) ).status, 200 );
} );

test( 'uploads: big file in pieces, then the same bytes come back', async () => {
	const a = await visitor( site, maya ), nonce = await a.restNonce();
	const bytes = Buffer.alloc( 2.5 * 1024 * 1024, 7 );
	bytes.write( 'PK\x03\x04', 0, 'latin1' );
	const result = await a.upload( 'big job.zip', bytes, nonce, { note: '<b>bold</b> note' } );
	assert.equal( result.data.done, true );
	const back = Buffer.from( await ( await a.request( '/?portal_file=' + result.id ) ).arrayBuffer() );
	assert.ok( back.equals( bytes ) );
	const mail = ( await admin.page( '/wp-admin/admin.php?page=cp-demo-mailbox' ) ).html;
	assert.match( mail, /We received big-job\.zip/ );
	assert.match( mail, /New file from Alder Cafe/ );
} );

test( 'uploads: bad types, fake contents, wrong order and other people\'s uploads are refused', async () => {
	const a = await visitor( site, maya ), b = await visitor( site, priya );
	const nonce = await a.restNonce(), bNonce = await b.restNonce();
	for ( const name of [ 'shell.php', 'page.html', 'pic.svg', 'x.pdf.php', 'none' ] ) {
		assert.equal( ( await a.upload( name, Buffer.from( 'x' ), nonce ) ).status, 400, name );
	}
	assert.equal( ( await a.upload( 'fake.pdf', Buffer.from( '<?php echo 1;' ), nonce ) ).status, 400 );
	assert.equal( ( await a.json( '/wp-json/client-portal/v1/uploads', { name: 'a.zip', size: 999999999999 }, nonce ) ).status, 400 );

	const started = await a.json( '/wp-json/client-portal/v1/uploads', { name: 'a.stl', size: 10, team_id: 2 }, nonce );
	assert.equal( ( await a.chunk( started.data.id, 5, Buffer.from( '12345' ), nonce ) ).status, 409 );
	assert.equal( ( await b.chunk( started.data.id, 0, Buffer.from( '12345' ), bNonce ) ).status, 404 );
	assert.equal( ( await a.chunk( started.data.id, 0, Buffer.from( '12345678901' ), nonce ) ).status, 400 );
	assert.equal( ( await a.request( '/?portal_file=' + started.data.id ) ).status, 404, 'unfinished' );
	// Asking for another team's id is ignored, so the file lands on her own team.
	await a.chunk( started.data.id, 0, Buffer.from( '1234567890' ), nonce );
	assert.equal( ( await a.request( '/?portal_file=' + started.data.id ) ).status, 200 );
	assert.equal( ( await b.request( '/?portal_file=' + started.data.id ) ).status, 404 );

	assert.equal( ( await new Visitor( site.url ).json( '/wp-json/client-portal/v1/uploads', { name: 'a.pdf', size: 5 } ) ).status, 401 );
	const s = await visitor( site, sam );
	assert.match( ( await s.page( '/portal/files/' ) ).html, /membership isn't active/ );
} );

test( 'webhooks: only a correct, recent signature is accepted', async () => {
	const event = { type: 'customer.subscription.updated', data: { object: subscription( 2, 'sub_demo_2', 'canceled' ) } };
	const now = Math.floor( Date.now() / 1000 );
	assert.equal( ( await webhook( site, 'whsec_wrong', event ) ).status, 400 );
	assert.equal( ( await webhook( site, SECRET, event, { signature: '' } ) ).status, 400 );
	assert.equal( ( await webhook( site, SECRET, event, { time: now - 3600 } ) ).status, 400 );
	assert.equal( ( await webhook( site, SECRET, event, { tamper: ( p ) => p.replace( 'canceled', 'active' ) } ) ).status, 400 );
	const b = await visitor( site, priya );
	assert.equal( ( await b.request( '/?portal_file=' + await firstFileId( b ) ) ).status, 200, 'Birch unaffected' );
} );

test( 'webhooks: repeats, live events and old plans change nothing', async () => {
	const repeat = { id: 'evt_repeat', type: 'customer.subscription.updated', data: { object: subscription( 2, 'sub_demo_2', 'active' ) } };
	assert.equal( ( await webhook( site, SECRET, repeat ) ).data.result, 'updated' );
	assert.equal( ( await webhook( site, SECRET, repeat ) ).data.result, 'duplicate' );
	assert.equal( ( await webhook( site, SECRET, { ...repeat, id: 'evt_live', livemode: true } ) ).data.result, 'ignored' );
	const old = { type: 'customer.subscription.deleted', data: { object: subscription( 2, 'sub_older', 'canceled' ) } };
	assert.equal( ( await webhook( site, SECRET, old ) ).data.result, 'ignored' );
	assert.equal( ( await webhook( site, SECRET, { type: 'invoice.paid', data: { object: {} } } ) ).data.result, 'ignored' );
} );

test( 'a lapsed team loses files, guides, uploads and chat, and gets them back after paying', async () => {
	const b = await visitor( site, priya ), nonce = await b.restNonce(), file = await firstFileId( b );
	const guide = ( await b.page( '/portal/guides/' ) ).html.match( /guide=(\d+)/ )[ 1 ];
	const past = { items: { data: [ { current_period_end: Math.floor( Date.now() / 1000 ) - 3 * 86400 } ] } };
	for ( const [ status, extra ] of [ [ 'past_due' ], [ 'unpaid' ], [ 'canceled' ], [ 'active', past ] ] ) {
		assert.equal( ( await setStatus( 2, status, extra ) ).data.result, 'updated' );
		assert.equal( ( await b.request( '/?portal_file=' + file ) ).status, 404, status );
		assert.match( ( await b.page( '/portal/files/' ) ).html, /membership isn't active/ );
		assert.doesNotMatch( ( await b.page( '/portal/guides/?guide=' + guide ) ).html, /bleed|gsm|working days|reprint/ );
		assert.equal( ( await b.json( '/wp-json/client-portal/v1/uploads', { name: 'a.pdf', size: 5 }, nonce ) ).status, 403 );
		assert.equal( ( await b.json( '/wp-json/ask-this-site/v1/ask', { question: 'paper for flyers' }, nonce ) ).status, 403 );
	}
	await setStatus( 2, 'active' );
	assert.equal( ( await b.request( '/?portal_file=' + file ) ).status, 200 );
} );

test( 'guides don\'t leak through the rest of WordPress', async () => {
	const v = new Visitor( site.url );
	for ( const path of [ '/?s=bleed', '/?post_type=cp_guide', '/feed/?post_type=cp_guide', '/wp-json/wp/v2/search?search=bleed', '/wp-json/wp/v2/cp_guide', '/wp-sitemap.xml', '/?p=12', '/?cp_guide=preparing-artwork-for-print' ] ) {
		assert.doesNotMatch( ( await v.page( path ) ).html, /3 mm of bleed|Preparing artwork/, path );
	}
	assert.doesNotMatch( ( await v.page( '/wp-json/wp/v2/users' ) ).html, /maya|priya/i );
} );

test( 'chat: members only, approved guides only, private links', async () => {
	const ask = '/wp-json/ask-this-site/v1/ask';
	assert.equal( ( await new Visitor( site.url ).json( ask, { question: 'what bleed do I need' } ) ).status, 401 );
	const a = await visitor( site, maya ), nonce = await a.restNonce();
	const good = await a.json( ask, { question: 'what bleed do I need for artwork' }, nonce );
	assert.equal( good.status, 200 );
	assert.match( good.data.answer, /Preparing artwork/ );
	assert.match( good.data.sources[ 0 ].url, /\/portal\/guides\/\?guide=\d+/ );
	const draft = await a.json( ask, { question: '2027 discounts' }, nonce );
	assert.deepEqual( draft.data.sources, [] );
	assert.match( ( await a.page( '/portal/chat/' ) ).html, /searchParams\.set\( "_wpnonce"/ );
} );

test( 'team: invite, join once with the right email, and lose access when removed', async () => {
	const a = await visitor( site, maya ), b = await visitor( site, priya ), t = await visitor( site, theo );
	// Members don't get the invite form.
	assert.doesNotMatch( ( await t.page( '/portal/team/' ) ).html, /invite_member/ );
	assert.equal( ( await a.submit( '/portal/team/', 'invite_member', { email: 'new@aldercafe.example' } ) ).status, 303 );
	const token = await latestInviteToken();

	assert.match( await ( await b.submit( '/join/?invite=' + token, 'accept_invite', { invite: token } ) ).text(), /different email/ );

	const n = new Visitor( site.url );
	// The email field is ignored with an invite. The account gets the invited address.
	assert.equal( ( await n.submit( '/join/?invite=' + token, 'join', { invite: token, full_name: 'New Person', email: 'other@x.example', password: PASSWORD } ) ).status, 303 );
	assert.match( ( await n.page( '/portal/team/' ) ).html, /new@aldercafe\.example/ );
	const file = await firstFileId( n );
	assert.equal( ( await n.request( '/?portal_file=' + file ) ).status, 200 );
	assert.match( ( await new Visitor( site.url ).page( '/join/?invite=' + token ) ).html, /expired or was already used/ );

	const html = ( await a.page( '/portal/team/' ) ).html;
	const id = html.split( '<tr>' ).find( ( row ) => row.includes( 'new@aldercafe' ) ).match( /name="id" value="(\d+)"/ )[ 1 ];
	// Her owner's real remove form, sent with someone from another team, does nothing.
	const priyaId = ( await admin.page( '/wp-admin/users.php' ) ).html.match( /id=['"]user-(\d+)['"][\s\S]*?priya@birchbooks/g ).at( -1 ).match( /.*user-(\d+)/s )[ 1 ];
	await a.submit( '/portal/team/', 'remove_member', { id: priyaId } );
	assert.match( ( await b.page( '/portal/team/' ) ).html, /priya@birchbooks/ );
	assert.equal( ( await a.submit( '/portal/team/', 'remove_member', { id } ) ).status, 303 );
	assert.equal( ( await n.request( '/?portal_file=' + file ) ).status, 404 );
	assert.match( ( await n.page( '/portal/' ) ).html, /not on a team/ );
} );

test( 'team: seats run out at 5, counting unused invites', async () => {
	const b = await visitor( site, priya );
	for ( let i = 1; i <= 4; i++ ) {
		assert.equal( ( await b.submit( '/portal/team/', 'invite_member', { email: `p${ i }@birchbooks.example` } ) ).status, 303 );
	}
	assert.match( await ( await b.submit( '/portal/team/', 'invite_member', { email: 'p5@birchbooks.example' } ) ).text(), /seats are taken/ );
	// Another team's owner can't cancel Birch's invites, even using her own real cancel form.
	const inviteId = ( await b.page( '/portal/team/' ) ).html.split( '<tr>' ).find( ( row ) => row.includes( 'p1@birchbooks' ) ).match( /name="id" value="(\d+)"/ )[ 1 ];
	const a = await visitor( site, maya );
	await a.submit( '/portal/team/', 'invite_member', { email: 'spare@aldercafe.example' } );
	assert.equal( ( await a.submit( '/portal/team/', 'cancel_invite', { id: inviteId } ) ).status, 303 );
	assert.match( ( await b.page( '/portal/team/' ) ).html, /p1@birchbooks/ );
	await b.submit( '/portal/team/', 'cancel_invite', { id: inviteId } );
	assert.doesNotMatch( ( await b.page( '/portal/team/' ) ).html, /p1@birchbooks/ );
} );

test( 'sign up, pay in the demo checkout, cancel, and pay again', async () => {
	const v = new Visitor( site.url );
	assert.match( await ( await v.submit( '/join/', 'join', { full_name: 'Dana', email: 'dana@dunes.example', team: 'Dunes', password: 'short' } ) ).text(), /at least 10/ );
	assert.equal( ( await v.submit( '/join/', 'join', { full_name: 'Dana', email: 'dana@dunes.example', team: 'Dunes Studio', password: PASSWORD } ) ).status, 303 );
	assert.match( ( await v.page( '/portal/files/' ) ).html, /membership isn't active/ );
	const go = await v.submit( '/portal/billing/', 'checkout' );
	assert.match( go.headers.get( 'location' ), /demo_checkout=1/ );
	assert.equal( ( await v.submit( '/portal/billing/?demo_checkout=1', 'demo_billing', { change: 'pay' } ) ).status, 303 );
	assert.match( ( await v.page( '/portal/files/' ) ).html, /Upload file/ );
	await v.submit( '/portal/billing/', 'demo_billing', { change: 'cancel_later' } );
	assert.match( ( await v.page( '/portal/billing/' ) ).html, /You keep access until/ );
	assert.match( ( await v.page( '/portal/files/' ) ).html, /Upload file/ );
	await v.submit( '/portal/billing/', 'demo_billing', { change: 'cancel_now' } );
	assert.match( ( await v.page( '/portal/files/' ) ).html, /membership isn't active/ );
	await v.submit( '/portal/billing/?demo_checkout=1', 'demo_billing', { change: 'pay' } );
	assert.match( ( await v.page( '/portal/files/' ) ).html, /Upload file/ );
} );

test( 'members can\'t change billing or open wp-admin', async () => {
	const t = await visitor( site, theo );
	assert.match( ( await t.page( '/portal/billing/' ) ).html, /Only the account owner/ );
	assert.equal( ( await t.request( '/wp-admin/admin.php?page=client-portal' ) ).status, 403 );
	assert.match( ( await t.request( '/wp-admin/' ) ).headers.get( 'location' ), /\/portal\/$/ );
} );

test( 'the studio sends a file to one team and changes a file\'s status', async () => {
	const { html } = await admin.page( '/wp-admin/admin.php?page=client-portal' );
	const nonce = html.match( /cpUpload = .*?"nonce":"([^"]+)"/ )[ 1 ];
	const sent = await admin.upload( 'proof.pdf', Buffer.from( '%PDF-1.4 proof' ), nonce, { team_id: 1 } );
	assert.equal( sent.data.done, true );
	const a = await visitor( site, maya ), b = await visitor( site, priya );
	assert.equal( ( await a.request( '/?portal_file=' + sent.id ) ).status, 200 );
	assert.equal( ( await b.request( '/?portal_file=' + sent.id ) ).status, 404 );

	const wpNonce = html.split( '<form' ).find( ( f ) => f.includes( 'name="id" value="1"' ) ).match( /name="_wpnonce" value="([^"]+)"/ )[ 1 ];
	const body = () => new URLSearchParams( { action: 'cp_file_status', id: '1', status: 'done', _wpnonce: wpNonce } );
	assert.equal( ( await a.request( '/wp-admin/admin-post.php', { method: 'POST', body: body() } ) ).status, 403 );
	assert.match( ( await a.page( '/portal/files/' ) ).html, /cp-status--in_progress/ );
	assert.equal( ( await admin.request( '/wp-admin/admin-post.php', { method: 'POST', body: body() } ) ).status, 302 );
	assert.doesNotMatch( ( await a.page( '/portal/files/' ) ).html, /cp-status--in_progress/ );
} );

// Last, because it sets off the AI plugin's own limit of 10 questions in 10 minutes per address.
// The portal's limit of 15 a day is tested in with-keys.test.mjs.
test( 'chat: questions the AI plugin turns away are not counted', async () => {
	const t = await visitor( site, theo ), nonce = await t.restNonce();
	const results = await Promise.all( Array.from( { length: 25 }, () => t.json( '/wp-json/ask-this-site/v1/ask', { question: 'paper for flyers' }, nonce ) ) );
	const answered = results.filter( ( r ) => r.status === 200 ).length;
	assert.ok( results.some( ( r ) => r.status === 429 ) );
	const used = Number( ( await t.page( '/portal/chat/' ) ).html.match( /(\d+) of your 15 questions/ )[ 1 ] );
	assert.equal( used, answered, 'refused questions are not counted' );
} );
