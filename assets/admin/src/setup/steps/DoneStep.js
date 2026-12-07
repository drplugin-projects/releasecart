/**
 * The Done step: closes setup and lists what to do next.
 */

/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { useEffect } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';

/**
 * Internal dependencies
 */
import { removeSubmenuEntry } from '../../app/menuSync';
import { updateSetup } from '../api';

/**
 * The Done step.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.setup The GET /setup payload.
 * @return {Element} The step body.
 */
export default function DoneStep( { setup } ) {
	const queryClient = useQueryClient();
	const links = ( setup && setup.links ) || {};

	useEffect( () => {
		updateSetup( queryClient, { status: 'completed' } )
			.then( () => removeSubmenuEntry( '#/setup' ) )
			// The Setup item stays. The Dashboard card can still close setup.
			.catch( () => {} );
	}, [ queryClient ] );

	return (
		<>
			<p className="releasecart-setup__lead">
				{ __(
					'The basics are in place. Here is what to do next.',
					'releasecart'
				) }
			</p>
			<ul className="releasecart-setup__next">
				{ links.store && (
					<li>
						<a href={ links.store }>
							{ __( 'View your store', 'releasecart' ) }
						</a>
						<span>
							{ __(
								'Place a test order with Stripe in test mode to check checkout and the receipt email.',
								'releasecart'
							) }
						</span>
					</li>
				) }
				<li>
					<a href="#/products">
						{ __( 'Publish your product', 'releasecart' ) }
					</a>
					<span>
						{ __(
							'Add its files and check its price, then publish it.',
							'releasecart'
						) }
					</span>
				</li>
				<li>
					<a href="#/settings/payments">
						{ __( 'Switch Stripe to live mode', 'releasecart' ) }
					</a>
					<span>
						{ __(
							'Do this when you are ready to take real payments.',
							'releasecart'
						) }
					</span>
				</li>
				{ links.guide && (
					<li>
						<a
							href={ links.guide }
							target="_blank"
							rel="noopener noreferrer"
						>
							{ __( 'Read the user guide', 'releasecart' ) }
						</a>
						<span>
							{ __(
								'Every screen and setting is explained there.',
								'releasecart'
							) }
						</span>
					</li>
				) }
			</ul>
			<div className="releasecart-setup__actions">
				<a className="button button-primary" href="#/">
					{ __( 'Go to the Dashboard', 'releasecart' ) }
				</a>
			</div>
		</>
	);
}
