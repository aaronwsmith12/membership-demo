// Sends a file in 1 MB pieces, one after the other, and shows progress.
document.querySelectorAll( '.cp-upload' ).forEach( function ( form ) {
	var button = form.querySelector( 'button' );
	var bar    = form.querySelector( 'progress' );
	var status = form.querySelector( '.cp-upload__status' );

	// The nonce tells WordPress this request really came from this logged-in page.
	async function send( path, type, body ) {
		var url = new URL( window.cpUpload.url + path.route );
		if ( path.offset !== undefined ) {
			url.searchParams.set( 'offset', path.offset );
		}
		var response = await fetch( url, {
			method: 'POST',
			headers: { 'Content-Type': type, 'X-WP-Nonce': window.cpUpload.nonce },
			body: body
		} );
		var data = await response.json();
		if ( ! response.ok ) {
			throw new Error( data.message );
		}
		return data;
	}

	form.addEventListener( 'submit', async function ( event ) {
		event.preventDefault();
		var file = form.elements.file.files[ 0 ];
		if ( ! file || button.disabled ) {
			return;
		}
		if ( file.size > window.cpUpload.max ) {
			status.textContent = 'That file is too big.';
			return;
		}
		button.disabled = true;
		bar.hidden = false;
		bar.value = 0;
		status.textContent = 'Uploading…';

		try {
			var upload = await send( { route: '' }, 'application/json', JSON.stringify( {
				name: file.name,
				size: file.size,
				note: form.elements.note.value,
				team_id: form.elements.team_id ? Number( form.elements.team_id.value ) : 0
			} ) );
			var sent = 0;
			while ( sent < file.size ) {
				var result = await send( { route: '/' + upload.id + '/chunk', offset: sent }, 'application/octet-stream', file.slice( sent, sent + upload.chunk ) );
				sent = result.received;
				bar.value = Math.round( sent / file.size * 100 );
			}
			window.location.href = form.dataset.done;
		} catch ( error ) {
			status.textContent = error.message || 'The upload failed. Please try again.';
			bar.hidden = true;
			button.disabled = false;
		}
	} );
} );
