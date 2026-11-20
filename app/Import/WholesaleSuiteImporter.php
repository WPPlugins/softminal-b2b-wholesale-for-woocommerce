<?php

namespace SoftminalB2B\Import;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Models\QuantityRule;

/**
 * Imports from Wholesale Suite — "WooCommerce Wholesale Prices" (H8).
 *
 * Its model is small: wholesale roles live in one option, a user is wholesale by
 * WP role, and each product carries an absolute wholesale price in postmeta
 * keyed by role slug. Because that price is an absolute amount, it maps to a
 * fixed-price rule (type `fixed` = set the price to this value), one per product
 * per role.
 *
 * All reads are of core tables / options, so this works whether or not the
 * source plugin is active, and never writes to its keys.
 */
class WholesaleSuiteImporter extends SourceImporter
{
    private const ROLES_OPTION = 'wwp_options_registered_custom_roles';

    public function slug(): string
    {
        return 'wholesale_suite';
    }

    public function label(): string
    {
        return __('Wholesale Suite (WooCommerce Wholesale Prices)', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function isPresent(): bool
    {
        return !empty($this->roles());
    }

    /**
     * @return array<string, string> role slug => label
     */
    private function roles(): array
    {
        $raw   = $this->readOption(self::ROLES_OPTION);
        $out   = [];

        if (is_array($raw)) {
            foreach ($raw as $slug => $info) {
                $out[(string) $slug] = is_array($info) && !empty($info['roleName'])
                    ? (string) $info['roleName']
                    : (string) $slug;
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        global $wpdb;

        $roles             = $this->roles();
        $groups            = [];
        $users             = [];
        $rules             = [];
        $quantity_rules    = [];
        $tax_exempt_groups = [];
        $warnings          = [];

        // A store-wide %-off per role (managed even in the free plugin). Easy to
        // miss and high-impact — maps to one global percentage rule per role.
        $blanket = get_option('wwpp_option_wholesale_role_general_discount_mapping', []);
        $blanket = is_array($blanket) ? $blanket : [];

        // Tax exemption is a Premium feature: one store-wide toggle, which a
        // per-role mapping can override either way. (The free plugin shows a
        // locked `wwp_settings_tax_exempt_wholesale_users` field as an upsell;
        // it is never read at runtime, so it is not a source of truth.)
        $taxExemptAll = $this->truthy(get_option('wwpp_settings_tax_exempt_wholesale_users', ''));
        $taxByRole    = get_option('wwpp_option_wholesale_role_tax_option_mapping', []);
        $taxByRole    = is_array($taxByRole) ? $taxByRole : [];

        foreach ($roles as $slug => $label) {
            $groups[] = ['source_id' => $slug, 'name' => $label];

            // Users holding this wholesale role.
            foreach (get_users(['role' => $slug, 'fields' => 'ID']) as $userId) {
                $users[] = [
                    'user_id'         => (int) $userId,
                    'source_group_id' => $slug,
                    'status'          => 'approved', // free Wholesale Suite has no approval flow
                ];
            }

            // Every product/variation carrying this role's wholesale price.
            $metaKey = $slug . '_wholesale_price';

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''",
                $metaKey
            ));

            foreach ($rows as $row) {
                $productId = (int) $row->post_id;
                $price     = (float) $row->meta_value;

                if ($productId <= 0 || $price <= 0) {
                    continue;
                }

                $rules[] = [
                    'source_key'      => 'wsp:' . $slug . ':' . $productId,
                    'source_group_id' => $slug,
                    'customer_id'     => null,
                    'scope'           => PriceRule::SCOPE_PRODUCT,
                    'object_id'       => $productId,
                    'type'            => PriceRule::TYPE_FIXED,
                    'value'           => $price,
                    'min_qty'         => 1,
                ];
            }

            // A wholesale *sale* price on the product (Premium), optionally dated.
            $this->collectSalePrices((string) $slug, $rules);

            // Store-wide blanket discount for this role → one global percent rule.
            $discount = (float) ($blanket[$slug] ?? 0);
            if ($discount > 0) {
                $rules[] = [
                    'source_key'      => 'wsblanket:' . $slug,
                    'source_group_id' => $slug,
                    'customer_id'     => null,
                    'scope'           => PriceRule::SCOPE_GLOBAL,
                    'object_id'       => 0,
                    'type'            => PriceRule::TYPE_PERCENT,
                    'value'           => $discount,
                    'min_qty'         => 1,
                ];
            }

            // Per-product minimum order quantity + step for this role (Premium).
            $this->collectProductQuantities((string) $slug, $quantity_rules);

            $roleTax = is_array($taxByRole[$slug] ?? null) ? ($taxByRole[$slug]['tax_exempted'] ?? null) : null;
            $exempt  = in_array($roleTax, ['yes', 'no'], true) ? $roleTax === 'yes' : $taxExemptAll;

            if ($exempt) {
                $tax_exempt_groups[] = $slug;
            }
        }

        if (empty($groups)) {
            $warnings[] = __('No wholesale roles were found to import.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // Hide prices from non-wholesale visitors → our hide-prices-for-guests.
        $visibility = [];
        if ($this->truthy(get_option('wwp_hide_price_add_to_cart', ''))) {
            $visibility['hide_prices_guests'] = true;
        }

        return compact('groups', 'users', 'rules', 'quantity_rules', 'tax_exempt_groups', 'visibility', 'warnings');
    }

    /**
     * Wholesale Suite Premium lets a product carry a wholesale *sale* price per
     * role (`{role}_wholesale_sale_price`) with optional start / end timestamps
     * (`…_dates_from` / `…_dates_to`). While the sale runs, that is what the
     * wholesale buyer pays.
     *
     * It becomes a second fixed-price rule beside the regular wholesale one,
     * carrying the sale's dates. Two rules of equal priority resolve to the
     * lower price, so the sale price applies while it runs and the regular
     * wholesale price takes over again when it ends. A sale that has already
     * ended is not imported.
     *
     * @param array<int, array<string, mixed>> $rules
     */
    private function collectSalePrices(string $slug, array &$rules): void
    {
        global $wpdb;

        $priceKey = $slug . '_wholesale_sale_price';
        $fromKey  = $slug . '_wholesale_sale_price_dates_from';
        $toKey    = $slug . '_wholesale_sale_price_dates_to';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s) AND meta_value <> ''",
            $priceKey,
            $fromKey,
            $toKey
        ));

        $byProduct = [];
        foreach ($rows as $row) {
            $byProduct[(int) $row->post_id][(string) $row->meta_key] = (string) $row->meta_value;
        }

        $now = time();

        foreach ($byProduct as $productId => $data) {
            $price = (float) ($data[$priceKey] ?? 0);
            $from  = (int) ($data[$fromKey] ?? 0);
            $to    = (int) ($data[$toKey] ?? 0);

            if ($productId <= 0 || $price <= 0 || ($to > 0 && $to < $now)) {
                continue;
            }

            $rules[] = [
                'source_key'      => 'wspsale:' . $slug . ':' . $productId,
                'source_group_id' => $slug,
                'customer_id'     => null,
                'scope'           => PriceRule::SCOPE_PRODUCT,
                'object_id'       => (int) $productId,
                'type'            => PriceRule::TYPE_FIXED,
                'value'           => $price,
                'min_qty'         => 1,
                'starts_on'       => $from > 0 ? wp_date('Y-m-d', $from) : null,
                'ends_on'         => $to > 0 ? wp_date('Y-m-d', $to) : null,
            ];
        }
    }

    /**
     * Wholesale Suite Premium keeps a per-role minimum order quantity and an
     * order-quantity step on each product/variation
     * (`{role}_wholesale_minimum_order_quantity` / `{role}_wholesale_order_quantity_step`).
     * Each product carrying either becomes one product quantity rule for the role.
     *
     * @param array<int, array<string, mixed>> $quantityRules
     */
    private function collectProductQuantities(string $slug, array &$quantityRules): void
    {
        global $wpdb;

        $minKey  = $slug . '_wholesale_minimum_order_quantity';
        $stepKey = $slug . '_wholesale_order_quantity_step';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s) AND meta_value <> ''",
            $minKey,
            $stepKey
        ));

        $byProduct = [];
        foreach ($rows as $row) {
            $byProduct[(int) $row->post_id][(string) $row->meta_key] = (int) $row->meta_value;
        }

        foreach ($byProduct as $productId => $data) {
            $min  = (int) ($data[$minKey] ?? 0);
            $step = (int) ($data[$stepKey] ?? 0);

            if ($productId <= 0 || ($min < 1 && $step < 1)) {
                continue;
            }

            $quantityRules[] = [
                'source_key'      => 'wsqty:' . $productId,
                'source_group_id' => $slug,
                'scope'           => QuantityRule::SCOPE_PRODUCT,
                'object_id'       => (int) $productId,
                'min_qty'         => $min > 0 ? $min : null,
                'max_qty'         => null,
                'step_qty'        => $step > 0 ? $step : null,
                'min_order_value' => null,
            ];
        }
    }

    /**
     * WooCommerce checkbox settings store 'yes' / '1' / true when on.
     *
     * @param mixed $value
     */
    private function truthy($value): bool
    {
        return in_array($value, ['yes', '1', 1, true], true);
    }
}
