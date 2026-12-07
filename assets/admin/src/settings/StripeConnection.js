/**
 * The guided Stripe panel: each mode's account and webhook, with connect,
 * webhook actions, Check again and disconnect.
 *
 * It saves through the /payments/stripe routes, not the Settings form, so the
 * keys typed here never reach the staged settings values.
 */

/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Modal, Notice, TextControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { del, get, post, withQuery } from '../api/client';
import { createDirtyState, useUnsavedChanges } from '../app/dirtyState';
import { SkeletonPanel } from '../components/Skeleton';
import { joinList } from '../utils/list';
import { firstReadPending } from '../utils/listState';
import { toMessages } from '../screens/settings/values';

/**
 * The query key of the GET /payments/stripe/status payload.
 *
 * @since 1.1.0
 *
 * @type {Array<string>}
 */
export const STRIPE_STATUS_KEY = [ 'stripe-status' ];

/**
 * Keys typed into the panel's form and not connected yet. The Settings tabs
 * ask before a move drops them; the screen's own edits survive a tab move.
 * Extensions add their typed values through `boot.admin.registerSettingsDraft`.
 *
 * @since 1.1.0
 *
 * @type {Object}
 */
export const keyDrafts = createDirtyState();

/**
 * The text for a key that cannot write webhook endpoints.
 *
 * @return {string} The text.
 */
function restrictedKeyText() {
	return __(
		'This key cannot create webhook endpoints. Stripe advises against giving a payment key the Webhook Endpoints write permission. Set up the endpoint by hand in the Stripe Dashboard instead, and paste its signing secret under Enter keys by hand in the Payments settings.',
		'releasecart'
	);
}

/**
 * Why Stripe cannot reach this site.
 *
 * @param {string} problem A url_problem code.
 * @return {string} The reason.
 */
function problemText( problem ) {
	switch ( problem ) {
		case 'https_required':
			return __(
				'Stripe sends live events only to an https address, and this site’s address starts with http. Turn on https for the site, then select Check again.',
				'releasecart'
			);
		case 'private_ip':
			return __(
				'Stripe cannot reach this site, because its address is a private network address.',
				'releasecart'
			);
		default:
			return __(
				'Stripe cannot reach this site, because its address is a local one.',
				'releasecart'
			);
	}
}

/**
 * A time from the API, in the browser's locale.
 *
 * @param {(string|number|null)} value An ISO string, or Unix seconds.
 * @return {string} The time, or an empty string.
 */
function formatTime( value ) {
	if ( null === value || undefined === value || '' === value ) {
		return '';
	}
	const date = new Date( 'number' === typeof value ? value * 1000 : value );

	return Number.isNaN( date.getTime() )
		? String( value )
		: date.toLocaleString();
}

/**
 * The notice that follows a webhook outcome, or null.
 *
 * @param {Object}  webhook   The action's webhook result.
 * @param {boolean} [connect] Whether the outcome came with a connect.
 * @return {({status: string, messages: Array<string>}|null)} The notice.
 */
function outcomeNotice( webhook, connect = false ) {
	const warnings = Array.isArray( webhook && webhook.warnings )
		? webhook.warnings
		: [];
	const lead = connect ? [ __( 'Stripe is connected.', 'releasecart' ) ] : [];
	const state = webhook ? webhook.state : null;

	switch ( state ) {
		case 'managed':
			return {
				status: warnings.length > 0 ? 'warning' : 'success',
				messages: [
					...lead,
					webhook.created
						? __(
								'ReleaseCart created the webhook endpoint in Stripe.',
								'releasecart'
						  )
						: __(
								'The webhook endpoint in Stripe is up to date.',
								'releasecart'
						  ),
					...warnings,
				],
			};
		case 'removed':
			return {
				status: warnings.length > 0 ? 'warning' : 'success',
				messages: [
					__(
						'Stripe is disconnected for this mode.',
						'releasecart'
					),
					...warnings,
				],
			};
		case 'busy':
			return {
				status: 'warning',
				messages: [
					connect
						? __(
								'Your keys are saved. Another change to the webhook was running, so ReleaseCart did not set it up. Select Let ReleaseCart manage the webhook in a moment.',
								'releasecart'
						  )
						: webhook.message,
					...warnings,
				],
			};
		case 'unreachable':
			return {
				status: connect ? 'success' : 'warning',
				messages: [
					...lead,
					__(
						'Stripe cannot reach this site, so ReleaseCart did not create a webhook endpoint.',
						'releasecart'
					),
				],
			};
		case 'manual':
			return {
				status: 'success',
				messages: [
					...lead,
					__(
						'A signing secret you entered by hand is in place, so ReleaseCart left the webhook alone.',
						'releasecart'
					),
				],
			};
		case 'no_permission':
			return {
				status: 'warning',
				messages: [ ...lead, restrictedKeyText(), ...warnings ],
			};
		case 'conflict':
			// The dialog shows the warnings.
			return lead.length > 0
				? { status: 'success', messages: lead }
				: null;
		case 'rejected':
		case 'failed':
			return {
				status: connect ? 'warning' : 'error',
				messages: [
					...lead,
					webhook.message ||
						__(
							'Stripe did not set up the webhook.',
							'releasecart'
						),
					...warnings,
				],
			};
		default:
			return lead.length > 0
				? { status: 'success', messages: [ ...lead, ...warnings ] }
				: null;
	}
}

