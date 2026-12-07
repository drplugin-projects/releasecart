/**
 * The Product step: one draft product with one price, as EDD's wizard creates.
 */

/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
	Button,
	Notice,
	TextControl,
	ToggleControl,
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import { get, post } from '../../api/client';
import { useUnsavedChanges } from '../../app/dirtyState';
import { decimalToMinor } from '../../utils/currency';
import { toMessages } from '../../screens/settings/values';
import { SETUP_PRODUCT_KEY, updateSetup } from '../api';

/**
 * The Product step.
 *
 * @param {Object}   props            Component props.
 * @param {Object}   props.boot       The normalized boot object.
 * @param {Object}   props.step       The step entry.
 * @param {Object}   [props.setup]    The GET /setup payload.
 * @param {Function} props.complete   Marks the step done and moves on.
 * @param {Function} props.StepFooter The wizard's step actions.
 * @return {Element} The step body.
 */
export default function ProductStep( {
	boot,
	step,
	setup,
	complete,
	StepFooter,
} ) {
	const queryClient = useQueryClient();
	// The Store step may have changed the currency, so read the saved one.
	const settingsQuery = useQuery( {
		queryKey: [ 'settings' ],
		queryFn: () => get( '/settings' ),
	} );
	const currency =
		( settingsQuery.data &&
			settingsQuery.data.values &&
			settingsQuery.data.values.currency ) ||
		( boot && boot.settings && boot.settings.currency ) ||
		'USD';

	const [ name, setName ] = useState( '' );
	const [ amount, setAmount ] = useState( '' );
	const [ licensed, setLicensed ] = useState( true );
	const [ limit, setLimit ] = useState( '1' );
	const [ errors, setErrors ] = useState( null );
	const [ created, setCreated ] = useState(
		() => queryClient.getQueryData( SETUP_PRODUCT_KEY ) || null
	);
	const [ justCreated, setJustCreated ] = useState( false );
	// Done forgets the draft, so Back from Done finds the step done and no draft.
	const [ addAnother, setAddAnother ] = useState( false );
	const messageRef = useRef( null );
	const fieldsRef = useRef( null );
	const added =
		! created &&
		! addAnother &&
		Boolean(
			setup &&
				Array.isArray( setup.steps ) &&
				setup.steps.includes( step.id )
		);

	useUnsavedChanges( ! created && ( name !== '' || amount !== '' ) );

	// The form is replaced, so move focus to the message that replaces it.
	useEffect( () => {
		if ( justCreated && messageRef.current ) {
			messageRef.current.focus();
		}
	}, [ justCreated ] );

	// Add another product replaced its own button, so move focus to the form.
	useEffect( () => {
		const first =
			addAnother && fieldsRef.current
				? fieldsRef.current.querySelector( 'input' )
				: null;
		if ( first ) {
			first.focus();
		}
	}, [ addAnother ] );

	/**
	 * Create the draft product.
	 *
	 * @return {Promise<void>} Resolves when created. Rejects with the server error.
	 */
	const create = async () => {
		setErrors( null );

		if ( amount.trim() === '' ) {
			setErrors( [
				__( 'Enter a price. Use 0 for a free product.', 'releasecart' ),
			] );
			return;
		}

		const entered = parseInt( limit, 10 );
		if ( licensed && entered < 0 ) {
			setErrors( [
				__( 'The activation limit cannot be negative.', 'releasecart' ),
			] );
			return;
		}

		let product;
		try {
			product = await post( '/products', {
				name,
				status: 'draft',
				is_licensed: licensed,
				prices: [
					{
						name: __( 'Standard', 'releasecart' ),
						amount: decimalToMinor( amount, currency ),
						// Null is unlimited. A stored 0 would refuse every site.
						activation_limit:
							licensed && entered > 0 ? entered : null,
					},
				],
			} );
		} catch ( error ) {
			setErrors( toMessages( error ) );
			throw error;
		}

		setCreated( product );
		setJustCreated( true );
		// Kept for the page load, so Back from the editor does not offer the
		// form again and make a second draft. Done and a restart clear it.
		queryClient.setQueryDefaults( SETUP_PRODUCT_KEY, { gcTime: Infinity } );
		queryClient.setQueryData( SETUP_PRODUCT_KEY, product );
		queryClient.invalidateQueries( { queryKey: [ 'products' ] } );

		// Record the step now, in case the merchant leaves for the editor.
		updateSetup( queryClient, { step: step.id } ).catch( () => {} );
	};

	if ( added ) {
		return (
			<>
				<Notice status="info" isDismissible={ false }>
					<p>
						{ __(
							'You already added a product in the setup wizard. Find it under Products, where you can add its files and publish it.',
							'releasecart'
						) }
					</p>
					<p className="releasecart-setup__created">
						<a href="#/products">
							{ __( 'Products', 'releasecart' ) }
						</a>
					</p>
				</Notice>
				<p>
					<Button
						variant="secondary"
						onClick={ () => setAddAnother( true ) }
					>
						{ __( 'Add another product', 'releasecart' ) }
					</Button>
				</p>
				<StepFooter
					saveLabel={ __( 'Continue', 'releasecart' ) }
					onSave={ complete }
				/>
			</>
		);
	}

	if ( created ) {
		return (
			<>
				<Notice status="success" isDismissible={ false }>
					<p
						ref={ messageRef }
						tabIndex="-1"
						className="releasecart-setup__created-message"
					>
						{ __(
							'Your product is saved as a draft. Add its files and publish it in the product editor when it is ready.',
							'releasecart'
						) }
					</p>
					<p className="releasecart-setup__created">
						<a href={ `#/products/${ created.id }` }>
							{ __(
								'Open in the product editor',
								'releasecart'
							) }
						</a>
					</p>
				</Notice>
				<StepFooter
					saveLabel={ __( 'Continue', 'releasecart' ) }
					onSave={ complete }
				/>
			</>
		);
	}

	return (
		<>
			<p className="releasecart-setup__lead">
				{ __(
					'Add the first thing you sell. It is saved as a draft, so nothing goes live yet.',
					'releasecart'
				) }
			</p>
			{ errors && (
				<Notice status="error" isDismissible={ false }>
					<ul>
						{ errors.map( ( message ) => (
							<li key={ message }>{ message }</li>
						) ) }
					</ul>
				</Notice>
			) }
			<div className="releasecart-setup__fields" ref={ fieldsRef }>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Product name', 'releasecart' ) }
					value={ name }
					onChange={ setName }
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="number"
					min="0"
					label={ sprintf(
						/* translators: %s: the store's currency code, for example USD. */
						__( 'Amount (%s)', 'releasecart' ),
						currency
					) }
					value={ amount }
					onChange={ setAmount }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Licensed product', 'releasecart' ) }
					help={ __(
						'Each purchase gets a license key that limits the sites it can activate on.',
						'releasecart'
					) }
					checked={ licensed }
					onChange={ setLicensed }
				/>
				{ licensed && (
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="number"
						min="0"
						label={ __(
							'Activation limit (0 = unlimited)',
							'releasecart'
						) }
						value={ limit }
						onChange={ setLimit }
					/>
				) }
			</div>
			<StepFooter onSave={ async () => create() } />
		</>
	);
}
