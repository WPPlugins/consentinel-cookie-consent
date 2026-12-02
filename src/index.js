import { createRoot } from '@wordpress/element';
import { UIProvider } from './ui';
import App from './app/App';
import AppErrorBoundary from './app/ErrorBoundary';
import { boot } from './app/utils';
import './app/app.css';

const root = document.getElementById( 'consentinel-app' );

if ( root ) {
	// The boundary sits outside the kit provider too: If either throws while
	// rendering, the operator still gets the warnings and the downloads.
	createRoot( root ).render(
		<AppErrorBoundary boot={ boot }>
			<UIProvider>
				<App />
			</UIProvider>
		</AppErrorBoundary>
	);
}
