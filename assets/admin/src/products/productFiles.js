/**
 * Product file helpers shared by the Files tab and the product editor.
 */

/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatBytes } from '../utils/formatBytes';

/**
 * The product settings key of the download limit.
 *
 * @since 1.2.0
 *
 * @type {string}
 */
export const DOWNLOAD_LIMIT = 'download_limit';

/**
 * The product settings key of the download expiry, in days.
 *
 * @since 1.2.0
 *
 * @type {string}
 */
export const DOWNLOAD_EXPIRY_DAYS = 'download_expiry_days';

/**
 * Read one file entry in the shape the form holds.
 *
 * The key order is fixed, since the editor compares forms as JSON.
 *
 * @since 1.2.0
 *
 * @param {Object} raw A file entry from the server.
 * @return {{id: string, provider: string, key: string, label: string, name: string, size: (number|null)}} The entry.
 */
export function fileEntry( raw ) {
	const key = typeof raw.key === 'string' ? raw.key : '';
	const size = Number( raw.size );

	return {
		id: typeof raw.id === 'string' ? raw.id : '',
		provider: typeof raw.provider === 'string' ? raw.provider : '',
		key,
		label: typeof raw.label === 'string' ? raw.label : '',
		name:
			typeof raw.name === 'string' && raw.name !== ''
				? raw.name
				: key.split( /[\\/]/ ).pop(),
		size:
			raw.size === null ||
			raw.size === undefined ||
			! Number.isFinite( size )
				? null
				: size,
	};
}

/**
 * Read a list of file entries, skipping anything that is not one.
 *
 * @since 1.2.0
 *
 * @param {*} list The server's `files` value.
 * @return {Array<Object>} The entries.
 */
export function fileEntries( list ) {
	return Array.isArray( list )
		? list
				.filter( ( item ) => item && typeof item === 'object' )
				.map( fileEntry )
		: [];
}

/**
 * The files part of a product save: each entry's id, pointer and label, in order.
 *
 * @since 1.2.0
 *
 * @param {Array<Object>} files The form's files.
 * @return {Array<Object>} The request entries.
 */
export function filesBody( files ) {
	return files.map( ( file ) => ( {
		id: file.id,
		provider: file.provider,
		key: file.key,
		label: file.label,
	} ) );
}

/**
 * Merge a file route's list into the form's files.
 *
 * Entries match by id, one to one, since files stored before 1.2.0 can share an
 * id. A matched entry keeps its place and label from the form and takes the rest
 * from the server. A form entry the server no longer has is dropped, and a server
 * entry the form lacks is added at the end.
 *
 * @since 1.2.0
 *
 * @param {Array<Object>} current The form's files.
 * @param {Array<Object>} server  The files the route answered with.
 * @return {Array<Object>} The merged files.
 */
export function mergeServerFiles( current, server ) {
	const entries = fileEntries( server );
	const taken = entries.map( () => false );
	const merged = [];

	current.forEach( ( file ) => {
		const index = entries.findIndex(
			( entry, position ) => ! taken[ position ] && entry.id === file.id
		);
		if ( index === -1 ) {
			return;
		}
		taken[ index ] = true;
		merged.push( { ...entries[ index ], label: file.label } );
	} );

	entries.forEach( ( entry, position ) => {
		if ( ! taken[ position ] ) {
			merged.push( entry );
		}
	} );

	return merged;
}

/**
 * Why a chosen file cannot be sent, or null when it can.
 *
 * The server makes the same checks. These save sending a file it would refuse.
 *
 * @since 1.2.0
 *
 * @param {{name: string, size: number}}                 file    The chosen file.
 * @param {{maxSize: number, extensions: Array<string>}} uploads The boot data's upload limits.
 * @return {(string|null)} The message, or null.
 */
export function uploadProblem( file, uploads ) {
	if ( uploads.maxSize > 0 && file.size > uploads.maxSize ) {
		return sprintf(
			/* translators: %s: the upload limit, for example 64 MB. */
			__(
				'The file is larger than this site accepts (%s). Ask your host to raise the upload limit.',
				'releasecart'
			),
			formatBytes( uploads.maxSize )
		);
	}

	if ( uploads.extensions.length > 0 ) {
		const dot = file.name.lastIndexOf( '.' );
		const ext = dot === -1 ? '' : file.name.slice( dot + 1 ).toLowerCase();

		if ( ! uploads.extensions.includes( ext ) ) {
			return __(
				'This type of file cannot be added to a product.',
				'releasecart'
			);
		}
	}

	return null;
}

/**
 * Set a download limit or expiry in the product settings.
 *
 * Blank drops the key. A whole number is stored as a number. Anything else is
 * kept as typed, so the save shows the server's message for it.
 *
 * @since 1.2.0
 *
 * @param {Object} settings The product settings.
 * @param {string} key      `download_limit` or `download_expiry_days`.
 * @param {string} value    The value as typed.
 * @return {Object} The new settings.
 */
export function withDownloadSetting( settings, key, value ) {
	const next = { ...settings };
	const typed = String( value ).trim();

	if ( typed === '' ) {
		delete next[ key ];
	} else if ( /^\d+$/.test( typed ) ) {
		next[ key ] = Number( typed );
	} else {
		next[ key ] = typed;
	}

	return next;
}
