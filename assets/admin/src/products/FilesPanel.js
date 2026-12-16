/**
 * The Files tab: a product's downloadable files and their download limits.
 *
 * Adding, replacing and removing a file go to the file routes at once. Labels,
 * the order and the limits are saved with the product.
 */

/**
 * External dependencies
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Notice, TextControl } from '@wordpress/components';
// Multipart uploads use api-fetch, not the JSON client.
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { del, normalizeError } from '../api/client';
import EmptyState from '../components/EmptyState';
import { formatBytes } from '../utils/formatBytes';
import {
	DOWNLOAD_EXPIRY_DAYS,
	DOWNLOAD_LIMIT,
	uploadProblem,
	withDownloadSetting,
} from './productFiles';

/**
 * A key per row. Files stored before 1.2.0 can share an id.
 *
 * @since 1.2.0
 *
 * @param {Array<Object>} files The form's files.
 * @return {Array<string>} The keys, in the files' order.
 */
function rowKeys( files ) {
	const seen = {};
	return files.map( ( file ) => {
		seen[ file.id ] = ( seen[ file.id ] || 0 ) + 1;
		return `${ file.id }:${ seen[ file.id ] }`;
	} );
}

/**
 * The lines of an error notice.
 *
 * @since 1.2.0
 *
 * @param {{message: string, errors: (Object|Array|null)}} error The normalized error.
 * @return {Array<string>} The lines.
 */
function errorLines( error ) {
	if ( error.errors && typeof error.errors === 'object' ) {
		const lines = Object.values( error.errors ).flat().map( String );
		if ( lines.length > 0 ) {
			return lines;
		}
	}
	return [ error.message ];
}

/**
 * Render the Files tab.
 *
 * @since 1.2.0
 *
 * @param {Object}          props               Component props.
 * @param {(number|string)} props.productId     The product.
 * @param {Object}          props.form          The product form.
 * @param {Function}        props.setForm       The form state setter.
 * @param {Object}          props.uploads       The boot data's upload limit and extensions.
 * @param {Function}        props.onServerFiles Takes the list a file route answered with, and the product it was for.
 * @param {boolean}         props.busy          Whether a file request for this product runs.
 * @param {Function}        props.markBusy      Marks a product's file request as running or done.
 * @param {(Object|null)}   props.notice        This product's last refusal or announcement.
 * @param {Function}        props.setNotice     Sets a product's last refusal or announcement.
 * @param {boolean}         props.isHeld        Whether the product is being saved or read again.
 * @return {Element} The panel.
 */
