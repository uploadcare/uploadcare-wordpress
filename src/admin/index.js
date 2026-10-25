import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import App from './app';
import './index.scss';

domReady( () => {
	const el = document.getElementById( 'uploadcare-settings-root' );
	if ( el ) {
		createRoot( el ).render( <App /> );
	}
} );