/**
 * A notice with one or more lines.
 *
 * @param {Object}        props          Component props.
 * @param {string}        props.status   The notice status.
 * @param {Array<string>} props.messages The lines.
 * @return {Element} The notice.
 */
function Lines( { status, messages } ) {
	return (
		<Notice status={ status } isDismissible={ false }>
			{ 1 === messages.length ? (
				<p>{ messages[ 0 ] }</p>
			) : (
				<ul>
					{ messages.map( ( message ) => (
						<li key={ message }>{ message }</li>
					) ) }
				</ul>
			) }
		</Notice>
	);
}

/**
 * The publishable and secret key form.
 *
 * @param {Object}   props            Component props.
 * @param {string}   props.mode       `test` or `live`.
 * @param {boolean}  props.busy       Whether an action runs.
 * @param {Object}   props.fields     Messages per refused field.
 * @param {Function} props.onSubmit   Connects with `( publishable, secret )`.
 * @param {Function} [props.onCancel] Closes the form, when it can close.
 * @return {Element} The form.
 */
function KeyForm( { mode, busy, fields, onSubmit, onCancel } ) {
	const [ publishable, setPublishable ] = useState( '' );
	const [ secret, setSecret ] = useState( '' );

	const typed = '' !== publishable || '' !== secret;
	useUnsavedChanges( typed );
	useUnsavedChanges( typed, keyDrafts );

	return (
		<div className="releasecart-stripe-connection__form">
			<p>
				{ __(
					'Copy both keys from the API keys page of your Stripe Dashboard.',
					'releasecart'
				) }
			</p>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Publishable key', 'releasecart' ) }
				help={ sprintf(
					/* translators: %s: the start of a Stripe publishable key, such as pk_test_. */
					__( 'Starts with %s.', 'releasecart' ),
					`pk_${ mode }_`
				) }
				autoComplete="off"
				value={ publishable }
				onChange={ setPublishable }
			/>
			{ fields.publishable_key && (
				<p
					role="alert"
					className="releasecart-stripe-connection__field-error"
				>
					{ fields.publishable_key }
				</p>
			) }
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				type="password"
				label={ __( 'Secret key', 'releasecart' ) }
				help={ sprintf(
					/* translators: 1: the start of a Stripe secret key, such as sk_test_. 2: the start of a restricted key, such as rk_test_. */
					__(
						'Starts with %1$s or %2$s. Stored encrypted.',
						'releasecart'
					),
					`sk_${ mode }_`,
					`rk_${ mode }_`
				) }
				autoComplete="off"
				value={ secret }
				onChange={ setSecret }
			/>
			{ fields.secret_key && (
				<p
					role="alert"
					className="releasecart-stripe-connection__field-error"
				>
					{ fields.secret_key }
				</p>
			) }
			<div className="releasecart-stripe-connection__actions">
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ busy || '' === publishable || '' === secret }
					onClick={ () =>
						onSubmit( publishable.trim(), secret.trim() )
					}
				>
					{ __( 'Connect', 'releasecart' ) }
				</Button>
				{ onCancel && (
					<Button
						variant="tertiary"
						disabled={ busy }
						onClick={ onCancel }
					>
						{ __( 'Cancel', 'releasecart' ) }
					</Button>
				) }
			</div>
		</div>
	);
}

