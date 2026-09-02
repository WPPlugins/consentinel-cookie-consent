<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gutenberg block registration. Each block is dynamic (server-rendered)
 * so its output mirrors the shortcode it shadows — no duplicated markup
 * to drift out of sync.
 */
class Blocks {

	public function hooks(): void {
		add_action( 'init', [ $this, 'register' ] );
		add_action( 'enqueue_block_editor_assets', [ $this, 'editor_assets' ] );
		add_filter( 'block_categories_all', [ $this, 'category' ] );
	}

	/**
	 * Add the Consentinel block category.
	 *
	 * APPENDED, never prepended. This was `array_unshift()`, which put this
	 * plugin's category above core's Text/Media/Design groups in the block
	 * inserter for every user on the site — a plugin reordering a shared core
	 * UI to favour itself, which is the "do not hijack the admin" family even
	 * though nothing breaks. Three consent buttons do not outrank Paragraph.
	 *
	 * Nothing depends on the position. The three blocks bind to this group by
	 * SLUG — `category: 'consentinel'` in assets/js/blocks.js, which is where
	 * the editor-side registration lives — so the group renders identically
	 * wherever it sits in the returned array. Changing the SLUG would orphan
	 * all three into an uncategorized bucket; changing the ORDER does nothing.
	 *
	 * @param array $categories Categories registered so far.
	 * @return array
	 */
	public function category( $categories ) {
		$categories   = is_array( $categories ) ? $categories : [];
		$categories[] = [
			'slug'  => 'consentinel',
			'title' => __( 'Consentinel', 'consentinel-cookie-consent' ),
			'icon'  => null,
		];
		return $categories;
	}

	public function register(): void {
		$supports = [
			'html'                 => false,
			'anchor'               => true,
			'align'                => [ 'left', 'center', 'right' ],
			'color'                => [
				'background' => true,
				'text'       => true,
				'link'       => false,
			],
			'typography'           => [
				'fontSize'   => true,
				'lineHeight' => true,
			],
			'spacing'              => [
				'padding' => true,
				'margin'  => true,
			],
			'__experimentalBorder' => [
				'color'  => true,
				'radius' => true,
				'style'  => true,
				'width'  => true,
			],
		];

		register_block_type(
			'consentinel/preferences',
			[
				'render_callback' => [ $this, 'render_preferences' ],
				'supports'        => $supports,
			]
		);

		register_block_type(
			'consentinel/do-not-sell',
			[
				'render_callback' => [ $this, 'render_dns' ],
				'supports'        => $supports,
			]
		);

		register_block_type(
			'consentinel/withdraw',
			[
				'attributes'      => [
					'label' => [
						'type'    => 'string',
						'default' => 'Withdraw consent',
					],
				],
				'render_callback' => [ $this, 'render_withdraw' ],
				'supports'        => $supports,
			]
		);
	}

	/**
	 * Render a button with WP's block-wrapper attributes merged in so the
	 * standard color / typography / spacing / border controls in the block
	 * sidebar flow through to the button element directly.
	 */
	protected function button( string $action, string $label ): string {
		$wrapper = get_block_wrapper_attributes( [ 'class' => 'cg-btn' ] );
		return sprintf(
			'<button type="button" %s data-cg-action="%s">%s</button>',
			$wrapper,
			esc_attr( $action ),
			esc_html( $label )
		);
	}

	public function render_preferences(): string {
		return $this->button( 'reopen', __( 'Cookie preferences', 'consentinel-cookie-consent' ) );
	}

	public function render_dns(): string {
		// Shares ONE predicate with the shortcode and the Elementor widget, so
		// the three cannot drift. It no longer suppresses by region: geolocated
		// suppression was removed in 0.2.74 because a full-page cache serves one
		// copy to every visitor, so an EEA-first cache fill stripped the CCPA
		// control from Californian visitors — with no client-side recovery, since
		// banner.js only re-labels an existing [data-cg-action="dns"] node and
		// never creates one.
		if ( ! Consent::show_do_not_sell() ) {
			return '';
		}
		$label = (string) Settings::get( 'do_not_sell_text' );
		return $this->button( 'dns', $label );
	}

	public function render_withdraw( array $attrs ): string {
		$label = ! empty( $attrs['label'] )
			? sanitize_text_field( $attrs['label'] )
			: __( 'Withdraw consent', 'consentinel-cookie-consent' );
		return $this->button( 'withdraw', $label );
	}

	public function editor_assets(): void {
		wp_enqueue_script(
			'consentinel-blocks',
			CONSENTINEL_URL . 'assets/js/blocks.js',
			[ 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ],
			CONSENTINEL_VERSION,
			true
		);
		// Without this, the 15 wp.i18n __() calls in blocks.js can never
		// receive a translation — the JS strings render in English on every
		// locale regardless of what translate.wordpress.org produces. PHP
		// translations load automatically on wp.org-hosted plugins; script
		// translations only load for handles that opt in here.
		wp_set_script_translations( 'consentinel-blocks', 'consentinel-cookie-consent' );
		// Editor-only style: in the editor the front-end CSS isn't loaded by
		// the same enqueue path, so the buttons render unstyled. Reuse the
		// front-end stylesheet so previews match the live output.
		wp_enqueue_style(
			'consentinel-blocks-preview',
			CONSENTINEL_URL . 'assets/css/banner.css',
			[],
			CONSENTINEL_VERSION
		);
	}
}
