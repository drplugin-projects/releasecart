/**
 * Enhance the server-rendered checkout.
 */

/**
 * The shared frontend bootstrap config.
 *
 * @type {{apiRoot: string, nonce?: string}}
 */
const config = window.releaseCart || { apiRoot: '/wp-json/releasecart/v1/' };

/**
 * Builds headers for releasecart/v1 calls.
 *
 * @return {Object} Fetch headers.
 */
function apiHeaders() {
	const headers = { 'Content-Type': 'application/json' };
	if ( config.nonce ) {
		headers[ 'X-WP-Nonce' ] = config.nonce;
	}
	return headers;
}

/**
 * Informational message-region class.
 *
 * @type {string}
 */
const NOTICE_CLASS = 'releasecart-checkout__errors--notice';

/**
 * Delay before a totals quote.
 *
 * @type {number}
 */
const QUOTE_DEBOUNCE_MS = 400;

/**
 * Redirect marker for a refused discount change.
 *
 * @type {string}
 */
const ERROR_MARKER = 'releasecart_cart_error';

/**
 * Currencies stored as whole units in the minor field.
 *
 * @type {string[]}
 */
const ZERO_DECIMAL_CURRENCIES = [
	'BIF',
	'CLP',
	'DJF',
	'GNF',
	'JPY',
	'KMF',
	'KRW',
	'MGA',
	'PYG',
	'RWF',
	'UGX',
	'VND',
	'VUV',
	'XAF',
	'XOF',
	'XPF',
];

/**
 * Formats a minor-unit amount for the buyer locale.
 *
 * @param {number} minor    Amount in minor units.
 * @param {string} currency ISO 4217 currency code.
 * @return {string} Localized amount, e.g. "$49.00".
 */
function formatMoney( minor, currency ) {
	const divisor = ZERO_DECIMAL_CURRENCIES.includes( currency.toUpperCase() )
		? 1
		: 100;

	return new Intl.NumberFormat( undefined, {
		style: 'currency',
		currency,
		// Match server-rendered line prices.
		currencyDisplay: 'narrowSymbol',
	} ).format( minor / divisor );
}

/**
 * Show a message in the form's live error region.
 *
 * @param {HTMLFormElement} form    The checkout form.
 * @param {string}          message Text to announce; empty clears it.
 * @return {void}
 */
function showError( form, message ) {
	const region = form.querySelector( '.releasecart-checkout__errors' );
	if ( region ) {
		region.textContent = message;
		region.classList.remove( NOTICE_CLASS );
	}
}

/**
 * Collects extension checkout fields by ID.
 *
 * Empty fields are omitted. Checked boxes send '1'.
 *
 * @param {HTMLFormElement} form The checkout form.
 * @return {Object} Field id to string value.
 */
function collectFields( form ) {
	const values = {};

	form.querySelectorAll( '[data-releasecart-field]' ).forEach(
		( control ) => {
			const id = control.getAttribute( 'data-releasecart-field' );

			if ( ! id ) {
				return;
			}

			if ( 'checkbox' === control.type ) {
				if ( control.checked ) {
					values[ id ] = '1';
				}
				return;
			}

			const value =
				'string' === typeof control.value ? control.value.trim() : '';

			if ( value ) {
				values[ id ] = value;
			}
		}
	);

	return values;
}

/**
 * Gets the trimmed discount code, if present.
 *
 * @param {HTMLFormElement} form The checkout form.
 * @return {string} The code.
 */
function discountCode( form ) {
	const root = form.closest( '[data-releasecart-checkout]' ) || form;
	const input = root.querySelector( '#releasecart-checkout-discount' );

	return input ? input.value.trim() : '';
}

/**
 * How often the return panel asks for the order status, in milliseconds.
 *
 * @type {number}
 */
const POLL_INTERVAL_MS = 2000;

/**
 * How many times the return panel asks before it stops.
 *
 * @type {number}
 */
const POLL_ATTEMPTS = 30;

/**
 * The parameters Stripe adds to the return URL. A retry drops them, and Stripe
 * adds fresh ones.
 *
 * @type {string[]}
 */
const STRIPE_RETURN_PARAMS = [
	'payment_intent',
	'payment_intent_client_secret',
	'setup_intent',
	'setup_intent_client_secret',
	'redirect_status',
];

/**
 * Create the Payment Element for a client secret and mount it.
 *
 * @param {Object}             stripe       The Stripe.js instance.
 * @param {string}             clientSecret The intent's client secret.
 * @param {HTMLElement|string} target       Where to mount the element.
 * @param {Function}           onLoadError  Called with the Elements group when the element cannot load.
 * @return {Object} The Elements group the confirm call takes.
 */
function mountPaymentElement( stripe, clientSecret, target, onLoadError ) {
	const elements = stripe.elements( { clientSecret } );
	const paymentElement = elements.create( 'payment', { layout: 'tabs' } );

	paymentElement.on( 'loaderror', () => {
		paymentElement.destroy();
		onLoadError( elements );
	} );
	paymentElement.mount( target );

	return elements;
}

/**
 * Whether an intent's next action is a voucher or transfer the buyer pays later.
 *
 * @param {?Object} action The intent's next_action.
 * @return {boolean} True for vouchers such as OXXO or Boleto, bank transfers and microdeposits.
 */
function awaitsOfflinePayment( action ) {
	const type = action && 'string' === typeof action.type ? action.type : '';

	return (
		'display_bank_transfer_instructions' === type ||
		'verify_with_microdeposits' === type ||
		/_display_details$/.test( type )
	);
}

/**
 * The return panel state for an intent read with Stripe.js.
 *
 * @param {Object} intent A PaymentIntent or SetupIntent.
 * @return {?string} The state, or null for a status the panel does not know.
 */
function stateForIntent( intent ) {
	switch ( intent.status ) {
		case 'succeeded':
			return 'confirming';
		case 'processing':
			return 'processing';
		case 'requires_action':
			return awaitsOfflinePayment( intent.next_action )
				? 'awaiting'
				: 'failed';
		case 'requires_payment_method':
		case 'requires_confirmation':
			return 'failed';
		case 'canceled':
			return 'closed';
		default:
			return null;
	}
}

