/**
 * The setup checklist card on ReleaseCart's Dashboard.
 *
 * Shows while setup is open and a task is left. Dismiss closes setup for the
 * site. Plain markup, as the Dashboard loads no `@wordpress/components`.
 */

/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';

/**
 * Internal dependencies
 */
import { removeSubmenuEntry } from '../app/menuSync';
import { SETUP_KEY, updateSetup, useSetupState } from './api';

/**
 * The link a task's action points at.
 *
 * @param {Object} action The task action: `{ path }` or `{ url }`.
 * @return {string} The href.
 */
function actionHref( action ) {
	if ( ! action || typeof action !== 'object' ) {
		return '#/setup';
	}

	return action.path || action.url || '#/setup';
}

/**
 * The setup checklist card.
 *
 * @param {Object}   props             Component props.
 * @param {Object}   props.boot        The normalized boot object.
 * @param {Function} [props.onDismiss] Called after Dismiss, to place focus.
 * @return {Element|null} The card, or null when it must not show.
 */
export default function SetupChecklistCard( {
	boot,
	onDismiss: afterDismiss,
} ) {
	const queryClient = useQueryClient();
	const { allowed, open, data, loading } = useSetupState( boot );
	const [ dismissed, setDismissed ] = useState( false );

	// A read that found every task done closed setup on the server.
	const closedByRead = Boolean( data && ! data.open );
	useEffect( () => {
		if ( closedByRead ) {
			removeSubmenuEntry( '#/setup' );
		}
	}, [ closedByRead ] );

	const tasks = data && Array.isArray( data.tasks ) ? data.tasks : [];
	const doneCount = tasks.filter( ( task ) => task.done ).length;

	// Hold the card's place on the first read, so the Dashboard does not jump.
	if ( allowed && open && loading ) {
		return (
			<div className="releasecart-admin-card releasecart-setup-checklist">
				<div
					className="releasecart-skeleton releasecart-skeleton--text"
					role="status"
				>
					<span className="screen-reader-text">
						{ __( 'Loading the setup tasks', 'releasecart' ) }
					</span>
					<div className="releasecart-skeleton__line" />
					<div className="releasecart-skeleton__line" />
					<div className="releasecart-skeleton__line releasecart-skeleton__line--short" />
				</div>
			</div>
		);
	}

	if (
		! allowed ||
		! open ||
		dismissed ||
		tasks.length === 0 ||
		doneCount === tasks.length
	) {
		return null;
	}

	/**
	 * Close setup for this site and hide the card.
	 *
	 * @return {void}
	 */
	const onDismiss = () => {
		setDismissed( true );
		removeSubmenuEntry( '#/setup' );
		queryClient.setQueryData( SETUP_KEY, {
			...data,
			dismissed: true,
			open: false,
		} );
		// A failed write only means the card returns on the next load.
		updateSetup( queryClient, { dismissed: true } ).catch( () => {} );

		if ( afterDismiss ) {
			afterDismiss();
		}
	};

	return (
		<section
			className="releasecart-admin-card releasecart-setup-checklist"
			aria-labelledby="releasecart-setup-checklist-title"
		>
			<div className="releasecart-setup-checklist__head">
				<h2 id="releasecart-setup-checklist-title">
					{ __( 'Finish setting up your store', 'releasecart' ) }
				</h2>
				<p className="releasecart-setup-checklist__count">
					{ sprintf(
						/* translators: 1: tasks done, 2: all tasks. */
						__( '%1$d of %2$d done', 'releasecart' ),
						doneCount,
						tasks.length
					) }
				</p>
			</div>
			<ul className="releasecart-setup-checklist__tasks">
				{ tasks.map( ( task ) => (
					<li
						key={ task.id }
						className={
							task.done
								? 'releasecart-setup-checklist__task is-done'
								: 'releasecart-setup-checklist__task'
						}
					>
						<span
							className="releasecart-setup-checklist__marker"
							aria-hidden="true"
						/>
						{ task.done ? (
							<>
								<span>{ task.title }</span>
								<span className="screen-reader-text">
									{ __( '(done)', 'releasecart' ) }
								</span>
							</>
						) : (
							<a href={ actionHref( task.action ) }>
								{ task.title }
							</a>
						) }
					</li>
				) ) }
			</ul>
			<div className="releasecart-setup-checklist__actions">
				<a className="button button-primary" href="#/setup">
					{ __( 'Continue setup', 'releasecart' ) }
				</a>
				<button
					type="button"
					className="button-link releasecart-setup-checklist__dismiss"
					onClick={ onDismiss }
				>
					{ __( 'Dismiss', 'releasecart' ) }
				</button>
			</div>
		</section>
	);
}
