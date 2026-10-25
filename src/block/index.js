import { registerBlockType } from '@wordpress/blocks';
import metadata from './block.json';
import Edit from './edit';
import { LogoMark } from '../shared/logo';
import './editor.scss';

registerBlockType( metadata.name, {
	icon: <LogoMark size={ 24 } />,
	edit: Edit,
	save: () => null,
} );
