/**
 * The Checkout step: the checkout options, the legal pages and the store pages.
 */

/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { useRef, useState } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { Button, Notice } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { post } from '../../api/client';
import SettingsFieldList, { useSettingsStep } from '../SettingsFieldList';
import { SETUP_KEY } from '../api';

/**
 * The settings fields this step shows.
 *
 * @type {Array<string>}
 */
const FIELDS = [
	'checkout_guest_checkout',
	'checkout_auto_register',
	'checkout_require_first_name',
	'checkout_require_last_name',
	'checkout_require_terms',
	'terms_page',
	'privacy_page',
];

/**
 * The store pages and the button that creates the missing ones.
 *
 * @param {Object}        props       Component props.
 * @param {Array<Object>} props.pages The pages from GET /setup.
 * @return {Element} The page list.
 */
function StorePages( { pages: initial } ) {
	const queryClient = useQueryClient();
	const [ pages, setPages ] = useState(
		Array.isArray( initial ) ? initial : []
	);
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const headingRef = useRef( null );

	const missing = pages.some( ( page ) => ! page.exists );

	/**
	 * Create the missing pages, then show the new list.
	 *
	 * @return {Promise<void>} Resolves when the request settles.
	 */
	const create = async () => {
		setBusy( true );
		setError( null );
		try {
			const result = await post( '/setup/pages' );
			if ( result && Array.isArray( result.pages ) ) {
				setPages( result.pages );
			}
			// The button goes once nothing is missing, so keep focus nearby.
			if ( headingRef.current ) {
				headingRef.current.focus();
			}
			// The page settings and the checklist changed on the server.
			queryClient.invalidateQueries( { queryKey: [ 'settings' ] } );
			queryClient.invalidateQueries( { queryKey: SETUP_KEY } );
		} catch ( failure ) {
			setError( failure );
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="releasecart-setup__pages">
			<h3
				ref={ headingRef }
				tabIndex="-1"
				className="releasecart-setup__pages-title"
			>
				{ __( 'Store pages', 'releasecart' ) }
			</h3>
			<p>
				{ __(
					'ReleaseCart uses these pages for the store, product details, checkout, sign-in and the customer account.',
					'releasecart'
				) }
			</p>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error.message }
				</Notice>
			) }
			<ul
				className="releasecart-setup__page-list"
				aria-label={ __( 'Store pages', 'releasecart' ) }
			>
				{ pages.map( ( page ) => (
					<li
						key={ page.key }
						className={
							page.exists
								? 'releasecart-setup__page is-ready'
								: 'releasecart-setup__page is-missing'
						}
					>
						<span className="releasecart-setup__page-title">
							{ page.url ? (
								<a href={ page.url }>{ page.title }</a>
							) : (
								page.title
							) }
						</span>
						<span className="releasecart-setup__page-state">
							{ page.exists
								? __( 'Ready', 'releasecart' )
								: __( 'Missing', 'releasecart' ) }
						</span>
					</li>
				) ) }
			</ul>
			{ missing && (
				<Button
					variant="secondary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ create }
				>
					{ __( 'Create missing pages', 'releasecart' ) }
				</Button>
			) }
		</div>
	);
}

/**
 * The Checkout step.
 *
 * @param {Object}   props            Component props.
 * @param {Object}   props.boot       The normalized boot object.
 * @param {Object}   props.setup      The GET /setup payload.
 * @param {Function} props.complete   Marks the step done and moves on.
 * @param {Function} props.StepFooter The wizard's step actions.
 * @return {Element} The step body.
 */
export default function CheckoutStep( { boot, setup, complete, StepFooter } ) {
	const form = useSettingsStep( FIELDS, boot );

	return (
		<>
			<p className="releasecart-setup__lead">
				{ __(
					'Choose who can buy and what checkout asks for, and check that the store pages exist.',
					'releasecart'
				) }
			</p>
			<SettingsFieldList form={ form } boot={ boot } />
			<StorePages pages={ setup ? setup.pages : [] } />
			<StepFooter
				onSave={ async () => {
					await form.save();
					await complete();
				} }
			/>
		</>
	);
}