/**
 * The webhook state of a connected mode, in words, with its action.
 *
 * @param {Object}   props            Component props.
 * @param {Object}   props.webhook    The mode's webhook status.
 * @param {?string}  props.problem    Why Stripe cannot reach the site, if it cannot.
 * @param {string}   props.webhookUrl The site's webhook URL.
 * @param {boolean}  props.busy       Whether an action runs.
 * @param {Function} props.onManage   Runs the manage action.
 * @return {Element} The webhook part.
 */
function WebhookState( { webhook, problem, webhookUrl, busy, onManage } ) {
	const lines = [];
	let action = null;

	if ( 'unreachable' === webhook.state ) {
		return (
			<div className="releasecart-stripe-connection__webhook">
				<p>{ problemText( problem ) }</p>
				{ 'https_required' !== problem && (
					<>
						<p>
							{ __(
								'To test payments on this site, forward Stripe’s events with the Stripe CLI, then paste the signing secret it prints into the test webhook signing secret under Enter keys by hand in the Payments settings:',
								'releasecart'
							) }
						</p>
						<p>
							<code>{ `stripe listen --forward-to ${ webhookUrl }` }</code>
						</p>
					</>
				) }
			</div>
		);
	}

	switch ( webhook.state ) {
		case 'managed':
			lines.push(
				sprintf(
					/* translators: %s: a Stripe webhook endpoint id, such as we_123. */
					__(
						'ReleaseCart manages the webhook endpoint %s in Stripe.',
						'releasecart'
					),
					webhook.endpoint_id
				)
			);
			if ( 'disabled' === webhook.endpoint_status ) {
				lines.push(
					__(
						'Stripe has turned this endpoint off, so no events arrive. Select Repair to turn it back on.',
						'releasecart'
					)
				);
			}
			if (
				Array.isArray( webhook.missing_events ) &&
				webhook.missing_events.length > 0
			) {
				lines.push(
					sprintf(
						/* translators: %s: a comma-separated list of Stripe event names. */
						__(
							'The endpoint does not send these events yet: %s. Select Repair to add them.',
							'releasecart'
						),
						joinList( webhook.missing_events )
					)
				);
			}
			if (
				'disabled' === webhook.endpoint_status ||
				( Array.isArray( webhook.missing_events ) &&
					webhook.missing_events.length > 0 )
			) {
				action = __( 'Repair', 'releasecart' );
			}
			break;
		case 'duplicate':
			lines.push(
				__(
					'Stripe has more than one endpoint for this site’s address. Each one gets every event, and the extra ones fail. Select Repair to remove them.',
					'releasecart'
				)
			);
			action = __( 'Repair', 'releasecart' );
			break;
		case 'manual':
			lines.push(
				__(
					'This mode uses a webhook signing secret you entered by hand. ReleaseCart does not manage that endpoint.',
					'releasecart'
				)
			);
			action = __( 'Let ReleaseCart manage the webhook', 'releasecart' );
			break;
		default:
			lines.push(
				__(
					'This mode has no webhook endpoint yet. ReleaseCart needs one to learn when Stripe confirms a payment.',
					'releasecart'
				)
			);
			action = __( 'Let ReleaseCart manage the webhook', 'releasecart' );
	}

	if ( 'no_permission' === webhook.error ) {
		lines.push( restrictedKeyText() );
	} else if ( 'failed' === webhook.error ) {
		lines.push(
			__(
				'ReleaseCart could not check the endpoint at Stripe. Select Check again in a few minutes.',
				'releasecart'
			)
		);
	}

	return (
		<div className="releasecart-stripe-connection__webhook">
			{ lines.map( ( line ) => (
				<p key={ line }>{ line }</p>
			) ) }
			{ action && (
				<Button
					variant="secondary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ onManage }
				>
					{ action }
				</Button>
			) }
		</div>
	);
}

/**
 * The dialog that asks before ReleaseCart replaces endpoints it did not create.
 *
 * @param {Object}        props           Component props.
 * @param {Array<Object>} props.conflicts The endpoints on the site's URL.
 * @param {Array<string>} props.warnings  Endpoints ReleaseCart left alone on the way.
 * @param {?Object}       props.error     A failed replace, shown in the dialog.
 * @param {boolean}       props.busy      Whether the replace runs.
 * @param {Function}      props.onReplace Replaces them.
 * @param {Function}      props.onCancel  Closes the dialog.
 * @return {Element} The dialog.
 */
