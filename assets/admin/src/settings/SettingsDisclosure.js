/**
 * A closed panel for settings fields that share a disclosure label.
 */

/**
 * External dependencies
 */
import { useEffect, useState } from '@wordpress/element';

/**
 * A button that shows or hides the fields under it.
 *
 * @since 1.1.0
 *
 * @param {Object}  props            Component props.
 * @param {string}  props.id         The id of the panel body.
 * @param {string}  props.label      The button text.
 * @param {boolean} props.startOpen  Whether it starts open, as when a field inside has changes.
 * @param {number}  props.openSignal Opens it each time it grows, as on each failed save with a field inside changed.
 * @param {Element} props.children   The fields.
 * @return {Element} The panel.
 */
export default function SettingsDisclosure( {
	id,
	label,
	startOpen = false,
	openSignal = 0,
	children,
} ) {
	const [ open, setOpen ] = useState( () => Boolean( startOpen ) );

	useEffect( () => {
		if ( openSignal > 0 ) {
			setOpen( true );
		}
	}, [ openSignal ] );

	return (
		<div className="releasecart-settings__disclosure">
			<button
				type="button"
				className="button-link releasecart-settings__disclosure-toggle"
				aria-expanded={ open ? 'true' : 'false' }
				aria-controls={ open ? id : undefined }
				onClick={ () => setOpen( ! open ) }
			>
				{ label }
			</button>
			{ open && (
				<div
					id={ id }
					className="releasecart-settings__disclosure-body"
				>
					{ children }
				</div>
			) }
		</div>
	);
}