/**
 * The return URL for a retry: this page without Stripe's parameters.
 *
 * @return {string} Absolute return URL.
 */
function retryReturnUrl() {
	const url = new URL( window.location.href );

	STRIPE_RETURN_PARAMS.forEach( ( name ) => url.searchParams.delete( name ) );

	return url.toString();
}

/**
 * Drive the payment return panel: read the intent, offer the retry, poll the order.
 *
 * @param {HTMLElement} panel The confirmation panel.
 * @return {void}
 */
function wireReturn( panel ) {
	const uuid = panel.getAttribute( 'data-order-uuid' ) || '';
	const hint = panel.getAttribute( 'data-redirect-status' ) || '';
	const secret = panel.getAttribute( 'data-client-secret' ) || '';
	const key = panel.getAttribute( 'data-publishable-key' ) || '';
	const isSetup = 0 === secret.indexOf( 'seti_' );
	const heading = panel.querySelector(
		'.releasecart-checkout__confirmation-heading'
	);
	const line = panel.querySelector(
		'.releasecart-checkout__confirmation-status'
	);
	const store = panel.querySelector( '.releasecart-checkout__return-store' );
	const retry = panel.querySelector( '.releasecart-checkout__retry' );
	const view = {
		state: panel.getAttribute( 'data-return-state' ) || 'confirming',
		canRetry: !! retry,
		intentKnown: false,
		polling: false,
		stripe: null,
		elements: null,
	};

	/**
	 * Show a state: heading, line, store link and form.
	 *
	 * @param {string} state The state to show.
	 * @return {void}
	 */
	function show( state ) {
		const headingKey = {
			confirming: 'thanks',
			confirmed: 'thanks',
			processing: 'thanks',
			awaiting: 'thanks',
			timeout: 'thanks',
			failed: 'failed',
			closed: 'closed',
		}[ state ];
		let lineKey = state;

		if ( 'failed' === state ) {
			lineKey = view.canRetry ? 'retry' : 'again';
		} else if ( 'closed' === state ) {
			lineKey = 'again';
		}

		view.state = state;
		panel.setAttribute( 'data-return-state', state );

		const headingText =
			headingKey && panel.getAttribute( 'data-heading-' + headingKey );

		if ( heading && headingText ) {
			heading.textContent = headingText;
			heading.hidden = false;
		}

		const lineText = panel.getAttribute( 'data-msg-' + lineKey );

		if ( line && lineText ) {
			line.textContent = lineText;
		}

		if ( store ) {
			store.hidden = ! (
				'closed' === state ||
				( 'failed' === state && ! view.canRetry )
			);
		}

		if ( retry ) {
			retry.hidden = ! ( 'failed' === state && view.canRetry );
		}
	}

	/**
	 * Ask for the order status until it completes or the tries run out.
	 *
	 * @return {void}
	 */
	function poll() {
		if ( ! uuid || view.polling ) {
			return;
		}

		view.polling = true;
		let attempts = 0;

		/**
		 * Schedule the next try, or end the poll.
		 *
		 * @return {void}
		 */
		function next() {
			if ( attempts < POLL_ATTEMPTS ) {
				window.setTimeout( tick, POLL_INTERVAL_MS );
				return;
			}

			view.polling = false;

			// Processing and awaiting already say the email follows.
			if ( 'confirming' === view.state ) {
				show( 'timeout' );
			}
		}

		/**
		 * One try.
		 *
		 * @return {void}
		 */
		function tick() {
			attempts += 1;
			fetch(
				config.apiRoot +
					'checkout/status/' +
					encodeURIComponent( uuid ),
				{ headers: apiHeaders() }
			)
				.then( ( response ) =>
					response.ok ? response.json() : null
				)
				.then( ( body ) => {
					if ( body && true === body.completed ) {
						view.polling = false;
						show( 'confirmed' );
						return;
					}

					// After a retry the order stays failed until its webhook, so trust
					// a known intent or a non-failed redirect over the order.
					if (
						body &&
						'failed' === body.status &&
						! view.intentKnown &&
						( '' === hint || 'failed' === hint ) &&
						'failed' !== view.state
					) {
						show( 'failed' );
					}

					next();
				} )
				.catch( next );
		}

		tick();
	}

	/**
	 * Read the intent the return URL named.
	 *
	 * @return {Promise<?Object>} The intent, or null when the read fails.
	 */
	function readIntent() {
		let read;

		try {
			read = isSetup
				? view.stripe.retrieveSetupIntent( secret )
				: view.stripe.retrievePaymentIntent( secret );
		} catch {
			return Promise.resolve( null );
		}

		return Promise.resolve( read )
			.then( ( result ) => {
				if ( ! result || result.error ) {
					return null;
				}

				return result.setupIntent || result.paymentIntent || null;
			} )
			.catch( () => null );
	}

	/**
	 * Mount the Payment Element in the retry form.
	 *
	 * @return {void}
	 */
	function mountRetry() {
		if ( view.elements || ! retry ) {
			return;
		}

		try {
			view.elements = mountPaymentElement(
				view.stripe,
				secret,
				retry.querySelector( '.releasecart-checkout__retry-payment' ),
				() => {
					view.elements = null;
					view.canRetry = false;
					show( view.state );
				}
			);
		} catch {
			view.elements = null;
			view.canRetry = false;
		}
	}

	/**
	 * Show the state an intent is in.
	 *
	 * @param {?Object} intent The intent, or null.
	 * @return {boolean} False when the intent says nothing the panel knows.
	 */
	function applyIntent( intent ) {
		const state = intent ? stateForIntent( intent ) : null;

		if ( null === state ) {
			return false;
		}

		view.intentKnown = true;

		if ( 'failed' === state && view.canRetry ) {
			mountRetry();
		}

		show( state );

		if ( 'failed' !== state && 'closed' !== state ) {
			poll();
		}

		return true;
	}

	/**
	 * Confirm the same intent again from the retry form.
	 *
	 * @return {void}
	 */
	function wireRetry() {
		if ( ! retry ) {
			return;
		}

		const region = retry.querySelector( '.releasecart-checkout__errors' );
		let busy = false;

		retry.addEventListener( 'submit', ( event ) => {
			event.preventDefault();

			if ( busy || ! view.elements ) {
				return;
			}

			busy = true;
			retry.classList.add( 'releasecart-checkout__retry--busy' );

			if ( region ) {
				region.textContent = '';
			}

			const args = {
				elements: view.elements,
				confirmParams: { return_url: retryReturnUrl() },
			};

			Promise.resolve(
				isSetup
					? view.stripe.confirmSetup( args )
					: view.stripe.confirmPayment( args )
			)
				.then( ( result ) => {
					// A good confirm leaves for the return URL.
					if ( ! result || ! result.error ) {
						return null;
					}

					if ( region ) {
						region.textContent =
							result.error.message ||
							panel.getAttribute( 'data-msg-error' ) ||
							'';
					}

					// Another tab may have paid this intent meanwhile.
					return readIntent().then( ( intent ) => {
						const state = intent ? stateForIntent( intent ) : null;

						if ( state && 'failed' !== state ) {
							applyIntent( intent );
						}
					} );
				} )
				.catch( () => {
					if ( region ) {
						region.textContent =
							panel.getAttribute( 'data-msg-error' ) || '';
					}
				} )
				.finally( () => {
					busy = false;
					retry.classList.remove(
						'releasecart-checkout__retry--busy'
					);
				} );
		} );
	}

	// A settled order has nothing left to read or wait for.
	if (
		[ 'confirmed', 'refunded', 'closed', 'not_found' ].includes(
			view.state
		)
	) {
		return;
	}

	if ( secret && key && 'function' === typeof window.Stripe ) {
		try {
			view.stripe = window.Stripe( key );
		} catch {
			view.stripe = null;
		}
	}

	if ( ! view.stripe ) {
		view.canRetry = false;
		show( view.state );
		poll();
		return;
	}

	wireRetry();

	readIntent().then( ( intent ) => {
		if ( applyIntent( intent ) ) {
			return;
		}

		// Without the intent the form cannot be trusted to work.
		view.canRetry = false;

		if ( 'failed' === view.state ) {
			show( 'failed' );
		}

		poll();
	} );
}

