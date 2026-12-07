/**
 * Settings fields inside a setup step.
 *
 * A step names its field ids. The fields come from GET /settings and render
 * through the Settings screen's controls, so the help text and the server
 * validation are the same.
 */

/**
 * External dependencies
 */
import {
	useContext,
	useMemo,
	useState,
	useSyncExternalStore,
} from '@wordpress/element';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Notice } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { get, put } from '../api/client';
import { useUnsavedChanges } from '../app/dirtyState';
import { SkeletonForm } from '../components/Skeleton';
import { firstReadPending } from '../utils/listState';
import { FieldRendererContext } from '../settings/fieldRenderers';
import FieldControl from '../settings/FieldControl';
import { buildPutValues, toMessages } from '../screens/settings/values';

/**
 * The Settings screen's query key, so both share one cache entry.
 *
 * @type {Array<string>}
 */
const SETTINGS_KEY = [ 'settings' ];

/**
 * Staged edits and the save for a step's settings fields.
 *
 * @param {Array<string>} fieldIds The field ids, in display order.
 * @param {Object}        boot     The normalized boot object.
 * @return {Object} The form state: query, fields, values, staged, stage, restore, errors, save.
 */
export function useSettingsStep( fieldIds, boot ) {
	const queryClient = useQueryClient();
	const query = useQuery( {
		queryKey: SETTINGS_KEY,
		queryFn: () => get( '/settings' ),
	} );
	const [ staged, setStaged ] = useState( {} );
	const [ errors, setErrors ] = useState( null );

	const data = query.data;
	const fieldsById = useMemo( () => {
		const map = {};
		( data && Array.isArray( data.fields ) ? data.fields : [] ).forEach(
			( field ) => {
				map[ field.id ] = field;
			}
		);
		return map;
	}, [ data ] );

	// A field an extension removed from the schema is skipped.
	const fields = fieldIds.map( ( id ) => fieldsById[ id ] ).filter( Boolean );
	const pending = buildPutValues( staged, fieldsById );
	const hasPending = Object.keys( pending ).length > 0;

	useUnsavedChanges( hasPending );

	/**
	 * Save the changed fields. Nothing is sent when nothing changed.
	 *
	 * @return {Promise<void>} Resolves when saved. Rejects with the server error.
	 */
	const save = async () => {
		setErrors( null );
		if ( ! hasPending ) {
			return;
		}

		let fresh;
		try {
			fresh = await put( '/settings', { values: pending } );
		} catch ( error ) {
			setErrors( toMessages( error ) );
			throw error;
		}

		queryClient.setQueryData( SETTINGS_KEY, fresh );
		setStaged( {} );

		if ( 'currency' in pending ) {
			// Other screens format amounts with the boot currency. The product
			// step and the editor open next without a reload.
			if ( boot && boot.settings && fresh && fresh.values ) {
				boot.settings.currency = fresh.values.currency;
			}
			queryClient.invalidateQueries( { queryKey: [ 'reports' ] } );
			queryClient.invalidateQueries( { queryKey: [ 'dashboard' ] } );
		}
	};

	return {
		query,
		fields,
		values: data && data.values ? data.values : {},
		staged,
		/**
		 * Stage a value for a field.
		 *
		 * @param {string} id    The field id.
		 * @param {*}      value The value.
		 * @return {void}
		 */
		stage: ( id, value ) =>
			setStaged( ( prev ) => ( { ...prev, [ id ]: value } ) ),
		/**
		 * Undo a staged secret clear.
		 *
		 * @param {string} id The field id.
		 * @return {void}
		 */
		restore: ( id ) =>
			setStaged( ( prev ) => {
				const next = { ...prev };
				delete next[ id ];
				return next;
			} ),
		errors,
		save,
	};
}

/**
 * Render a step's settings fields, with the load state and the save errors.
 *
 * @param {Object} props      Component props.
 * @param {Object} props.form The state from useSettingsStep().
 * @param {Object} props.boot The normalized boot object.
 * @return {Element} The fields.
 */
export default function SettingsFieldList( { form, boot } ) {
	const registry = useContext( FieldRendererContext );
	const renderers = useSyncExternalStore(
		registry.subscribe,
		registry.getSnapshot
	);
	const catalog =
		boot && boot.catalog
			? boot.catalog
			: { countries: [], currencies: [], pages: [] };
	const upsell =
		boot && boot.upsell
			? boot.upsell
			: { url: '', intro: '', features: [], linkLabel: '' };

	return (
		<div className="releasecart-setup__fields">
			{ firstReadPending( form.query ) && <SkeletonForm fields={ 3 } /> }
			{ form.query.isError && (
				<Notice status="error" isDismissible={ false }>
					{ form.query.error.message }
				</Notice>
			) }
			{ form.errors && (
				<Notice status="error" isDismissible={ false }>
					<ul>
						{ form.errors.map( ( message ) => (
							<li key={ message }>{ message }</li>
						) ) }
					</ul>
				</Notice>
			) }
			{ form.fields.map( ( field ) => (
				<FieldControl
					key={ field.id }
					field={ field }
					currentValue={
						field.id in form.staged
							? form.staged[ field.id ]
							: form.values[ field.id ]
					}
					stagedValue={
						field.id in form.staged
							? form.staged[ field.id ]
							: undefined
					}
					served={ form.values[ field.id ] }
					onChange={ form.stage }
					onRestoreSecret={ form.restore }
					renderer={ renderers[ field.type ] }
					catalog={ catalog }
					upsell={ upsell }
				/>
			) ) }
		</div>
	);
}
