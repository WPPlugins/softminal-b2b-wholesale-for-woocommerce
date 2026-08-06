<?php

namespace SoftminalB2B\Import;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\PriceRule;

/**
 * Imports from B2BKing (H8).
 *
 * B2BKing keeps groups and rules as custom post types and the user's group on
 * user meta. Its rule model has two dimensions — who (group/user/everyone) and
 * what it applies to (all/product/category) — which map onto our (group_id ×
 * scope). We read everything from core tables directly, so the import works
 * with B2BKing deactivated and never touches its data.
 *
 * Faithful where the models line up; honest where they don't: rule types beyond
 * the three we support, and per-product rules targeting a single user (our
 * customer scope is store-wide), are reported as warnings rather than
 * silently approximated.
 */
class B2BKingImporter extends SourceImporter
{
    public function slug(): string
    {
        return 'b2bking';
    }

    public function label(): string
    {
        return __('B2BKing', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function isPresent(): bool
    {
        return $this->countPosts('b2bking_group') > 0 || $this->countPosts('b2bking_rule') > 0;
    }

    private function countPosts(string $type): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'trash'",
            $type
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        global $wpdb;

        $groups   = [];
        $users    = [];
        $rules    = [];
        $warnings = [];

        // --- Groups (b2bking_group CPT) -------------------------------------
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $groupPosts = $wpdb->get_results(
            "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'b2bking_group' AND post_status <> 'trash'"
        );

        foreach ($groupPosts as $g) {
            $groups[] = ['source_id' => (string) $g->ID, 'name' => (string) $g->post_title ?: ('Group #' . $g->ID)];
        }

        // --- Users (b2bking_customergroup meta) -----------------------------
        // A meta_key lookup is the only way to find B2BKing's group members, and
        // this runs once, on an admin-initiated migration — not a request path —
        // so the slow-query concern doesn't apply here.
        $memberIds = get_users([
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time migration read; see note above.
            'meta_key' => 'b2bking_customergroup',
            'fields'   => 'ID',
        ]);

        foreach ($memberIds as $userId) {
            $sourceGroup = (string) get_user_meta((int) $userId, 'b2bking_customergroup', true);

            if ($sourceGroup === '' || $sourceGroup === 'b2c') {
                continue;
            }

            $approved = get_user_meta((int) $userId, 'b2bking_account_approved', true);

            $users[] = [
                'user_id'         => (int) $userId,
                'source_group_id' => $sourceGroup,
                'status'          => $approved === 'no' ? 'pending' : 'approved',
            ];
        }

        // --- Rules (b2bking_rule CPT) ---------------------------------------
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rulePosts = $wpdb->get_col(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'b2bking_rule' AND post_status <> 'trash'"
        );

        foreach ($rulePosts as $ruleId) {
            $this->collectRule((int) $ruleId, $rules, $warnings);
        }

        return compact('groups', 'users', 'rules', 'warnings');
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     * @param array<int, string>               $warnings
     */
    private function collectRule(int $ruleId, array &$rules, array &$warnings): void
    {
        $what = (string) get_post_meta($ruleId, 'b2bking_rule_what', true);

        $typeMap = [
            'discount_percentage' => PriceRule::TYPE_PERCENT,
            'discount_amount'     => PriceRule::TYPE_AMOUNT_OFF,
            'fixed_price'         => PriceRule::TYPE_FIXED,
        ];

        if (!isset($typeMap[$what])) {
            $warnings[] = sprintf(
                /* translators: 1: rule id, 2: rule type */
                __('B2BKing rule #%1$d is a "%2$s" rule, which has no equivalent yet — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                $ruleId,
                $what ?: 'unknown'
            );
            return;
        }

        $value   = (float) get_post_meta($ruleId, 'b2bking_rule_howmuch', true);
        $minQty  = max(1, (int) get_post_meta($ruleId, 'b2bking_rule_quantity_value', true) ?: 1);
        $whoList = $this->tokens($ruleId, 'b2bking_rule_who', 'b2bking_rule_who_multiple_options');
        $applies = $this->tokens($ruleId, 'b2bking_rule_applies', 'b2bking_rule_applies_multiple_options');

        foreach ($whoList as $who) {
            [$whoKind, $whoId] = $this->parseToken($who);

            foreach ($applies as $target) {
                [$scope, $objectId] = $this->parseApplies($target);

                if ($scope === null) {
                    continue;
                }

                // Group targets map cleanly to a group rule.
                if ($whoKind === 'group') {
                    $rules[] = [
                        'source_key'      => 'rule:' . $ruleId . ':' . $target,
                        'source_group_id' => $whoId,
                        'customer_id'     => null,
                        'scope'           => $scope,
                        'object_id'       => $objectId,
                        'type'            => $typeMap[$what],
                        'value'           => $value,
                        'min_qty'         => $minQty,
                    ];
                    continue;
                }

                // "Everyone registered" fans out to every imported group.
                if (in_array($who, ['everyone_registered', 'everyone_registered_b2b'], true)) {
                    $rules[] = [
                        'source_key'      => 'rule:' . $ruleId . ':' . $target,
                        'source_group_id' => '*',
                        'customer_id'     => null,
                        'scope'           => $scope,
                        'object_id'       => $objectId,
                        'type'            => $typeMap[$what],
                        'value'           => $value,
                        'min_qty'         => $minQty,
                    ];
                    continue;
                }

                // A rule for one user maps to our customer scope — but that scope
                // is store-wide, so it can't also target a single product.
                if ($whoKind === 'user') {
                    if ($scope === PriceRule::SCOPE_GLOBAL) {
                        $rules[] = [
                            'source_key'      => 'rule:' . $ruleId . ':user:' . $whoId,
                            'source_group_id' => null,
                            'customer_id'     => (int) $whoId,
                            'scope'           => PriceRule::SCOPE_CUSTOMER,
                            'object_id'       => (int) $whoId,
                            'type'            => $typeMap[$what],
                            'value'           => $value,
                            'min_qty'         => $minQty,
                        ];
                    } else {
                        $warnings[] = sprintf(
                            /* translators: %d: rule id */
                            __('B2BKing rule #%d targets a single user and a specific product/category; a per-customer rule here applies store-wide, so it was skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                            $ruleId
                        );
                    }
                    continue;
                }

                $warnings[] = sprintf(
                    /* translators: 1: rule id, 2: who token */
                    __('B2BKing rule #%1$d targets "%2$s", which is not mapped — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $ruleId,
                    $who
                );
            }
        }
    }

    /**
     * Resolve a who/applies value into a token list, following the
     * multiple_options indirection.
     *
     * @return array<int, string>
     */
    private function tokens(int $ruleId, string $singleKey, string $multiKey): array
    {
        $value = (string) get_post_meta($ruleId, $singleKey, true);

        if ($value === 'multiple_options') {
            $multi = (string) get_post_meta($ruleId, $multiKey, true);

            return array_values(array_filter(array_map('trim', explode(',', $multi))));
        }

        return $value === '' ? [] : [$value];
    }

    /**
     * @return array{0:string, 1:string} [kind, id]
     */
    private function parseToken(string $token): array
    {
        if (strpos($token, 'group_') === 0) {
            return ['group', substr($token, 6)];
        }
        if (strpos($token, 'user_') === 0) {
            return ['user', substr($token, 5)];
        }

        return [$token, ''];
    }

    /**
     * @return array{0:?string, 1:int} [scope, objectId]
     */
    private function parseApplies(string $token): array
    {
        if ($token === 'cart_total' || $token === 'all') {
            return [PriceRule::SCOPE_GLOBAL, 0];
        }
        if (strpos($token, 'product_') === 0) {
            return [PriceRule::SCOPE_PRODUCT, (int) substr($token, 8)];
        }
        if (strpos($token, 'category_') === 0) {
            return [PriceRule::SCOPE_CATEGORY, (int) substr($token, 9)];
        }

        return [null, 0];
    }
}
