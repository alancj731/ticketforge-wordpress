/**
 * Editor UI shared by all Ticketforge blocks.
 *
 * The blocks are dynamic: PHP (render.php) produces their HTML on every page view, so the
 * editor only needs a placeholder plus settings. `save` returns null for the same reason:
 * nothing is stored in the post content except the block comment and its attributes.
 */
import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, Placeholder, TextControl } from '@wordpress/components';

/**
 * Build an `edit` component for a block.
 *
 * @param {Object} metadata Parsed block.json.
 * @return {(props: Object) => Element} The edit component.
 */
export function placeholderEdit( metadata ) {
	const hasProject = Boolean( metadata.attributes?.project );

	return function Edit( { attributes, setAttributes } ) {
		const blockProps = useBlockProps();

		return (
			<>
				{ hasProject && (
					<InspectorControls>
						<PanelBody title={ __( 'Settings', 'ticketforge' ) }>
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Project key', 'ticketforge' ) }
								help={ __(
									'For example WEB. Leave empty to use the project of the page being viewed.',
									'ticketforge'
								) }
								value={ attributes.project }
								onChange={ ( project ) =>
									setAttributes( {
										project: project.toUpperCase(),
									} )
								}
							/>
						</PanelBody>
					</InspectorControls>
				) }
				<div { ...blockProps }>
					<Placeholder
						icon={ metadata.icon }
						label={ metadata.title }
						instructions={ metadata.description }
					/>
				</div>
			</>
		);
	};
}
