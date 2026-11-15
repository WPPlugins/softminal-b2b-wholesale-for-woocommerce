<?php

namespace SoftminalB2B\Storefront;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Pricing\Context;
use SoftminalB2B\Pricing\Resolver;
use SoftminalB2B\Services\Settings;

/**
 * "How prices are shown" (Settings → General) for B2B customers:
 *
 *  - show_savings_badge: a small "Save 20%" badge next to a B2B price that is
 *    below the shop price.
 *  - price_display_suffix: merchant text after every B2B price ("ex. VAT",
 *    "per case").
 *
 * Presentation only. The price itself is never changed here: the saving is
 * read from the same Resolver result the shop charges, so the badge can never
 * disagree with the cart.
 *
 * Retail shoppers and guests see neither: these settings describe the B2B
 * price, and retail customers are never shown one.
 */
class PriceDisplay
{
    /** Below this a "Save 0%" style badge is noise, so it is not shown. */
    private const MIN_PERCENT = 1.0;

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        // After Woo builds the price HTML (struck-through regular + B2B price)
        // and before the quantity badge (priority 99), so the order reads:
        // price · suffix · savings · MOQ.
        add_filter('woocommerce_get_price_html', [self::class, 'filterPriceHtml'], 20, 2);
        add_action('wp_enqueue_scripts', [self::class, 'enqueueStyles']);
    }

    /**
     * @param string $html
     * @param mixed  $product
     * @return string
     */
    public static function filterPriceHtml($html, $product)
    {
        if (!$product instanceof \WC_Product || !is_string($html) || $html === '') {
            return $html;
        }

        // Admin screens (product list, order edit) keep Woo's own rendering.
        if (is_admin() && !wp_doing_ajax()) {
            return $html;
        }

        // The price is hidden from this visitor: nothing to decorate.
        if (PriceVisibility::isHidden()) {
            return $html;
        }

        if (Context::forUser()->isRetail()) {
            return $html;
        }

        $suffix = self::suffix();

        if ($suffix !== '') {
            $html .= ' <small class="smb2b-price-suffix">' . esc_html($suffix) . '</small>';
        }

        $percent = self::savingsPercent($product);

        if ($percent !== null) {
            $html .= sprintf(
                ' <span class="smb2b-savings-badge">%s</span>',
                esc_html(
                    sprintf(
                        /* translators: %s: percentage saved, e.g. "20%". */
                        __('Save %s', 'softminal-b2b-wholesale-for-woocommerce'),
                        self::formatPercent($percent)
                    )
                )
            );
        }

        return $html;
    }

    public static function enqueueStyles(): void
    {
        if (!function_exists('is_woocommerce') || is_admin()) {
            return;
        }

        $css = ''
            . '.smb2b-price-suffix{font-size:.8em;font-weight:400;opacity:.75}'
            . '.smb2b-savings-badge{display:inline-block;margin-left:6px;padding:1px 8px;border-radius:999px;'
            . 'background:rgba(22,163,74,.1);color:#15803d;font-size:11px;font-weight:600;line-height:1.7;'
            . 'vertical-align:middle;white-space:nowrap}';

        wp_register_style('smb2b-price-display', false, [], SMB2B_VERSION);
        wp_enqueue_style('smb2b-price-display');
        wp_add_inline_style('smb2b-price-display', $css);
    }

    private static function suffix(): string
    {
        // A group's own suffix (G5) wins over the store-wide one.
        return Context::forUser()->priceSuffix() ?? trim((string) Settings::get('price_display_suffix', ''));
    }

    /**
     * The saving off the shop price, in percent, or null when no badge should
     * show (setting off, no B2B rule, no real saving, or a variable parent:
     * its range has no single saving, and each variation shows its own badge
     * when chosen).
     */
    private static function savingsPercent(\WC_Product $product): ?float
    {
        if (Settings::get('show_savings_badge', 'yes') === 'no') {
            return null;
        }

        if ($product->is_type('variable') || $product->is_type('grouped')) {
            return null;
        }

        $productId   = $product->get_parent_id() ?: $product->get_id();
        $variationId = $product->get_parent_id() ? $product->get_id() : null;

        if (!$productId) {
            return null;
        }

        $resolved = Resolver::resolve((int) $productId, $variationId ? (int) $variationId : null);

        if (!$resolved->applies()) {
            return null;
        }

        // Measured against the regular price, because that is the price Woo
        // strikes through next to the B2B price. During a storewide sale a
        // percentage off the sale price would disagree with what is on screen.
        $regular = Resolver::regularPrice($product);
        $price   = $resolved->price();

        if ($regular <= 0 || $price >= $regular) {
            return null;
        }

        $percent = round((($regular - $price) / $regular) * 100, 2);

        return $percent >= self::MIN_PERCENT ? $percent : null;
    }

    private static function formatPercent(float $percent): string
    {
        // Whole numbers read best; keep one decimal only when it matters (12.5%).
        $rounded = round($percent, 1);
        $text    = fmod($rounded, 1.0) === 0.0
            ? number_format_i18n($rounded, 0)
            : number_format_i18n($rounded, 1);

        return $text . '%';
    }
}