/**
 * Build the Stripe return URL with the order UUID.
 *
 * @param {string} uuid The order uuid.
 * @return {string} Absolute return URL.
 */
function returnUrl( uuid ) {
	const url = new URL( window.location.href );
	url.searchParams.delete( 'releasecart_cart_error' );
	url.searchParams.set( 'releasecart_order', uuid );
	return url.toString();
}

/**
 * Write an amount into the summary's total row.
 *
 * @param {HTMLElement} root     The checkout root.
 * @param {number}      minor    Grand total in minor units.
 * @param {string}      currency ISO 4217 currency code.
 * @return {boolean} True when this actually moved the displayed figure.
 */
function writeTotal( root, minor, currency ) {
	const total = root.querySelector( '[data-total-minor]' );

	if ( ! total ) {
		return false;
	}

	const moved = readMinor( total, 'data-total-minor' ) !== minor;

	total.textContent = formatMoney( minor, currency );
	total.setAttribute( 'data-total-minor', String( minor ) );

	return moved;
}

/**
 * Read the rendered minor-unit amount for later comparison.
 *
 * @param {?HTMLElement} element   The element carrying the attribute.
 * @param {string}       attribute The attribute name.
 * @return {?number} The amount, or null when absent or unparseable.
 */
function readMinor( element, attribute ) {
	if ( ! element ) {
		return null;
	}

	const value = parseInt( element.getAttribute( attribute ), 10 );

	return Number.isNaN( value ) ? null : value;
}

/**
 * Update the tax row and hide it when tax is zero.
 *
 * @param {HTMLElement} root     The checkout root.
 * @param {number}      minor    Tax in minor units.
 * @param {string}      currency ISO 4217 currency code.
 * @return {boolean} True when this actually moved the displayed figure.
 */
function writeTax( root, minor, currency ) {
	const row = root.querySelector( '[data-releasecart-tax-line]' );
	const amount = row && row.querySelector( '[data-releasecart-tax-amount]' );

	if ( ! row || ! amount ) {
		return false;
	}

	const moved = readMinor( row, 'data-tax-minor' ) !== minor;

	amount.textContent = formatMoney( minor, currency );
	row.setAttribute( 'data-tax-minor', String( minor ) );
	row.hidden = 0 === minor;

	return moved;
}

/**
 * Update the code discount row from a quote.
 *
 * @param {HTMLElement} root     The checkout root.
 * @param {*}           discount The `discount` field of a quote response.
 * @param {string}      currency ISO 4217 currency code.
 * @return {void}
 */
function writeDiscount( root, discount, currency ) {
	const summary = root.querySelector( '.releasecart-checkout__summary' );

	if ( ! summary ) {
		return;
	}

	let line = summary.querySelector( '[data-releasecart-discount-line]' );

	const valid =
		discount &&
		true === discount.valid &&
		'number' === typeof discount.amount &&
		discount.amount > 0;

	if ( ! valid ) {
		if ( line ) {
			line.remove();
		}
		return;
	}

	if ( ! line ) {
		line = document.createElement( 'p' );
		line.className = 'releasecart-checkout__discount-line';
		line.setAttribute( 'data-releasecart-discount-line', '' );
		line.appendChild( document.createElement( 'span' ) );
		const amountEl = document.createElement( 'span' );
		amountEl.setAttribute( 'data-releasecart-discount-amount', '' );
		line.appendChild( amountEl );

		// Keep code discounts before automatic discounts and tax.
		const anchor =
			summary.querySelector( '[data-releasecart-auto-discount-line]' ) ||
			summary.querySelector( '[data-releasecart-tax-line]' ) ||
			summary.querySelector( '.releasecart-checkout__total' );
		if ( anchor ) {
			summary.insertBefore( line, anchor );
		} else {
			summary.appendChild( line );
		}
	}

	line.querySelector( 'span' ).textContent =
		'string' === typeof discount.label ? discount.label : '';
	line.querySelector( '[data-releasecart-discount-amount]' ).textContent =
		'-' + formatMoney( discount.amount, currency );
	// Keep the rendered code discount for intent reconciliation.
	line.setAttribute( 'data-discount-minor', String( discount.amount ) );
}

