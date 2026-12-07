/**
 * Settings screen.
 *
 * Plugin settings screen.
 *
 * Loads settings from REST and saves staged field changes across tabs.
 */

/**
 * External dependencies
 */
import {
	Fragment,
	useContext,
	useMemo,
	useRef,
	useState,
	useSyncExternalStore,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
	TextControl,
	ToggleControl,
	CheckboxControl,
	Button,
	Notice,
	Modal,
	Tooltip,
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import { get, put, post, del } from '../api/client';
import { useUnsavedChanges } from '../app/dirtyState';
import { replaceHashAnnounced } from '../app/navigate';
import { SkeletonForm, SkeletonPanel } from '../components/Skeleton';
import { firstReadPending } from '../utils/listState';
import { FieldRendererContext } from '../settings/fieldRenderers';
import FieldControl from '../settings/FieldControl';
import SettingsDisclosure from '../settings/SettingsDisclosure';
import { keyDrafts, STRIPE_STATUS_KEY } from '../settings/StripeConnection';
import { unsavedChangesMessage } from '../app/unsavedChangesGuard';
import {
	groupFieldsBySection,
	partitionByGateway,
	gatewayLabel,
	runsByDisclosure,
	runsByGroup,
	groupLabel,
	buildPutValues,
	webhookEventsLabel,
	toMessages,
} from './settings/values';

/**
 * Settings query key.
 *
 * @type {Array<string>}
 */
const SETTINGS_KEY = [ 'settings' ];

/**
 * Webhooks query key.
 *
 * @type {Array<string>}
 */
const WEBHOOKS_KEY = [ 'settings', 'webhooks' ];

/**
 * Renders the webhook table and toolbar. Deletes require confirmation.
 *
 * @param {Object}                                             props            Component props.
 * @param {{catalog: Array<string>, endpoints: Array<Object>}} props.data       The webhooks payload.
 * @param {(id: string) => boolean}                            props.isToggling Whether that endpoint's active write is in flight.
 * @param {(id: string) => boolean}                            props.isDeleting Whether that endpoint's delete is in flight.
 * @param {(id: string, active: boolean) => void}              props.onToggle   Toggle an endpoint's active flag.
 * @param {(id: string) => void}                               props.onDelete   Delete an endpoint.
 * @param {() => void}                                         props.onAdd      Open the add-endpoint modal.
 * @return {Element} The webhooks panel element.
 */
function WebhooksPanel( {
	data,
	isToggling,
	isDeleting,
	onToggle,
	onDelete,
	onAdd,
} ) {
	const [ confirmingId, setConfirmingId ] = useState( null );
	const endpoints = Array.isArray( data.endpoints ) ? data.endpoints : [];

	return (
		<div className="releasecart-webhooks">
			<div className="releasecart-toolbar releasecart-webhooks__toolbar">
				<Button variant="secondary" onClick={ onAdd }>
					{ __( 'Add endpoint', 'releasecart' ) }
				</Button>
			</div>

			{ endpoints.length === 0 ? (
				<p>{ __( 'No webhook endpoints yet.', 'releasecart' ) }</p>
			) : (
				<table className="releasecart-webhooks__table wp-list-table widefat striped">
					<thead>
						<tr>
							<th>{ __( 'URL', 'releasecart' ) }</th>
							<th>{ __( 'Events', 'releasecart' ) }</th>
							<th>{ __( 'Active', 'releasecart' ) }</th>
							<th>{ __( 'Status', 'releasecart' ) }</th>
							<th>{ __( 'Actions', 'releasecart' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ endpoints.map( ( endpoint ) => (
							<tr key={ endpoint.id }>
								<td>{ endpoint.url }</td>
								<td>
									{ webhookEventsLabel( endpoint.events ) }
								</td>
								<td>
									{ /* ToggleControl needs native disabled while saving. */ }
									{ /* CSS hides this unique label without an unsupported prop. */ }
									<ToggleControl
										__nextHasNoMarginBottom
										label={ sprintf(
											// translators: %s is the endpoint URL.
											__(
												'Active for %s',
												'releasecart'
											),
											endpoint.url
										) }
										checked={ !! endpoint.active }
										disabled={ isToggling( endpoint.id ) }
										onChange={ ( value ) =>
											onToggle( endpoint.id, value )
										}
									/>
								</td>
								<td>
									{ endpoint.failing && (
										<Tooltip
											text={ __(
												'Every retry to this endpoint failed, so ReleaseCart stopped sending to it. Check that the URL is reachable and returns a 2xx response, then switch the endpoint back to active.',
												'releasecart'
											) }
										>
											<span className="releasecart-badge releasecart-badge--failing">
												{ __(
													'Failing',
													'releasecart'
												) }
											</span>
										</Tooltip>
									) }
								</td>
								<td>
									{ confirmingId === endpoint.id ? (
										<>
											<Button
												variant="link"
												isDestructive
												onClick={ () => {
													onDelete( endpoint.id );
													setConfirmingId( null );
												} }
											>
												{ __(
													'Confirm delete',
													'releasecart'
												) }
											</Button>
											<Button
												variant="tertiary"
												onClick={ () =>
													setConfirmingId( null )
												}
											>
												{ __(
													'Cancel',
													'releasecart'
												) }
											</Button>
										</>
									) : (
										/* Keep delete unavailable until its mutation settles. */
										<Button
											variant="link"
											isDestructive
											isBusy={ isDeleting( endpoint.id ) }
											disabled={ isDeleting(
												endpoint.id
											) }
											__experimentalIsFocusable
											onClick={ () =>
												setConfirmingId( endpoint.id )
											}
										>
											{ __( 'Delete', 'releasecart' ) }
										</Button>
									) }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
		</div>
	);
}

/**
 * Renders the add-endpoint modal and its one-time secret view.
 *
 * @param {Object}                                                  props          Component props.
 * @param {Array<string>}                                           props.catalog  Available event names.
 * @param {boolean}                                                 props.busy     Whether a create request is in flight.
 * @param {(Array<string>|null)}                                    props.errors   Validation messages to display.
 * @param {(string|null)}                                           props.secret   The one-time signing secret, once created.
 * @param {() => void}                                              props.onClose  Close and reset the modal.
 * @param {(payload: {url: string, events: Array<string>}) => void} props.onCreate Create the endpoint.
 * @return {Element} The modal element.
 */
function AddEndpointModal( {
	catalog,
	busy,
	errors,
	secret,
	onClose,
	onCreate,
} ) {
	const [ url, setUrl ] = useState( '' );
	const [ selected, setSelected ] = useState( [] );
	const [ copied, setCopied ] = useState( false );
	const events = Array.isArray( catalog ) ? catalog : [];

	if ( secret ) {
		/**
		 * Copy the signing secret to the clipboard, tolerating denial.
		 *
		 * @return {Promise<void>} Resolves once the copy attempt settles.
		 */
		const copy = async () => {
			try {
				if (
					typeof navigator !== 'undefined' &&
					navigator.clipboard &&
					navigator.clipboard.writeText
				) {
					await navigator.clipboard.writeText( secret );
					setCopied( true );
				}
			} catch {
				// A clipboard denial is non-fatal: the field stays selectable
				// so the user can copy manually.
				setCopied( false );
			}
		};

		return (
			<Modal
				className="releasecart-modal releasecart-modal--confirm"
				title={ __( 'Endpoint created', 'releasecart' ) }
				onRequestClose={ onClose }
			>
				<div className="releasecart-form-stack">
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'Copy this signing secret now. For your security it is shown once and can never be retrieved again.',
							'releasecart'
						) }
					</Notice>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						readOnly
						label={ __( 'Signing secret', 'releasecart' ) }
						value={ secret }
						onChange={ () => undefined }
					/>
				</div>
				<div className="releasecart-modal-actions">
					<Button variant="secondary" onClick={ copy }>
						{ __( 'Copy secret', 'releasecart' ) }
					</Button>
					{ copied && (
						<span role="status">
							{ __( 'Copied.', 'releasecart' ) }
						</span>
					) }
					<Button variant="primary" onClick={ onClose }>
						{ __( 'Done', 'releasecart' ) }
					</Button>
				</div>
			</Modal>
		);
	}

	/**
	 * Toggle an event in the pending selection.
	 *
	 * @param {string}  name    The event name.
	 * @param {boolean} checked Whether it is now selected.
	 * @return {void}
	 */
	const toggleEvent = ( name, checked ) => {
		setSelected( ( prev ) =>
			checked ? [ ...prev, name ] : prev.filter( ( n ) => n !== name )
		);
	};

	return (
		<Modal
			className="releasecart-modal"
			title={ __( 'Add endpoint', 'releasecart' ) }
			onRequestClose={ onClose }
		>
			<div className="releasecart-form-stack">
				{ errors && (
					<Notice status="error" isDismissible={ false }>
						<ul>
							{ errors.map( ( message ) => (
								<li key={ message }>{ message }</li>
							) ) }
						</ul>
					</Notice>
				) }
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="url"
					label={ __( 'Endpoint URL', 'releasecart' ) }
					value={ url }
					onChange={ setUrl }
				/>
				<fieldset className="releasecart-modal__events">
					<legend>{ __( 'Events', 'releasecart' ) }</legend>
					{ events.map( ( name ) => (
						<CheckboxControl
							__nextHasNoMarginBottom
							key={ name }
							label={ name }
							checked={ selected.includes( name ) }
							onChange={ ( checked ) =>
								toggleEvent( name, checked )
							}
						/>
					) ) }
				</fieldset>
			</div>
			<div className="releasecart-modal-actions">
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ () => onCreate( { url, events: selected } ) }
				>
					{ __( 'Create endpoint', 'releasecart' ) }
				</Button>
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'releasecart' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * Renders the active settings tab with one staged-edit map.
 *
 * @param {Object} props          Component props.
 * @param {Object} props.boot     Normalized boot data and reference catalogs.
 * @param {Object} [props.params] Optional active tab and payment subtab.
 * @return {Element} The settings screen element.
 */
export default function Settings( { boot, params } ) {
	const queryClient = useQueryClient();

	// The catalog-backed field controls (currency, country, page) read their
	// options from here. Defaulted defensively so the screen renders even when a
	// caller passes a partial boot (the isolation tests do).
	const catalog =
		boot && boot.catalog
			? boot.catalog
			: { countries: [], currencies: [], pages: [] };

	// The Pro teaser tab reads its copy from here. Defaulted so a partial boot
	// (the isolation tests) still renders the screen.
	const upsell =
		boot && boot.upsell
			? boot.upsell
			: { url: '', intro: '', features: [], linkLabel: '' };

	// Extension-provided field renderers. Subscribing to the registry re-renders
	// this screen when a renderer registers late (for example a bundle that
	// finishes loading after a deep link mounts the screen).
	const fieldRenderers = useContext( FieldRendererContext );
	const renderers = useSyncExternalStore(
		fieldRenderers.subscribe,
		fieldRenderers.getSnapshot
	);

	const settingsQuery = useQuery( {
		queryKey: SETTINGS_KEY,
		queryFn: () => get( '/settings' ),
	} );
	const webhooksQuery = useQuery( {
		queryKey: WEBHOOKS_KEY,
		queryFn: () => get( '/settings/webhooks' ),
	} );

	// The staged-edit map holds only fields the user has touched. Success
	// notice and save errors are UI-only state cleared on the next edit/save.
	const [ staged, setStaged ] = useState( {} );
	// The staged map as it was at submit time. A ref, not state, because nothing
	// renders from it: it exists so a successful save can tell the fields it sent
	// from the ones typed while it was out.
	const submittedStaged = useRef( {} );
	const [ saved, setSaved ] = useState( false );
	const [ saveErrors, setSaveErrors ] = useState( null );
	// Counts failed saves, so each one can open a closed disclosure again.
	const [ saveFailures, setSaveFailures ] = useState( 0 );
	const [ modalOpen, setModalOpen ] = useState( false );
	const [ createdSecret, setCreatedSecret ] = useState( null );
	const [ modalErrors, setModalErrors ] = useState( null );

	// Track each endpoint action locally so pending writes stay guarded.
	const [ busyKeys, setBusyKeys ] = useState( { toggle: [], delete: [] } );

	/**
	 * Mark one endpoint as having a write of the given kind in flight.
	 *
	 * @param {string} action One of `toggle` or `delete`.
	 * @param {string} id     The endpoint the write was issued for.
	 * @return {void}
	 */
	const markBusy = ( action, id ) => {
		setBusyKeys( ( prev ) => ( {
			...prev,
			[ action ]: prev[ action ].concat( id ),
		} ) );
	};

	/**
	 * Removes one settled endpoint key without freeing other busy controls.
	 *
	 * @param {string} action One of `toggle` or `delete`.
	 * @param {string} id     The endpoint the write was issued for.
	 * @return {void}
	 */
	const clearBusy = ( action, id ) => {
		setBusyKeys( ( prev ) => ( {
			...prev,
			[ action ]: prev[ action ].filter( ( entry ) => entry !== id ),
		} ) );
	};

	/**
	 * Whether an endpoint's active flag is being written, so its toggle must be
	 * refused.
	 *
	 * @param {string} id The endpoint id.
	 * @return {boolean} True while that endpoint's PUT is in flight.
	 */
	const isToggling = ( id ) => busyKeys.toggle.includes( id );

	/**
	 * Whether an endpoint is being deleted, so its row's Delete must be refused.
	 *
	 * @param {string} id The endpoint id.
	 * @return {boolean} True while that endpoint's DELETE is in flight.
	 */
	const isDeleting = ( id ) => busyKeys.delete.includes( id );

	const data = settingsQuery.data;
	const values = data ? data.values : {};

	// Derive from the stable react-query `data` reference so these memos do not
	// re-run every render (a fresh `data ? data.fields : []` array otherwise
	// would change identity each time).
	const fieldsById = useMemo( () => {
		const map = {};
		( data ? data.fields : [] ).forEach( ( field ) => {
			map[ field.id ] = field;
		} );
		return map;
	}, [ data ] );

	const grouped = useMemo(
		() =>
			groupFieldsBySection(
				data ? data.sections : [],
				data ? data.fields : []
			),
		[ data ]
	);

	// Show tabs only for populated sections, apart from the Webhooks panel.
	const tabSections = useMemo(
		() =>
			grouped.filter(
				( section ) =>
					'webhooks' === section.id ||
					( Array.isArray( section.fields ) &&
						section.fields.length > 0 )
			),
		[ grouped ]
	);

	// The active tab is the one named in the hash, or the first tab when the hash
	// names none or names one that no longer exists (a hand-typed or stale link).
	const requestedTab = params && params.tab;
	const firstTabId = tabSections[ 0 ] ? tabSections[ 0 ].id : null;
	const activeTabId = tabSections.some(
		( section ) => section.id === requestedTab
	)
		? requestedTab
		: firstTabId;
	const activeSection =
		tabSections.find( ( section ) => section.id === activeTabId ) || null;

	const pendingValues = useMemo(
		() => buildPutValues( staged, fieldsById ),
		[ staged, fieldsById ]
	);
	const hasPending = Object.keys( pendingValues ).length > 0;

	// Core field edits live here until a successful save clears them.
	useUnsavedChanges( hasPending );

	const saveMutation = useMutation( {
		mutationFn: ( body ) => put( '/settings', { values: body } ),
		onSuccess: ( fresh ) => {
			// The response is the authoritative fresh payload; reset from it.
			queryClient.setQueryData( SETTINGS_KEY, fresh );
			const invalidations = [];
			if ( 'currency' in submittedStaged.current ) {
				// Both report reads format minor units in the store currency. A
				// currency save makes their cached payloads stale immediately.
				invalidations.push(
					queryClient.invalidateQueries( {
						queryKey: [ 'reports' ],
					} ),
					queryClient.invalidateQueries( {
						queryKey: [ 'dashboard' ],
					} )
				);
			}
			// A key saved by hand changes what the Stripe panel shows.
			if (
				Object.keys( submittedStaged.current ).some( ( id ) =>
					id.startsWith( 'stripe_' )
				)
			) {
				invalidations.push(
					queryClient.invalidateQueries( {
						queryKey: STRIPE_STATUS_KEY,
					} )
				);
			}
			// Clear only saved values that did not change during the request.
			setStaged( ( prev ) => {
				const sent = submittedStaged.current;
				const next = {};

				Object.keys( prev ).forEach( ( id ) => {
					if ( ! ( id in sent ) || prev[ id ] !== sent[ id ] ) {
						next[ id ] = prev[ id ];
					}
				} );

				return next;
			} );
			setSaveErrors( null );
			setSaved( true );
			return Promise.all( invalidations );
		},
		onError: ( error ) => {
			setSaved( false );
			setSaveErrors( toMessages( error ) );
			setSaveFailures( ( count ) => count + 1 );
		},
	} );

	// Return row refreshes so controls stay guarded until current data arrives.
	const toggleMutation = useMutation( {
		mutationFn: ( { id, active } ) =>
			put( `/settings/webhooks/${ id }`, { active } ),
		onMutate: ( { id } ) => {
			markBusy( 'toggle', id );
		},
		onSuccess: () =>
			queryClient.invalidateQueries( { queryKey: WEBHOOKS_KEY } ),
		// `result` rather than `data`, which is the settings payload in this
		// scope; the settled response is not used either way.
		onSettled: ( result, error, { id } ) => {
			clearBusy( 'toggle', id );
		},
	} );

	const deleteMutation = useMutation( {
		mutationFn: ( id ) => del( `/settings/webhooks/${ id }` ),
		onMutate: ( id ) => {
			markBusy( 'delete', id );
		},
		onSuccess: () =>
			queryClient.invalidateQueries( { queryKey: WEBHOOKS_KEY } ),
		onSettled: ( result, error, id ) => {
			clearBusy( 'delete', id );
		},
	} );

	const createMutation = useMutation( {
		mutationFn: ( { url, events } ) =>
			post( '/settings/webhooks', { url, events } ),
		onSuccess: ( result ) => {
			setModalErrors( null );
			setCreatedSecret( result && result.secret ? result.secret : '' );
			queryClient.invalidateQueries( { queryKey: WEBHOOKS_KEY } );
		},
		onError: ( error ) => setModalErrors( toMessages( error ) ),
	} );

	/**
	 * Stage a value for a field and drop any lingering saved notice.
	 *
	 * @param {string} id    The field id.
	 * @param {*}      value The staged value (plaintext or null for secrets).
	 * @return {void}
	 */
	const stageField = ( id, value ) => {
		setSaved( false );
		setStaged( ( prev ) => ( { ...prev, [ id ]: value } ) );
	};

	/**
	 * Undo a staged secret clear by removing it from the staged map.
	 *
	 * @param {string} id The field id.
	 * @return {void}
	 */
	const restoreSecret = ( id ) => {
		setSaved( false );
		setStaged( ( prev ) => {
			const next = { ...prev };
			delete next[ id ];
			return next;
		} );
	};

	/**
	 * Whether a tab move may drop values typed in a panel: Stripe's keys, or an
	 * extension's through `registerSettingsDraft`. The screen's own staged edits
	 * survive a tab move, so only the panel values ask.
	 *
	 * @return {boolean} True when it is fine to move.
	 */
	const leaveKeyDrafts = () =>
		// eslint-disable-next-line no-alert
		! keyDrafts.isDirty() || window.confirm( unsavedChangesMessage() );

	/**
	 * Close the add-endpoint modal and reset its transient state.
	 *
	 * @return {void}
	 */
	const closeModal = () => {
		setModalOpen( false );
		setCreatedSecret( null );
		setModalErrors( null );
	};

	/**
	 * Render one field's control, wired to the shared staged/served value maps.
	 *
	 * @param {Object} field The field definition.
	 * @return {Element} The control.
	 */
	const renderField = ( field ) => (
		<FieldControl
			key={ field.id }
			field={ field }
			currentValue={
				field.id in staged ? staged[ field.id ] : values[ field.id ]
			}
			stagedValue={ field.id in staged ? staged[ field.id ] : undefined }
			served={ values[ field.id ] }
			onChange={ stageField }
			onRestoreSecret={ restoreSecret }
			renderer={ renderers[ field.type ] }
			catalog={ catalog }
			upsell={ upsell }
		/>
	);

	/**
	 * Render a field list, boxing any field that names a group into a fieldset
	 * with the rest of its group.
	 *
	 * @param {Array<Object>} fields The fields to render, in served order.
	 * @return {Array<Element>} The controls and boxes.
	 */
	const renderGrouped = ( fields ) =>
		runsByGroup( fields ).map( ( run ) =>
			null === run.group ? (
				renderField( run.fields[ 0 ] )
			) : (
				<fieldset
					key={ `group:${ run.group }` }
					className={ `releasecart-settings__group releasecart-settings__group--${ run.group }` }
				>
					<legend>{ groupLabel( run.group ) }</legend>
					{ run.fields.map( renderField ) }
				</fieldset>
			)
		);

	/**
	 * Render a field list, with the fields of each disclosure in one closed
	 * panel. A panel opens when a save fails while a field inside it changed.
	 *
	 * @param {Array<Object>} fields The fields to render, in served order.
	 * @return {Array<Element>} The controls, boxes and panels.
	 */
	const renderFields = ( fields ) =>
		runsByDisclosure( fields ).map( ( run, index ) => {
			if ( null === run.disclosure ) {
				return (
					<Fragment key={ `plain:${ index }` }>
						{ renderGrouped( run.fields ) }
					</Fragment>
				);
			}

			const changed = run.fields.some( ( field ) => field.id in staged );

			return (
				<SettingsDisclosure
					key={ `disclosure:${ run.disclosure }` }
					id={ `releasecart-disclosure-${ run.fields[ 0 ].id }` }
					label={ run.disclosure }
					startOpen={ changed }
					openSignal={ changed ? saveFailures : 0 }
				>
					{ renderGrouped( run.fields ) }
				</SettingsDisclosure>
			);
		} );

	// The Webhooks tab's content: the endpoints panel with its own load gate. It
	// only mounts when that tab is active, so it is built here and placed below.
	const webhooksContent = (
		<>
			{ firstReadPending( webhooksQuery ) && <SkeletonPanel /> }
			{ webhooksQuery.isError && (
				<Notice status="error" isDismissible={ false }>
					{ webhooksQuery.error.message }
				</Notice>
			) }
			{ webhooksQuery.data && (
				<WebhooksPanel
					data={ webhooksQuery.data }
					isToggling={ isToggling }
					isDeleting={ isDeleting }
					onToggle={ ( id, active ) =>
						toggleMutation.mutate( { id, active } )
					}
					onDelete={ ( id ) => deleteMutation.mutate( id ) }
					onAdd={ () => {
						setModalErrors( null );
						setCreatedSecret( null );
						setModalOpen( true );
					} }
				/>
			) }
		</>
	);

	// Build the active tab's body and the list of fields it shows. The Payments
	// tab splits into gateway sub-tabs; the Webhooks tab is the endpoints panel;
	// every other tab is a plain field list.
	let panelBody = null;
	let visibleFields = [];
	if ( activeSection ) {
		if ( 'webhooks' === activeSection.id ) {
			panelBody = webhooksContent;
		} else if ( 'payments' === activeSection.id ) {
			const groups = partitionByGateway( activeSection.fields );
			const requestedSubtab = params && params.subtab;
			const firstGroupId = groups[ 0 ] ? groups[ 0 ].id : null;
			const activeSubtabId = groups.some(
				( group ) => group.id === requestedSubtab
			)
				? requestedSubtab
				: firstGroupId;
			const activeGroup =
				groups.find( ( group ) => group.id === activeSubtabId ) ||
				groups[ 0 ] ||
				null;
			visibleFields = activeGroup ? activeGroup.fields : [];

			panelBody = (
				<>
					{ groups.length > 1 && (
						<nav
							className="releasecart-settings__subtabs"
							aria-label={ __(
								'Payment gateways',
								'releasecart'
							) }
						>
							<ul className="releasecart-settings__subtab-list">
								{ groups.map( ( group ) => {
									const isActive =
										group.id === activeSubtabId;
									const target = `#/settings/payments/${ group.id }`;
									return (
										<li key={ group.id }>
											<a
												href={ target }
												className={
													isActive
														? 'releasecart-settings__subtab is-active'
														: 'releasecart-settings__subtab'
												}
												aria-current={
													isActive
														? 'page'
														: undefined
												}
												onClick={ ( event ) => {
													event.preventDefault();
													if ( leaveKeyDrafts() ) {
														replaceHashAnnounced(
															target
														);
													}
												} }
											>
												{ gatewayLabel( group ) }
											</a>
										</li>
									);
								} ) }
							</ul>
						</nav>
					) }
					{ renderFields( visibleFields ) }
				</>
			);
		} else {
			visibleFields = activeSection.fields;
			panelBody = renderFields( visibleFields );
		}
	}

	// Save submits all staged core fields from any editable tab.
	const showSave = visibleFields.some( ( field ) => ! field.external );

	return (
		<section className="releasecart-admin-screen releasecart-settings">
			<h1>{ __( 'Settings', 'releasecart' ) }</h1>

			{ firstReadPending( settingsQuery ) && (
				<SkeletonForm fields={ 5 } />
			) }
			{ settingsQuery.isError && (
				<Notice status="error" isDismissible={ false }>
					{ settingsQuery.error.message }
				</Notice>
			) }

			{ saved && (
				<Notice status="success" onRemove={ () => setSaved( false ) }>
					{ __( 'Settings saved.', 'releasecart' ) }
				</Notice>
			) }
			{ saveErrors && (
				<Notice status="error" onRemove={ () => setSaveErrors( null ) }>
					<ul>
						{ saveErrors.map( ( message ) => (
							<li key={ message }>{ message }</li>
						) ) }
					</ul>
				</Notice>
			) }

			{ data && tabSections.length > 0 && (
				<>
					<nav
						className="releasecart-settings__tabs"
						aria-label={ __( 'Settings sections', 'releasecart' ) }
					>
						<ul className="releasecart-settings__tab-list">
							{ tabSections.map( ( section ) => {
								const isActive = section.id === activeTabId;
								const target = `#/settings/${ section.id }`;
								return (
									<li key={ section.id }>
										<a
											href={ target }
											className={
												isActive
													? 'releasecart-settings__tab is-active'
													: 'releasecart-settings__tab'
											}
											aria-current={
												isActive ? 'page' : undefined
											}
											onClick={ ( event ) => {
												event.preventDefault();
												if ( leaveKeyDrafts() ) {
													replaceHashAnnounced(
														target
													);
												}
											} }
										>
											{ section.title }
										</a>
									</li>
								);
							} ) }
						</ul>
					</nav>

					{ activeSection && (
						<div className="releasecart-settings__panel">
							<h2 className="releasecart-settings__panel-title">
								{ activeSection.title }
							</h2>
							{ panelBody }
							{ showSave && (
								<div className="releasecart-form-actions">
									<Button
										variant="primary"
										isBusy={ saveMutation.isPending }
										disabled={
											! hasPending ||
											saveMutation.isPending
										}
										onClick={ () => {
											submittedStaged.current = staged;
											saveMutation.mutate(
												pendingValues
											);
										} }
									>
										{ __( 'Save changes', 'releasecart' ) }
									</Button>
								</div>
							) }
						</div>
					) }
				</>
			) }

			{ modalOpen && (
				<AddEndpointModal
					catalog={
						webhooksQuery.data ? webhooksQuery.data.catalog : []
					}
					busy={ createMutation.isPending }
					errors={ modalErrors }
					secret={ createdSecret }
					onClose={ closeModal }
					onCreate={ ( payload ) => createMutation.mutate( payload ) }
				/>
			) }
		</section>
	);
}

/**
 * Route registry entry for the settings screen.
 *
 * @type {{path: string, title: string, capability: string, component: Function}}
 */
export const route = {
	path: '#/settings',
	title: __( 'Settings', 'releasecart' ),
	capability: 'manage_releasecart_settings',
	component: Settings,
};

/**
 * Route entry for a settings tab. It preserves staged edits between tabs.
 *
 * @type {{path: string, title: string, capability: string, component: Function}}
 */
export const tabRoute = {
	path: '#/settings/:tab',
	title: __( 'Settings', 'releasecart' ),
	capability: 'manage_releasecart_settings',
	component: Settings,
};

/**
 * Route entry for a settings sub-tab (`#/settings/:tab/:subtab`), which the
 * Payments gateway sub-tabs deep-link into.
 *
 * @type {{path: string, title: string, capability: string, component: Function}}
 */
export const subtabRoute = {
	path: '#/settings/:tab/:subtab',
	title: __( 'Settings', 'releasecart' ),
	capability: 'manage_releasecart_settings',
	component: Settings,
};
