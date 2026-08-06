<?php

namespace SoftminalB2B\Storefront;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Pricing\Context;

/**
 * "View as customer" (FEATURES A7): the merchant browses the real storefront
 * and sees exactly what one buyer sees.
 *
 * Deliberately read-only and short-lived. It swaps the pricing context only —
 * it never logs anyone in, never touches the session or cart, and refuses to
 * run for anyone without `manage_woocommerce`. That keeps a mis-shared preview
 * link from becoming a way to browse as another user.
 */
class ViewAsCustomer
{
    public const QUERY_VAR = 'smb2b_view_as';
    private const NONCE_ACTION = 'smb2b_view_as';

    private static ?int $previewUserId = null;
    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_action('template_redirect', [self::class, 'maybeStartPreview'], 1);
        add_filter('smb2b_pricing_context_user', [self::class, 'filterContextUser']);
        add_action('wp_footer', [self::class, 'renderBanner']);
    }

    public static function capability(): string
    {
        return 'manage_woocommerce';
    }

    /**
     * A signed, capability-checked preview URL. Returns null when previewing
     * makes no sense (no buyer) or the caller may not preview.
     */
    public static function previewUrl(int $userId): ?string
    {
        if ($userId <= 0 || !current_user_can(self::capability())) {
            return null;
        }

        return add_query_arg(
            [
                self::QUERY_VAR => $userId,
                '_wpnonce'      => wp_create_nonce(self::NONCE_ACTION . ':' . $userId),
            ],
            home_url('/')
        );
    }

    public static function stopUrl(): string
    {
        return remove_query_arg([self::QUERY_VAR, '_wpnonce']);
    }

    public static function maybeStartPreview(): void
    {
        if (!isset($_GET[self::QUERY_VAR])) {
            return;
        }

        $userId = absint(wp_unslash($_GET[self::QUERY_VAR]));

        if ($userId <= 0 || !current_user_can(self::capability())) {
            return;
        }

        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';

        if (!wp_verify_nonce($nonce, self::NONCE_ACTION . ':' . $userId)) {
            return;
        }

        if (!get_userdata($userId)) {
            return;
        }

        self::$previewUserId = $userId;
        Context::flush();
    }

    public static function isPreviewing(): bool
    {
        return self::$previewUserId !== null;
    }

    public static function previewUserId(): ?int
    {
        return self::$previewUserId;
    }

    /**
     * @param int $userId
     * @return int
     */
    public static function filterContextUser($userId)
    {
        return self::$previewUserId ?? $userId;
    }

    /**
     * A preview that does not announce itself is a support ticket waiting to
     * happen ("why are my prices wrong?"), so the banner is not dismissible.
     */
    public static function renderBanner(): void
    {
        if (!self::isPreviewing()) {
            return;
        }

        $user = get_userdata((int) self::$previewUserId);

        if (!$user) {
            return;
        }

        printf(
            '<div style="position:fixed;left:0;right:0;bottom:0;z-index:99999;background:#1e1e1e;color:#fff;padding:12px 16px;font:14px/1.4 -apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;display:flex;gap:16px;align-items:center;justify-content:center;flex-wrap:wrap">
                <span>%s</span><a href="%s" style="color:#fff;text-decoration:underline">%s</a>
            </div>',
            esc_html(
                sprintf(
                    /* translators: %s: customer name */
                    __('Previewing the shop as %s. Prices below are what they see.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $user->display_name
                )
            ),
            esc_url(self::stopUrl()),
            esc_html__('Stop previewing', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }
}
