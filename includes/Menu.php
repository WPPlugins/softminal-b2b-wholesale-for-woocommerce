<?php

namespace SoftminalB2B;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Conversation;
use SoftminalB2B\Support\Tier;

class Menu {
    public function init() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
    }

    public function add_admin_menu() {
        $isPro = Tier::isPro();

        $title = $isPro
            ? __('B2B Suite Pro', 'softminal-b2b-wholesale-for-woocommerce')
            : __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce');

        add_menu_page(
            __('Softminal B2B Suite for WooCommerce', 'softminal-b2b-wholesale-for-woocommerce'),
            $title . $this->unreadBubble(),
            'manage_options',
            'softminal-b2b-wholesale-for-woocommerce',
            [$this, 'render_dashboard'],
            $this->menuIcon(),
            58
        );
    }

    /**
     * A WooCommerce-style count bubble on the menu item for unread buyer
     * messages, so a merchant who lives in wp-admin (not the SPA) still sees a
     * thread is waiting. Empty when nothing is unread. Server-rendered per page
     * load — the SPA bell covers live updates while the app is open.
     */
    private function unreadBubble(): string {
        $count = Conversation::unreadThreadCountForShop();

        if ($count < 1) {
            return '';
        }

        return sprintf(
            ' <span class="awaiting-mod update-plugins count-%1$d"><span class="pending-count">%2$s</span></span>',
            (int) $count,
            esc_html(number_format_i18n($count))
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
