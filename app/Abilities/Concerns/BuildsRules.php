<?php

namespace SoftminalB2B\Abilities\Concerns;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Models\PriceRule;

/**
 * Rule input for the price-rule abilities. Validation is PriceRule::validate()
 * — the admin's own validator — after resolving `object_name`, since an
 * assistant rarely knows a product or category id.
 */
trait BuildsRules
{
    /**
     * @return array<string, mixed>
     */
    protected static function ruleSchema(): array
    {
        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['scope', 'type', 'value'],
            'properties'           => [
                'group_id'    => Schema::id('The group it prices. Not used for scope customer.'),
                'scope'       => ['type' => 'string', 'enum' => PriceRule::scopes(), 'description' => 'global = the whole shop; category, tag or product = that item; customer = one person.'],
                'object_id'   => Schema::id('The product, category, tag or customer id (not for global).'),
                'object_name' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Instead of object_id: a product SKU or exact name, a category or tag name or slug, or a customer email.'],
                'type'        => ['type' => 'string', 'enum' => PriceRule::types(), 'description' => 'percent = % off, amount_off = money off each, fixed = a set price.'],
                'value'       => ['type' => 'number', 'minimum' => 0],
                'min_qty'     => ['type' => 'integer', 'minimum' => 1],
                'max_qty'     => ['type' => 'integer', 'minimum' => 1],
                'priority'    => ['type' => 'integer'],
                'active'      => ['type' => 'boolean'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>|string Validated attributes, or an error.
     */
    protected function buildRule(array $rule)
    {
        if (empty($rule['object_id']) && !empty($rule['object_name']) && ($rule['scope'] ?? '') !== PriceRule::SCOPE_GLOBAL) {
            $found = self::findObject((string) $rule['scope'], (string) $rule['object_name']);

            if (is_string($found)) {
                return $found;
            }

            $rule['object_id'] = $found;
        }

        unset($rule['object_name']);

        // Vendor-scope rules belong to the Dokan bridge's own screens.
        if (($rule['scope'] ?? '') === PriceRule::SCOPE_VENDOR) {
            return __('Vendor price rules are managed by the marketplace vendor, not here.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return PriceRule::validate($rule);
    }

    /**
     * @return int|string The id, or an error.
     */
    private static function findObject(string $scope, string $name)
    {
        $name = trim($name);

        switch ($scope) {
            case PriceRule::SCOPE_PRODUCT:
                $id = (int) wc_get_product_id_by_sku($name);
                if ($id) {
                    return $id;
                }
                $ids = wc_get_products(['name' => $name, 'limit' => 2, 'return' => 'ids', 'status' => 'publish']);
                if (count($ids) === 1) {
                    return (int) $ids[0];
                }
                /* translators: %s: what the assistant searched for */
                return sprintf(count($ids) ? __('More than one product is called "%s"; give its SKU or id.', 'softminal-b2b-wholesale-for-woocommerce') : __('No product has the SKU or name "%s".', 'softminal-b2b-wholesale-for-woocommerce'), $name);

            case PriceRule::SCOPE_CATEGORY:
            case PriceRule::SCOPE_TAG:
                $taxonomy = $scope === PriceRule::SCOPE_CATEGORY ? 'product_cat' : 'product_tag';
                $term     = get_term_by('slug', sanitize_title($name), $taxonomy) ?: get_term_by('name', $name, $taxonomy);
                /* translators: %s: what the assistant searched for */
                return $term ? (int) $term->term_id : sprintf(__('No category or tag is called "%s".', 'softminal-b2b-wholesale-for-woocommerce'), $name);

            case PriceRule::SCOPE_CUSTOMER:
                $user = get_user_by('email', sanitize_email($name));
                return ($user && !user_can($user, 'edit_posts')) ? (int) $user->ID : __('No customer has that email.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return __('Choose what this rule applies to.', 'softminal-b2b-wholesale-for-woocommerce');
    }
}
