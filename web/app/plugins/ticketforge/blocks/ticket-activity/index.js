/**
 * Editor registration (the front end is rendered by render.php).
 */
import { registerBlockType } from '@wordpress/blocks';
import { placeholderEdit } from '../shared/placeholder-edit';
import metadata from './block.json';
import './style.scss';

registerBlockType( metadata.name, {
	edit: placeholderEdit( metadata ),
	save: () => null,
} );
