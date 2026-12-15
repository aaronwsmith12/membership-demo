// Starts a throwaway copy of the site on its own port, and a small browser stand-in that keeps cookies.
import { spawn } from 'node:child_process';
import { createHmac, randomBytes } from 'node:crypto';
import { mkdtempSync, mkdirSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
export const PASSWORD = 'proofmark-demo-1'; // From demo/seed.php. Only exists on the local demo.

export async function startSite( { port, keys, muPlugin } ) {
	const data = mkdtempSync( join( tmpdir(), 'client-portal-test-' ) );
	const config = join( data, 'config' );
	mkdirSync( config );
	writeFileSync( join( config, 'keys.local.php' ), '<?php\n' + keys );
	const child = spawn( 'bash', [ 'bin/start.sh' ], {
		cwd: root,
		detached: true, // So the whole group can be stopped together.
		env: { ...process.env, PORT: String( port ), DATA_DIR: join( data, 'site' ), CONFIG_DIR: config, EXTRA_MU_PLUGIN: muPlugin ? join( root, muPlugin ) : '' },
	} );
	let output = '';
	await new Promise( ( resolve, reject ) => {
		const timer = setTimeout( () => reject( new Error( 'Site did not start:\n' + output ) ), 180000 );
		const read = ( chunk ) => {
			output += chunk;
			if ( output.includes( 'Ready!' ) ) {
				clearTimeout( timer );
				resolve();
			}
		};
		child.stdout.on( 'data', read );
		child.stderr.on( 'data', read );
		child.on( 'exit', () => reject( new Error( 'Site stopped:\n' + output ) ) );
	} );
	return {
		url: `http://127.0.0.1:${ port }`,
		stop() {
			try { process.kill( -child.pid, 'SIGTERM' ); } catch {}
			rmSync( data, { recursive: true, force: true, maxRetries: 5, retryDelay: 300 } );
		},
	};
}

export class Visitor {
	constructor( base ) {
		this.base = base;
		this.cookies = new Map();
	}

	async request( path, options = {} ) {
		const url = path.startsWith( 'http' ) ? path : this.base + path;
		const headers = { ...options.headers, cookie: [ ...this.cookies ].map( ( [ k, v ] ) => `${ k }=${ v }` ).join( '; ' ) };
		const response = await fetch( url, { ...options, headers, redirect: 'manual' } );
		for ( const line of response.headers.getSetCookie() ) {
			const [ pair ] = line.split( ';' );
			const at = pair.indexOf( '=' );
			this.cookies.set( pair.slice( 0, at ), pair.slice( at + 1 ) );
		}
		return response;
	}

	async page( path ) {
		let response = await this.request( path );
		for ( let i = 0; i < 5 && response.status >= 300 && response.status < 400; i++ ) {
			response = await this.request( new URL( response.headers.get( 'location' ), this.base ).href );
		}
		return { status: response.status, html: await response.text() };
	}

	// Sends a portal form the way a browser does: load the page, take the form's nonce, post it.
	async submit( path, action, fields = {}, match = '' ) {
		const { html } = await this.page( path );
		const forms = html.split( '<form' ).filter( ( f ) => f.includes( `value="${ action }"` ) && f.includes( match ) );
		const nonce = forms[ 0 ]?.match( /name="cp_nonce" value="([^"]+)"/ )?.[ 1 ];
		return this.post( path, action, nonce ?? 'missing', fields );
	}

	post( path, action, nonce, fields = {} ) {
		return this.request( path, { method: 'POST', body: new URLSearchParams( { cp_action: action, cp_nonce: nonce, ...fields } ) } );
	}

	login( email ) {
		return this.submit( '/login/', 'login', { email, password: PASSWORD } );
	}

	async restNonce() {
		const { html } = await this.page( '/portal/files/' );
		return html.match( /cpUpload = .*?"nonce":"([^"]+)"/ )?.[ 1 ];
	}

	async json( path, body, nonce ) {
		const response = await this.request( path, { method: 'POST', headers: { 'content-type': 'application/json', ...( nonce ? { 'x-wp-nonce': nonce } : {} ) }, body: JSON.stringify( body ) } );
		return { status: response.status, data: await response.json() };
	}

	async upload( name, bytes, nonce, extra = {} ) {
		const started = await this.json( '/wp-json/client-portal/v1/uploads', { name, size: bytes.length, ...extra }, nonce );
		if ( started.status !== 200 ) {
			return started;
		}
		let sent = 0, last;
		while ( sent < bytes.length ) {
			last = await this.chunk( started.data.id, sent, bytes.subarray( sent, sent + started.data.chunk ), nonce );
			if ( last.status !== 200 ) {
				return last;
			}
			sent = last.data.received;
		}
		return { ...last, id: started.data.id };
	}

	async chunk( id, offset, bytes, nonce ) {
		const response = await this.request( `/wp-json/client-portal/v1/uploads/${ id }/chunk?offset=${ offset }`, { method: 'POST', headers: { 'content-type': 'application/octet-stream', 'x-wp-nonce': nonce }, body: bytes } );
		return { status: response.status, data: await response.json() };
	}
}

export async function visitor( site, email ) {
	const v = new Visitor( site.url );
	if ( email ) {
		const response = await v.login( email );
		if ( response.status !== 303 ) {
			throw new Error( `Login failed for ${ email }: ${ response.status }` );
		}
	}
	return v;
}

// Signs and sends a webhook the way Stripe does.
export async function webhook( site, secret, event, { time = Math.floor( Date.now() / 1000 ), signature, tamper = ( x ) => x } = {} ) {
	const payload = JSON.stringify( { id: 'evt_' + randomBytes( 8 ).toString( 'hex' ), livemode: false, ...event } );
	const v1 = signature ?? createHmac( 'sha256', secret ).update( `${ time }.${ payload }` ).digest( 'hex' );
	const response = await fetch( site.url + '/wp-json/client-portal/v1/stripe-webhook', { method: 'POST', headers: { 'content-type': 'application/json', 'stripe-signature': `t=${ time },v1=${ v1 }` }, body: tamper( payload ) } );
	return { status: response.status, data: await response.json() };
}

export function subscription( teamId, id, status, extra = {} ) {
	return { id, customer: 'cus_test', status, cancel_at_period_end: false, metadata: { team_id: String( teamId ) }, items: { data: [ { current_period_end: Math.floor( Date.now() / 1000 ) + 86400 * 300 } ] }, ...extra };
}