export default function FilesPanel( {
	productId,
	form,
	setForm,
	uploads,
	onServerFiles,
	busy,
	markBusy,
	notice,
	setNotice,
	isHeld,
} ) {
	// The editor holds these, so they outlive a switch to another tab.
	const error = notice ? notice.error : null;
	const announcement = notice ? notice.announcement : '';
	const [ refocus, setRefocus ] = useState( false );
	const addArea = useRef( null );
	const addInput = useRef( null );
	const replaceInputs = useRef( {} );

	const files = form.files;
	const settings = form.settings || {};
	const keys = rowKeys( files );
	// A read during a request could put back the list from before it.
	const locked = busy || isHeld;

	// After a removal the row and its Remove button are gone, so focus Add file
	// once it is enabled again.
	useEffect( () => {
		if ( ! refocus || locked ) {
			return;
		}
		const button = addArea.current
			? addArea.current.querySelector( 'button' )
			: null;
		if ( button ) {
			button.focus();
		}
		setRefocus( false );
	}, [ refocus, locked ] );
	const restBase = `/releasecart/v1/products/${ productId }/files`;
	const accept = uploads.extensions.map( ( ext ) => `.${ ext }` ).join( ',' );

	/**
	 * Run one file request and merge its answer into the form.
	 *
	 * @param {Function} request Sends the request and resolves with its answer.
	 * @param {string}   done    What to announce when it succeeds.
	 * @return {Promise<boolean>} Whether it succeeded.
	 */
	const run = async ( request, done ) => {
		markBusy( productId, true );
		setNotice( productId, { error: null, announcement: '' } );
		try {
			const result = await request();
			// Every file route answers with the stored list.
			if ( result && Array.isArray( result.files ) ) {
				onServerFiles( result.files, productId );
			}
			setNotice( productId, { error: null, announcement: done } );
			return true;
		} catch ( caught ) {
			setNotice( productId, { error: caught, announcement: '' } );
			return false;
		} finally {
			markBusy( productId, false );
		}
	};

	/**
	 * Send a file to a file route as multipart.
	 *
	 * @param {string} path    The route.
	 * @param {File}   file    The chosen file.
	 * @param {Object} headers Extra headers.
	 * @return {Promise<Object>} The route's answer.
	 */
	const sendFile = async ( path, file, headers = {} ) => {
		const body = new FormData();
		body.append( 'file', file );
		try {
			return await apiFetch( { path, method: 'POST', headers, body } );
		} catch ( caught ) {
			throw normalizeError( caught );
		}
	};

	/**
	 * Take the file from a file input, check it, then send it.
	 *
	 * @param {Event}    event The input's change event.
	 * @param {Function} send  Sends the checked file.
	 * @param {string}   done  What to announce when it succeeds.
	 * @return {void}
	 */
	const choose = ( event, send, done ) => {
		const file =
			event.target.files && event.target.files[ 0 ]
				? event.target.files[ 0 ]
				: null;
		// Let the merchant choose the same file again.
		event.target.value = '';
		if ( ! file ) {
			return;
		}
		const problem = uploadProblem( file, uploads );
		if ( problem ) {
			setNotice( productId, {
				error: { message: problem, errors: null },
				announcement: '',
			} );
			return;
		}
		run( () => send( file ), done );
	};

	/**
	 * Move the file at one place up or down the list.
	 *
	 * @param {number} index The file's place.
	 * @param {number} step  -1 for up, 1 for down.
	 * @return {void}
	 */
	const move = ( index, step ) =>
		setForm( ( prev ) => {
			const next = prev.files.slice();
			const target = index + step;
			if ( target < 0 || target >= next.length ) {
				return prev;
			}
			[ next[ index ], next[ target ] ] = [
				next[ target ],
				next[ index ],
			];
			return { ...prev, files: next };
		} );

	/**
	 * Set the label of the file at one place.
	 *
	 * @param {number} index The file's place.
	 * @param {string} label The label.
	 * @return {void}
	 */
	const setLabel = ( index, label ) =>
		setForm( ( prev ) => {
			const next = prev.files.slice();
			next[ index ] = { ...next[ index ], label };
			return { ...prev, files: next };
		} );

	/**
	 * Set a download limit or expiry.
	 *
	 * @param {string} key   The settings key.
	 * @param {string} value The value as typed.
	 * @return {void}
	 */
	const setLimit = ( key, value ) =>
		setForm( ( prev ) => ( {
			...prev,
			settings: withDownloadSetting( prev.settings || {}, key, value ),
		} ) );

	/**
	 * Remove a file after confirming.
	 *
	 * @param {Object} file The file.
	 * @return {void}
	 */
	const confirmRemove = ( file ) => {
		// eslint-disable-next-line no-alert
		const confirmed = window.confirm(
			__(
				'Remove this file? Buyers can no longer download it.',
				'releasecart'
			)
		);
		if ( ! confirmed ) {
			return;
		}
		run(
			() => del( `/products/${ productId }/files/${ file.id }` ),
			__( 'File removed.', 'releasecart' )
		).then( setRefocus );
	};

	return (
		<div className="releasecart-panel releasecart-files">
			<div
				role="status"
				aria-live="polite"
				className="screen-reader-text"
			>
				{ announcement }
			</div>
			<p className="releasecart-files__intro">
				{ __(
					'Adding, replacing and removing a file takes effect at once. Save the product to keep the labels, the order and the limits.',
					'releasecart'
				) }
			</p>

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ errorLines( error ).map( ( line, index ) => (
						<p key={ index }>{ line }</p>
					) ) }
				</Notice>
			) }

			{ files.length === 0 && (
				<EmptyState
					className="releasecart-empty-state--panel"
					message={ __(
						'No files yet. Add one below to deliver it with each purchase.',
						'releasecart'
					) }
				/>
			) }

			{ files.map( ( file, index ) => {
				const rowKey = keys[ index ];
				return (
					<fieldset key={ rowKey } className="releasecart-file-row">
						<legend className="releasecart-file-row__name">
							{ file.name }
						</legend>
						{ file.size !== null && (
							<span className="releasecart-file-row__size">
								{ formatBytes( file.size ) }
							</span>
						) }
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Label', 'releasecart' ) }
							value={ file.label }
							placeholder={ file.name }
							onChange={ ( value ) => setLabel( index, value ) }
						/>
						<div className="releasecart-form-actions">
							<Button
								variant="secondary"
								disabled={ locked }
								__experimentalIsFocusable
								onClick={ () =>
									replaceInputs.current[ rowKey ].click()
								}
							>
								{ __( 'Replace file', 'releasecart' ) }
							</Button>
							<input
								type="file"
								hidden
								accept={ accept }
								aria-label={ __(
									'Replace file',
									'releasecart'
								) }
								disabled={ locked }
								ref={ ( node ) => {
									replaceInputs.current[ rowKey ] = node;
								} }
								onChange={ ( event ) =>
									choose(
										event,
										( chosen ) =>
											sendFile(
												`${ restBase }/${ file.id }`,
												chosen,
												{
													'X-HTTP-Method-Override':
														'PUT',
												}
											),
										__( 'File replaced.', 'releasecart' )
									)
								}
							/>
							<Button
								variant="tertiary"
								disabled={ index === 0 }
								__experimentalIsFocusable
								onClick={ () => move( index, -1 ) }
							>
								{ __( 'Move up', 'releasecart' ) }
							</Button>
							<Button
								variant="tertiary"
								disabled={ index === files.length - 1 }
								__experimentalIsFocusable
								onClick={ () => move( index, 1 ) }
							>
								{ __( 'Move down', 'releasecart' ) }
							</Button>
							<Button
								variant="secondary"
								isDestructive
								disabled={ locked }
								__experimentalIsFocusable
								onClick={ () => confirmRemove( file ) }
							>
								{ __( 'Remove', 'releasecart' ) }
							</Button>
						</div>
					</fieldset>
				);
			} ) }

			<div className="releasecart-files__add" ref={ addArea }>
				<Button
					variant="secondary"
					isBusy={ busy }
					disabled={ locked }
					__experimentalIsFocusable
					onClick={ () => addInput.current.click() }
				>
					{ __( 'Add file', 'releasecart' ) }
				</Button>
				<input
					type="file"
					hidden
					accept={ accept }
					aria-label={ __( 'Add file', 'releasecart' ) }
					disabled={ locked }
					ref={ addInput }
					onChange={ ( event ) =>
						choose(
							event,
							( chosen ) => sendFile( restBase, chosen ),
							__( 'File added.', 'releasecart' )
						)
					}
				/>
				{ uploads.maxSize > 0 && (
					<p className="releasecart-files__limit">
						{ sprintf(
							/* translators: %s: the upload limit, for example 64 MB. */
							__(
								'Maximum upload file size: %s.',
								'releasecart'
							),
							formatBytes( uploads.maxSize )
						) }
					</p>
				) }
			</div>

			<div className="releasecart-files__limits releasecart-form-stack">
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="number"
					min={ 1 }
					label={ __( 'Download limit', 'releasecart' ) }
					help={ __(
						'Downloads of each file per purchase. Leave blank for no limit.',
						'releasecart'
					) }
					value={ String( settings[ DOWNLOAD_LIMIT ] ?? '' ) }
					onChange={ ( value ) => setLimit( DOWNLOAD_LIMIT, value ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="number"
					min={ 1 }
					label={ __( 'Download expiry (days)', 'releasecart' ) }
					help={ __(
						'Days after the purchase. Leave blank to keep the files available.',
						'releasecart'
					) }
					value={ String( settings[ DOWNLOAD_EXPIRY_DAYS ] ?? '' ) }
					onChange={ ( value ) =>
						setLimit( DOWNLOAD_EXPIRY_DAYS, value )
					}
				/>
				<p className="releasecart-files__note">
					{ __(
						'A change to either limit also applies to orders already placed.',
						'releasecart'
					) }
				</p>
			</div>
		</div>
	);
}
