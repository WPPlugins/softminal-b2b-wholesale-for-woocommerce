<?php

namespace SoftminalB2B\Cart;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Compat\MultiCurrency;
use SoftminalB2B\Install;
use SoftminalB2B\Models\QuantityRule;
use SoftminalB2B\Pricing\Context;
use SoftminalB2B\Support\Tier;

/**
 * Whole-order rules (roadmap G2): a minimum and/or maximum order value and a
 * minimum and/or maximum number of items, store-wide or per customer group.
 *
 * Stored as `quantity_rules` rows with the global scope: `min_order_value` /
 * `max_order_value` for the value (base currency, before tax and shipping)
 * and `min_qty` / `max_qty` for the item count. A rule for the buyer's group
 * beats the all-customers rule; per-group rules need Pro.
 *
 * Checked where the per-product quantity rules are, so the classic cart and
 * checkout and the Blocks / Store API checkout all refuse an order that
 * breaks one, with a message saying what to change.
 */
class OrderRules
{
    private static bool $registered = false;

    /** @var array<int, QuantityRule|null> group id (0 = none) => rule */
    private static array $memo = [];

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_action('woocommerce_check_cart_items', [self::class, 'validateCart']);
        add_action('woocommerce_store_api_cart_errors', [self::class, 'validateStoreApiCart'], 10, 2);
        add_action('smb2b_pricing_data_changed', [self::class, 'flush']);
    }

    public static function flush(): void
    {
        self::$memo = [];
    }

    /**
     * The whole-order rule for a buyer: their group's own rule, else the
     * all-customers rule, else null. The newest active rule wins a tie.
     */
    public static function forUser(?int $userId = null): ?QuantityRule
    {
        $groupId = (int) Context::forUser($userId)->groupId();

        // Per-group order rules are Pro; without it only the store-wide rule applies.
        if (!Tier::isPro()) {
            $groupId = 0;
        }

        if (array_key_exists($groupId, self::$memo)) {
            return self::$memo[$groupId];
        }

        global $wpdb;

        $table = Install::tableName('quantity_rules');

        // $table is a plugin-owned identifier from Install::tableName(), not user input.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $ruleId = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM `{$table}`
                 WHERE active = 1
                   AND deleted_at IS NULL
                   AND scope = %s
                   AND (group_id = %d OR group_id IS NULL)
                 ORDER BY (group_id IS NULL) ASC, id DESC
                 LIMIT 1",
                QuantityRule::SCOPE_GLOBAL,
                $groupId
            )
        );
        // phpcs:enable

        return self::$memo[$groupId] = $ruleId ? QuantityRule::find($ruleId) : null;
    }

    public static function validateCart(): void
    {
        foreach (self::violations() as $message) {
            wc_add_notice($message, 'error');
        }
    }

    /**
     * Blocks checkout: Store API collects errors in a WP_Error.
     *
     * @param \WP_Error $errors
     */
    public static function validateStoreApiCart($errors, $cart): void
    {
        if (!$errors instanceof \WP_Error) {
            return;
        }

        foreach (self::violations($cart instanceof \WC_Cart ? $cart : null) as $message) {
            $errors->add('smb2b_order_rule', $message);
        }
    }

    /**
     * What the cart breaks, as messages naming the limit and where the cart
     * stands. Free gift lines from Buy X get Y deals are not counted.
     *
     * @return array<int, string>
     */
    public static function violations(?\WC_Cart $cart = null): array
    {
        $cart = $cart ?: (function_exists('WC') && WC()->cart ? WC()->cart : null);

        if (!$cart || $cart->is_empty()) {
            return [];
        }

        $rule = self::forUser(get_current_user_id() ?: null);

        if (!$rule) {
            return [];
        }

        $items = 0;
        $value = 0.0;

        foreach ($cart->get_cart() as $item) {
            if (!empty($item[BogoRewards::FLAG])) {
                continue;
            }

            $items += (int) ($item['quantity'] ?? 0);
            $value += (float) ($item['line_subtotal'] ?? 0);
        }

        // Rules are kept in the store's base currency; a currency switcher may
        // have converted the cart.
        $value = MultiCurrency::toBase($value);

        $messages = [];

        $min = $rule->min_order_value !== null ? (float) $rule->min_order_value : null;
        $max = $rule->max_order_value !== null ? (float) $rule->max_order_value : null;

        if ($min !== null && $min > 0 && $value + 0.0001 < $min) {
            $messages[] = sprintf(
                /* translators: 1: minimum order value, 2: the cart's current value */
                __('The minimum order is %1$s before tax and shipping. Your cart is %2$s.', 'softminal-b2b-wholesale-for-woocommerce'),
                self::money($min),
                self::money($value)
            );
        }

        if ($max !== null && $max > 0 && $value > $max + 0.0001) {
            $messages[] = sprintf(
                /* translators: 1: maximum order value, 2: the cart's current value */
                __('The maximum order is %1$s before tax and shipping. Your cart is %2$s.', 'softminal-b2b-wholesale-for-woocommerce'),
                self::money($max),
                self::money($value)
            );
        }

        $minItems = $rule->min_qty !== null ? (int) $rule->min_qty : null;
        $maxItems = $rule->max_qty !== null ? (int) $rule->max_qty : null;

        if ($minItems !== null && $minItems > 0 && $items < $minItems) {
            $messages[] = sprintf(
                /* translators: 1: minimum number of items, 2: items in the cart */
                __('Orders need at least %1$d items. Your cart has %2$d.', 'softminal-b2b-wholesale-for-woocommerce'),
                $minItems,
                $items
            );
        }

        if ($maxItems !== null && $maxItems > 0 && $items > $maxItems) {
            $messages[] = sprintf(
                /* translators: 1: maximum number of items, 2: items in the cart */
                __('Orders can have at most %1$d items. Your cart has %2$d.', 'softminal-b2b-wholesale-for-woocommerce'),
                $maxItems,
                $items
            );
        }

        return $messages;
    }

    private static function money(float $amount): string
    {
        return html_entity_decode(wp_strip_all_tags(wc_price($amount)), ENT_QUOTES, 'UTF-8');
    }
}