function ConflictDialog( {
	conflicts,
	warnings,
	error,
	busy,
	onReplace,
	onCancel,
} ) {
	return (
		<Modal
			className="releasecart-modal releasecart-modal--confirm"
			title={ __(
				'Replace the existing webhook endpoint?',
				'releasecart'
			) }
			onRequestClose={ onCancel }
		>
			{ warnings.length > 0 && (
				<Lines status="warning" messages={ warnings } />
			) }
			{ error && (
				<Lines status={ error.status } messages={ error.messages } />
			) }
			<p>
				{ __(
					'Stripe already has a webhook endpoint for this site’s address that ReleaseCart did not create. Replace deletes the endpoints below and keeps ReleaseCart’s own endpoint, which it creates first when this mode has none.',
					'releasecart'
				) }
			</p>
			<p>
				{ __(
					'When it creates one, do this while no payment is in progress: an event Stripe sends during the switch goes only to the old endpoint, and ReleaseCart cannot verify it.',
					'releasecart'
				) }
			</p>
			<ul className="releasecart-stripe-connection__conflicts">
				{ conflicts.map( ( endpoint ) => (
					<li key={ endpoint.id }>
						<code>{ endpoint.url }</code>
						<span>
							{ sprintf(
								/* translators: %s: a comma-separated list of Stripe event names. */
								__( 'Events: %s', 'releasecart' ),
								joinList( endpoint.enabled_events )
							) }
						</span>
						<span>
							{ sprintf(
								/* translators: %s: a Stripe API version, such as 2024-06-20. */
								__( 'API version: %s', 'releasecart' ),
								endpoint.api_version ||
									__( 'the account default', 'releasecart' )
							) }
						</span>
						<span>
							{ sprintf(
								/* translators: %s: a date and time. */
								__( 'Created: %s', 'releasecart' ),
								formatTime( endpoint.created )
							) }
						</span>
					</li>
				) ) }
			</ul>
			<div className="releasecart-modal-actions">
				<Button
					variant="tertiary"
					disabled={ busy }
					onClick={ onCancel }
				>
					{ __( 'Cancel', 'releasecart' ) }
				</Button>
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ onReplace }
				>
					{ __( 'Replace', 'releasecart' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * The dialog that confirms a disconnect and names the endpoint it deletes.
 *
 * @param {Object}   props           Component props.
 * @param {string}   props.mode      `test` or `live`.
 * @param {?string}  props.endpoint  The managed endpoint id, if any.
 * @param {?Object}  props.error     A failed disconnect, shown in the dialog.
 * @param {boolean}  props.busy      Whether the disconnect runs.
 * @param {Function} props.onConfirm Disconnects.
 * @param {Function} props.onCancel  Closes the dialog.
 * @return {Element} The dialog.
 */
function DisconnectDialog( {
	mode,
	endpoint,
	error,
	busy,
	onConfirm,
	onCancel,
} ) {
	return (
		<Modal
			className="releasecart-modal releasecart-modal--confirm"
			title={
				'live' === mode
					? __( 'Disconnect Stripe live mode?', 'releasecart' )
					: __( 'Disconnect Stripe test mode?', 'releasecart' )
			}
			onRequestClose={ onCancel }
		>
			{ error && (
				<Lines status={ error.status } messages={ error.messages } />
			) }
			<p>
				{ endpoint
					? sprintf(
							/* translators: %s: a Stripe webhook endpoint id, such as we_123. */
							__(
								'ReleaseCart deletes the webhook endpoint %s in Stripe, then removes this mode’s keys, signing secret and account details from this site.',
								'releasecart'
							),
							endpoint
					  )
					: __(
							'ReleaseCart deletes any webhook endpoint it created for this site’s address, then removes this mode’s keys, signing secret and account details from this site. A webhook endpoint you set up by hand stays in Stripe.',
							'releasecart'
					  ) }
			</p>
			<div className="releasecart-modal-actions">
				<Button
					variant="tertiary"
					disabled={ busy }
					onClick={ onCancel }
				>
					{ __( 'Cancel', 'releasecart' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					isBusy={ busy }
					disabled={ busy }
					onClick={ onConfirm }
				>
					{ __( 'Disconnect', 'releasecart' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * One mode's part of the panel.
 *
 * @param {Object}   props              Component props.
 * @param {string}   props.mode         `test` or `live`.
 * @param {Object}   props.status       The mode's status.
 * @param {?string}  props.problem      Why Stripe cannot reach the site in this mode.
 * @param {string}   props.webhookUrl   The site's webhook URL.
 * @param {boolean}  props.active       Whether checkout uses this mode.
 * @param {number}   props.headingLevel The heading level of the mode name.
 * @param {boolean}  props.locked       Whether Check again runs, which keeps the actions off.
 * @param {number}   props.readAt       When the status was last read, or a read last failed.
 * @param {number}   props.checks       How many Check again reads have landed.
 * @param {Function} props.onBusy       Told `( mode, busy )` when an action starts or ends.
 * @param {Function} props.onChanged    Reads the status and the settings again.
 * @return {Element} The mode part.
 */
function ModePanel( {
	mode,
	status,
	problem,
	webhookUrl,
	active,
	headingLevel,
	locked,
	readAt,
	checks,
	onBusy,
	onChanged,
} ) {
	const [ busy, setBusy ] = useState( false );
	const [ editing, setEditing ] = useState( false );
	const [ fields, setFields ] = useState( {} );
	const [ notice, setNotice ] = useState( null );
	const [ conflicts, setConflicts ] = useState( null );
	const [ conflictWarnings, setConflictWarnings ] = useState( [] );
	const [ confirming, setConfirming ] = useState( false );
	const [ focusTick, setFocusTick ] = useState( 0 );
	const headingRef = useRef( null );
	const afterAction = useRef( false );
	const seenStatus = useRef( status );
	const seenRead = useRef( readAt );
	const seenChecks = useRef( checks );
	const off = busy || locked;

	useEffect( () => {
		onBusy( mode, busy );
	}, [ onBusy, mode, busy ] );

	// A mode that goes away mid-action must not hold the panel busy.
	useEffect( () => () => onBusy( mode, false ), [ onBusy, mode ] );

	/**
	 * Move focus to the mode heading when the control used went away, as
	 * focus would fall to the page body.
	 *
	 * @return {void}
	 */
	const rescueFocus = () => {
		const focused = headingRef.current
			? headingRef.current.ownerDocument.activeElement
			: null;
		if (
			headingRef.current &&
			( ! focused || focused === focused.ownerDocument.body )
		) {
			headingRef.current.focus();
		}
	};

	useEffect( () => {
		if ( focusTick > 0 ) {
			rescueFocus();
		}
	}, [ focusTick ] );

	// The read after this panel's action can remove the control used, so check
	// focus again. Any other read that changes this mode makes the notice old.
	useEffect( () => {
		if ( seenStatus.current === status ) {
			return;
		}
		seenStatus.current = status;
		if ( afterAction.current ) {
			afterAction.current = false;
			rescueFocus();
			return;
		}
		setNotice( null );
	}, [ status ] );

	// A read that changed nothing here, or failed, still ends the wait for the
	// action's read.
	useEffect( () => {
		if ( seenRead.current !== readAt ) {
			seenRead.current = readAt;
			afterAction.current = false;
		}
	}, [ readAt ] );

	// Check again reads Stripe afresh, so a notice from before it is old news.
	useEffect( () => {
		if ( seenChecks.current !== checks ) {
			seenChecks.current = checks;
			setNotice( null );
		}
	}, [ checks ] );

	/**
	 * Check focus after the next render.
	 *
	 * @return {void}
	 */
	const keepFocus = () => setFocusTick( ( tick ) => tick + 1 );

	const Heading = `h${ headingLevel }`;
	const headingId = `releasecart-stripe-connection-${ mode }`;
	const account = status.account;
	const webhook = status.webhook || {};

	/**
	 * Run an action, show its outcome and read the state again.
	 *
	 * @param {Function} request Sends the request.
	 * @param {Function} handle  Reads the answer.
	 * @return {Promise<void>} Resolves when the action settles.
	 */
	const run = async ( request, handle ) => {
		setBusy( true );
		setNotice( null );
		setFields( {} );
		try {
			handle( await request() );
		} catch ( error ) {
			const refused =
				error && error.fields && 'object' === typeof error.fields
					? error.fields
					: {};
			setFields( refused );
			if ( 0 === Object.keys( refused ).length ) {
				setNotice( { status: 'error', messages: toMessages( error ) } );
			}
		} finally {
			setBusy( false );
			keepFocus();
			afterAction.current = true;
			onChanged();
		}
	};

	/**
	 * Show a webhook result, opening the conflict dialog for a conflict.
	 *
	 * @param {Object}  result    The action's answer.
	 * @param {boolean} [connect] Whether it came with a connect.
	 * @return {void}
	 */
	const showOutcome = ( result, connect = false ) => {
		const outcome = result && result.webhook ? result.webhook : null;
		const accountWarnings =
			connect && result && Array.isArray( result.warnings )
				? result.warnings
				: [];
		const next = outcomeNotice( outcome, connect );

		if ( next ) {
			setNotice( {
				...next,
				status:
					accountWarnings.length > 0 && 'success' === next.status
						? 'warning'
						: next.status,
				messages: [ ...next.messages, ...accountWarnings ].filter(
					Boolean
				),
			} );
		}
		const conflict = outcome && 'conflict' === outcome.state;
		setConflicts( conflict ? outcome.conflicts : null );
		setConflictWarnings(
			conflict && Array.isArray( outcome.warnings )
				? outcome.warnings
				: []
		);
	};

	const connect = ( publishable, secret ) =>
		run(
			() =>
				post( '/payments/stripe/connect', {
					mode,
					publishable_key: publishable,
					secret_key: secret,
				} ),
			( result ) => {
				setEditing( false );
				showOutcome( result, true );
			}
		);

	const manage = ( replace = [] ) =>
		run(
			() => post( '/payments/stripe/webhook', { mode, replace } ),
			( result ) => showOutcome( result )
		);

	const disconnect = () =>
		run(
			() => del( withQuery( '/payments/stripe/connection', { mode } ) ),
			( result ) => {
				setConfirming( false );
				showOutcome( result );
			}
		);

	const showForm = ! status.configured || editing;
	// A failed dialog action shows in the dialog, not behind it.
	const dialogError = notice && 'error' === notice.status ? notice : null;
	const endpoint =
		'managed' === webhook.state || 'duplicate' === webhook.state
			? webhook.endpoint_id
			: null;

	return (
		<section
			className="releasecart-stripe-connection__mode"
			aria-labelledby={ headingId }
		>
			<div className="releasecart-stripe-connection__mode-head">
				<Heading id={ headingId } ref={ headingRef } tabIndex="-1">
					{ 'live' === mode
						? __( 'Live mode', 'releasecart' )
						: __( 'Test mode', 'releasecart' ) }
				</Heading>
				{ active && (
					<span className="releasecart-stripe-connection__active">
						{ __( 'Checkout uses this mode', 'releasecart' ) }
					</span>
				) }
			</div>

			{ notice && ! ( dialogError && ( conflicts || confirming ) ) && (
				<Lines status={ notice.status } messages={ notice.messages } />
			) }

			{ status.configured && ! editing && (
				<div className="releasecart-stripe-connection__account">
					{ account ? (
						<>
							<p>
								<strong>
									{ account.name ||
										__( 'Unnamed account', 'releasecart' ) }
								</strong>{ ' ' }
								<code>{ account.id }</code>
							</p>
							<p>
								{ sprintf(
									/* translators: 1: a country code, such as GB. 2: a currency code, such as GBP. */
									__(
										'Country: %1$s. Currency: %2$s.',
										'releasecart'
									),
									account.country || '?',
									( account.currency || '?' ).toUpperCase()
								) }
							</p>
							{ ! account.charges_enabled && (
								<p className="releasecart-stripe-connection__warning">
									{ __(
										'Charges are off for this account. Finish the account setup in the Stripe Dashboard before you take payments.',
										'releasecart'
									) }
								</p>
							) }
						</>
					) : (
						<p>
							{ __(
								'ReleaseCart cannot read this account’s name or country with this key.',
								'releasecart'
							) }
						</p>
					) }
					<div className="releasecart-stripe-connection__actions">
						<Button
							variant="secondary"
							disabled={ off }
							onClick={ () => {
								setNotice( null );
								setEditing( true );
								keepFocus();
							} }
						>
							{ __( 'Change keys', 'releasecart' ) }
						</Button>
						<Button
							variant="tertiary"
							isDestructive
							disabled={ off }
							onClick={ () => setConfirming( true ) }
						>
							{ __( 'Disconnect', 'releasecart' ) }
						</Button>
					</div>
				</div>
			) }

			{ showForm && (
				<KeyForm
					mode={ mode }
					busy={ off }
					fields={ fields }
					onSubmit={ connect }
					onCancel={
						status.configured
							? () => {
									setFields( {} );
									setEditing( false );
									keepFocus();
							  }
							: undefined
					}
				/>
			) }

			{ status.configured && ! editing && (
				<WebhookState
					webhook={ webhook }
					problem={ problem }
					webhookUrl={ webhookUrl }
					busy={ off }
					onManage={ () => manage() }
				/>
			) }

			{ conflicts && (
				<ConflictDialog
					conflicts={ conflicts }
					warnings={ conflictWarnings }
					error={ dialogError }
					busy={ busy }
					onReplace={ () =>
						manage( conflicts.map( ( entry ) => entry.id ) )
					}
					onCancel={ () => {
						setConflicts( null );
						keepFocus();
					} }
				/>
			) }

			{ confirming && (
				<DisconnectDialog
					mode={ mode }
					error={ dialogError }
					endpoint={ endpoint }
					busy={ busy }
					onConfirm={ disconnect }
					onCancel={ () => {
						setConfirming( false );
						keepFocus();
					} }
				/>
			) }
		</section>
	);
}

/**
 * The newest verified Stripe event, in words. It names no mode: the body's
 * livemode comes from whoever signed it.
 *
 * @param {Object}  props       Component props.
 * @param {?Object} props.event The status's last_event.
 * @return {Element} The line.
 */
function LastEvent( { event } ) {
	if ( ! event ) {
		return (
			<p className="releasecart-stripe-connection__last-event">
				{ __( 'No verified event has arrived yet.', 'releasecart' ) }
			</p>
		);
	}

	return (
		<div className="releasecart-stripe-connection__last-event">
			<p>
				{ sprintf(
					/* translators: 1: a Stripe event name, such as payment_intent.succeeded. 2: a date and time. */
					__( 'Last verified event: %1$s, %2$s.', 'releasecart' ),
					event.type,
					formatTime( event.at )
				) }
			</p>
			{ event.for_other_mode && (
				<p>
					{ __(
						'ReleaseCart ignored it, because the test mode signing secret verified it while the store is live.',
						'releasecart'
					) }
					{ true === event.livemode &&
						' ' +
							__(
								'The event says it is a live event. If you pasted a live signing secret into the test field, move it to the live field.',
								'releasecart'
							) }
				</p>
			) }
		</div>
	);
}

/**
 * The guided Stripe panel.
 *
 * @since 1.1.0
 *
 * @param {Object}        props                The component props.
 * @param {Array<string>} [props.modes]        The modes to show.
 * @param {number}        [props.headingLevel] The heading level of each mode name.
 * @param {Function}      [props.onBusyChange] Told `true` while an action or a check runs.
 * @return {Element} The panel.
 */
export default function StripeConnection( {
	modes = [ 'test', 'live' ],
	headingLevel = 3,
	onBusyChange,
} ) {
	const queryClient = useQueryClient();
	const [ copied, setCopied ] = useState( false );
	const [ checking, setChecking ] = useState( false );
	const [ checkError, setCheckError ] = useState( null );
	const [ checks, setChecks ] = useState( 0 );
	const [ busyModes, setBusyModes ] = useState( [] );
	const busyChange = useRef( onBusyChange );
	busyChange.current = onBusyChange;

	// One action at a time: an older answer must not land over a newer one.
	const busy = checking || busyModes.length > 0;

	useEffect( () => {
		if ( busyChange.current ) {
			busyChange.current( busy );
		}
	}, [ busy ] );

	/**
	 * Record that a mode's action started or ended.
	 *
	 * @param {string}  mode     The mode.
	 * @param {boolean} isActive Whether its action runs.
	 * @return {void}
	 */
	const markMode = useRef( ( mode, isActive ) =>
		setBusyModes( ( current ) => {
			const others = current.filter( ( entry ) => entry !== mode );
			return isActive ? [ ...others, mode ] : others;
		} )
	).current;

	const statusQuery = useQuery( {
		queryKey: STRIPE_STATUS_KEY,
		queryFn: () => get( '/payments/stripe/status' ),
	} );
	const status = statusQuery.data;

	/**
	 * Read the status, the settings and the setup checklist again.
	 *
	 * @return {void}
	 */
	const changed = () => {
		queryClient.invalidateQueries( { queryKey: STRIPE_STATUS_KEY } );
		queryClient.invalidateQueries( { queryKey: [ 'settings' ] } );
		queryClient.invalidateQueries( { queryKey: [ 'setup' ] } );
	};

	/**
	 * Check the endpoints at Stripe now, past the two-hour cache.
	 *
	 * @return {Promise<void>} Resolves when the check settles.
	 */
	const checkAgain = async () => {
		setChecking( true );
		setCheckError( null );
		try {
			const fresh = await get( '/payments/stripe/status', {
				refresh: 1,
			} );
			// A plain read still running must not land over this answer. One
			// that started after the click may be newer, so read once more.
			const cancelled =
				queryClient.isFetching( { queryKey: STRIPE_STATUS_KEY } ) > 0;
			await queryClient.cancelQueries( { queryKey: STRIPE_STATUS_KEY } );
			queryClient.setQueryData( STRIPE_STATUS_KEY, fresh );
			setChecks( ( count ) => count + 1 );
			if ( cancelled ) {
				queryClient.invalidateQueries( {
					queryKey: STRIPE_STATUS_KEY,
				} );
			}
		} catch ( error ) {
			setCheckError( error );
		} finally {
			setChecking( false );
		}
	};

	/**
	 * Copy the webhook URL.
	 *
	 * @return {Promise<void>} Resolves once copied.
	 */
	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText( status.webhook_url );
			setCopied( true );
		} catch {
			// The URL stays selectable on the page.
			setCopied( false );
		}
	};

	if ( firstReadPending( statusQuery ) ) {
		return <SkeletonPanel />;
	}

	const readError =
		statusQuery.isError && statusQuery.error ? (
			<Notice status="error" isDismissible={ false }>
				{ statusQuery.error.message ||
					__( 'Something went wrong.', 'releasecart' ) }
			</Notice>
		) : null;

	// A later read that fails keeps the last answer on screen.
	if ( ! status ) {
		return (
			readError || (
				<Notice status="error" isDismissible={ false }>
					{ __( 'Something went wrong.', 'releasecart' ) }
				</Notice>
			)
		);
	}

	return (
		<div className="releasecart-stripe-connection">
			{ readError }
			<div className="releasecart-stripe-connection__summary">
				<p className="releasecart-stripe-connection__url">
					<span>{ __( 'Webhook URL', 'releasecart' ) }</span>{ ' ' }
					<code>{ status.webhook_url }</code>
				</p>
				<div className="releasecart-stripe-connection__actions">
					<Button variant="secondary" onClick={ copy }>
						{ __( 'Copy', 'releasecart' ) }
					</Button>
					<Button
						variant="secondary"
						isBusy={ checking }
						disabled={ busy }
						onClick={ checkAgain }
					>
						{ __( 'Check again', 'releasecart' ) }
					</Button>
					{ copied && (
						<span role="status">
							{ __( 'Copied.', 'releasecart' ) }
						</span>
					) }
				</div>
				{ checkError && (
					<Notice status="error" isDismissible={ false }>
						{ checkError.message }
					</Notice>
				) }
				<LastEvent event={ status.last_event } />
			</div>

			{ modes
				.filter( ( mode ) => status.modes && status.modes[ mode ] )
				.map( ( mode ) => (
					<ModePanel
						key={ mode }
						mode={ mode }
						status={ status.modes[ mode ] }
						problem={
							status.url_problem
								? status.url_problem[ mode ]
								: null
						}
						webhookUrl={ status.webhook_url }
						active={ modes.length > 1 && status.mode === mode }
						headingLevel={ headingLevel }
						locked={ checking }
						readAt={ Math.max(
							statusQuery.dataUpdatedAt,
							statusQuery.errorUpdatedAt
						) }
						checks={ checks }
						onBusy={ markMode }
						onChanged={ changed }
					/>
				) ) }
		</div>
	);
}
