import apiFetch from '@wordpress/api-fetch';

const NS = '/uploadcare/v1';
export const api = {
	get: ( path ) => apiFetch( { path: NS + path } ),
	post: ( path, data = {} ) =>
		apiFetch( { path: NS + path, method: 'POST', data } ),
	del: ( path ) => apiFetch( { path: NS + path, method: 'DELETE' } ),
};
