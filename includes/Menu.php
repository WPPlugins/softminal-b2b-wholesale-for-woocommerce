<?php

namespace SoftminalB2B;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Support\Tier;

class Menu {
    public function init() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
    }

    public function add_admin_menu() {
        $isPro = Tier::isPro();

        add_menu_page(
            __('Softminal B2B Suite for WooCommerce', 'softminal-b2b-wholesale-for-woocommerce'),
            $isPro
                ? __('B2B Suite Pro', 'softminal-b2b-wholesale-for-woocommerce')
                : __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce'),
            'manage_options',
            'softminal-b2b-wholesale-for-woocommerce',
            [$this, 'render_dashboard'],
            $this->menuIcon(),
            58
        );
    }

    private function menuIcon(): string {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor">'
            . '<rect x="3" y="5" width="9" height="4" rx="2"/>'
            . '<rect x="3" y="10" width="14" height="4" rx="2"/>'
            . '<rect x="3" y="15" width="18" height="4" rx="2"/>'
            . '</svg>';

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required for a WordPress SVG menu icon
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    public function render_dashboard() {
        wp_enqueue_media();
        echo '<div id="softminal-b2b-wholesale-for-woocommerce-app"></div>';
    }
}
