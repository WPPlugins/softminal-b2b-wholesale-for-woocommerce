<?php

namespace SoftminalB2B\Pricing;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Cart\BogoRewards;
use SoftminalB2B\Compat\MultiCurrency;
use SoftminalB2B\Models\CartDiscountRule;
use SoftminalB2B\Support\Schedule;
use SoftminalB2B\Support\Tier;

/**
 * The cart-level stage of the pricing pipeline (roadmap G3). Product prices
 * are resolved line by line first; this then looks at the whole cart and
 * works out one discount for the buyer, which PriceFilters adds as a single
 * negative fee (taxed in proportion, correct in classic and Blocks checkout).
 *
 * Reached only through Resolver::cartDiscount(), so the precedence and
 * caching rules stay in one place.
 */
class CartDiscount
{
    /**
     * The buyer's cart discount, or null when none applies.
     *
     * @return array{rule: CartDiscountRule, amount: float, label: string, tier: array, next: ?array}|null
     *         amount is in the cart's currency; next describes the next tier
     *         up ({needed, tier}) for the "spend more" notice.
     */
    public static function forCart(\WC_Cart $cart, ?int $userId): ?array
    {
        $rule = self::ruleFor($userId);

        if (!$rule) {
            return null;
        }

        $metric   = self::metric($cart, (string) $rule->basis);
        $subtotal = self::metric($cart, CartDiscountRule::BASIS_SUBTOTAL);
        $tiers    = $rule->sortedTiers();

        // Free: one tier per rule.
        if (!Tier::isPro()) {
            $tiers = array_slice($tiers, 0, 1);
        }

        if (!$tiers || $subtotal <= 0) {
            return null;
        }

        $reached = null;
        $next    = null;

        foreach ($tiers as $tier) {
            $threshold = self::threshold($tier['min'], (string) $rule->basis);

            if ($metric + 0.0001 >= $threshold) {
                $reached = $tier;
            } elseif ($next === null) {
                $next = ['needed' => $threshold - $metric, 'tier' => $tier];
            }
        }

        $amount = 0.0;

        if ($reached) {
            $amount = $reached['type'] === CartDiscountRule::TYPE_PERCENT
                ? $subtotal * min(100.0, $reached['value']) / 100
                : min($subtotal, MultiCurrency::toActive($reached['value']));
            $amount = round($amount, wc_get_price_decimals());
        }

        if ($amount <= 0 && $next === null) {
            return null;
        }

        return [
            'rule'   => $rule,
            'amount' => $amount,
            'label'  => (string) $rule->title !== '' ? (string) $rule->title : __('B2B discount', 'softminal-b2b-wholesale-for-woocommerce'),
            'tier'   => $reached ?? [],
            'next'   => $next,
        ];
    }

    /**
     * The rule for a buyer: their group's own live rule, else the rule for
     * all B2B customers. Retail shoppers and guests never get one.
     */
    public static function ruleFor(?int $userId): ?CartDiscountRule
    {
        $context = Context::forUser($userId);

        if ($context->isRetail()) {
            return null;
        }

        $groupId  = (int) $context->groupId();
        $own      = null;
        $everyone = null;

        foreach (CartDiscountRule::where('active', 1)->orderBy('id', 'DESC')->get() as $rule) {
            if (!Schedule::isLive($rule)) {
                continue;
            }

            // A Pro basis on a free install doesn't apply.
            if (!Tier::isPro() && !in_array((string) $rule->basis, CartDiscountRule::freeBases(), true)) {
                continue;
            }

            if ($rule->group_id === null) {
                $everyone = $everyone ?? $rule;
            } elseif ((int) $rule->group_id === $groupId) {
                $own = $own ?? $rule;
            }
        }

        return $own ?? $everyone;
    }

    /**
     * What the cart holds by a basis. Free gift lines from Buy X get Y deals
     * don't count. Subtotal is in the cart's currency, before tax.
     */
    public static function metric(\WC_Cart $cart, string $basis): float
    {
        $total = 0.0;

        foreach ($cart->get_cart() as $item) {
            if (!empty($item[BogoRewards::FLAG])) {
                continue;
            }

            $qty = (float) ($item['quantity'] ?? 0);

            if ($basis === CartDiscountRule::BASIS_QUANTITY) {
                $total += $qty;
            } elseif ($basis === CartDiscountRule::BASIS_WEIGHT) {
                $product = $item['data'] ?? null;
                $total  += $product instanceof \WC_Product ? (float) $product->get_weight() * $qty : 0.0;
            } else {
                $total += (float) ($item['line_subtotal'] ?? 0);
            }
        }

        return $total;
    }

    /**
     * A tier threshold in the cart's terms: subtotal thresholds are stored in
     * the base currency, so convert them like the prices are.
     */
    private static function threshold(float $min, string $basis): float
    {
        return $basis === CartDiscountRule::BASIS_SUBTOTAL ? MultiCurrency::toActive($min) : $min;
    }

    /**
     * The "spend $X more" line for a cart, or '' when there's no next tier.
     */
    public static function nextTierMessage(\WC_Cart $cart, ?int $userId): string
    {
        $discount = self::forCart($cart, $userId);

        if (!$discount || !$discount['next']) {
            return '';
        }

        $tier   = $discount['next']['tier'];
        $needed = $discount['next']['needed'];
        $basis  = (string) $discount['rule']->basis;

        $off = $tier['type'] === CartDiscountRule::TYPE_PERCENT
            ? wc_format_localized_decimal((string) (float) $tier['value']) . '%'
            : html_entity_decode(wp_strip_all_tags(wc_price(MultiCurrency::toActive($tier['value']))), ENT_QUOTES, 'UTF-8');

        if ($basis === CartDiscountRule::BASIS_QUANTITY) {
            $more = (int) ceil($needed);

            return sprintf(
                /* translators: 1: number of items, 2: discount such as 5% or $20 */
                _n('Add %1$d more item to get %2$s off your order.', 'Add %1$d more items to get %2$s off your order.', $more, 'softminal-b2b-wholesale-for-woocommerce'),
                $more,
                $off
            );
        }

        if ($basis === CartDiscountRule::BASIS_WEIGHT) {
            return sprintf(
                /* translators: 1: weight with unit, 2: discount such as 5% or $20 */
                __('Add %1$s more to get %2$s off your order.', 'softminal-b2b-wholesale-for-woocommerce'),
                wc_format_weight($needed),
                $off
            );
        }

        return sprintf(
            /* translators: 1: amount still to spend, 2: discount such as 5% or $20 */
            __('Spend %1$s more to get %2$s off your order.', 'softminal-b2b-wholesale-for-woocommerce'),
            html_entity_decode(wp_strip_all_tags(wc_price($needed)), ENT_QUOTES, 'UTF-8'),
            $off
        );
    }
}
