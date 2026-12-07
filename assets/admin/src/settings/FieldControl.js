/**
 * One settings control, shared by the Settings screen and the setup wizard.
 *
 * Extension renderers get the full props contract. A missing extension renderer
 * shows a read-only placeholder.
 */

/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	TextControl,
	ToggleControl,
	SelectControl,
	ComboboxControl,
	Button,
	Notice,
	Dropdown,
	ColorPicker,
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import UpsellFeatures from '../upsell/UpsellFeatures';
import StripeConnection from './StripeConnection';
import {
	countryOptions,
	currencyOptions,
	pageOptions,
} from '../screens/settings/values';

/**
 * Converts a page-picker value to an integer.
 *
 * @param {(string|null)} raw The selected option value.
 * @return {number} The parsed page id, or 0.
 */
function coercePage( raw ) {
	const parsed = parseInt( raw, 10 );
	return Number.isNaN( parsed ) ? 0 : parsed;
}

/**
 * Renders one secret field.
 *
 * @param {Object}                                            props             Component props.
 * @param {{id: string, label: string, description?: string}} props.field       The field definition.
 * @param {{set: boolean, mask: (string|null)}}               props.served      The served secret metadata.
 * @param {(string|null|undefined)}                           props.stagedValue The staged value, if any.
 * @param {(id: string, value: (string|null)) => void}        props.onChange    Stage a value.
 * @param {(id: string) => void}                              props.onRestore   Undo a staged clear.
 * @return {Element} The secret field element.
 */
function SecretField( { field, served, stagedValue, onChange, onRestore } ) {
	const isSet = !! ( served && served.set );
	const mask = served && served.mask ? served.mask : '';
	const stagedForRemoval = stagedValue === null;
	const typed = typeof stagedValue === 'string' ? stagedValue : '';

	if ( stagedForRemoval ) {
		return (
			<div className="releasecart-secret-field releasecart-secret-field--removing">
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						// translators: %s is the human-readable field label.
						__(
							'The "%s" secret will be removed when you save.',
							'releasecart'
						),
						field.label
					) }
				</Notice>
				<Button variant="link" onClick={ () => onRestore( field.id ) }>
					{ __( 'Undo', 'releasecart' ) }
				</Button>
			</div>
		);
	}

	const label = isSet
		? sprintf(
				// translators: %s is the human-readable field label.
				__( '%s (enter a new value to replace)', 'releasecart' ),
				field.label
		  )
		: field.label;

	return (
		<div className="releasecart-secret-field">
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				type="password"
				autoComplete="off"
				label={ label }
				help={ field.description || undefined }
				value={ typed }
				placeholder={ isSet ? mask : undefined }
				onChange={ ( value ) => onChange( field.id, value ) }
			/>
			{ isSet && (
				<Button
					variant="secondary"
					onClick={ () => onChange( field.id, null ) }
				>
					{ __( 'Clear', 'releasecart' ) }
				</Button>
			) }
		</div>
	);
}

/**
 * Renders a colour control. Clear stages the server's default value.
 *
 * @param {Object}                         props              Component props.
 * @param {{id: string, label: string}}    props.field        The field definition.
 * @param {*}                              props.currentValue The current value (staged when dirty, else served).
 * @param {(string|undefined)}             props.help         The field's help text.
 * @param {(id: string, value: *) => void} props.onChange     Stage a value.
 * @return {Element} The colour field element.
 */
function ColorField( { field, currentValue, help, onChange } ) {
	const value = typeof currentValue === 'string' ? currentValue : '';
	const shown = value || __( 'Default', 'releasecart' );

	return (
		<div className="releasecart-field releasecart-color-field">
			<span className="releasecart-color-field__label">
				{ field.label }
			</span>
			<Dropdown
				className="releasecart-color-field__dropdown"
				contentClassName="releasecart-color-field__popover"
				popoverProps={ { placement: 'bottom-start' } }
				renderToggle={ ( { isOpen, onToggle } ) => (
					<Button
						variant="secondary"
						className="releasecart-color-field__toggle"
						aria-expanded={ isOpen }
						aria-label={ sprintf(
							// translators: 1: a label, 2: its value.
							__( '%1$s: %2$s', 'releasecart' ),
							field.label,
							shown
						) }
						onClick={ onToggle }
					>
						<span
							className="releasecart-color-field__swatch"
							style={ {
								backgroundColor: value || 'transparent',
							} }
							aria-hidden="true"
						/>
						<span className="releasecart-color-field__value">
							{ shown }
						</span>
					</Button>
				) }
				renderContent={ () => (
					<div className="releasecart-color-field__content">
						<ColorPicker
							color={ value || undefined }
							enableAlpha={ false }
							copyFormat="hex"
							onChange={ ( next ) => onChange( field.id, next ) }
						/>
						<Button
							variant="tertiary"
							className="releasecart-color-field__clear"
							onClick={ () => onChange( field.id, '' ) }
						>
							{ __( 'Clear', 'releasecart' ) }
						</Button>
					</div>
				) }
			/>
			{ help && (
				<p className="releasecart-color-field__help">{ help }</p>
			) }
		</div>
	);
}

