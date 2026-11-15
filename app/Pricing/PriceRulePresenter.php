<?php

namespace SoftminalB2B\Pricing;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;

/**
 * The one shape a price rule takes outside the database — shared by the
 * admin REST API and the AI Connect abilities, so the two never disagree on
 * what a rule looks like or how its target is labelled.
 */
class PriceRulePresenter
{
    /**
     * Present a page of rules, batching the group names and object lookups
     * so the per-row labels are cache hits instead of a query per rule.
     *
     * @param iterable<object> $rules
     * @return array<int, array<string, mixed>>
     */
    public static function presentPage($rules): array
    {
        $groups = self::groupNamesFor($rules);
        self::primeObjectCaches($rules);

        $presented = [];

        foreach ($rules as $rule) {
            $presented[] = self::present($rule, $groups);
        }

        return $presented;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function scopeOptions(): array
    {
        $labels = [
            PriceRule::SCOPE_GLOBAL   => __('Everything in the shop', 'softminal-b2b-wholesale-for-woocommerce'),
            PriceRule::SCOPE_PRODUCT  => __('One product', 'softminal-b2b-wholesale-for-woocommerce'),
            PriceRule::SCOPE_CATEGORY => __('A category', 'softminal-b2b-wholesale-for-woocommerce'),
            PriceRule::SCOPE_TAG      => __('A tag', 'softminal-b2b-wholesale-for-woocommerce'),
            PriceRule::SCOPE_CUSTOMER => __('One customer', 'softminal-b2b-wholesale-for-woocommerce'),
        ];

        $options = [];

        foreach ($labels as $value => $label) {
            $options[] = [
                'value' => $value,
                'label' => $label,
                // Every core scope is available in Free.
                'pro'   => false,
            ];
        }

        /**
         * The scope choices offered by the price-rule dialog. An add-on may append
         * its own scope so the option appears only when that add-on is active — the
         * Dokan bridge adds a `vendor` scope carrying an embedded `choices` list of
         * vendors for the picker. Each option is `['value','label','pro']`, plus an
         * optional `choices` array of `['id','label']` for a fixed-list picker.
         *
         * @param array<int, array<string, mixed>> $options
         * @param string                           $ruleType 'price' or 'quantity'
         */
        return apply_filters('smb2b_rule_scope_options', $options, 'price');
    }

    /**
     * @return array<int, array<string, string>>
     */
    public static function typeOptions(): array
    {
        return [
            ['value' => PriceRule::TYPE_PERCENT, 'label' => __('Percentage off', 'softminal-b2b-wholesale-for-woocommerce')],
            ['value' => PriceRule::TYPE_AMOUNT_OFF, 'label' => __('Amount off', 'softminal-b2b-wholesale-for-woocommerce')],
            ['value' => PriceRule::TYPE_FIXED, 'label' => __('Fixed price', 'softminal-b2b-wholesale-for-woocommerce')],
        ];
    }

    /**
     * Group id => name for the groups referenced by a page of rules, in one query.
     *
     * @param iterable<object> $rules
     * @return array<int, string>
     */
    private static function groupNamesFor($rules): array
    {
        $ids = [];
        foreach ($rules as $rule) {
            if ($rule->group_id) {
                $ids[(int) $rule->group_id] = true;
            }
        }

        if (empty($ids)) {
            return [];
        }

        $names = [];
        // withTrashed: a trashed rule may belong to a trashed group, and the
        // Trash view still wants its name. Live rules never reference one.
        foreach (Group::query()->whereIn('id', array_keys($ids))->withTrashed()->get() as $group) {
            $names[(int) $group->id] = (string) $group->name;
        }

        return $names;
    }

    /**
     * Prime the product / term / user caches for a page of rules in one query
     * each, so objectLabel()'s per-row wc_get_product()/get_term()/get_userdata()
     * become cache hits.
     *
     * @param iterable<object> $rules
     */
    private static function primeObjectCaches($rules): void
    {
        $productIds = [];
        $termIds    = [];
        $userIds    = [];

        foreach ($rules as $rule) {
            $objectId = (int) $rule->object_id;
            if ($objectId <= 0) {
                continue;
            }
            switch ((string) $rule->scope) {
                case PriceRule::SCOPE_PRODUCT:
                    $productIds[] = $objectId;
                    break;
                case PriceRule::SCOPE_CATEGORY:
                case PriceRule::SCOPE_TAG:
                    $termIds[] = $objectId;
                    break;
                case PriceRule::SCOPE_CUSTOMER:
                    $userIds[] = $objectId;
                    break;
            }
        }

        if (!empty($productIds) && function_exists('_prime_post_caches')) {
            _prime_post_caches(array_values(array_unique($productIds)), false, true);
        }
        if (!empty($termIds)) {
            // No taxonomy → primes the term cache for these ids across taxonomies.
            get_terms(['include' => array_values(array_unique($termIds)), 'hide_empty' => false]);
        }
        if (!empty($userIds)) {
            cache_users(array_values(array_unique($userIds)));
        }
    }

    /**
     * @param array<int, string>|null $groups id => name map for a page (batched);
     *                                         null for single-rule callers.
     * @return array<string, mixed>
     */
    public static function present($rule, ?array $groups = null): array
    {
        $scope    = (string) $rule->scope;
        $objectId = (int) $rule->object_id;
        $gid      = $rule->group_id === null ? null : (int) $rule->group_id;

        if ($gid === null) {
            $groupName = null;
        } elseif ($groups !== null) {
            $groupName = $groups[$gid] ?? null;
        } else {
            $group     = Group::findWithTrashed($gid);
            $groupName = $group ? (string) $group->name : null;
        }

        return [
            'id'          => (int) $rule->id,
            'group_id'    => $gid,
            'group_name'  => $groupName,
            'scope'       => $scope,
            'object_id'   => $objectId,
            'object_label' => self::objectLabel($scope, $objectId),
            'type'        => (string) $rule->type,
            'value'       => (float) $rule->value,
            'min_qty'     => (int) $rule->min_qty,
            'max_qty'     => $rule->max_qty === null ? null : (int) $rule->max_qty,
            'priority'    => (int) $rule->priority,
            'active'      => (bool) $rule->active,
            'starts_on'   => $rule->starts_on ?: null,
            'ends_on'     => $rule->ends_on ?: null,
            'schedule'    => \SoftminalB2B\Support\Schedule::state($rule),
        ];
    }

    public static function objectLabel(string $scope, int $objectId): string
    {
        if ($scope === PriceRule::SCOPE_GLOBAL) {
            return __('Storewide', 'softminal-b2b-wholesale-for-woocommerce');
        }

        switch ($scope) {
            case PriceRule::SCOPE_PRODUCT:
                $product = function_exists('wc_get_product') ? wc_get_product($objectId) : null;
                return $product ? $product->get_name() : __('(deleted product)', 'softminal-b2b-wholesale-for-woocommerce');

            case PriceRule::SCOPE_CATEGORY:
            case PriceRule::SCOPE_TAG:
                $term = get_term($objectId);
                return ($term && !is_wp_error($term)) ? html_entity_decode($term->name, ENT_QUOTES, 'UTF-8') : __('(deleted term)', 'softminal-b2b-wholesale-for-woocommerce');

            case PriceRule::SCOPE_CUSTOMER:
                $user = get_userdata($objectId);
                return $user ? $user->display_name : __('(deleted customer)', 'softminal-b2b-wholesale-for-woocommerce');
        }

        /**
         * Label the target of a scope core does not own (the Dokan bridge's
         * `vendor` scope, whose `object_id` is a vendor user id → the store name).
         *
         * @param string $label    Empty default.
         * @param string $scope    The rule scope.
         * @param int    $objectId The scope's target id.
         */
        return (string) apply_filters('smb2b_rule_object_label', '', $scope, $objectId);
    }
}