/**
 * Update the automatic discount row from a server response.
 *
 * @param {HTMLElement} root     The checkout root.
 * @param {*}           auto     The `auto_discount` field of a quote or intent response.
 * @param {string}      currency ISO 4217 currency code.
 * @return {void}
 */
function writeAutoDiscount( root, auto, currency ) {
	const summary = root.querySelector( '.releasecart-checkout__summary' );

	if ( ! summary ) {
		return;
	}

	let line = summary.querySelector( '[data-releasecart-auto-discount-line]' );

	const valid = auto && 'number' === typeof auto.amount && auto.amount > 0;

	if ( ! valid ) {
		if ( line ) {
			line.remove();
		}
		return;
	}

	if ( ! line ) {
		line = document.createElement( 'p' );
		line.className = 'releasecart-checkout__discount-line';
		line.setAttribute( 'data-releasecart-auto-discount-line', '' );
		line.appendChild( document.createElement( 'span' ) );
		const amountEl = document.createElement( 'span' );
		amountEl.setAttribute( 'data-releasecart-auto-discount-amount', '' );
		line.appendChild( amountEl );

		// Keep automatic discounts before tax.
		const anchor =
			summary.querySelector( '[data-releasecart-tax-line]' ) ||
			summary.querySelector( '.releasecart-checkout__total' );
		if ( anchor ) {
			summary.insertBefore( line, anchor );
		} else {
			summary.appendChild( line );
		}
	}

	line.querySelector( 'span' ).textContent =
		'string' === typeof auto.label ? auto.label : '';
	line.querySelector(
		'[data-releasecart-auto-discount-amount]'
	).textContent = '-' + formatMoney( auto.amount, currency );
	// Keep the rendered automatic discount for reconciliation.
	line.setAttribute( 'data-discount-minor', String( auto.amount ) );
}

/**
 * Join valid server notices for the shared message region.
 *
 * @param {*} notices The `notices` value from a quote or an intent response.
 * @return {string} The joined text, or '' when there is nothing to say.
 */
function noticeText( notices ) {
	return Array.isArray( notices )
		? notices
				.filter(
					( notice ) => 'string' === typeof notice && '' !== notice
				)
				.join( ' ' )
		: '';
}

/**
 * Text for a refused intent.
 *
 * A 400 carries the real reasons in `data.errors` under a generic summary.
 *
 * @param {*} body The error response.
 * @return {string} The reasons, else the message, else ''.
 */
function refusalText( body ) {
	if ( ! body ) {
		return '';
	}

	const reasons = body.data ? noticeText( body.data.errors ) : '';

	if ( '' !== reasons ) {
		return reasons;
	}

	return 'string' === typeof body.message ? body.message : '';
}

/**
 * Show current notices without clearing an error from an unchanged total.
 *
 * @param {HTMLFormElement} form       The checkout form.
 * @param {Array}           notices    Notice strings from the response.
 * @param {boolean}         superseded Whether this response moved a figure the
 *                                     buyer can see. Consulted only when there are no notices to show.
 * @return {void}
 */
function showNotices( form, notices, superseded ) {
	const region = form.querySelector( '.releasecart-checkout__errors' );

	if ( ! region ) {
		return;
	}

	const text = noticeText( notices );

	if ( '' !== text ) {
		region.textContent = text;
		region.classList.add( NOTICE_CLASS );
		return;
	}

	if ( region.classList.contains( NOTICE_CLASS ) || superseded ) {
		region.textContent = '';
		region.classList.remove( NOTICE_CLASS );
	}
}

/**
 * Provide a safe default quote-cancel hook.
 *
 * @return {void}
 */
function noop() {}

/**
 * Create per-form state shared by quotes and payment.
 *
 * @return {{stripe: ?Object, elements: ?Object, secret: ?string, uuid: ?string,
 *           busy: boolean, cancelQuote: Function, quoteSeq: number,
 *           requestQuote: ?Function}} The state object.
 */
function createSession() {
	return {
		stripe: null,
		elements: null,
		secret: null,
		uuid: null,
		busy: false,
		cancelQuote: noop,
		// Let newer quotes supersede older responses.
		quoteSeq: 0,
		// Let discount actions request a quote without field listeners.
		requestQuote: null,
	};
}

/**
 * Check whether payment owns the displayed total.
 *
 * @param {Object} session The shared per-form state.
 * @return {boolean} True when no quote may be issued or applied.
 */
function isCommitted( session ) {
	return session.busy || null !== session.elements;
}

/**
 * Turn the State input into a list of states while the billing country has one.
 *
 * The server renders the text input and puts the lists in the page data
 * (`stateField`), so a theme's copy of the template needs no change.
 *
 * @param {HTMLFormElement} form The checkout form.
 * @return {void}
 */
