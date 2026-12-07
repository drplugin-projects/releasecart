/**
 * The setup wizard screen.
 *
 * Steps come from the step registry, then the fixed Done step. The current step
 * is a hash path segment (`#/setup/store`), so a reload keeps it and the unsaved
 * changes guard sees a step change as a screen change.
 */

/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import {
	createContext,
	useContext,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { Button, Notice } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { replaceHashAnnounced, setHash } from '../app/navigate';
import { dirtyState } from '../app/dirtyState';
import { unsavedChangesMessage } from '../app/unsavedChangesGuard';
import { hasCapability } from '../routes/registry';
import { SkeletonForm } from '../components/Skeleton';
import { firstReadPending } from '../utils/listState';
import { DONE_STEP_ID, useSetupSteps } from './registry';
import { useSetupQuery, updateSetup } from './api';
import DoneStep from './steps/DoneStep';

/**
 * The fixed last step.
 *
 * @type {{id: string, title: string, component: Function}}
 */
const DONE_STEP = {
	id: DONE_STEP_ID,
	title: __( 'Done', 'releasecart' ),
	component: DoneStep,
};

/**
 * What the step footer needs from the wizard.
 *
 * @type {Object}
 */
const StepActionsContext = createContext( {
	onBack: null,
	onSkip: () => {},
	busy: false,
	setBusy: () => {},
} );

/**
 * The step to show: the one the hash names, else the first one not completed,
 * else the first.
 *
 * @param {Array<Object>} steps     Every step, Done last.
 * @param {string}        requested The step id in the hash, if any.
 * @param {Array<string>} completed The completed step ids.
 * @return {Object} The step.
 */
export function resolveStep( steps, requested, completed ) {
	const named = steps.find( ( step ) => step.id === requested );
	if ( named ) {
		return named;
	}

	const open = steps.find(
		( step ) => step.id !== DONE_STEP_ID && ! completed.includes( step.id )
	);

	return open || steps[ 0 ];
}

/**
 * Whether the merchant agrees to drop unsaved edits, when there are any.
 *
 * @return {boolean} True when it is fine to leave the step.
 */
function confirmLeave() {
	// eslint-disable-next-line no-alert
	return ! dirtyState.isDirty() || window.confirm( unsavedChangesMessage() );
}

/**
 * The step actions: Back, Skip this step and the save button.
 *
 * @param {Object}   props                Component props.
 * @param {Function} props.onSave         Saves the step. Returns a promise.
 * @param {string}   [props.saveLabel]    The save button text.
 * @param {boolean}  [props.disabled]     Whether the save button is off.
 * @param {boolean}  [props.confirmDirty] Ask before the save moves on, for a step whose save does not save its unsaved edits.
 * @return {Element} The footer.
 */
export function StepFooter( {
	onSave,
	saveLabel,
	disabled = false,
	confirmDirty = false,
} ) {
	const { onBack, onSkip, busy, setBusy } = useContext( StepActionsContext );

	/**
	 * Run the step's save. A failure leaves the step to show its errors.
	 *
	 * @return {Promise<void>} Resolves when the save settles.
	 */
	const save = async () => {
		if ( confirmDirty && ! confirmLeave() ) {
			return;
		}
		setBusy( true );
		try {
			await onSave();
		} catch {
			// The step or the wizard shows the error.
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="releasecart-setup__actions">
			{ onBack && (
				<Button
					variant="secondary"
					disabled={ busy }
					onClick={ onBack }
				>
					{ __( 'Back', 'releasecart' ) }
				</Button>
			) }
			<Button variant="tertiary" disabled={ busy } onClick={ onSkip }>
				{ __( 'Skip this step', 'releasecart' ) }
			</Button>
			<Button
				variant="primary"
				isBusy={ busy }
				disabled={ busy || disabled }
				onClick={ save }
			>
				{ saveLabel || __( 'Save and continue', 'releasecart' ) }
			</Button>
		</div>
	);
}

/**
 * The setup wizard.
 *
 * @param {Object} props          Component props.
 * @param {Object} props.boot     The normalized boot object.
 * @param {Object} [props.params] The route params: `step` on `#/setup/:step`.
 * @return {Element} The wizard screen.
 */
export default function SetupWizard( { boot, params } ) {
	const queryClient = useQueryClient();
	const registered = useSetupSteps();
	const setupQuery = useSetupQuery();
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const headingRef = useRef( null );
	const movedToDone = useRef( false );

	// A step can need more than the wizard's capability, as the product step does.
	const caps = ( boot && boot.caps ) || {};
	const listed = registered.filter( ( step ) =>
		hasCapability( caps, step.capability )
	);
	const steps = [ ...listed, DONE_STEP ];
	const data = setupQuery.data;
	const completed = data && Array.isArray( data.steps ) ? data.steps : [];
	const requested = params && params.step;

	// Done closes setup, so a bookmark or an old history entry cannot open it
	// while a step is still open. A completed setup has nothing left to close.
	const doneAllowed =
		movedToDone.current ||
		Boolean( data && 'completed' === data.status ) ||
		listed.every( ( step ) => completed.includes( step.id ) );
	const current = resolveStep(
		steps,
		DONE_STEP_ID === requested && ! doneAllowed ? null : requested,
		completed
	);
	const index = steps.indexOf( current );
	const isDone = current.id === DONE_STEP_ID;

	// Move focus to each step's heading, so a screen reader starts there. Not on
	// a cache update inside a step.
	const loaded = Boolean( data );
	useEffect( () => {
		if ( loaded && headingRef.current ) {
			headingRef.current.focus();
		}
	}, [ current.id, loaded ] );

	// Put the resolved step in the hash, so a later change to the completed
	// steps cannot move the merchant to another step.
	useEffect( () => {
		if ( loaded && requested !== current.id ) {
			replaceHashAnnounced( `#/setup/${ current.id }` );
		}
	}, [ loaded, requested, current.id ] );

	/**
	 * Show another step.
	 *
	 * @param {string} id The step id.
	 * @return {void}
	 */
	const goTo = ( id ) => {
		setError( null );
		if ( DONE_STEP_ID === id ) {
			movedToDone.current = true;
		}
		setHash( `#/setup/${ id }` );
	};

	/**
	 * Mark the current step completed, then show the next one.
	 *
	 * @return {Promise<void>} Resolves after the move. Rejects when the post fails.
	 */
	const complete = async () => {
		const from = window.location.hash;
		setError( null );
		try {
			await updateSetup( queryClient, { step: current.id } );
		} catch ( failure ) {
			setError( failure );
			throw failure;
		}

		// The merchant may have moved on while the post ran.
		if ( window.location.hash === from ) {
			goTo( steps[ index + 1 ].id );
		}
	};

	/**
	 * Close the wizard for now. The card and the Setup item stay.
	 *
	 * @return {Promise<void>} Resolves when the post settles.
	 */
	const skipSetup = async () => {
		if ( ! confirmLeave() ) {
			return;
		}

		// A closed setup stays closed: skipped would open it again.
		if ( data && ! data.open ) {
			setHash( '#/' );
			return;
		}

		const from = window.location.hash;
		setError( null );
		setBusy( true );
		try {
			await updateSetup( queryClient, { status: 'skipped' } );
			if ( window.location.hash === from ) {
				setHash( '#/' );
			}
		} catch ( failure ) {
			setError( failure );
		} finally {
			setBusy( false );
		}
	};

	const actions = {
		onBack:
			index > 0
				? () => confirmLeave() && goTo( steps[ index - 1 ].id )
				: null,
		onSkip: () => confirmLeave() && goTo( steps[ index + 1 ].id ),
		busy,
		setBusy,
	};

	const Step = current.component;

	return (
		<section className="releasecart-admin-screen releasecart-setup">
			<div className="releasecart-setup__header">
				<div>
					<h1>{ __( 'Set up your store', 'releasecart' ) }</h1>
					<p className="releasecart-setup__intro">
						{ __(
							'A few steps to get ReleaseCart ready to sell. You can change all of it later under Settings.',
							'releasecart'
						) }
					</p>
				</div>
				{ ! isDone && (
					<Button
						variant="tertiary"
						disabled={ busy }
						onClick={ skipSetup }
					>
						{ __( 'Skip setup', 'releasecart' ) }
					</Button>
				) }
			</div>

			<ol
				className="releasecart-setup__progress"
				aria-label={ __( 'Setup steps', 'releasecart' ) }
			>
				{ steps.map( ( step, position ) => {
					let state = '';
					if ( step === current ) {
						state = ' is-current';
					} else if ( position < index ) {
						state = ' is-past';
					}

					return (
						<li
							key={ step.id }
							className={ `releasecart-setup__progress-item${ state }` }
							aria-current={
								step === current ? 'step' : undefined
							}
						>
							{ step.title }
						</li>
					);
				} ) }
			</ol>

			{ firstReadPending( setupQuery ) && <SkeletonForm fields={ 3 } /> }
			{ setupQuery.isError && (
				<Notice status="error" isDismissible={ false }>
					{ setupQuery.error.message }
				</Notice>
			) }
			{ error && ! data && (
				<Notice status="error" isDismissible={ false }>
					{ error.message }
				</Notice>
			) }

			{ data && (
				<div className="releasecart-admin-card releasecart-setup__step">
					<h2
						ref={ headingRef }
						tabIndex="-1"
						className="releasecart-setup__step-title"
					>
						{ current.title }
					</h2>
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error.message }
						</Notice>
					) }
					<StepActionsContext.Provider value={ actions }>
						<Step
							key={ current.id }
							boot={ boot }
							step={ current }
							setup={ data }
							complete={ complete }
							StepFooter={ StepFooter }
						/>
					</StepActionsContext.Provider>
				</div>
			) }
		</section>
	);
}

/**
 * Route entry for the setup wizard. The bare chrome leaves out the upsell banner.
 *
 * @type {{path: string, title: string, capability: string, chrome: string, component: Function}}
 */
export const route = {
	path: '#/setup',
	title: __( 'Setup', 'releasecart' ),
	capability: 'manage_releasecart_settings',
	chrome: 'bare',
	component: SetupWizard,
};

/**
 * Route entry for one wizard step, `#/setup/<step>`.
 *
 * @type {{path: string, title: string, capability: string, chrome: string, component: Function}}
 */
export const stepRoute = {
	...route,
	path: '#/setup/:step',
};
