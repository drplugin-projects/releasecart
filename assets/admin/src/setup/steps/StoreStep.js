/**
 * The Store step: the currency and the email sender.
 */

/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import SettingsFieldList, { useSettingsStep } from '../SettingsFieldList';

/**
 * The settings fields this step shows.
 *
 * @type {Array<string>}
 */
const FIELDS = [ 'currency', 'email_from_name', 'email_from_address' ];

/**
 * The Store step.
 *
 * @param {Object}   props            Component props.
 * @param {Object}   props.boot       The normalized boot object.
 * @param {Function} props.complete   Marks the step done and moves on.
 * @param {Function} props.StepFooter The wizard's step actions.
 * @return {Element} The step body.
 */
export default function StoreStep( { boot, complete, StepFooter } ) {
	const form = useSettingsStep( FIELDS, boot );

	return (
		<>
			<p className="releasecart-setup__lead">
				{ __(
					'Pick the currency your prices are in, and the name and address your store emails come from.',
					'releasecart'
				) }
			</p>
			<SettingsFieldList form={ form } boot={ boot } />
			<StepFooter
				onSave={ async () => {
					await form.save();
					await complete();
				} }
			/>
		</>
	);
}