function wireStateField( form ) {
	const data = config.stateField;
	const country = form.querySelector(
		'[data-releasecart-field="billing_country"]'
	);
	let control = form.querySelector(
		'[data-releasecart-field="billing_state"]'
	);

	if (
		! country ||
		! control ||
		! data ||
		! data.regions ||
		'object' !== typeof data.regions
	) {
		return;
	}

	const labels = data.labels || {};
	const label = control.id
		? form.querySelector( 'label[for="' + control.id + '"]' )
		: null;
	// Carried over to each new control, so the server and collectFields() see one field.
	const shared = [ 'id', 'name', 'data-releasecart-field', 'autocomplete' ]
		.filter( ( attribute ) => control.hasAttribute( attribute ) )
		.map( ( attribute ) => [
			attribute,
			control.getAttribute( attribute ),
		] );

	// The country whose list is showing, '' for the text input.
	let shown = '';
	let typed = control.value;
	const chosen = {};

	/**
	 * Find the listed code for what the buyer typed, code or name in any case.
	 *
	 * @param {Array} list Code and name pairs.
	 * @return {string} The code, or ''.
	 */
	function typedCode( list ) {
		const wanted = typed.trim().toLowerCase();
		const match = list.find(
			( pair ) =>
				'' !== wanted &&
				( pair[ 0 ].toLowerCase() === wanted ||
					pair[ 1 ].toLowerCase() === wanted )
		);

		return match ? match[ 0 ] : '';
	}

	/**
	 * Build the select for one country's list.
	 *
	 * @param {string} code The country code.
	 * @param {Array}  list Code and name pairs.
	 * @return {HTMLSelectElement} The select.
	 */
	function buildSelect( code, list ) {
		const select = document.createElement( 'select' );
		const placeholder = document.createElement( 'option' );

		select.className = 'releasecart-select';
		placeholder.value = '';
		placeholder.textContent = data.placeholder || '';
		select.appendChild( placeholder );

		list.forEach( ( pair ) => {
			const option = document.createElement( 'option' );
			option.value = pair[ 0 ];
			option.textContent = pair[ 1 ];
			select.appendChild( option );
		} );

		if ( data.required ) {
			select.required = true;
			select.setAttribute( 'aria-required', 'true' );
			placeholder.disabled = true;
		}

		select.value = chosen[ code ] || typedCode( list );

		if ( '' === select.value ) {
			placeholder.selected = true;
		}

		return select;
	}

	/**
	 * Build the free-text input, holding what the buyer typed.
	 *
	 * @return {HTMLInputElement} The input.
	 */
	function buildInput() {
		const input = document.createElement( 'input' );

		input.type = 'text';
		input.className = 'releasecart-input';
		input.value = typed;

		return input;
	}

	/**
	 * Show the list or the text input for the chosen country.
	 *
	 * @return {void}
	 */
	function sync() {
		const code = country.value;
		const list = Array.isArray( data.regions[ code ] )
			? data.regions[ code ]
			: null;
		const wanted = list ? code : '';

		if ( wanted === shown ) {
			return;
		}

		if ( '' === shown ) {
			typed = control.value;
		} else {
			chosen[ shown ] = control.value;
		}

		const next = list ? buildSelect( code, list ) : buildInput();

		shared.forEach( ( pair ) => next.setAttribute( pair[ 0 ], pair[ 1 ] ) );
		control.replaceWith( next );
		control = next;
		shown = wanted;

		if ( label ) {
			let text = labels.text;

			if ( list ) {
				text = data.required ? labels.list : labels.list_optional;
			}

			if ( text ) {
				label.textContent = text;
			}
		}
	}

	country.addEventListener( 'change', sync );
	sync();
}

/**
 * Re-price the summary after relevant field changes.
 * The payment intent remains authoritative after submission.
 *
 * @param {HTMLFormElement} form    The checkout form.
 * @param {Object}          session The shared per-form state.
 * @return {void}
 */
function wireLiveQuote( form, session ) {
	const root = form.closest( '[data-releasecart-checkout]' );

	if ( ! root ) {
		return;
	}

	// Do not quote discount codes until the buyer applies them.
	const controls = Array.prototype.slice.call(
		form.querySelectorAll( '[data-releasecart-field]' )
	);

	/**
	 * Debounce handle for the pending quote request.
	 *
	 * @type {?number}
	 */
	let timer = null;

	/**
	 * Quote request.
	 *
	 * @param {string} [codeOverride] Code.
	 * @return {Promise<?Object>} Quote or null.
	 */
	function requestQuote( codeOverride ) {
		session.quoteSeq += 1;
		const sequence = session.quoteSeq;

		const body = collectFields( form );
		const code = undefined !== codeOverride ? codeOverride : '';
		if ( code ) {
			body.discount_code = code;
		}

		return fetch( config.apiRoot + 'checkout/quote', {
			method: 'POST',
			headers: apiHeaders(),
			body: JSON.stringify( body ),
		} )
			.then( ( response ) => ( response.ok ? response.json() : null ) )
			.then( ( answer ) => {
				// Mark stale quotes as distinct from failed quotes.
				if ( sequence !== session.quoteSeq || isCommitted( session ) ) {
					return undefined;
				}

				// Leave totals unchanged when the quote fails.
				if ( ! answer || ! answer.currency ) {
					return answer || null;
				}

				// Clear errors only when this quote changed a figure.
				let moved = false;

				if ( 'number' === typeof answer.tax_total ) {
					moved = writeTax( root, answer.tax_total, answer.currency );
				}

				if ( 'number' === typeof answer.total ) {
					moved =
						writeTotal( root, answer.total, answer.currency ) ||
						moved;
				}

				writeDiscount( root, answer.discount, answer.currency );
				writeAutoDiscount(
					root,
					answer.auto_discount,
					answer.currency
				);
				showNotices( form, answer.notices, moved );

				// Remove an invalid stored code from the rendered cart.
				if (
					'' === code &&
					answer.discount &&
					false === answer.discount.valid &&
					'function' === typeof session.onDiscountInvalidated
				) {
					session.onDiscountInvalidated( answer.discount.message );
				}

				return answer;
			} )
			.catch( () => null );
	}

	// Let discount actions quote without quote-relevant fields.
	session.requestQuote = requestQuote;

	/**
	 * Cancel pending quotes before the payment intent sets totals.
	 *
	 * @return {void}
	 */
	function cancelQuote() {
		window.clearTimeout( timer );
		timer = null;
		session.quoteSeq += 1;
	}

	session.cancelQuote = cancelQuote;

	// No fields need quotes, but discount actions can still quote.
	if ( ! controls.length ) {
		return;
	}

	/**
	 * Debounce rapid field changes into one quote.
	 *
	 * @return {void}
	 */
	function schedule() {
		window.clearTimeout( timer );
		timer = null;

		// Ignore field changes after payment starts.
		if ( isCommitted( session ) ) {
			return;
		}

		timer = window.setTimeout( requestQuote, QUOTE_DEBOUNCE_MS );
	}

	// Listen on the form, so a control swapped in later (the State list) quotes
	// too. The capture phase also sees a change event dispatched without bubbles.
	form.addEventListener(
		'change',
		( event ) => {
			const target = event.target;

			if (
				target &&
				'function' === typeof target.matches &&
				target.matches( '[data-releasecart-field]' )
			) {
				schedule();
			}
		},
		true
	);

	// Quote prefilled fields, but not an empty form.
	if ( controls.some( hasQuotableValue ) ) {
		schedule();
	}
}

