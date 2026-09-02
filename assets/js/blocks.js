/* global wp */
(function (blocks, element, blockEditor, components, i18n, serverSideRender) {
	'use strict';

	var el = element.createElement;
	var Fragment = element.Fragment;
	var __ = i18n.__;
	var ServerSideRender = serverSideRender.default || serverSideRender;
	var InspectorControls = blockEditor.InspectorControls;
	var PanelBody = components.PanelBody;
	var TextControl = components.TextControl;

	function noopSave() { return null; }

	blocks.registerBlockType('consentinel/preferences', {
		apiVersion: 3,
		title: __('Cookie Preferences Link', 'consentinel-cookie-consent'),
		description: __(
			'Re-opens the cookie preferences modal so visitors can change their saved choices. GDPR Art. 7(3): withdrawing consent must be as easy as giving it.',
			'consentinel-cookie-consent'
		),
		category: 'consentinel',
		icon: 'admin-generic',
		keywords: [
			__('consent', 'consentinel-cookie-consent'),
			__('cookies', 'consentinel-cookie-consent'),
			__('preferences', 'consentinel-cookie-consent'),
		],
		supports: {
			html: false,
			anchor: true,
			align: ['left', 'center', 'right'],
			color: { background: true, text: true, link: false },
			typography: { fontSize: true, lineHeight: true },
			spacing: { padding: true, margin: true },
			__experimentalBorder: { color: true, radius: true, style: true, width: true },
		},
		edit: function () {
			return el(ServerSideRender, { block: 'consentinel/preferences' });
		},
		save: noopSave,
	});

	blocks.registerBlockType('consentinel/do-not-sell', {
		apiVersion: 3,
		title: __('Do Not Sell or Share Link', 'consentinel-cookie-consent'),
		description: __(
			'CCPA / CPRA "Do Not Sell or Share My Personal Information" link. Required in the site footer for California-facing sites. Renders for every visitor.',
			'consentinel-cookie-consent'
		),
		category: 'consentinel',
		icon: 'shield',
		keywords: [
			__('ccpa', 'consentinel-cookie-consent'),
			__('cpra', 'consentinel-cookie-consent'),
			__('california', 'consentinel-cookie-consent'),
			__('do not sell', 'consentinel-cookie-consent'),
		],
		supports: {
			html: false,
			anchor: true,
			align: ['left', 'center', 'right'],
			color: { background: true, text: true, link: false },
			typography: { fontSize: true, lineHeight: true },
			spacing: { padding: true, margin: true },
			__experimentalBorder: { color: true, radius: true, style: true, width: true },
		},
		edit: function () {
			return el(ServerSideRender, { block: 'consentinel/do-not-sell' });
		},
		save: noopSave,
	});

	blocks.registerBlockType('consentinel/withdraw', {
		apiVersion: 3,
		title: __('Withdraw Cookie Consent', 'consentinel-cookie-consent'),
		description: __(
			'One-click withdrawal of all non-essential cookie consent. Optional convenience link for privacy-conscious visitors.',
			'consentinel-cookie-consent'
		),
		category: 'consentinel',
		icon: 'dismiss',
		keywords: [
			__('withdraw', 'consentinel-cookie-consent'),
			__('revoke', 'consentinel-cookie-consent'),
			__('opt out', 'consentinel-cookie-consent'),
		],
		supports: {
			html: false,
			anchor: true,
			align: ['left', 'center', 'right'],
			color: { background: true, text: true, link: false },
			typography: { fontSize: true, lineHeight: true },
			spacing: { padding: true, margin: true },
			__experimentalBorder: { color: true, radius: true, style: true, width: true },
		},
		attributes: {
			label: { type: 'string', default: 'Withdraw consent' },
		},
		edit: function (props) {
			return el(
				Fragment,
				{},
				el(
					InspectorControls,
					{},
					el(
						PanelBody,
						{ title: __('Settings', 'consentinel-cookie-consent'), initialOpen: true },
						el(TextControl, {
							label: __('Button label', 'consentinel-cookie-consent'),
							value: props.attributes.label,
							onChange: function (val) { props.setAttributes({ label: val }); },
						})
					)
				),
				el(ServerSideRender, {
					block: 'consentinel/withdraw',
					attributes: props.attributes,
				})
			);
		},
		save: noopSave,
	});
})(
	window.wp.blocks,
	window.wp.element,
	window.wp.blockEditor,
	window.wp.components,
	window.wp.i18n,
	window.wp.serverSideRender
);
