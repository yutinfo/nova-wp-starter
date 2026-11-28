/* Nova consent banner. No dependencies. Reads the nova_consent cookie at runtime (page HTML is cached). */
( () => {
	'use strict';

	const COOKIE = 'nova_consent';
	const MAX_AGE = 180 * 24 * 60 * 60;
	const root = document.querySelector( '[data-nova-consent-root]' );
	if ( ! root ) {
		return;
	}

	const banner = root.querySelector( '#nova-consent-banner' );
	const dialog = root.querySelector( '#nova-consent-dialog' );
	const version = root.dataset.version || '1';
	const lang = root.dataset.lang === 'en' ? 'en' : 'th';
	const endpoint = root.dataset.endpoint || '';
	const categories = {
		analytics: root.dataset.analytics === '1',
		marketing: root.dataset.marketing === '1',
	};
	const activated = new Set();
	let lastTrigger = null;
	let pendingLog = Promise.resolve();
	let lastReceipt = null;

	const readCookie = () => {
		const match = document.cookie.match( new RegExp( '(?:^|; )' + COOKIE + '=([^;]*)' ) );
		if ( ! match ) {
			return null;
		}
		try {
			const data = JSON.parse( decodeURIComponent( match[ 1 ] ) );
			if ( data && typeof data === 'object' && data.v === version ) {
				return data;
			}
		} catch ( e ) {
			// Corrupt cookie: treat as no choice.
		}
		return null;
	};

	const writeCookie = ( data ) => {
		const secure = location.protocol === 'https:' ? '; Secure' : '';
		document.cookie = COOKIE + '=' + encodeURIComponent( JSON.stringify( data ) ) +
			'; Max-Age=' + MAX_AGE + '; Path=/; SameSite=Lax' + secure;
	};

	const uuid = () => {
		if ( window.crypto && typeof window.crypto.randomUUID === 'function' ) {
			return window.crypto.randomUUID();
		}
		const bytes = new Uint8Array( 16 );
		window.crypto.getRandomValues( bytes );
		bytes[ 6 ] = ( bytes[ 6 ] & 0x0f ) | 0x40;
		bytes[ 8 ] = ( bytes[ 8 ] & 0x3f ) | 0x80;
		const hex = Array.from( bytes, ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' );
		return [ hex.slice( 0, 8 ), hex.slice( 8, 12 ), hex.slice( 12, 16 ), hex.slice( 16, 20 ), hex.slice( 20 ) ].join( '-' );
	};

	const gtagUpdate = ( choice ) => {
		window.dataLayer = window.dataLayer || [];
		const g = typeof window.gtag === 'function' ? window.gtag : function () {
			window.dataLayer.push( arguments );
		};
		const marketing = choice.marketing ? 'granted' : 'denied';
		g( 'consent', 'update', {
			ad_storage: marketing,
			ad_user_data: marketing,
			ad_personalization: marketing,
			analytics_storage: choice.analytics ? 'granted' : 'denied',
		} );
	};

	const activateScripts = ( choice ) => {
		document.querySelectorAll( 'script[type="text/plain"][data-nova-consent]' ).forEach( ( el ) => {
			const cat = el.getAttribute( 'data-nova-consent' );
			if ( ( cat !== 'analytics' && cat !== 'marketing' ) || ! categories[ cat ] || choice[ cat ] !== true || el.dataset.novaActivated === '1' ) {
				return;
			}
			let src;
			try {
				src = new URL( el.getAttribute( 'data-src' ) || '', location.href );
			} catch ( e ) {
				return;
			}
			if ( src.protocol !== 'https:' && src.protocol !== 'http:' ) {
				return;
			}
			const script = document.createElement( 'script' );
			script.src = src.href;
			script.async = el.hasAttribute( 'async' );
			script.defer = el.hasAttribute( 'defer' );
			el.dataset.novaActivated = '1';
			activated.add( cat );
			el.parentNode.insertBefore( script, el.nextSibling );
		} );
	};

	const clearTrackingCookies = () => {
		const host = location.hostname.split( '.' );
		const domains = [ '' ];
		for ( let i = 0; i < host.length - 1; i++ ) {
			domains.push( '; Domain=' + host.slice( i ).join( '.' ) );
		}
		document.cookie.split( '; ' ).forEach( ( pair ) => {
			const name = pair.split( '=' )[ 0 ];
			if ( /^(_ga|_gid|_gat|_gcl|_fbp|_fbc)/.test( name ) ) {
				domains.forEach( ( d ) => {
					document.cookie = name + '=; Max-Age=0; Path=/' + d;
				} );
			}
		} );
	};

	const sendLog = async ( data ) => {
		if ( ! endpoint || typeof fetch !== 'function' ) {
			return;
		}
		const body = {
			analytics: data.analytics,
			marketing: data.marketing,
			version: data.v,
			nonce: data.nonce,
			lang,
		};
		const previousReceipt = lastReceipt || data;
		if ( previousReceipt.id && previousReceipt.sig ) {
			body.id = previousReceipt.id;
			body.sig = previousReceipt.sig;
		}
		try {
			const response = await fetch( endpoint, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( body ),
				credentials: 'omit',
				keepalive: true,
			} );
			const receipt = response.ok ? await response.json() : null;
			if ( ! receipt || receipt.nonce !== data.nonce || typeof receipt.id !== 'string' || typeof receipt.sig !== 'string' ) {
				return;
			}

			// Queued requests reuse the signed ID, even when the cookie already holds a newer choice.
			lastReceipt = { id: receipt.id, sig: receipt.sig };
			const current = readCookie();
			if ( current && current.nonce === receipt.nonce ) {
				writeCookie( { ...current, ...lastReceipt } );
				return true;
			}
		} catch ( e ) {
			// Keep the local choice if the receipt request fails.
		}
	};

	const hideBanner = () => {
		if ( banner ) {
			banner.hidden = true;
		}
	};

	const save = ( choice ) => {
		const previous = readCookie();
		const data = {
			v: version,
			nonce: uuid(),
			id: previous && typeof previous.id === 'string' ? previous.id : '',
			sig: previous && typeof previous.sig === 'string' ? previous.sig : '',
			ts: Math.floor( Date.now() / 1000 ),
			analytics: !! ( categories.analytics && choice.analytics ),
			marketing: !! ( categories.marketing && choice.marketing ),
		};
		writeCookie( data );
		gtagUpdate( data );
		hideBanner();

		const revoked = [ 'analytics', 'marketing' ].some( ( c ) => activated.has( c ) && ! data[ c ] );
		if ( revoked ) {
			clearTrackingCookies();
		} else {
			activateScripts( data );
		}

		pendingLog = pendingLog.then( async () => {
			const saved = await sendLog( data );
			if ( revoked && saved && readCookie()?.nonce === data.nonce ) {
				// Already-loaded third-party scripts cannot be unloaded: reload without them.
				location.reload();
			}
		} );
		document.dispatchEvent( new CustomEvent( 'nova:consent', { detail: { ...data } } ) );
	};

	const openPrefs = ( trigger ) => {
		if ( ! dialog ) {
			return;
		}
		lastTrigger = trigger || null;
		const current = readCookie();
		dialog.querySelectorAll( 'input[data-nova-cat]' ).forEach( ( input ) => {
			input.checked = !! ( current && current[ input.dataset.novaCat ] === true );
		} );
		if ( typeof dialog.showModal === 'function' ) {
			dialog.showModal();
		} else {
			dialog.setAttribute( 'open', '' );
		}
		const first = dialog.querySelector( 'input[data-nova-cat], button[data-nova-action]' );
		if ( first ) {
			first.focus();
		}
	};

	const closeDialog = () => {
		if ( ! dialog ) {
			return;
		}
		if ( typeof dialog.close === 'function' ) {
			dialog.close();
		} else {
			dialog.removeAttribute( 'open' );
		}
	};

	if ( dialog ) {
		dialog.addEventListener( 'close', () => {
			if ( lastTrigger && document.contains( lastTrigger ) && lastTrigger.offsetParent !== null ) {
				lastTrigger.focus();
			}
			lastTrigger = null;
		} );
		// Click on the backdrop (the dialog element itself) closes it.
		dialog.addEventListener( 'click', ( event ) => {
			if ( event.target === dialog ) {
				closeDialog();
			}
		} );
	}

	document.addEventListener( 'click', ( event ) => {
		const target = event.target;
		if ( ! ( target instanceof Element ) ) {
			return;
		}

		const reopen = target.closest( 'a[href="#nova-cookie-settings"]' );
		if ( reopen ) {
			event.preventDefault();
			openPrefs( reopen );
			return;
		}

		const button = target.closest( '[data-nova-action]' );
		if ( ! button || ! root.contains( button ) ) {
			return;
		}

		switch ( button.dataset.novaAction ) {
			case 'accept':
				closeDialog();
				save( { analytics: true, marketing: true } );
				break;
			case 'reject':
				save( { analytics: false, marketing: false } );
				break;
			case 'prefs':
				openPrefs( button );
				break;
			case 'save': {
				const choice = { analytics: false, marketing: false };
				dialog.querySelectorAll( 'input[data-nova-cat]' ).forEach( ( input ) => {
					choice[ input.dataset.novaCat ] = input.checked;
				} );
				closeDialog();
				save( choice );
				break;
			}
			case 'close':
				closeDialog();
				break;
			default:
				break;
		}
	} );

	// Initial state.
	const existing = readCookie();
	if ( existing ) {
		// Only enabled categories count, whatever an old or tampered cookie says.
		const effective = Object.assign( {}, existing, {
			analytics: categories.analytics && existing.analytics === true,
			marketing: categories.marketing && existing.marketing === true,
		} );
		activateScripts( effective );
		document.dispatchEvent( new CustomEvent( 'nova:consent', { detail: effective } ) );
	} else if ( banner ) {
		banner.hidden = false;
	}
} )();
