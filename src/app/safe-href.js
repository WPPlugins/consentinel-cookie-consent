/**
 * A link or form target built from server data, admitted only when it points
 * at an http(s) page. Every such URL today is composed in PHP (admin_url(),
 * wp_nonce_url(), the Cloud base URL), so this never changes what renders; it
 * stops a future payload carrying `javascript:`, `data:` or `vbscript:` from
 * becoming something an admin can click.
 *
 * Relative URLs are kept: They resolve against this wp-admin page, which is
 * http(s). The URL parser strips tabs, newlines and leading spaces the same
 * way the browser does, so "java\tscript:" is caught as `javascript:`.
 *
 * Imports nothing, so AppErrorBoundary can use it when the rest of the app
 * has failed.
 *
 * @param {unknown} url Candidate URL from the server.
 * @return {string} The URL as given, or '' when it is not safe to use.
 */
export function safeHref( url ) {
	if ( 'string' !== typeof url || '' === url ) {
		return '';
	}
	try {
		const { protocol } = new URL( url, window.location.href );
		return 'https:' === protocol || 'http:' === protocol ? url : '';
	} catch {
		return '';
	}
}
