/**
 * The Payments step: the guided Stripe panel for test mode.
 *
 * It reads only its props, as an extension step does: the footer comes from
 * the wizard.
 */

/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import StripeConnection from '../../settings/StripeConnection';

/**
 * The Payments step.
 *
 * @since 1.1.0
 *
 * @param {Object}   props            Component props.
 * @param {Function} props.complete   Marks the step done and moves on.
 * @param {Function} props.StepFooter The wizard's step actions.
 * @return {Element} The step body.
 */
export default function PaymentsStep( { complete, StepFooter } ) {
	const [ busy, setBusy ] = useState( false );

	return (
		<>
			<p className="releasecart-setup__lead">
				{ __(
					'Connect Stripe in test mode, so you can place test orders before you take real payments. ReleaseCart reads the account and sets up the webhook for you.',
					'releasecart'
				) }
			</p>
			<StripeConnection
				modes={ [ 'test' ] }
				headingLevel={ 3 }
				onBusyChange={ setBusy }
			/>
			<p className="releasecart-setup__note">
				{ __(
					'Your live keys go in the Payments settings when you are ready to take real payments.',
					'releasecart'
				) }{ ' ' }
				<a href="#/settings/payments">
					{ __( 'Open the Payments settings', 'releasecart' ) }
				</a>
			</p>
			{ /* Keys typed but not connected are not saved by Continue. */ }
			<StepFooter
				saveLabel={ __( 'Continue', 'releasecart' ) }
				onSave={ complete }
				disabled={ busy }
				confirmDirty
			/>
		</>
	);
}
