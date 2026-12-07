/**
 * React Query client factory.
 *
 * Keeps query defaults in one place. Data stays fresh for 30 seconds, and writes
 * invalidate their affected queries.
 */

/**
 * External dependencies
 */
import { QueryClient } from '@tanstack/react-query';

/**
 * A client whose invalidation also restarts a first read that is still running.
 *
 * TanStack Query restarts a running read only when the query already has data,
 * and otherwise joins it, so a read that started before a write could answer
 * without the write. A quiet cancel hands that read's waiters the new read.
 *
 * @since 1.1.0
 */
class AdminQueryClient extends QueryClient {
	/**
	 * Mark matching queries stale and read the active ones again.
	 *
	 * @since 1.1.0
	 *
	 * @param {Object} [filters] Query filters.
	 * @param {Object} [options] Refetch options.
	 * @return {Promise<void>} Resolves once the reads are done.
	 */
	invalidateQueries( filters = {}, options = {} ) {
		const type = filters.refetchType ?? filters.type ?? 'active';

		if ( 'none' !== type ) {
			// Only reads the refetch below starts again, as refetchQueries() picks them.
			this.getQueryCache()
				.findAll( { ...filters, type } )
				.filter(
					( query ) =>
						undefined === query.state.data &&
						'fetching' === query.state.fetchStatus &&
						! query.isDisabled() &&
						! query.isStatic()
				)
				.forEach( ( query ) => query.cancel( { silent: true } ) );
		}

		return super.invalidateQueries( filters, options );
	}
}

/**
 * Create a QueryClient with the app-wide defaults.
 *
 * @since 1.0.0
 * @since 1.1.0 Invalidation restarts a first read that is still running.
 *
 * @return {QueryClient} A configured React Query client.
 */
export function createQueryClient() {
	return new AdminQueryClient( {
		defaultOptions: {
			queries: {
				refetchOnWindowFocus: false,
				retry: 1,
				staleTime: 30000,
			},
		},
	} );
}
