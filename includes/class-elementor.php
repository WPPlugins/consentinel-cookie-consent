<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Elementor integration. Registers three widgets that wrap the same
 * shortcode methods used by [consentinel_*]. Hooks only fire if
 * Elementor is loaded — safe to instantiate unconditionally.
 */
class Elementor_Integration {

	public function hooks(): void {
		add_action( 'elementor/elements/categories_registered', [ $this, 'register_category' ] );
		add_action( 'elementor/widgets/register', [ $this, 'register_widgets' ] );
	}

	public function register_category( $elements_manager ): void {
		$elements_manager->add_category(
			'consentinel',
			[
				'title' => __( 'Consentinel', 'consentinel-cookie-consent' ),
				'icon'  => 'eicon-lock-user',
			]
		);
	}

	public function register_widgets( $widgets_manager ): void {
		// Loaded here (not at file scope) because the widget classes
		// extend \Elementor\Widget_Base — which only exists when Elementor
		// is active.
		require_once CONSENTINEL_DIR . 'includes/elementor-widgets.php';

		$widgets_manager->register( new Elementor_Widget_Preferences() );
		$widgets_manager->register( new Elementor_Widget_Do_Not_Sell() );
		$widgets_manager->register( new Elementor_Widget_Withdraw() );
	}
}