/**
 * Check whether a control can affect a quote.
 *
 * @param {HTMLElement} control A [data-releasecart-field] control.
 * @return {boolean} True when the control already has a value.
 */
function hasQuotableValue( control ) {
	if ( 'checkbox' === control.type || 'radio' === control.type ) {
		return true === control.checked;
	}

	return 'string' === typeof control.value && '' !== control.value.trim();
}

/**
 * Reconcile the rendered total with the payment intent.
 * Show a warning unless the server notice explains the change.
 *
 * @param {HTMLFormElement} form    The checkout form.
 * @param {Object}          body    The intent response (amount, tax_total, currency, notices).
 * @param {Object}          session The shared per-form state, for reverting the discount chip.
 * @return {void}
 */
function reconcileTotal( form, body, session ) {
	if ( 'number' !== typeof body.amount || ! body.currency ) {
		return;
	}

	const root = form.closest( '[data-releasecart-checkout]' );
	const total = root && root.querySelector( '[data-total-minor]' );

	if ( ! total ) {
		return;
	}

	// Read displayed values before replacing either one.
	const rendered = readMinor( total, 'data-total-minor' );
	const moved = rendered !== body.amount;
	const explained = ! moved || taxExplainsTheChange( root, body, rendered );

	if ( 'number' === typeof body.tax_total ) {
		writeTax( root, body.tax_total, body.currency );
	}

	if ( moved ) {
		writeTotal( root, body.amount, body.currency );
	}

	// Match the automatic discount line to the payment intent.
	writeAutoDiscount( root, body.auto_discount, body.currency );

	// Remove the code row when the payment intent drops that code.
	const codeAmount =
		body.discount &&
		true === body.discount.valid &&
		'number' === typeof body.discount.amount
			? body.discount.amount
			: 0;
	if ( 0 === codeAmount ) {
		const staleLine = root.querySelector(
			'[data-releasecart-discount-line]'
		);
		if ( staleLine ) {
			staleLine.remove();

			if ( 'function' === typeof session.showDiscountInput ) {
				session.showDiscountInput();
			}
		}
	}

	if ( explained ) {
		showNotices( form, body.notices, moved );
		return;
	}

	showError( form, form.getAttribute( 'data-msg-total-changed' ) || '' );
}

/**
 * Check whether tax and discounts fully explain a total change.
 *
 * @param {HTMLElement} root     The checkout root.
 * @param {Object}      body     The intent response.
 * @param {?number}     rendered The total in minor units the buyer was shown.
 * @return {boolean} True when the movement is fully explained.
 */
function taxExplainsTheChange( root, body, rendered ) {
	if (
		'' === noticeText( body.notices ) ||
		null === rendered ||
		'number' !== typeof body.tax_total
	) {
		return false;
	}

	const renderedTax = readMinor(
		root.querySelector( '[data-releasecart-tax-line]' ),
		'data-tax-minor'
	);

	if ( null === renderedTax ) {
		return false;
	}

	// Combine rendered code and automatic discounts for comparison.
	const renderedDiscount =
		( readMinor(
			root.querySelector( '[data-releasecart-discount-line]' ),
			'data-discount-minor'
		) || 0 ) +
		( readMinor(
			root.querySelector( '[data-releasecart-auto-discount-line]' ),
			'data-discount-minor'
		) || 0 );
	const discountTotal =
		'number' === typeof body.discount_total ? body.discount_total : 0;

	return (
		body.amount - rendered ===
		body.tax_total - renderedTax + ( renderedDiscount - discountTotal )
	);
}

/**
 * Replace a stale checkout form with the login-required message.
 *
 * @param {HTMLFormElement} form The checkout form.
 * @param {Object}          body The error response ({ code, message }).
 * @return {void}
 */
function handleLoginRequired( form, body ) {
	form.querySelectorAll( 'button[type="submit"]' ).forEach( ( button ) => {
		button.hidden = true;
		button.disabled = true;
	} );

	const region = form.querySelector( '.releasecart-checkout__errors' );

	if ( ! region ) {
		return;
	}

	region.classList.remove( NOTICE_CLASS );
	region.textContent =
		( body && body.message ) || form.getAttribute( 'data-msg-error' ) || '';

	const reloadText = form.getAttribute( 'data-msg-reload' );

	if ( ! reloadText ) {
		return;
	}

	region.appendChild( document.createTextNode( ' ' ) );

	// Reload to render the server-side login form.
	const link = document.createElement( 'a' );
	link.href = window.location.href;
	link.className = 'releasecart-checkout__login-reload';
	link.textContent = reloadText;
	region.appendChild( link );
}

/**
 * Wire intent creation and Stripe payment confirmation.
 *
 * @param {HTMLFormElement} form  The checkout form.
 * @param {Object}          state The shared per-form state, see createSession().
 * @return {void}
 */
