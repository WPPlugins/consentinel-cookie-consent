<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Elementor widget definitions. This file is require_once'd only inside
 * Elementor_Integration::register_widgets() so \Elementor\Widget_Base is
 * guaranteed to be loaded — never include this file directly.
 */

abstract class Elementor_Widget_Base extends \Elementor\Widget_Base {
	public function get_categories() {
		return [ 'consentinel' ];
	}
	public function get_keywords() {
		return [ 'consent', 'cookie', 'gdpr', 'ccpa', 'cpra', 'privacy' ];
	}

	/**
	 * Standard button-style controls under the Style tab. Mirrors the
	 * shape of Elementor's own Button widget so the widgets feel native:
	 * typography, normal/hover color tabs, border, radius, padding.
	 */
	protected function register_style_section(): void {
		$selector = '{{WRAPPER}} .cg-btn';

		$this->start_controls_section(
			'cg_style',
			[
				'label' => __( 'Button', 'consentinel-cookie-consent' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			[
				'name'     => 'cg_typography',
				'selector' => $selector,
			]
		);

		$this->start_controls_tabs( 'cg_state_tabs' );

		// --- Normal state ---
		$this->start_controls_tab( 'cg_tab_normal', [ 'label' => __( 'Normal', 'consentinel-cookie-consent' ) ] );
		$this->add_control(
			'cg_text_color',
			[
				'label'     => __( 'Text color', 'consentinel-cookie-consent' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [ $selector => 'color: {{VALUE}};' ],
			]
		);
		$this->add_control(
			'cg_bg_color',
			[
				'label'     => __( 'Background', 'consentinel-cookie-consent' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [ $selector => 'background-color: {{VALUE}};' ],
			]
		);
		$this->end_controls_tab();

		// --- Hover state ---
		$this->start_controls_tab( 'cg_tab_hover', [ 'label' => __( 'Hover', 'consentinel-cookie-consent' ) ] );
		$this->add_control(
			'cg_text_color_hover',
			[
				'label'     => __( 'Text color', 'consentinel-cookie-consent' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [ $selector . ':hover, ' . $selector . ':focus' => 'color: {{VALUE}};' ],
			]
		);
		$this->add_control(
			'cg_bg_color_hover',
			[
				'label'     => __( 'Background', 'consentinel-cookie-consent' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [ $selector . ':hover, ' . $selector . ':focus' => 'background-color: {{VALUE}};' ],
			]
		);
		$this->add_control(
			'cg_border_color_hover',
			[
				'label'     => __( 'Border color', 'consentinel-cookie-consent' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => [ $selector . ':hover, ' . $selector . ':focus' => 'border-color: {{VALUE}};' ],
			]
		);
		$this->end_controls_tab();

		$this->end_controls_tabs();

		$this->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			[
				'name'     => 'cg_border',
				'selector' => $selector,
			]
		);

		$this->add_responsive_control(
			'cg_border_radius',
			[
				'label'      => __( 'Border radius', 'consentinel-cookie-consent' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%', 'em' ],
				'selectors'  => [
					$selector => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			[
				'name'     => 'cg_box_shadow',
				'selector' => $selector,
			]
		);

		$this->add_responsive_control(
			'cg_padding',
			[
				'label'      => __( 'Padding', 'consentinel-cookie-consent' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%', 'em' ],
				'selectors'  => [
					$selector => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		$this->add_responsive_control(
			'cg_align',
			[
				'label'     => __( 'Alignment', 'consentinel-cookie-consent' ),
				'type'      => \Elementor\Controls_Manager::CHOOSE,
				'options'   => [
					'left'   => [
						'title' => __( 'Left', 'consentinel-cookie-consent' ),
						'icon'  => 'eicon-text-align-left',
					],
					'center' => [
						'title' => __( 'Center', 'consentinel-cookie-consent' ),
						'icon'  => 'eicon-text-align-center',
					],
					'right'  => [
						'title' => __( 'Right', 'consentinel-cookie-consent' ),
						'icon'  => 'eicon-text-align-right',
					],
				],
				'selectors' => [ '{{WRAPPER}}' => 'text-align: {{VALUE}};' ],
			]
		);

		$this->end_controls_section();
	}
}

/* ---------- Cookie preferences link ---------- */

class Elementor_Widget_Preferences extends Elementor_Widget_Base {

	public function get_name() {
		return 'consentinel_preferences'; }
	public function get_title() {
		return __( 'Cookie Preferences Link', 'consentinel-cookie-consent' ); }
	public function get_icon() {
		return 'eicon-info-circle'; }

	protected function register_controls() {
		$this->start_controls_section(
			'cg_info',
			[
				'label' => __( 'About this widget', 'consentinel-cookie-consent' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);
		$this->add_control(
			'cg_info_note',
			[
				'type' => \Elementor\Controls_Manager::RAW_HTML,
				'raw'  => esc_html__( 'Re-opens the cookie preferences modal so visitors can change their saved choices. Recommended in your site footer or privacy page (GDPR Art. 7(3) — withdrawing consent must be as easy as giving it).', 'consentinel-cookie-consent' ),
			]
		);
		$this->end_controls_section();

		$this->register_style_section();
	}

	protected function render() {
		echo '<button type="button" class="cg-btn" data-cg-action="reopen">'
			. esc_html__( 'Cookie preferences', 'consentinel-cookie-consent' )
			. '</button>';
	}
}

/* ---------- Do Not Sell or Share (CCPA / CPRA) ---------- */

class Elementor_Widget_Do_Not_Sell extends Elementor_Widget_Base {

	public function get_name() {
		return 'consentinel_do_not_sell'; }
	public function get_title() {
		return __( 'Do Not Sell or Share Link', 'consentinel-cookie-consent' ); }
	public function get_icon() {
		return 'eicon-lock-user'; }

	protected function register_controls() {
		$this->start_controls_section(
			'cg_info',
			[
				'label' => __( 'About this widget', 'consentinel-cookie-consent' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);
		$this->add_control(
			'cg_info_note',
			[
				'type' => \Elementor\Controls_Manager::RAW_HTML,
				'raw'  => '<strong style="color:#8a1c1c">' . esc_html__( 'Required for California (CCPA / CPRA).', 'consentinel-cookie-consent' ) . '</strong> '
					. esc_html__( 'Place this in your site footer on every page reachable from the homepage. It renders for every visitor. Clicking it opts the visitor out of analytics, marketing, and social trackers in one action.', 'consentinel-cookie-consent' ),
			]
		);
		$this->end_controls_section();

		$this->register_style_section();
	}

	protected function render() {
		if ( ! Consent::show_do_not_sell() ) {
			return;
		}
		$label = (string) Settings::get( 'do_not_sell_text' );
		echo '<button type="button" class="cg-btn" data-cg-action="dns">'
			. esc_html( $label )
			. '</button>';
	}
}

/* ---------- Withdraw all consent ---------- */

class Elementor_Widget_Withdraw extends Elementor_Widget_Base {

	public function get_name() {
		return 'consentinel_withdraw'; }
	public function get_title() {
		return __( 'Withdraw Cookie Consent', 'consentinel-cookie-consent' ); }
	public function get_icon() {
		return 'eicon-close-circle'; }

	protected function register_controls() {
		$this->start_controls_section(
			'cg_content',
			[
				'label' => __( 'Content', 'consentinel-cookie-consent' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			]
		);
		$this->add_control(
			'label',
			[
				'label'       => __( 'Button label', 'consentinel-cookie-consent' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => __( 'Withdraw consent', 'consentinel-cookie-consent' ),
				'placeholder' => __( 'Withdraw consent', 'consentinel-cookie-consent' ),
			]
		);
		$this->add_control(
			'cg_info_note',
			[
				'type'            => \Elementor\Controls_Manager::RAW_HTML,
				'raw'             => esc_html__( 'One-click withdrawal of all non-essential consent (keeps only strictly-necessary cookies). Optional convenience link — not legally required, but improves trust.', 'consentinel-cookie-consent' ),
				'content_classes' => 'elementor-control-field-description',
			]
		);
		$this->end_controls_section();

		$this->register_style_section();
	}

	protected function render() {
		$settings = $this->get_settings_for_display();
		$label    = ! empty( $settings['label'] )
			? sanitize_text_field( $settings['label'] )
			: __( 'Withdraw consent', 'consentinel-cookie-consent' );
		echo '<button type="button" class="cg-btn" data-cg-action="withdraw">'
			. esc_html( $label )
			. '</button>';
	}
}