/**
 * Renders one settings control. Missing external renderers show a disabled placeholder.
 *
 * @param {Object}                         props                 Component props.
 * @param {Object}                         props.field           The field definition (id, type, label, external, ...).
 * @param {*}                              props.currentValue    The current value (staged when dirty, else served).
 * @param {(string|null|undefined)}        props.stagedValue     The staged value for secrets.
 * @param {*}                              props.served          The served value (the {set, mask} object for secrets).
 * @param {(id: string, value: *) => void} props.onChange        Stage a value for a field.
 * @param {(id: string) => void}           props.onRestoreSecret Undo a staged secret clear.
 * @param {(Function|undefined)}           props.renderer        An extension-registered renderer for this field type, if any.
 * @param {Object}                         props.catalog         The boot reference catalogs (countries, currencies, pages).
 * @param {Object}                         props.upsell          The boot upsell block (url, intro, features, linkLabel).
 * @return {Element} The field control element.
 */
export default function FieldControl( {
	field,
	currentValue,
	stagedValue,
	served,
	onChange,
	onRestoreSecret,
	renderer,
	catalog,
	upsell,
} ) {
	// The built-in Pro teaser: the intro line and the feature cards. It is
	// render-only, so it is caught before the external-field placeholder below.
	if ( field.type === 'pro_upsell' ) {
		return (
			<div className="releasecart-field releasecart-upsell releasecart-upsell--settings">
				{ upsell.intro && (
					<p className="releasecart-upsell__intro">
						{ upsell.intro }
					</p>
				) }
				<UpsellFeatures
					features={ upsell.features }
					url={ upsell.url }
					linkLabel={
						upsell.linkLabel ||
						__( 'See ReleaseCart Pro', 'releasecart' )
					}
				/>
			</div>
		);
	}

	// The guided Stripe panel saves through its own routes.
	if ( field.type === 'stripe_connection' ) {
		return <StripeConnection />;
	}

	// An extension owns this field type: hand it the full props contract.
	if ( renderer ) {
		const Renderer = renderer;
		return (
			<Renderer
				field={ field }
				currentValue={ currentValue }
				stagedValue={ stagedValue }
				served={ served }
				onChange={ onChange }
				onRestoreSecret={ onRestoreSecret }
			/>
		);
	}

	// An extension-owned field whose renderer never loaded: show a read-only
	// placeholder so the field is accounted for but cannot be edited or saved.
	if ( field.external ) {
		return (
			<div className="releasecart-field releasecart-field--external">
				<span className="releasecart-field__label">
					{ field.label }
				</span>
				<p className="releasecart-field__external-note">
					{ __(
						'This setting is provided by an extension that is not loaded.',
						'releasecart'
					) }
				</p>
			</div>
		);
	}

	if ( field.type === 'secret' ) {
		return (
			<SecretField
				field={ field }
				served={ served }
				stagedValue={ stagedValue }
				onChange={ onChange }
				onRestore={ onRestoreSecret }
			/>
		);
	}

	const help = field.description || undefined;

	switch ( field.type ) {
		case 'color':
			return (
				<ColorField
					field={ field }
					currentValue={ currentValue }
					help={ help }
					onChange={ onChange }
				/>
			);
		case 'toggle':
			return (
				<ToggleControl
					__nextHasNoMarginBottom
					label={ field.label }
					help={ help }
					checked={ !! currentValue }
					onChange={ ( value ) => onChange( field.id, value ) }
				/>
			);
		case 'select':
			return (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ field.label }
					help={ help }
					value={ currentValue ?? '' }
					options={ field.options || [] }
					onChange={ ( value ) => onChange( field.id, value ) }
				/>
			);
		case 'currency':
			return (
				<ComboboxControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ field.label }
					help={ help }
					value={ currentValue ?? '' }
					options={ currencyOptions(
						catalog.currencies,
						currentValue
					) }
					onChange={ ( value ) => onChange( field.id, value ?? '' ) }
				/>
			);
		case 'country':
			return (
				<ComboboxControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ field.label }
					help={ help }
					value={ currentValue ?? '' }
					options={ countryOptions(
						catalog.countries,
						currentValue
					) }
					onChange={ ( value ) => onChange( field.id, value ?? '' ) }
				/>
			);
		case 'page':
			return (
				<ComboboxControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ field.label }
					help={ help }
					value={ String( currentValue ?? 0 ) }
					options={ pageOptions( catalog.pages, currentValue ) }
					onChange={ ( value ) =>
						onChange( field.id, coercePage( value ) )
					}
				/>
			);
		case 'email':
			return (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="email"
					label={ field.label }
					help={ help }
					value={ currentValue ?? '' }
					onChange={ ( value ) => onChange( field.id, value ) }
				/>
			);
		default:
			return (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="text"
					label={ field.label }
					help={ help }
					value={ currentValue ?? '' }
					onChange={ ( value ) => onChange( field.id, value ) }
				/>
			);
	}
}
