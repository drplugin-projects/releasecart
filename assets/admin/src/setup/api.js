/**
 * Reads and writes the setup state over REST, shared by the wizard and the card.
 */

/**
 * External dependencies
 */
import { useQuery, useQueryClient } from '@tanstack/react-query';

/**
 * Internal dependencies
 */
import { get, post } from '../api/client';
import { firstReadPending } from '../utils/listState';

/**
 * The query key of the GET /setup payload.
 *
 * @type {Array<string>}
 */
export const SETUP_KEY = [ 'setup' ];

/**
 * Where the Product step keeps the draft it created, for the page load.
 *
 * @since 1.1.0
 *
 * @type {Array<string>}
 */
export const SETUP_PRODUCT_KEY = [ 'setup-product' ];

/**
 * Read the setup state, the checklist and the store pages.
 *
 * Read again on every mount: the tasks are done on other screens, which do not
 * touch this cache.
 *
 * @param {boolean} [enabled] Whether to fetch.
 * @return {Object} The query result.
 */
export function useSetupQuery( enabled = true ) {
	return useQuery( {
		queryKey: SETUP_KEY,
		queryFn: () => get( '/setup' ),
		enabled,
		refetchOnMount: 'always',
	} );
}

/**
 * Post a step, a status or the dismissal, and keep the answer in the cache.
 *
 * @param {Object} queryClient The query client.
 * @param {Object} body        One or more of `step`, `status` and `dismissed`.
 * @return {Promise<Object>} The fresh setup payload.
 */
export async function updateSetup( queryClient, body ) {
	const fresh = await post( '/setup', body );
	queryClient.setQueryData( SETUP_KEY, fresh );

	// Done and a restart end the run, so the next one offers the product form.
	if ( 'completed' === body.status || 'pending' === body.status ) {
		queryClient.removeQueries( { queryKey: SETUP_PRODUCT_KEY } );
	}

	return fresh;
}

/**
 * Whether setup is open for this user, live once the payload is read.
 *
 * Reads GET /setup only for a settings manager while setup is open, so a closed
 * store pays no request on the Dashboard.
 *
 * @param {Object} boot The normalized boot object.
 * @return {{allowed: boolean, open: boolean, data: (Object|undefined), loading: boolean}} The state.
 */
export function useSetupState( boot ) {
	const queryClient = useQueryClient();
	const caps = ( boot && boot.caps ) || {};
	const allowed = Boolean( caps.manage_releasecart_settings );
	const bootOpen = Boolean( boot && boot.setup && boot.setup.open );

	// A restart or a dismissal in this page load wins over the boot value.
	const cached = queryClient.getQueryData( SETUP_KEY );
	const query = useSetupQuery(
		allowed && ( cached ? Boolean( cached.open ) : bootOpen )
	);
	const data = query.data;

	return {
		allowed,
		open: data ? Boolean( data.open ) : bootOpen,
		data,
		loading: firstReadPending( query ),
	};
}