function wireForm( form, state ) {
	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();

		if ( state.busy ) {
			return;
		}

		// Prevent an advisory quote from replacing intent totals.
		state.cancelQuote();

		showError( form, '' );

		const gateway = submittedGateway( event, form );

		// Confirm Stripe after Elements mounts; other gateways redirect.
		if ( 'stripe' === gateway && state.elements ) {
			confirmPayment();
			return;
		}

		createIntent( gateway );
	} );

	/**
	 * Create an intent, then mount Stripe or redirect to the gateway.
	 *
	 * @param {string} gateway The selected gateway id.
	 * @return {void}
	 */
	function createIntent( gateway ) {
		const email = form.querySelector( '#releasecart-checkout-email' );

		if ( email && ! email.reportValidity() ) {
			return;
		}

		const firstName = form.querySelector(
			'#releasecart-checkout-first-name'
		);
		const lastName = form.querySelector(
			'#releasecart-checkout-last-name'
		);
		const company = form.querySelector( '#releasecart-checkout-company' );
		const code = discountCode( form );

		state.busy = true;
		form.classList.add( 'releasecart-checkout__form--busy' );

		// Core details override extension fields with matching IDs.
		const payload = Object.assign( collectFields( form ), {
			gateway,
			email: email ? email.value : '',
			first_name: firstName ? firstName.value : '',
			last_name: lastName ? lastName.value : '',
			company_name: company ? company.value : '',
		} );

		// Send only a typed code to avoid a rejected empty value.
		if ( code ) {
			payload.discount_code = code;
		}

		fetch( config.apiRoot + 'checkout/intent', {
			method: 'POST',
			headers: apiHeaders(),
			body: JSON.stringify( payload ),
		} )
			.then( ( response ) =>
				response
					.json()
					.then( ( body ) => ( { ok: response.ok, body } ) )
			)
			.then( ( { ok, body } ) => {
				if ( ! ok ) {
					// Show the login-required state instead of a generic error.
					if ( body && 'releasecart_login_required' === body.code ) {
						handleLoginRequired( form, body );
						return;
					}

					showError(
						form,
						refusalText( body ) ||
							form.getAttribute( 'data-msg-error' ) ||
							''
					);
					return;
				}

				// Redirect gateways continue on the gateway approval page.
				if ( body.redirect_url ) {
					window.location.assign( body.redirect_url );
					return;
				}

				if ( ! body.client_secret || ! body.publishable_key ) {
					showError(
						form,
						form.getAttribute( 'data-msg-error' ) || ''
					);
					return;
				}

				if ( 'undefined' === typeof window.Stripe ) {
					showError(
						form,
						form.getAttribute( 'data-msg-error' ) || ''
					);
					return;
				}

				state.uuid = body.order_uuid;
				state.secret = body.client_secret;
				state.stripe = window.Stripe( body.publishable_key );

				// Stripe refuses the secret of a settled intent, which leaves an empty box.
				// Drop the element so the next click asks the server, not a dead form.
				state.elements = mountPaymentElement(
					state.stripe,
					body.client_secret,
					'#releasecart-checkout-payment',
					( elements ) => {
						if ( state.elements === elements ) {
							state.elements = null;
						}
						showError(
							form,
							form.getAttribute( 'data-msg-error' ) || ''
						);
					}
				);

				showError( form, '' );
				reconcileTotal( form, body, state );

				// Show the payment hint only when the total check left nothing to say.
				const hint = form.getAttribute( 'data-msg-continue' );
				const region = form.querySelector(
					'.releasecart-checkout__errors'
				);
				if ( hint && region && '' === region.textContent ) {
					region.textContent = hint;
					region.classList.add( NOTICE_CLASS );
				}
			} )
			.catch( () =>
				showError( form, form.getAttribute( 'data-msg-error' ) || '' )
			)
			.finally( () => {
				state.busy = false;
				form.classList.remove( 'releasecart-checkout__form--busy' );
			} );
	}

	/**
	 * Confirm the Stripe intent and follow its return URL.
	 *
	 * @return {void}
	 */
	function confirmPayment() {
		state.busy = true;
		form.classList.add( 'releasecart-checkout__form--busy' );

		const confirmArgs = {
			elements: state.elements,
			confirmParams: { return_url: returnUrl( state.uuid ) },
		};
		const confirm =
			state.secret && 0 === state.secret.indexOf( 'seti_' )
				? state.stripe.confirmSetup( confirmArgs )
				: state.stripe.confirmPayment( confirmArgs );

		confirm
			.then( ( result ) => {
				// Successful Stripe confirmation redirects to the return URL.
				if ( result && result.error && result.error.message ) {
					showError( form, result.error.message );
				}
			} )
			.finally( () => {
				state.busy = false;
				form.classList.remove( 'releasecart-checkout__form--busy' );
			} );
	}
}

/**
 * Resolve the selected gateway from the submit control or page state.
 *
 * @param {SubmitEvent}     event The submit event.
 * @param {HTMLFormElement} form  The checkout form.
 * @return {string} The gateway id.
 */
function submittedGateway( event, form ) {
	if ( event.submitter && event.submitter.getAttribute( 'data-gateway' ) ) {
		return event.submitter.getAttribute( 'data-gateway' );
	}

	const root = form.closest( '[data-releasecart-checkout]' );
	const checked =
		root &&
		root.querySelector( '[data-releasecart-gateway-radio]:checked' );
	if ( checked ) {
		return checked.value;
	}

	const region =
		root && root.querySelector( '.releasecart-checkout__gateway' );
	return region ? region.getAttribute( 'data-gateway' ) : 'stripe';
}

/**
 * Show the selected gateway region and hide the others.
 *
 * @param {HTMLElement} root The checkout root.
 * @return {void}
 */
function wireGatewayChooser( root ) {
	const radios = root.querySelectorAll( '[data-releasecart-gateway-radio]' );
	if ( ! radios.length ) {
		return;
	}

	radios.forEach( ( radio ) => {
		radio.addEventListener( 'change', () => {
			root.querySelectorAll( '.releasecart-checkout__gateway' ).forEach(
				( region ) => {
					region.hidden =
						region.getAttribute( 'data-gateway' ) !== radio.value;
				}
			);
		} );
	} );
}

/**
 * Focus company details when enabled and clear them when disabled.
 *
 * @param {HTMLElement} root The checkout root.
 * @return {void}
 */
