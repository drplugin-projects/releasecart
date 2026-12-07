/**
 * Setup wizard step registry.
 *
 * Extensions add steps before or after the core bundle loads, through
 * `boot.admin.setupSteps` or `boot.admin.registerSetupStep()`. Core ids and the
 * fixed Done step cannot be taken.
 */

/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import {
	createContext,
	useContext,
	useSyncExternalStore,
} from '@wordpress/element';

/**
 * Internal dependencies
 */
import StoreStep from './steps/StoreStep';
import CheckoutStep from './steps/CheckoutStep';
import ProductStep from './steps/ProductStep';
import PaymentsStep from './steps/PaymentsStep';

/**
 * The id of the fixed last step.
 *
 * @type {string}
 */
export const DONE_STEP_ID = 'done';

/**
 * Core steps. Order 20 is left for the Payments step. A step that needs more
 * than the wizard's own capability names it.
 *
 * @type {Array<{id: string, title: string, order: number, component: Function, capability?: string}>}
 */
export const coreSetupSteps = [
	{
		id: 'store',
		title: __( 'Store details', 'releasecart' ),
		order: 10,
		component: StoreStep,
	},
	{
		id: 'checkout',
		title: __( 'Checkout and pages', 'releasecart' ),
		order: 30,
		component: CheckoutStep,
	},
	{
		id: 'product',
		title: __( 'First product', 'releasecart' ),
		order: 40,
		// Creating a product needs the store capability.
		capability: 'manage_releasecart',
		component: ProductStep,
	},
];

/**
 * The Payments step. It is added through the same check extension steps pass,
 * so the seam has a core user, and it reads only its props, as theirs do.
 *
 * @since 1.1.0
 *
 * @type {{id: string, title: string, order: number, component: Function}}
 */
export const paymentsSetupStep = {
	id: 'payments',
	title: __( 'Payments', 'releasecart' ),
	order: 20,
	component: PaymentsStep,
};

/**
 * Whether a value is a usable step entry.
 *
 * The id is a lowercase key, as the server stores completed steps.
 *
 * @param {*} entry The candidate entry.
 * @return {boolean} True when the entry can be registered.
 */
function isValidStep( entry ) {
	return Boolean(
		entry &&
			typeof entry === 'object' &&
			typeof entry.id === 'string' &&
			/^[a-z0-9_-]{1,64}$/.test( entry.id ) &&
			entry.id !== DONE_STEP_ID &&
			typeof entry.title === 'string' &&
			entry.title.trim() !== '' &&
			typeof entry.order === 'number' &&
			Number.isFinite( entry.order ) &&
			( undefined === entry.capability ||
				typeof entry.capability === 'string' ) &&
			( typeof entry.component === 'function' ||
				( !! entry.component && typeof entry.component === 'object' ) )
	);
}

/**
 * Sort steps by order. Ties keep their registration order.
 *
 * @param {Array<Object>} steps The steps.
 * @return {Array<Object>} A new sorted list.
 */
function sortSteps( steps ) {
	return steps
		.map( ( step, index ) => ( { step, index } ) )
		.sort( ( a, b ) => a.step.order - b.step.order || a.index - b.index )
		.map( ( { step } ) => step );
}

/**
 * Create a live step registry bound to the boot namespace.
 *
 * @param {Object} [boot] The normalized boot object.
 * @return {{getSnapshot: Function, register: Function, subscribe: Function}} The registry API.
 */
export function createSetupStepRegistry( boot ) {
	let registered = [ ...coreSetupSteps ];
	let snapshot = sortSteps( registered );
	const subscribers = new Set();

	/**
	 * Add a step when it is valid and its id is free.
	 *
	 * @param {Object} entry The step entry.
	 * @return {boolean} True when the step was added.
	 */
	const add = ( entry ) => {
		if (
			! isValidStep( entry ) ||
			registered.some( ( step ) => step.id === entry.id )
		) {
			return false;
		}

		registered = [ ...registered, entry ];
		snapshot = sortSteps( registered );

		return true;
	};

	// Before the early extension steps, so none of them can take its id.
	add( paymentsSetupStep );

	const early = boot && boot.admin ? boot.admin.setupSteps : undefined;
	if ( Array.isArray( early ) ) {
		early.forEach( add );
	}

	/**
	 * Register a step and notify mounted subscribers.
	 *
	 * @param {Object} entry The step entry: `{ id, title, order, component, capability? }`.
	 * @return {void}
	 */
	const register = ( entry ) => {
		if ( add( entry ) ) {
			subscribers.forEach( ( callback ) => callback() );
		}
	};

	if ( boot && boot.admin ) {
		boot.admin.registerSetupStep = register;
	}

	return {
		/**
		 * Get the current steps, sorted by order.
		 *
		 * @return {Array<Object>} The steps.
		 */
		getSnapshot: () => snapshot,
		register,
		/**
		 * Subscribe to registry changes.
		 *
		 * @param {Function} callback Invoked after a step is added.
		 * @return {Function} An unsubscribe function.
		 */
		subscribe: ( callback ) => {
			subscribers.add( callback );
			return () => subscribers.delete( callback );
		},
	};
}

/**
 * The app-level step registry.
 *
 * @type {Object}
 */
export const SetupStepContext = createContext( null );

/**
 * Subscribe to an absent registry.
 *
 * @return {Function} A no-op unsubscribe function.
 */
function emptySubscribe() {
	return () => {};
}

/**
 * The core steps and the Payments step, for a wizard rendered without the app provider.
 *
 * @type {Array<Object>}
 */
const FALLBACK_STEPS = sortSteps( [ ...coreSetupSteps, paymentsSetupStep ] );

/**
 * The steps for a wizard rendered without the app provider.
 *
 * @return {Array<Object>} The steps.
 */
function coreSnapshot() {
	return FALLBACK_STEPS;
}

/**
 * The registered steps, sorted by order.
 *
 * @return {Array<Object>} The steps.
 */
export function useSetupSteps() {
	const registry = useContext( SetupStepContext );

	return useSyncExternalStore(
		registry ? registry.subscribe : emptySubscribe,
		registry ? registry.getSnapshot : coreSnapshot,
		registry ? registry.getSnapshot : coreSnapshot
	);
}
