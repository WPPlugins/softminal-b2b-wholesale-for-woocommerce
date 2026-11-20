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
    /**
     * "Who" tokens meaning every logged-in / B2B customer. B2BKing Pro writes
     * `all_registered` ("All logged-in users"); older versions wrote
     * `everyone_registered`. Each fans out to every imported group.
     */
    private const EVERYONE = ['all_registered', 'everyone_registered', 'everyone_registered_b2b'];

    /**
     * Whole-order minimums / maximums gathered while reading the rules, keyed by
     * source group id. Only one whole-order rule applies per group here, so
     * B2BKing's separate cart-total rules are merged into one row per group.
     *
     * @var array<string, array<string, float|int|null>>
     */
    private array $orderRules = [];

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
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'",
            $type
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        global $wpdb;

        $groups           = [];
        $users            = [];
        $rules            = [];
        $quantity_rules   = [];
        $tax_exempt_groups = [];
        $visibility       = [];
        $method_gating    = [];
        $companies        = [];
        $quotes           = [];
        $warnings         = [];

        $this->orderRules = [];

        // --- Groups (b2bking_group CPT) -------------------------------------
        // B2BKing itself only ever reads published groups, rules and offers: a
        // draft is a disabled one (and an auto-draft is an abandoned "Add new"
        // screen), so importing anything else would switch on what was off.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $groupPosts = $wpdb->get_results(
            "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'b2bking_group' AND post_status = 'publish'"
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

            // 'no' is what B2BKing writes for a customer moved to B2C — they
            // are retail shoppers, not members of a group.
            if (in_array($sourceGroup, ['', 'b2c', 'no'], true)) {
                continue;
            }

            $approved = get_user_meta((int) $userId, 'b2bking_account_approved', true);

            $users[] = [
                'user_id'         => (int) $userId,
                'source_group_id' => $sourceGroup,
                'status'          => $approved === 'no' ? 'pending' : 'approved',
            ];
        }

        // Applicants still waiting for approval have no group yet, so the group
        // lookup above never sees them. Carry them over as pending.
        $this->collectPendingApplicants($users);

        // --- Rules (b2bking_rule CPT) ---------------------------------------
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rulePosts = $wpdb->get_col(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'b2bking_rule' AND post_status = 'publish'"
        );

        $groupSourceIds = array_map(static fn ($g) => (string) $g['source_id'], $groups);

        foreach ($rulePosts as $ruleId) {
            $this->collectRule((int) $ruleId, $groupSourceIds, $rules, $quantity_rules, $tax_exempt_groups, $visibility, $warnings);
        }

        // One merged whole-order rule per group (cart-total minimums / maximums).
        foreach ($this->orderRules as $gid => $fields) {
            $quantity_rules[] = array_merge([
                'source_key'      => 'qorder',
                'source_group_id' => (string) $gid,
                'scope'           => \SoftminalB2B\Models\QuantityRule::SCOPE_GLOBAL,
                'object_id'       => 0,
                'min_qty'         => null,
                'max_qty'         => null,
                'step_qty'        => null,
                'min_order_value' => null,
                'max_order_value' => null,
            ], $fields);
        }

        // --- Per-group product prices + tiers (product meta, not rule CPT) ----
        // A whole second pricing source B2BKing keeps directly on the product:
        // fixed per-group price + quantity price tiers.
        $this->collectProductPrices($groupSourceIds, $rules, $warnings);

        // --- Product-level min/max/step (held per group on the product) ------
        $this->collectProductQuantities($groupSourceIds, $quantity_rules);

        // --- Catalog visibility ---------------------------------------------
        // What logged-out visitors may see is B2BKing's "guest access
        // restriction" setting (hide prices by default). Its *plugin status*
        // ('b2b' vs 'hybrid') is something else — whether B2B features apply to
        // every user or only to B2B users — and is 'b2b' on a fresh install, so
        // it must never be read as "private catalogue".
        switch ((string) get_option('b2bking_guest_access_restriction_setting', 'hide_prices')) {
            case 'hide_website':
            case 'hide_website_completely':
                $visibility['full_private'] = true;
                break;
            case 'hide_prices':
            case 'replace_prices_quote':
                $visibility['hide_prices_guests'] = true;
                break;
        }
        $this->collectCategoryVisibility($groupSourceIds, $visibility);

        // --- Per-group payment/shipping method gating -----------------------
        $this->collectMethodGating($groupSourceIds, $method_gating, $warnings);

        // --- Companies / sub-accounts (+ per-company credit) ----------------
        $this->collectCompanies($companies, $warnings);

        // --- Offers → quotes (line items; conversations not migrated) --------
        $this->collectQuotes($quotes, $warnings);

        return compact('groups', 'users', 'rules', 'quantity_rules', 'tax_exempt_groups', 'visibility', 'method_gating', 'companies', 'quotes', 'warnings');
    }

    /**
     * B2BKing marks a registration awaiting approval with
     * `b2bking_account_approved = 'no'` and only assigns the group on approval.
     *
     * @param array<int, array<string, mixed>> $users
     */
    private function collectPendingApplicants(array &$users): void
    {
        $seen = [];
        foreach ($users as $user) {
            $seen[(int) $user['user_id']] = true;
        }

        $pendingIds = get_users([
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time migration read.
            'meta_key'   => 'b2bking_account_approved',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one-time migration read.
            'meta_value' => 'no',
            'fields'     => 'ID',
        ]);

        foreach ($pendingIds as $userId) {
            if (isset($seen[(int) $userId])) {
                continue;
            }

            $users[] = [
                'user_id'         => (int) $userId,
                'source_group_id' => '',
                'status'          => 'pending',
            ];
        }
    }

    /**
     * B2BKing "offers" (merchant-created quotes) → our quotes, one per targeted
     * customer. Line items live in `b2bking_offer_details` as
     * "item;quantity;price|item;quantity;price", where the item is `product_{id}`
     * (picked with the product selector) or free text. The targeted customers
     * are a comma-separated list of usernames. Group-only offers (no named
     * customers) and the RFQ conversation threads are not migrated.
     *
     * @param array<int, array<string, mixed>> $quotes
     * @param array<int, string>               $warnings
     */
    private function collectQuotes(array &$quotes, array &$warnings): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $offerIds = $wpdb->get_col(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'b2bking_offer' AND post_status = 'publish'"
        );

        $groupOnly = 0;
        $textOnly  = 0;

        foreach ($offerIds as $offerId) {
            $details = (string) get_post_meta((int) $offerId, 'b2bking_offer_details', true);
            $items   = $this->parseOfferItems($details);

            if (empty($items)) {
                if (trim($details) !== '') {
                    $textOnly++;
                }
                continue;
            }

            $userIds = $this->offerUserIds((string) get_post_meta((int) $offerId, 'b2bking_category_users_textarea', true));

            if (empty($userIds)) {
                $groupOnly++;
                continue;
            }

            foreach ($userIds as $userId) {
                $quotes[] = [
                    'source_key' => 'bkoffer:' . $offerId . ':' . $userId,
                    'user_id'    => $userId,
                    'status'     => 'offered',
                    'items'      => $items,
                ];
            }
        }

        if ($groupOnly > 0) {
            $warnings[] = sprintf(
                /* translators: %d: number of offers */
                _n(
                    '%d B2BKing offer targets a whole group rather than named customers. A quote here belongs to one customer, so it was skipped — re-issue it to the customers who need it.',
                    '%d B2BKing offers target whole groups rather than named customers. A quote here belongs to one customer, so they were skipped — re-issue them to the customers who need them.',
                    $groupOnly,
                    'softminal-b2b-wholesale-for-woocommerce'
                ),
                $groupOnly
            );
        }

        if ($textOnly > 0) {
            $warnings[] = sprintf(
                /* translators: %d: number of offers */
                _n(
                    '%d B2BKing offer lists its items as free text rather than store products. A quote line here needs a product, so it was skipped — recreate it by hand.',
                    '%d B2BKing offers list their items as free text rather than store products. A quote line here needs a product, so they were skipped — recreate them by hand.',
                    $textOnly,
                    'softminal-b2b-wholesale-for-woocommerce'
                ),
                $textOnly
            );
        }
    }

    /**
     * B2BKing stores the customers an offer is for as usernames (the visible
     * text of its user picker), not ids.
     *
     * @return array<int, int>
     */
    private function offerUserIds(string $userList): array
    {
        $ids = [];

        foreach (array_filter(array_map('trim', explode(',', $userList))) as $login) {
            $user = get_user_by('login', $login);

            if ($user) {
                $ids[] = (int) $user->ID;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Parse B2BKing's "item;quantity;price|..." offer line items. Only items
     * picked from the catalogue (`product_{id}`) can become quote lines; free-text
     * items have no product to attach to, so they are dropped.
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseOfferItems(string $details): array
    {
        $items = [];

        foreach (array_filter(explode('|', $details)) as $line) {
            $parts = explode(';', $line);
            $item  = trim((string) ($parts[0] ?? ''));

            if (!preg_match('/^product_(\d+)$/', $item, $m)) {
                continue;
            }

            $postId = (int) $m[1];
            $type   = get_post_type($postId);

            if ($type === 'product_variation') {
                $productId   = (int) wp_get_post_parent_id($postId);
                $variationId = $postId;
            } elseif ($type === 'product') {
                $productId   = $postId;
                $variationId = null;
            } else {
                continue;
            }

            if ($productId <= 0) {
                continue;
            }

            $price = trim((string) ($parts[2] ?? ''));

            $items[] = [
                'product_id'    => $productId,
                'variation_id'  => $variationId,
                'quantity'      => max(1, (int) ($parts[1] ?? 1)),
                'offered_price' => $price !== '' ? (float) $price : null,
            ];
        }

        return $items;
    }

    /**
     * B2BKing gates methods per group via post meta on the group:
     * `b2bking_group_payment_method_{gatewayId}` = '1'|'0' (0 = hidden). We map
     * payment gating to our allow-list only when the group is actually restricted
     * (has at least one hidden gateway). Shipping keys concatenate method+instance
     * ids ambiguously, so a restricted shipping set is reported for manual review.
     *
     * @param array<int, string>               $groupSourceIds b2bking group post ids
     * @param array<int, array<string, mixed>> $gating
     * @param array<int, string>               $warnings
     */
    private function collectMethodGating(array $groupSourceIds, array &$gating, array &$warnings): void
    {
        $shippingRestricted = false;

        foreach ($groupSourceIds as $groupId) {
            $meta = get_post_meta((int) $groupId);
            if (!is_array($meta)) {
                continue;
            }

            $allowedPayments = [];
            $paymentDenied   = false;

            foreach ($meta as $key => $values) {
                $value = is_array($values) ? (string) reset($values) : (string) $values;

                if (strpos($key, 'b2bking_group_payment_method_') === 0) {
                    $gateway = substr($key, strlen('b2bking_group_payment_method_'));
                    if ($value === '0') {
                        $paymentDenied = true;
                    } elseif ($gateway !== '') {
                        $allowedPayments[] = $gateway;
                    }
                } elseif (strpos($key, 'b2bking_group_shipping_method_') === 0 && $value === '0') {
                    $shippingRestricted = true;
                }
            }

            // Only record an allow-list when the group is genuinely restricted.
            if ($paymentDenied) {
                $gating[] = [
                    'source_group_id' => (string) $groupId,
                    'payments'        => array_values(array_unique($allowedPayments)),
                ];
            }
        }

        if ($shippingRestricted) {
            $warnings[] = __('B2BKing restricts shipping methods for one or more groups. B2B Suite gates shipping too, but the method ids differ, so set the shipping allow-lists by hand under Settings → Payment & shipping.', 'softminal-b2b-wholesale-for-woocommerce');
        }
    }

    /**
     * B2BKing models a company as a parent user with sub-accounts (user meta
     * `b2bking_account_parent` on each sub-account). Group them by parent → one
     * company per parent, with the parent as admin and sub-accounts as buyers.
     *
     * @param array<int, array<string, mixed>> $companies
     * @param array<int, string>               $warnings
     */
    private function collectCompanies(array &$companies, array &$warnings): void
    {
        // All sub-accounts point at their parent (company owner) here.
        $subIds = get_users([
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time migration read.
            'meta_key' => 'b2bking_account_parent',
            'fields'   => 'ID',
        ]);

        $byParent = [];
        foreach ($subIds as $subId) {
            $parentId = (int) get_user_meta((int) $subId, 'b2bking_account_parent', true);
            if ($parentId > 0) {
                $byParent[$parentId][] = (int) $subId;
            }
        }

        foreach ($byParent as $parentId => $members) {
            $parent = get_userdata($parentId);
            if (!$parent) {
                continue;
            }

            $name = get_user_meta($parentId, 'billing_company', true);
            $name = $name !== '' ? $name : ($parent->display_name ?: $parent->user_login);

            $group = (string) get_user_meta($parentId, 'b2bking_customergroup', true);

            $companyMembers = [['user_id' => (int) $parentId, 'role' => 'admin']];
            foreach ($members as $memberId) {
                $companyMembers[] = ['user_id' => $memberId, 'role' => 'buyer'];
            }

            $companies[] = [
                'source_key'      => 'bkco:' . $parentId,
                'name'            => (string) $name,
                'source_group_id' => ($group !== '' && $group !== 'b2c') ? $group : null,
                // B2BKing keeps the VAT number in a merchant-defined custom
                // registration field, so there is no fixed key to read it from.
                'vat_number'      => null,
                'members'         => $companyMembers,
                // Net terms / credit: our credit is per company, so it rides the
                // company owner's B2BKing credit limit + consumed balance.
                'credit'          => $this->companyCredit($parentId),
            ];
        }

        $this->warnStandaloneCredit(array_keys($byParent), $warnings);
    }

    /**
     * The company owner's credit limit + consumed balance, or null if none.
     *
     * @return array<string, mixed>|null
     */
    private function companyCredit(int $userId): ?array
    {
        $limit = (float) get_user_meta($userId, 'b2bking_user_credit_limit', true);

        if ($limit <= 0) {
            return null;
        }

        return [
            'limit'      => $limit,
            'consumed'   => (float) get_user_meta($userId, 'b2bking_user_credit_consumed_balance', true),
            'terms_days' => 30,
        ];
    }

    /**
     * B2BKing credit can sit on any user; ours is per company. Report the count
     * of credit-holding users that aren't company owners rather than dropping
     * them silently.
     *
     * @param array<int, int>    $companyOwnerIds
     * @param array<int, string> $warnings
     */
    private function warnStandaloneCredit(array $companyOwnerIds, array &$warnings): void
    {
        $owners = array_flip(array_map('intval', $companyOwnerIds));

        $creditUsers = get_users([
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time migration read.
            'meta_key' => 'b2bking_user_credit_limit',
            'fields'   => 'ID',
        ]);

        $count = 0;
        foreach ($creditUsers as $uid) {
            if (isset($owners[(int) $uid])) {
                continue;
            }
            if ((float) get_user_meta((int) $uid, 'b2bking_user_credit_limit', true) > 0) {
                $count++;
            }
        }

        if ($count > 0) {
            $warnings[] = sprintf(
                /* translators: %d: number of customers */
                _n(
                    '%d customer has a credit limit but is not a company account. B2B Suite runs credit per company, so create a company for them (or ignore) to carry the limit over.',
                    '%d customers have credit limits but are not company accounts. B2B Suite runs credit per company, so create companies for them (or ignore) to carry the limits over.',
                    $count,
                    'softminal-b2b-wholesale-for-woocommerce'
                ),
                $count
            );
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     * @param array<int, string>               $warnings
     */
    private function collectRule(int $ruleId, array $groupSourceIds, array &$rules, array &$quantityRules, array &$taxExemptGroups, array &$visibility, array &$warnings): void
    {
        $what = (string) get_post_meta($ruleId, 'b2bking_rule_what', true);

        // Order quantity constraints map to our quantity_rules table.
        if (in_array($what, ['minimum_order', 'maximum_order', 'required_multiple'], true)) {
            $this->collectQuantityRule($ruleId, $what, $groupSourceIds, $quantityRules, $warnings);
            return;
        }

        // Tax exemption maps to our per-group tax-exempt setting.
        if (in_array($what, ['tax_exemption', 'tax_exemption_user'], true)) {
            $this->collectTaxExemption($ruleId, $taxExemptGroups, $warnings);
            return;
        }

        // Hidden prices map to our hide-prices-for-guests visibility setting.
        if ($what === 'hidden_price') {
            $this->collectHiddenPrice($ruleId, $visibility, $warnings);
            return;
        }

        // Free shipping has no direct rule, but there's a clean manual path.
        if ($what === 'free_shipping') {
            $warnings[] = sprintf(
                /* translators: %d: rule id */
                __('B2BKing free-shipping rule #%d wasn’t imported. Recreate it with WooCommerce’s built-in Free Shipping method and restrict it to this group under Settings → Payment & shipping.', 'softminal-b2b-wholesale-for-woocommerce'),
                $ruleId
            );
            return;
        }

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
        $whoList = $this->tokens($ruleId, 'b2bking_rule_who', 'b2bking_rule_who_multiple_options');
        $applies = $this->tokens($ruleId, 'b2bking_rule_applies', 'b2bking_rule_applies_multiple_options');

        // A rule can carry conditions ("only when the cart total is over 500").
        // The one shape a price rule here can express is a minimum quantity of
        // the product itself; anything else would turn a conditional discount
        // into an unconditional one, so the rule is reported instead.
        $minQty = $this->minQtyFromConditions($ruleId, $applies);

        if ($minQty === null) {
            $warnings[] = sprintf(
                /* translators: %d: rule id */
                __('B2BKing rule #%d only applies under conditions (cart total, category quantity, …) that a price rule here can’t express. Importing it would discount every order, so it was skipped — recreate it by hand.', 'softminal-b2b-wholesale-for-woocommerce'),
                $ruleId
            );
            return;
        }

        if ($this->warnUnmappedTargets($ruleId, $applies, $warnings)) {
            return;
        }

        foreach ($whoList as $who) {
            [$whoKind, $whoId] = $this->parseToken($who);

            // Guests (`user_0`) have no account, so there is no customer to
            // attach a price rule to.
            if ($who === 'user_0') {
                $warnings[] = sprintf(
                    /* translators: %d: rule id */
                    __('B2BKing rule #%d gives a discount to logged-out visitors. Price rules here are for customer groups, so it was skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $ruleId
                );
                continue;
            }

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
                if (in_array($who, self::EVERYONE, true)) {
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
     * The minimum quantity a rule's conditions amount to: 1 when it has none,
     * N+1 for a lone "product quantity greater than N" on product targets, and
     * null when the conditions can't be expressed as a quantity break.
     *
     * Conditions are stored as "name;operator;number|name;operator;number".
     *
     * @param array<int, string> $applies
     */
    private function minQtyFromConditions(int $ruleId, array $applies): ?int
    {
        $conditions = [];

        foreach (explode('|', (string) get_post_meta($ruleId, 'b2bking_rule_conditions', true)) as $condition) {
            $parts = array_map('trim', explode(';', $condition));

            // A row with no number was never filled in; B2BKing ignores it too.
            if (count($parts) < 3 || $parts[0] === '' || $parts[2] === '') {
                continue;
            }

            $conditions[] = $parts;
        }

        if (empty($conditions)) {
            return 1;
        }

        if (count($conditions) > 1) {
            return null;
        }

        [$name, $operator, $number] = $conditions[0];

        if ($name !== 'product_quantity' || $operator !== 'greater' || !is_numeric($number)) {
            return null;
        }

        foreach ($applies as $target) {
            if (strpos($target, 'product_') !== 0) {
                return null;
            }
        }

        return max(1, (int) $number + 1);
    }

    /**
     * A B2BKing minimum_order / maximum_order / required_multiple rule → one of
     * our quantity rules per who × applies target.
     *
     * @param array<int, array<string, mixed>> $quantityRules
     * @param array<int, string>               $warnings
     */
    private function collectQuantityRule(int $ruleId, string $what, array $groupSourceIds, array &$quantityRules, array &$warnings): void
    {
        // Kept as a float: an order-value minimum can carry decimals (99.50).
        $howmuch = (float) get_post_meta($ruleId, 'b2bking_rule_howmuch', true);
        // 'quantity' = measured in pieces, 'value' = measured in currency.
        $measure = (string) get_post_meta($ruleId, 'b2bking_rule_quantity_value', true);

        if ($howmuch <= 0) {
            return;
        }

        $whoList = $this->tokens($ruleId, 'b2bking_rule_who', 'b2bking_rule_who_multiple_options');
        $applies = $this->tokens($ruleId, 'b2bking_rule_applies', 'b2bking_rule_applies_multiple_options');

        if ($this->warnUnmappedTargets($ruleId, $applies, $warnings)) {
            return;
        }

        $fields = $this->quantityFields($what, $howmuch, $measure);

        foreach ($whoList as $who) {
            [$whoKind, $whoId] = $this->parseToken($who);

            if ($whoKind === 'group') {
                $sourceGroup = $whoId;
            } elseif (in_array($who, self::EVERYONE, true)) {
                $sourceGroup = '*';
            } else {
                $warnings[] = sprintf(
                    /* translators: 1: rule id, 2: who token */
                    __('B2BKing quantity rule #%1$d targets "%2$s", which a quantity rule here can’t scope to — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $ruleId,
                    $who
                );
                continue;
            }

            foreach ($applies as $target) {
                [$scope, $objectId] = $this->parseApplies($target);

                if ($scope === null) {
                    continue;
                }

                // Cart total → the group's single whole-order rule.
                if ($scope === PriceRule::SCOPE_GLOBAL) {
                    if ($what === 'required_multiple') {
                        $warnings[] = sprintf(
                            /* translators: %d: rule id */
                            __('B2BKing rule #%d requires every product to be bought in multiples. A pack size here is set per product or category, so it was skipped — add it to the products that need it.', 'softminal-b2b-wholesale-for-woocommerce'),
                            $ruleId
                        );
                        continue;
                    }

                    foreach ($sourceGroup === '*' ? $groupSourceIds : [$sourceGroup] as $gid) {
                        $this->mergeOrderRule((string) $gid, $fields);
                    }
                    continue;
                }

                // B2BKing counts a category minimum / maximum across the whole
                // category, and a value limit across the line; a product or
                // category rule here limits each product's quantity instead.
                $perProductQuantity = $what === 'required_multiple'
                    || ($scope === PriceRule::SCOPE_PRODUCT && $measure !== 'value');

                if (!$perProductQuantity) {
                    $warnings[] = sprintf(
                        /* translators: %d: rule id */
                        __('B2BKing rule #%d limits the total quantity or value ordered from a category (or the value of one product). A quantity rule here limits each product’s quantity, so it was skipped — set it up by hand.', 'softminal-b2b-wholesale-for-woocommerce'),
                        $ruleId
                    );
                    continue;
                }

                $quantityRules[] = array_merge([
                    'source_key'      => 'qrule:' . $ruleId . ':' . $target,
                    'source_group_id' => $sourceGroup,
                    'scope'           => $scope,
                    'object_id'       => $objectId,
                    'min_qty'         => null,
                    'max_qty'         => null,
                    'step_qty'        => null,
                    'min_order_value' => null,
                ], $fields);
            }
        }
    }

    /**
     * Fold one cart-total rule into the group's whole-order rule. Where several
     * rules set the same limit B2BKing keeps the loosest (smallest minimum,
     * largest maximum), so the merge does too.
     *
     * @param array<string, float|int> $fields
     */
    private function mergeOrderRule(string $gid, array $fields): void
    {
        foreach ($fields as $key => $value) {
            $current = $this->orderRules[$gid][$key] ?? null;

            if ($current === null) {
                $this->orderRules[$gid][$key] = $value;
                continue;
            }

            $this->orderRules[$gid][$key] = strpos($key, 'min_') === 0 ? min($current, $value) : max($current, $value);
        }
    }

    /**
     * Report a rule whose "applies to" is something a rule here can't target
     * (everything except a list, a pasted id list, product tags). Returns true
     * when the rule should be skipped.
     *
     * @param array<int, string> $applies
     * @param array<int, string> $warnings
     */
    private function warnUnmappedTargets(int $ruleId, array $applies, array &$warnings): bool
    {
        foreach ($applies as $target) {
            [$scope] = $this->parseApplies($target);

            if ($scope === null) {
                $warnings[] = sprintf(
                    /* translators: %d: rule id */
                    __('B2BKing rule #%d applies to a selection (everything except a list, product tags, or pasted ids) that a rule here can’t target — skipped. Recreate it by hand.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $ruleId
                );
                return true;
            }
        }

        return false;
    }

    /**
     * Map a quantity rule type + amount to our quantity-rule columns.
     *
     * @return array<string, float|int>
     */
    private function quantityFields(string $what, float $howmuch, string $measure): array
    {
        if ($what === 'minimum_order') {
            return $measure === 'value'
                ? ['min_order_value' => $howmuch]
                : ['min_qty' => (int) $howmuch];
        }

        if ($what === 'maximum_order') {
            return $measure === 'value'
                ? ['max_order_value' => $howmuch]
                : ['max_qty' => (int) $howmuch];
        }

        // required_multiple → pack/step size.
        return ['step_qty' => (int) $howmuch];
    }

    /**
     * A B2BKing tax_exemption / tax_exemption_user rule → our per-group
     * tax-exempt flag. Only whole-account (cart-wide) group exemptions map; a
     * product/category-scoped or per-user exemption is reported, not guessed.
     *
     * @param array<int, string> $taxExemptGroups source group ids to exempt
     * @param array<int, string> $warnings
     */
    private function collectTaxExemption(int $ruleId, array &$taxExemptGroups, array &$warnings): void
    {
        $whoList = $this->tokens($ruleId, 'b2bking_rule_who', 'b2bking_rule_who_multiple_options');
        $applies = $this->tokens($ruleId, 'b2bking_rule_applies', 'b2bking_rule_applies_multiple_options');

        // A user exemption has no "applies to" (B2BKing hides the field, so any
        // value left in it is stale) and can be set to only *display* prices
        // without tax while still charging it — that is not an exemption.
        $isUserRule = (string) get_post_meta($ruleId, 'b2bking_rule_what', true) === 'tax_exemption_user';

        if ($isUserRule && (string) get_post_meta($ruleId, 'b2bking_rule_showtax', true) === 'display_only') {
            $warnings[] = sprintf(
                /* translators: %d: rule id */
                __('B2BKing tax rule #%d only changes how prices are displayed (tax is still charged), so no exemption was imported for it.', 'softminal-b2b-wholesale-for-woocommerce'),
                $ruleId
            );
            return;
        }

        foreach ($isUserRule ? [] : $applies as $target) {
            [$scope] = $this->parseApplies($target);
            if ($scope !== null && $scope !== PriceRule::SCOPE_GLOBAL) {
                $warnings[] = sprintf(
                    /* translators: %d: rule id */
                    __('B2BKing tax-exemption rule #%d is limited to specific products/categories; B2B Suite exempts a whole customer group, so it was skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $ruleId
                );
                return;
            }
        }

        // B2BKing only exempts buyers in the rule's countries, and can require a
        // validated VAT number. A group exemption here is unconditional, so it
        // is only a faithful copy when the rule had neither restriction.
        if ((string) get_post_meta($ruleId, 'b2bking_rule_requires', true) === 'validated_vat') {
            $warnings[] = sprintf(
                /* translators: %d: rule id */
                __('B2BKing tax-exemption rule #%d only applies to customers with a validated VAT number. Exempting the whole group would drop tax for everyone in it, so it was skipped — turn on VIES reverse charge under Settings → Tax instead.', 'softminal-b2b-wholesale-for-woocommerce'),
                $ruleId
            );
            return;
        }

        if (!$this->coversEverySellingCountry((string) get_post_meta($ruleId, 'b2bking_rule_countries', true))) {
            $warnings[] = sprintf(
                /* translators: %d: rule id */
                __('B2BKing tax-exemption rule #%d only applies in some countries. A group exemption here applies everywhere, so it was skipped — set it up by hand if the whole group should be exempt.', 'softminal-b2b-wholesale-for-woocommerce'),
                $ruleId
            );
            return;
        }

        foreach ($whoList as $who) {
            [$kind, $id] = $this->parseToken($who);

            if ($kind === 'group') {
                $taxExemptGroups[] = $id;
            } else {
                $warnings[] = sprintf(
                    /* translators: 1: rule id, 2: who token */
                    __('B2BKing tax-exemption rule #%1$d applies to "%2$s"; B2B Suite exempts whole groups, so it was skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $ruleId,
                    $who
                );
            }
        }
    }

    /**
     * Whether a rule's comma-separated country list includes every country the
     * store sells to — i.e. the country restriction restricts nothing.
     */
    private function coversEverySellingCountry(string $countryList): bool
    {
        $listed = array_filter(array_map('trim', explode(',', strtoupper($countryList))));

        if (empty($listed) || !function_exists('WC') || !WC()->countries) {
            return false;
        }

        $selling = array_keys((array) WC()->countries->get_allowed_countries());

        return !empty($selling) && empty(array_diff($selling, $listed));
    }

    /**
     * A B2BKing hidden_price rule → our hide-prices-for-guests setting when it
     * targets logged-out visitors. Per-group price hiding has no equivalent
     * (we hide prices from non-B2B viewers, not from a specific logged-in group).
     *
     * @param array<string, mixed> $visibility
     * @param array<int, string>   $warnings
     */
    private function collectHiddenPrice(int $ruleId, array &$visibility, array &$warnings): void
    {
        foreach ($this->tokens($ruleId, 'b2bking_rule_who', 'b2bking_rule_who_multiple_options') as $who) {
            if ($who === 'user_0') {
                $visibility['hide_prices_guests'] = true;
            } else {
                $warnings[] = sprintf(
                    /* translators: 1: rule id, 2: who token */
                    __('B2BKing hides prices for "%2$s" (rule #%1$d); B2B Suite hides prices from logged-out visitors — set per-group price hiding by hand if needed.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $ruleId,
                    $who
                );
            }
        }
    }

    /**
     * B2BKing stores per-group category visibility as term meta on product_cat:
     * `b2bking_group_{gid} = '0'` means the category is hidden from that group
     * (only while B2BKing's own visibility feature is switched on).
     * Collect those into our group→hidden-categories map.
     *
     * @param array<int, string>   $groupSourceIds imported group ids
     * @param array<string, mixed> $visibility
     */
    private function collectCategoryVisibility(array $groupSourceIds, array &$visibility): void
    {
        if (empty($groupSourceIds)) {
            return;
        }

        // B2BKing only applies category visibility when its "all products
        // visible to all users" setting is switched off (it is on by default).
        // With it on, leftover term meta hides nothing, so neither should we.
        if ((int) get_option('b2bking_all_products_visible_all_users_setting', 1) === 1) {
            return;
        }

        global $wpdb;

        $wanted = array_flip(array_map('strval', $groupSourceIds));

        // One join to read only product_cat term meta of the hidden-per-group shape.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            "SELECT tm.term_id, tm.meta_key
             FROM {$wpdb->termmeta} tm
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = 'product_cat'
             WHERE tm.meta_key LIKE 'b2bking_group_%' AND tm.meta_value = '0'"
        );

        foreach ($rows as $row) {
            if (!preg_match('/^b2bking_group_(.+)$/', (string) $row->meta_key, $m)) {
                continue;
            }
            $gid = $m[1];

            if ($gid === 'b2c' || $gid === '0' || !isset($wanted[$gid])) {
                continue;
            }

            $visibility['group_hidden_categories'][$gid][] = (int) $row->term_id;
        }
    }

    /**
     * B2BKing's per-group product pricing lives on the product itself, not in the
     * rule CPT: a fixed per-group price (`b2bking_regular_product_price_group_{gid}`
     * / `b2bking_sale_product_price_group_{gid}`) and quantity price tiers
     * (`b2bking_product_pricetiers_group_{gid}` = "qty:price;qty:price;"). Each
     * becomes a product-scoped price rule (tiers → one rule per quantity break).
     *
     * @param array<int, string>               $groupSourceIds imported group ids
     * @param array<int, array<string, mixed>> $rules
     * @param array<int, string>               $warnings
     */
    private function collectProductPrices(array $groupSourceIds, array &$rules, array &$warnings): void
    {
        if (empty($groupSourceIds)) {
            return;
        }

        global $wpdb;

        $wanted = array_flip(array_map('strval', $groupSourceIds));

        // Tiers are stored as a discount percentage when this option is on, else
        // as an absolute price.
        $tiersArePercent = (int) get_option('b2bking_enter_percentage_tiered_setting', 0) === 1;

        // One scan of the meta table for all three per-group price key shapes.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
             WHERE meta_key LIKE 'b2bking_regular_product_price_group_%'
                OR meta_key LIKE 'b2bking_sale_product_price_group_%'
                OR meta_key LIKE 'b2bking_product_pricetiers_group_%'"
        );

        // Accumulate per product+group so a fixed price and its tiers combine.
        $byProductGroup = [];
        foreach ($rows as $row) {
            if (!preg_match('/^b2bking_(regular_product_price|sale_product_price|product_pricetiers)_group_(.+)$/', (string) $row->meta_key, $m)) {
                continue;
            }
            [$kind, $gid] = [$m[1], $m[2]];

            if (!isset($wanted[$gid]) || $gid === 'b2c') {
                continue;
            }

            $byProductGroup[(int) $row->post_id][$gid][$kind] = (string) $row->meta_value;
        }

        foreach ($byProductGroup as $productId => $groups) {
            foreach ($groups as $gid => $data) {
                $this->emitProductPriceRules((int) $productId, (string) $gid, $data, $tiersArePercent, $rules);
            }
        }

        $this->warnPerUserProductPrices($warnings);
    }

    /**
     * @param array<string, string>            $data  regular_product_price / sale_product_price / product_pricetiers
     * @param array<int, array<string, mixed>> $rules
     */
    private function emitProductPriceRules(int $productId, string $gid, array $data, bool $tiersArePercent, array &$rules): void
    {
        // Fixed per-group price: the sale price is what the buyer pays if set,
        // otherwise the group regular price.
        $sale = isset($data['sale_product_price']) ? (float) $data['sale_product_price'] : 0.0;
        $reg  = isset($data['regular_product_price']) ? (float) $data['regular_product_price'] : 0.0;
        $fixed = $sale > 0 ? $sale : $reg;

        if ($fixed > 0) {
            $rules[] = [
                'source_key'      => 'gprice:' . $productId . ':fixed',
                'source_group_id' => $gid,
                'customer_id'     => null,
                'scope'           => PriceRule::SCOPE_PRODUCT,
                'object_id'       => $productId,
                'type'            => PriceRule::TYPE_FIXED,
                'value'           => $fixed,
                'min_qty'         => 1,
            ];
        }

        // Quantity price tiers: "qty:price;qty:price;".
        foreach (array_filter(explode(';', (string) ($data['product_pricetiers'] ?? ''))) as $tier) {
            $parts = explode(':', $tier);
            if (!isset($parts[1])) {
                continue;
            }

            $qty   = (int) $parts[0];
            $value = (float) $parts[1];

            if ($qty < 1 || $value <= 0) {
                continue;
            }

            $rules[] = [
                'source_key'      => 'gtier:' . $productId . ':q' . $qty,
                'source_group_id' => $gid,
                'customer_id'     => null,
                'scope'           => PriceRule::SCOPE_PRODUCT,
                'object_id'       => $productId,
                'type'            => $tiersArePercent ? PriceRule::TYPE_PERCENT : PriceRule::TYPE_FIXED,
                'value'           => $value,
                'min_qty'         => $qty,
            ];
        }
    }

    /**
     * B2BKing's product-level min / max / step is held per group on the product
     * or variation: `b2bking_quantity_product_min_{gid}` / `_max_{gid}` /
     * `_step_{gid}`. Each product+group carrying any of them becomes one product
     * quantity rule for that group. The feature sits behind a B2BKing setting
     * that is off by default; while off, B2BKing ignores the values, so we do too.
     *
     * @param array<int, string>               $groupSourceIds imported group ids
     * @param array<int, array<string, mixed>> $quantityRules
     */
    private function collectProductQuantities(array $groupSourceIds, array &$quantityRules): void
    {
        if (empty($groupSourceIds) || (int) get_option('b2bking_disable_product_level_minmaxstep_setting', 1) === 1) {
            return;
        }

        global $wpdb;

        $wanted = array_flip(array_map('strval', $groupSourceIds));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
             WHERE (meta_key LIKE 'b2bking_quantity_product_min_%'
                OR meta_key LIKE 'b2bking_quantity_product_max_%'
                OR meta_key LIKE 'b2bking_quantity_product_step_%')
               AND meta_value <> ''"
        );

        $byProductGroup = [];
        foreach ($rows as $row) {
            if (!preg_match('/^b2bking_quantity_product_(min|max|step)_(.+)$/', (string) $row->meta_key, $m)) {
                continue;
            }
            [$kind, $gid] = [$m[1], $m[2]];

            // The `_b2c` variant is for retail shoppers, who have no group here.
            if (!isset($wanted[$gid])) {
                continue;
            }

            $byProductGroup[(int) $row->post_id][$gid][$kind] = (int) $row->meta_value;
        }

        foreach ($byProductGroup as $productId => $groups) {
            foreach ($groups as $gid => $data) {
                $min  = (int) ($data['min'] ?? 0);
                $max  = (int) ($data['max'] ?? 0);
                $step = (int) ($data['step'] ?? 0);

                if ($min < 1 && $max < 1 && $step < 1) {
                    continue;
                }

                $quantityRules[] = [
                    'source_key'      => 'pqty:' . $productId,
                    'source_group_id' => (string) $gid,
                    'scope'           => \SoftminalB2B\Models\QuantityRule::SCOPE_PRODUCT,
                    'object_id'       => (int) $productId,
                    'min_qty'         => $min > 0 ? $min : null,
                    'max_qty'         => $max > 0 ? $max : null,
                    'step_qty'        => $step > 0 ? $step : null,
                    'min_order_value' => null,
                ];
            }
        }
    }

    /**
     * B2BKing also supports per-user (not per-group) product prices/tiers. Our
     * per-customer scope is store-wide, so it can't price one product for one
     * user — report the count rather than silently dropping them.
     *
     * @param array<int, string> $warnings
     */
    private function warnPerUserProductPrices(array &$warnings): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->postmeta}
             WHERE meta_key LIKE 'b2bking_regular_price_user_%'
                OR meta_key LIKE 'b2bking_sale_price_user_%'
                OR meta_key LIKE 'b2bking_product_pricetiers_user_%'"
        );

        if ($count > 0) {
            $warnings[] = sprintf(
                /* translators: %d: number of per-customer product prices */
                _n(
                    '%d per-customer product price was found. B2B Suite prices per customer group (store-wide), not per product for one customer, so it was skipped — set these up by hand if needed.',
                    '%d per-customer product prices were found. B2B Suite prices per customer group (store-wide), not per product for one customer, so they were skipped — set these up by hand if needed.',
                    $count,
                    'softminal-b2b-wholesale-for-woocommerce'
                ),
                $count
            );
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