function wireCompanyToggle( root ) {
	const toggle = root.querySelector( '#releasecart-checkout-company-toggle' );

	if ( ! toggle ) {
		return;
	}

	toggle.addEventListener( 'change', () => {
		if ( toggle.checked ) {
			const company = root.querySelector(
				'#releasecart-checkout-company'
			);
			if ( company ) {
				company.focus();
			}
			return;
		}

		[
			'#releasecart-checkout-company',
			'#releasecart-checkout-vat',
		].forEach( ( selector ) => {
			const field = root.querySelector( selector );
			if ( field && field.value ) {
				field.value = '';
				// Re-price after removing the tax ID.
				field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		} );
	} );
}

/**
 * Enhance server-rendered discount apply and remove forms.
 * Persist each cart change before changing the applied state.
 *
 * @param {HTMLFormElement} form    The checkout form.
 * @param {Object}          session The shared per-form state.
 * @return {void}
 */
function wireDiscount( form, session ) {
	const root = form.closest( '[data-releasecart-checkout]' );

	if ( ! root ) {
		return;
	}

	const section = root.querySelector( '.releasecart-checkout__discount' );

	if ( ! section ) {
		return;
	}

	const input = section.querySelector( '#releasecart-checkout-discount' );
	const applyButton = section.querySelector(
		'[data-releasecart-discount-apply]'
	);
	const row = section.querySelector( '.releasecart-checkout__discount-row' );
	const chip = section.querySelector( '[data-releasecart-discount-chip]' );
	const chipLabel = section.querySelector(
		'[data-releasecart-discount-chip-label]'
	);
	const error = section.querySelector( '[data-releasecart-discount-error]' );

	if (
		! input ||
		! applyButton ||
		! row ||
		! chip ||
		! chipLabel ||
		! error
	) {
		return;
	}

	const removeButton = section.querySelector(
		'[data-releasecart-discount-remove]'
	);
	const applyForm = applyButton.closest( 'form' );
	const removeForm = removeButton ? removeButton.closest( 'form' ) : null;
	const appliedTemplate = section.getAttribute( 'data-msg-applied' ) || '';
	const failedText = section.getAttribute( 'data-msg-error' ) || '';

	/**
	 * Show or clear the inline error under the input.
	 *
	 * @param {string} message Text to show; empty clears and hides the node.
	 * @return {void}
	 */
	function setError( message ) {
		error.textContent = message || '';
		error.hidden = ! message;
	}

	/**
	 * Collapse the input row into the applied chip.
	 *
	 * @param {string} label The code to name in the chip.
	 * @return {void}
	 */
	function showApplied( label ) {
		chipLabel.textContent = appliedTemplate
			? appliedTemplate.replace( '%s', label )
			: label;
		row.hidden = true;
		chip.hidden = false;
		setError( '' );
	}

	/**
	 * Restore the input row and drop the applied state.
	 *
	 * @return {void}
	 */
	function showInput() {
		row.hidden = false;
		chip.hidden = true;
	}

	// Let intent reconciliation restore the discount input.
	session.showDiscountInput = showInput;

	/**
	 * Mark a discount request as busy for users and assistive tools.
	 *
	 * @param {HTMLButtonElement} button The button that triggered the request.
	 * @param {boolean}           on     Whether the request is in progress.
	 * @return {void}
	 */
	function setBusy( button, on ) {
		button.disabled = on;
		button.classList.toggle( 'is-busy', on );

		if ( on ) {
			section.setAttribute( 'aria-busy', 'true' );
		} else {
			section.removeAttribute( 'aria-busy' );
		}
	}

	/**
	 * Persist a discount form and detect its redirect result.
	 *
	 * @param {HTMLFormElement} target The apply or remove form.
	 * @return {Promise<boolean>} True when the cart was mutated.
	 */
	function persistForm( target ) {
		return fetch( target.action, {
			method: 'POST',
			// Send the cart cookie with the form request.
			credentials: 'same-origin',
			body: new FormData( target ),
		} )
			.then(
				( response ) =>
					! ( response.url || '' ).includes( ERROR_MARKER )
			)
			.catch( () => false );
	}

	// Restore input and persist removal for an invalid stored code.
	session.onDiscountInvalidated = ( message ) => {
		showInput();
		setError( message || failedText );

		if ( removeForm ) {
			persistForm( removeForm );
		}
	};

	/**
	 * Validate and persist a code before showing it as applied.
	 *
	 * @param {string} code The code to apply.
	 * @return {Promise<void>} Resolves once the outcome is rendered.
	 */
	function applyCode( code ) {
		// Prevent a field quote from superseding this code quote.
		if ( 'function' === typeof session.cancelQuote ) {
			session.cancelQuote();
		}

		setBusy( applyButton, true );

		return session.requestQuote( code ).then( ( answer ) => {
			// Leave the UI to the newer quote.
			if ( undefined === answer ) {
				setBusy( applyButton, false );
				return undefined;
			}

			// Do not apply a code when its quote fails.
			if ( ! answer ) {
				setBusy( applyButton, false );
				setError( failedText );
				return undefined;
			}

			const discount = answer.discount;

			if ( ! ( discount && true === discount.valid ) ) {
				// Keep the input available after a refused code.
				setBusy( applyButton, false );
				showInput();
				setError(
					discount && discount.message ? discount.message : failedText
				);
				return undefined;
			}

			// Keep the busy state until the cart update finishes.
			return persistForm( applyForm ).then( ( ok ) => {
				setBusy( applyButton, false );

				if ( ! ok ) {
					// Keep the typed code when cart persistence fails.
					setError( failedText );
					return;
				}

				showApplied( discount.code || code );
				input.value = '';
			} );
		} );
	}

	if ( applyForm ) {
		applyForm.addEventListener( 'submit', ( event ) => {
			event.preventDefault();

			// Payment intents own totals after submission.
			if (
				isCommitted( session ) ||
				'function' !== typeof session.requestQuote
			) {
				return;
			}

			const code = input.value.trim();

			if ( ! code ) {
				input.focus();
				return;
			}

			applyCode( code );
		} );
	}

	if ( removeForm ) {
		removeForm.addEventListener( 'submit', ( event ) => {
			event.preventDefault();

			if (
				isCommitted( session ) ||
				'function' !== typeof session.requestQuote
			) {
				return;
			}

			// Clear the hidden code before a payment can submit it.
			input.value = '';
			setError( '' );

			if ( 'function' === typeof session.cancelQuote ) {
				session.cancelQuote();
			}

			setBusy( removeButton, true );

			// Persist removal before the no-code quote reads the cart.
			persistForm( removeForm )
				.then( () => session.requestQuote( '' ) )
				.then( () => {
					setBusy( removeButton, false );
					showInput();
				} );
		} );
	}
}

const roots = document.querySelectorAll( '[data-releasecart-checkout]' );

roots.forEach( ( root ) => {
	const panel = root.querySelector( '.releasecart-checkout__confirmation' );
	if ( panel ) {
		wireReturn( panel );
	}

	wireGatewayChooser( root );
	wireCompanyToggle( root );

	const form = root.querySelector( '.releasecart-checkout__form' );
	if ( form ) {
		// Share state across quote, discount and payment handlers.
		const session = createSession();

		// Before the live quote, which reads the fields' first values.
		wireStateField( form );
		wireLiveQuote( form, session );
		wireDiscount( form, session );
		wireForm( form, session );
	}
} );
