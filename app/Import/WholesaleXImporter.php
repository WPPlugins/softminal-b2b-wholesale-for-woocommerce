<?php

namespace SoftminalB2B\Import;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\PriceRule;

/**
 * Imports from WholesaleX (H8).
 *
 * WholesaleX uses no custom tables. Its model lives entirely in core storage:
 *
 *   - Roles ("customer roles")     → option `_wholesalex_roles`
 *                                    (assoc, keyed by slug; `_role_title` label).
 *   - A user's role               → user meta `__wholesalex_role` (role slug).
 *   - A user's approval status    → user meta `__wholesalex_status`
 *                                    (`active` | `pending` | `inactive`).
 *   - Wholesale pricing rules     → option `__wholesalex_pricing_rules`
 *                                    (assoc, keyed by rule id — the modern
 *                                    "Wholesale Pricing" engine, mirroring the
 *                                    dynamic-rules storage pattern).
 *
 * A pricing rule carries its own targeting: `product_filter` (what it applies
 * to) × `user_role_filter` (who gets it) × a `regular` adjustment and optional
 * quantity `tiers`. That maps onto our (group_id × scope × type/value/min_qty).
 *
 * We read only core options/meta, so the import works with WholesaleX
 * deactivated and never writes to its keys. Faithful where the models line up
 * (percentage / amount-off / fixed price, per product / category / global,
 * per role / everyone / single user); honest where they don't — cart, BOGO and
 * buy-x-get-y rules, and brand/attribute/SKU targeting, are reported as
 * warnings rather than silently approximated.
 */
class WholesaleXImporter extends SourceImporter
{
    private const ROLES_OPTION = '_wholesalex_roles';
    private const RULES_OPTION  = '__wholesalex_pricing_rules';
    private const ROLE_META     = '__wholesalex_role';
    private const STATUS_META    = '__wholesalex_status';

    /**
     * Built-in WholesaleX roles that are not real B2B customer groups
     * (guests and default retail buyers) — skipped so the import stays clean.
     */
    private const SKIP_ROLES = ['wholesalex_guest', 'wholesalex_b2c_users'];

    public function slug(): string
    {
        return 'wholesalex';
    }

    public function label(): string
    {
        return __('WholesaleX', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function isPresent(): bool
    {
        return !empty($this->roles()) || !empty($this->rules());
    }

    /**
     * Importable roles: slug => label, excluding WholesaleX's built-in
     * guest / B2C buckets.
     *
     * @return array<string, string>
     */
    private function roles(): array
    {
        $raw = $this->readOption(self::ROLES_OPTION);
        $out = [];

        if (is_array($raw)) {
            foreach ($raw as $slug => $info) {
                $slug = (string) $slug;

                if (in_array($slug, self::SKIP_ROLES, true)) {
                    continue;
                }

                $out[$slug] = is_array($info) && !empty($info['_role_title'])
                    ? (string) $info['_role_title']
                    : $slug;
            }
        }

        return $out;
    }

    /**
     * The raw `_wholesalex_roles` option (slug => role data, incl. `_restrictions`),
     * so the importer can read the per-role tax / quantity settings.
     *
     * @return array<string, array<string, mixed>>
     */
    private function rawRoles(): array
    {
        $raw = $this->readOption(self::ROLES_OPTION);

        return is_array($raw) ? $raw : [];
    }

    /**
     * Wholesale-pricing rules, keyed by rule id.
     *
     * @return array<string, array<string, mixed>>
     */
    private function rules(): array
    {
        $raw = $this->readOption(self::RULES_OPTION);

        return is_array($raw) ? $raw : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        $roles             = $this->roles();
        $rawRoles          = $this->rawRoles();
        $groups            = [];
        $users             = [];
        $rules             = [];
        $quantity_rules    = [];
        $bogo_rules        = [];
        $tax_exempt_groups = [];
        $method_gating     = [];
        $companies         = [];
        $quotes            = [];
        $warnings          = [];

        foreach ($roles as $slug => $label) {
            $groups[] = ['source_id' => $slug, 'name' => $label];

            // Per-role checkout & tax settings live in the role's _restrictions.
            $restrictions = is_array($rawRoles[$slug]['_restrictions'] ?? null)
                ? $rawRoles[$slug]['_restrictions']
                : [];

            $this->collectRoleTax($slug, $label, $restrictions, $tax_exempt_groups, $warnings);
            $this->collectRoleQuantity($slug, $restrictions, $quantity_rules, $warnings);

            // Per-role shipping + payment allow-lists live at the role's top level.
            $gating   = ['source_group_id' => $slug];
            $shipping = $rawRoles[$slug]['_shipping_methods'] ?? null;
            if (is_array($shipping) && !empty(array_filter($shipping))) {
                $methodIds = $this->shippingMethodIds($shipping);

                if (empty($methodIds)) {
                    $warnings[] = sprintf(
                        /* translators: %s: role name */
                        __('WholesaleX limits the shipping methods for role "%s", but those methods no longer exist in your shipping zones, so no restriction was imported. Set it by hand under Settings → Payment & shipping.', 'softminal-b2b-wholesale-for-woocommerce'),
                        $label
                    );
                } else {
                    $gating['shipping'] = $methodIds;
                }
            }

            $payments = $this->restrictedPaymentMethods($rawRoles[$slug] ?? [], $label, $warnings);
            if ($payments !== null) {
                $gating['payments'] = $payments;
            }

            if (count($gating) > 1) {
                $method_gating[] = $gating;
            }
        }

        // Role prices held on the product / category itself (not in a rule).
        $this->collectProductPrices($roles, $rules);

        $this->collectUsers($roles, $users);

        foreach ($this->rules() as $ruleId => $rule) {
            if (is_array($rule)) {
                $this->collectRule((string) $ruleId, $rule, $roles, $rules, $warnings);
            }
        }

        $this->collectBogo($roles, $bogo_rules, $warnings);
        $this->collectCompanies($roles, $companies);
        $this->collectQuotes($quotes);

        if (empty($groups)) {
            $warnings[] = __('No WholesaleX customer roles were found to import.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return compact('groups', 'users', 'rules', 'quantity_rules', 'bogo_rules', 'tax_exempt_groups', 'method_gating', 'companies', 'quotes', 'warnings');
    }

    /**
     * WholesaleX keeps the payment gateways a role may use in `_payment_methods`
     * (the on/off switches in the role editor). Once the key exists it is an
     * allow-list. It is only imported when it actually restricts the role —
     * i.e. an enabled gateway is missing from it — so a role with every gateway
     * switched on isn't frozen to today's list of gateways.
     *
     * @param array<string, mixed> $role
     * @param array<int, string>   $warnings
     * @return array<int, string>|null the allow-list, or null for "no restriction"
     */
    private function restrictedPaymentMethods(array $role, string $label, array &$warnings): ?array
    {
        if (!array_key_exists('_payment_methods', $role) || !is_array($role['_payment_methods'])) {
            return null;
        }

        $allowed = array_values(array_unique(array_filter(array_map('strval', $role['_payment_methods']), 'strlen')));

        if (empty($allowed)) {
            $warnings[] = sprintf(
                /* translators: %s: role name */
                __('WholesaleX has every payment method switched off for role "%s". Importing that would leave the group unable to pay, so no restriction was imported — set it by hand under Settings → Payment & shipping.', 'softminal-b2b-wholesale-for-woocommerce'),
                $label
            );
            return null;
        }

        $enabled = $this->enabledGatewayIds();

        // Unknown (WooCommerce not loaded) → keep the list rather than drop it.
        if (!empty($enabled) && empty(array_diff($enabled, $allowed))) {
            return null;
        }

        return $allowed;
    }

    /**
     * Ids of the payment gateways currently enabled in WooCommerce.
     *
     * @return array<int, string>
     */
    private function enabledGatewayIds(): array
    {
        if (!function_exists('WC') || !WC()->payment_gateways()) {
            return [];
        }

        $ids = [];
        foreach (WC()->payment_gateways()->payment_gateways() as $gateway) {
            if (isset($gateway->enabled) && $gateway->enabled === 'yes') {
                $ids[] = (string) $gateway->id;
            }
        }

        return $ids;
    }

    /**
     * WholesaleX stores a role's allowed shipping methods as shipping-zone
     * *instance* ids ("3", "7"). Our gating matches a rate's base method id
     * ("flat_rate"), so each instance is resolved to its method; copying the
     * instance ids verbatim would match nothing and remove every rate.
     *
     * @param array<int, mixed> $instanceIds
     * @return array<int, string>
     */
    private function shippingMethodIds(array $instanceIds): array
    {
        $out = [];

        foreach (array_filter($instanceIds) as $value) {
            $value = (string) $value;

            // Tolerate a "method:instance" rate id.
            if (strpos($value, ':') !== false) {
                $out[] = (string) strtok($value, ':');
                continue;
            }

            if (!ctype_digit($value) || !class_exists('\WC_Shipping_Zones')) {
                continue;
            }

            $method = \WC_Shipping_Zones::get_shipping_method((int) $value);

            if (is_object($method) && !empty($method->id)) {
                $out[] = (string) $method->id;
            }
        }

        return array_values(array_unique(array_filter($out)));
    }

    /**
     * WholesaleX's per-product role pricing, held on the product/variation:
     * `{role}_base_price` / `{role}_sale_price` (an absolute price → a fixed
     * rule; the sale price wins when set) and `{role}_tiers` quantity tiers
     * (rows of `_discount_type` amount|percentage|fixed_price, `_discount_amount`,
     * `_min_quantity`). Categories carry the same `{role}_tiers` as term meta.
     *
     * @param array<string, string>            $roles importable role slugs
     * @param array<int, array<string, mixed>> $rules
     */
    private function collectProductPrices(array $roles, array &$rules): void
    {
        global $wpdb;

        foreach (array_keys($roles) as $slug) {
            $slug = (string) $slug;

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s) AND meta_value <> ''",
                $slug . '_base_price',
                $slug . '_sale_price'
            ));

            $prices = [];
            foreach ($rows as $row) {
                $kind = substr((string) $row->meta_key, -11) === '_sale_price' ? 'sale' : 'base';
                $prices[(int) $row->post_id][$kind] = (float) $row->meta_value;
            }

            foreach ($prices as $productId => $price) {
                $fixed = ($price['sale'] ?? 0) > 0 ? $price['sale'] : ($price['base'] ?? 0);

                if ($productId <= 0 || $fixed <= 0) {
                    continue;
                }

                $rules[] = [
                    'source_key'      => 'whxprod:' . $productId . ':fixed',
                    'source_group_id' => $slug,
                    'customer_id'     => null,
                    'scope'           => PriceRule::SCOPE_PRODUCT,
                    'object_id'       => (int) $productId,
                    'type'            => PriceRule::TYPE_FIXED,
                    'value'           => (float) $fixed,
                    'min_qty'         => 1,
                ];
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $productIds = $wpdb->get_col($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s",
                $slug . '_tiers'
            ));

            foreach ($productIds as $productId) {
                $this->emitTiers('whxprod', $slug, PriceRule::SCOPE_PRODUCT, (int) $productId, get_post_meta((int) $productId, $slug . '_tiers', true), $rules);
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $termIds = $wpdb->get_col($wpdb->prepare(
                "SELECT tm.term_id FROM {$wpdb->termmeta} tm
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = 'product_cat'
                 WHERE tm.meta_key = %s",
                $slug . '_tiers'
            ));

            foreach ($termIds as $termId) {
                $this->emitTiers('whxcat', $slug, PriceRule::SCOPE_CATEGORY, (int) $termId, get_term_meta((int) $termId, $slug . '_tiers', true), $rules);
            }
        }
    }

    /**
     * One price rule per filled-in quantity tier row.
     *
     * @param mixed                            $tiers
     * @param array<int, array<string, mixed>> $rules
     */
    private function emitTiers(string $prefix, string $slug, string $scope, int $objectId, $tiers, array &$rules): void
    {
        $types = [
            'amount'      => PriceRule::TYPE_AMOUNT_OFF,
            'percentage'  => PriceRule::TYPE_PERCENT,
            'fixed_price' => PriceRule::TYPE_FIXED,
            'fixed'       => PriceRule::TYPE_FIXED,
        ];

        if ($objectId <= 0 || !is_array($tiers)) {
            return;
        }

        foreach ($tiers as $tier) {
            if (!is_array($tier)) {
                continue;
            }

            $type   = (string) ($tier['_discount_type'] ?? '');
            $amount = (float) ($tier['_discount_amount'] ?? 0);
            $minQty = (int) ($tier['_min_quantity'] ?? 0);

            if (!isset($types[$type]) || $amount <= 0 || $minQty < 1) {
                continue;
            }

            $rules[] = [
                'source_key'      => $prefix . ':' . $objectId . ':q' . $minQty . ':' . $types[$type],
                'source_group_id' => $slug,
                'customer_id'     => null,
                'scope'           => $scope,
                'object_id'       => $objectId,
                'type'            => $types[$type],
                'value'           => $amount,
                'min_qty'         => $minQty,
            ];
        }
    }

    /**
     * WholesaleX RAQ quotes (Pro add-on): the `wholesalex_quote` CPT, one per
     * customer (post_author), with line items in `__wholesalex_quote_data['items']`.
     *
     * @param array<int, array<string, mixed>> $quotes
     */
    private function collectQuotes(array &$quotes): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            "SELECT ID, post_author FROM {$wpdb->posts} WHERE post_type = 'wholesalex_quote' AND post_status <> 'trash'"
        );

        foreach ($rows as $row) {
            $userId = (int) $row->post_author;
            if ($userId <= 0) {
                continue;
            }

            $data     = get_post_meta((int) $row->ID, '__wholesalex_quote_data', true);
            $rawItems = (is_array($data) && isset($data['items']) && is_array($data['items'])) ? $data['items'] : [];

            $items = [];
            foreach ($rawItems as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $productId = (int) ($item['product_id'] ?? 0);
                if ($productId <= 0) {
                    continue;
                }
                $items[] = [
                    'product_id'    => $productId,
                    'variation_id'  => (int) ($item['variation_id'] ?? 0) ?: null,
                    'quantity'      => max(1, (int) ($item['quantity'] ?? 1)),
                    'offered_price' => isset($item['unit_price']) && $item['unit_price'] !== '' ? (float) $item['unit_price'] : null,
                ];
            }

            if (empty($items)) {
                continue;
            }

            $quotes[] = [
                'source_key' => 'whxquote:' . $row->ID,
                'user_id'    => $userId,
                'status'     => $this->mapQuoteStatus((string) get_post_meta((int) $row->ID, '__wholesalex_quote_status', true)),
                'items'      => $items,
            ];
        }
    }

    /**
     * Map a WholesaleX quote status onto ours.
     */
    private function mapQuoteStatus(string $status): string
    {
        switch ($status) {
            case 'accepted':
                return 'accepted';
            case 'rejected':
            case 'declined':
                return 'declined';
            case 'expired':
                return 'expired';
            case 'offered':
            case 'make_offer':
                return 'offered';
            case 'pending':
            default:
                return 'submitted';
        }
    }

    /**
     * WholesaleX sub-accounts (Pro add-on): a parent user with sub-accounts
     * (`__wholesalex_parent_id` on each sub) → one company per parent, parent as
     * admin and sub-accounts as buyers. Mirrors the B2BKing company model.
     *
     * @param array<string, string>            $roles importable role slugs
     * @param array<int, array<string, mixed>> $companies
     */
    private function collectCompanies(array $roles, array &$companies): void
    {
        $subIds = get_users([
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time migration read.
            'meta_key' => '__wholesalex_parent_id',
            'fields'   => 'ID',
        ]);

        $byParent = [];
        foreach ($subIds as $subId) {
            $parentId = (int) get_user_meta((int) $subId, '__wholesalex_parent_id', true);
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

            $role = (string) get_user_meta($parentId, '__wholesalex_role', true);

            $companyMembers = [['user_id' => (int) $parentId, 'role' => 'admin']];
            foreach ($members as $memberId) {
                $companyMembers[] = ['user_id' => $memberId, 'role' => 'buyer'];
            }

            $companies[] = [
                'source_key'      => 'whxco:' . $parentId,
                'name'            => (string) $name,
                'source_group_id' => isset($roles[$role]) ? $role : null,
                'vat_number'      => null,
                'members'         => $companyMembers,
            ];
        }
    }

    /**
     * WholesaleX dynamic rules (`__wholesalex_dynamic_rules`) — a flat list.
     *
     * @return array<int, array<string, mixed>>
     */
    private function dynamicRules(): array
    {
        $raw = $this->readOption('__wholesalex_dynamic_rules');

        return is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];
    }

    /**
     * WholesaleX "Buy X get one free" dynamic rules → our BOGO rules (buy N of a
     * product/category, get 1 free of the same). One rule per target × role.
     *
     * @param array<string, string>            $roles slug => label (importable)
     * @param array<int, array<string, mixed>> $bogo
     * @param array<int, string>               $warnings
     */
    private function collectBogo(array $roles, array &$bogo, array &$warnings): void
    {
        foreach ($this->dynamicRules() as $index => $rule) {
            // WholesaleX writes 'no' for a rule that was switched off — a
            // non-empty string, so it must be tested as a flag, not for emptiness.
            if (($rule['_rule_type'] ?? '') !== 'buy_x_get_one' || !$this->isYes($rule['_rule_status'] ?? '')) {
                continue;
            }

            $data   = is_array($rule['buy_x_get_one'] ?? null) ? $rule['buy_x_get_one'] : [];
            $buyQty = (int) ($data['_minimum_purchase_count'] ?? 0);
            if ($buyQty < 1) {
                continue;
            }

            $title    = (string) ($rule['_rule_title'] ?? 'WholesaleX BOGO');
            $ruleId   = (string) ($rule['id'] ?? $index);
            $repeat   = ($data['_per_cart_once'] ?? 'no') !== 'yes';
            $targets  = $this->bogoTargets($rule, $title, $warnings);
            $recipients = $this->bogoRecipients($rule, $roles, $title, $warnings);

            if (empty($targets) || empty($recipients)) {
                continue;
            }

            foreach ($targets as [$buyType, $buyId]) {
                foreach ($recipients as $recipient) {
                    $bogo[] = [
                        'source_key'        => 'whxbogo:' . $ruleId . ':' . $buyType . ':' . $buyId,
                        'source_group_id'   => $recipient,
                        'title'             => $title,
                        'buy_type'          => $buyType,
                        'buy_id'            => $buyId,
                        'buy_qty'           => $buyQty,
                        'reward_type'       => 'free',
                        'reward_qty'        => 1,
                        'reward_value'      => 0,
                        'reward_scope'      => 'same',
                        'reward_product_id' => 0,
                        'repeat_reward'     => $repeat,
                    ];
                }
            }
        }
    }

    /**
     * The buy targets of a dynamic rule → [buy_type, buy_id] pairs. "All products"
     * has no equivalent (a BOGO rule needs a concrete trigger) → warning.
     *
     * @param array<string, mixed> $rule
     * @param array<int, string>   $warnings
     * @return array<int, array{0:string, 1:int}>
     */
    private function bogoTargets(array $rule, string $title, array &$warnings): array
    {
        $filter = (string) ($rule['_product_filter'] ?? '');

        if ($filter === 'products_in_list') {
            return array_map(
                static fn ($id) => [\SoftminalB2B\Models\BogoRule::BUY_PRODUCT, (int) $id],
                $this->itemValues($rule['products_in_list'] ?? [])
            );
        }

        if ($filter === 'cat_in_list') {
            return array_map(
                static fn ($id) => [\SoftminalB2B\Models\BogoRule::BUY_CATEGORY, (int) $id],
                $this->itemValues($rule['cat_in_list'] ?? [])
            );
        }

        $warnings[] = sprintf(
            /* translators: 1: rule name, 2: filter */
            __('WholesaleX BOGO "%1$s" targets by "%2$s", which a BOGO rule here can’t use (it needs a specific product or category) — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
            $title,
            $filter ?: 'all products'
        );

        return [];
    }

    /**
     * The roles a dynamic rule is for → source group ids ('*' = every group).
     *
     * @param array<string, mixed>  $rule
     * @param array<string, string> $roles
     * @param array<int, string>    $warnings
     * @return array<int, string>
     */
    private function bogoRecipients(array $rule, array $roles, string $title, array &$warnings): array
    {
        $for = (string) ($rule['_rule_for'] ?? '');

        if (in_array($for, ['all', 'all_users', 'all_roles'], true)) {
            return ['*'];
        }

        if ($for === 'specific_roles') {
            $out = [];
            foreach ($this->itemValues($rule['specific_roles'] ?? [], 'string') as $value) {
                $slug = strpos((string) $value, 'role_') === 0 ? substr((string) $value, 5) : (string) $value;
                // WholesaleX stores either the slug or role_{slug}; accept whichever matches.
                if (isset($roles[$value])) {
                    $out[] = (string) $value;
                } elseif (isset($roles[$slug])) {
                    $out[] = $slug;
                }
            }
            return $out;
        }

        $warnings[] = sprintf(
            /* translators: 1: rule name, 2: audience */
            __('WholesaleX BOGO "%1$s" is for "%2$s", which is not mapped (BOGO applies per customer group) — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
            $title,
            $for ?: 'unknown'
        );

        return [];
    }

    /**
     * Read a WholesaleX restriction value, preferring the nested block it now
     * uses and falling back to the legacy flat key (mirrors WholesaleX's own
     * reader). $nestedPath is a dot path inside the nested block.
     *
     * @param array<string, mixed> $restrictions
     * @param string               $nestedKey   e.g. '_tax_rule' | '_checkout_restriction'
     * @param string               $nestedPath  e.g. 'tax_exempted' | 'quantity.min'
     * @param string               $flatKey     e.g. '_tax_exempted' | '_min_quantity'
     * @return mixed
     */
    private function restriction(array $restrictions, string $nestedKey, string $nestedPath, string $flatKey)
    {
        $nested = is_array($restrictions[$nestedKey] ?? null) ? $restrictions[$nestedKey] : [];
        $cursor = $nested;

        foreach (explode('.', $nestedPath) as $segment) {
            if (is_array($cursor) && array_key_exists($segment, $cursor)) {
                $cursor = $cursor[$segment];
            } else {
                $cursor = null;
                break;
            }
        }

        if ($cursor !== null && $cursor !== '') {
            return $cursor;
        }

        return $restrictions[$flatKey] ?? null;
    }

    /**
     * Role tax exemption → our per-group tax-exempt setting. WholesaleX only
     * exempts when the tax rule is switched on, set to "exempt", and applies to
     * all products in every country; a group exemption here is unconditional,
     * so a narrower rule is reported rather than widened.
     *
     * @param array<string, mixed> $restrictions
     * @param array<int, string>   $taxExemptGroups
     * @param array<int, string>   $warnings
     */
    private function collectRoleTax(string $slug, string $label, array $restrictions, array &$taxExemptGroups, array &$warnings): void
    {
        if (!$this->isYes($this->restriction($restrictions, '_tax_rule', 'tax_exempted', '_tax_exempted'))) {
            return;
        }

        $data = is_array($restrictions['_tax_rule'] ?? null) ? $restrictions['_tax_rule'] : [];

        // Mirrors WholesaleX: the flat `_tax_enabled` key wins, then the nested
        // `enabled`, and a rule with neither counts as enabled.
        if (array_key_exists('_tax_enabled', $restrictions)) {
            $enabled = $this->isYes($restrictions['_tax_enabled']);
        } elseif (array_key_exists('enabled', $data)) {
            $enabled = $this->isYes($data['enabled']);
        } else {
            $enabled = true;
        }

        if (!$enabled) {
            return;
        }

        $countries = $data['countries'] ?? $restrictions['_tax_exempted_country'] ?? $restrictions['_exempted_country'] ?? [];
        $filter    = (string) ($data['filter'] ?? $restrictions['_tax_filter'] ?? '');

        $allProducts  = in_array($filter, ['all', 'all_products'], true);
        $allCountries = empty($this->itemValues($countries, 'string'));

        if ($allProducts && $allCountries) {
            $taxExemptGroups[] = $slug;
            return;
        }

        $warnings[] = sprintf(
            /* translators: %s: role name */
            __('WholesaleX exempts role "%s" from tax only for certain products or countries. A group exemption here covers everything, so it was skipped — set it up by hand if the whole group should be exempt.', 'softminal-b2b-wholesale-for-woocommerce'),
            $label
        );
    }

    private function isYes($value): bool
    {
        return in_array($value, ['yes', '1', 1, true], true);
    }

    /**
     * Role min/max quantity and min/max order value → one whole-order rule for
     * the role.
     *
     * @param array<string, mixed>             $restrictions
     * @param array<int, array<string, mixed>> $quantityRules
     * @param array<int, string>               $warnings
     */
    private function collectRoleQuantity(string $slug, array $restrictions, array &$quantityRules, array &$warnings): void
    {
        $minQty = null;
        $maxQty = null;
        $minVal = null;
        $maxVal = null;

        if ($this->isYes($this->restriction($restrictions, '_checkout_restriction', 'quantity.enabled', '_enable_min_max_quantity'))) {
            $min = (int) $this->restriction($restrictions, '_checkout_restriction', 'quantity.min', '_min_quantity');
            $max = (int) $this->restriction($restrictions, '_checkout_restriction', 'quantity.max', '_max_quantity');
            $minQty = $min > 0 ? $min : null;
            $maxQty = $max > 0 ? $max : null;
        }

        if ($this->isYes($this->restriction($restrictions, '_checkout_restriction', 'order_value.enabled', '_enable_min_max_order_value'))) {
            $min = (float) $this->restriction($restrictions, '_checkout_restriction', 'order_value.min', '_min_order_value');
            $minVal = $min > 0 ? $min : null;

            $max = (float) $this->restriction($restrictions, '_checkout_restriction', 'order_value.max', '_max_order_value');
            $maxVal = $max > 0 ? $max : null;
        }

        if ($minQty === null && $maxQty === null && $minVal === null && $maxVal === null) {
            return;
        }

        $quantityRules[] = [
            'source_key'      => 'whxqty:' . $slug,
            'source_group_id' => $slug,
            'scope'           => \SoftminalB2B\Models\QuantityRule::SCOPE_GLOBAL,
            'object_id'       => 0,
            'min_qty'         => $minQty,
            'max_qty'         => $maxQty,
            'step_qty'        => null,
            'min_order_value' => $minVal,
            'max_order_value' => $maxVal,
        ];
    }

    /**
     * @param array<string, string>            $roles
     * @param array<int, array<string, mixed>> $users
     */
    private function collectUsers(array $roles, array &$users): void
    {
        if (empty($roles)) {
            return;
        }

        // A meta_key lookup is the only way to find role members; this runs once,
        // on an admin-initiated migration (not a request path), so the slow-query
        // concern doesn't apply.
        $memberIds = get_users([
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time migration read; see note above.
            'meta_key' => self::ROLE_META,
            'fields'   => 'ID',
        ]);

        foreach ($memberIds as $userId) {
            $sourceRole = (string) get_user_meta((int) $userId, self::ROLE_META, true);

            if ($sourceRole === '' || !isset($roles[$sourceRole])) {
                continue;
            }

            $users[] = [
                'user_id'         => (int) $userId,
                'source_group_id' => $sourceRole,
                'status'          => $this->mapStatus((string) get_user_meta((int) $userId, self::STATUS_META, true)),
            ];
        }
    }

    private function mapStatus(string $status): string
    {
        // WholesaleX: active | pending | inactive. Our applicant flow has no
        // "inactive", so a deactivated account is treated as still pending.
        return $status === 'active' ? 'approved' : 'pending';
    }

    /**
     * @param array<string, mixed>             $rule
     * @param array<string, string>            $roles
     * @param array<int, array<string, mixed>> $rules
     * @param array<int, string>               $warnings
     */
    private function collectRule(string $ruleId, array $rule, array $roles, array &$rules, array &$warnings): void
    {
        $ruleType = (string) ($rule['rule_type'] ?? 'wholesale_pricing');
        $title    = (string) ($rule['title'] ?? $ruleId);

        // Only the price-adjustment rule types map to our per-line price rules.
        if (!in_array($ruleType, ['wholesale_pricing', 'product_discount'], true)) {
            $warnings[] = sprintf(
                /* translators: 1: rule name, 2: rule type */
                __('WholesaleX rule "%1$s" is a "%2$s" rule, which has no equivalent yet — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                $title,
                $ruleType
            );
            return;
        }

        // Inactive rules import as nothing (we only ever create active rules).
        if (($rule['status'] ?? 'inactive') !== 'active') {
            $warnings[] = sprintf(
                /* translators: %s: rule name */
                __('WholesaleX rule "%s" is inactive — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                $title
            );
            return;
        }

        // Conditions (cart total / quantity / weight) and excluded products have
        // no equivalent on a price rule here; importing the rule without them
        // would discount orders and products WholesaleX never did.
        if (!empty($rule['conditions']['tiers']) || !empty($this->itemValues($rule['exclude_products'] ?? []))) {
            $warnings[] = sprintf(
                /* translators: %s: rule name */
                __('WholesaleX rule "%s" has cart conditions or excluded products, which a price rule here can’t express. Importing it would discount more than WholesaleX did, so it was skipped — recreate it by hand.', 'softminal-b2b-wholesale-for-woocommerce'),
                $title
            );
            return;
        }

        // The rule's schedule carries over; one that has already ended is dead.
        $schedule = is_array($rule['schedule'] ?? null) ? $rule['schedule'] : [];
        $startsOn = $this->scheduleDate($schedule['start_date'] ?? '');
        $endsOn   = $this->scheduleDate($schedule['end_date'] ?? '');

        if ($endsOn !== null && $endsOn < wp_date('Y-m-d')) {
            $warnings[] = sprintf(
                /* translators: %s: rule name */
                __('WholesaleX rule "%s" has already ended — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                $title
            );
            return;
        }

        $targets = $this->targets($rule, $title, $warnings);
        if (empty($targets)) {
            return;
        }

        $recipients = $this->recipients($rule, $roles, $title, $warnings);
        if (empty($recipients)) {
            return;
        }

        // A rule's adjustments = the "regular" tier (qty 1) plus any quantity
        // tiers. Each becomes a price rule per target × recipient.
        $adjustments = $this->adjustments($rule);

        if (empty($adjustments)) {
            $warnings[] = sprintf(
                /* translators: %s: rule name */
                __('WholesaleX rule "%s" has no discount amount set — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                $title
            );
            return;
        }

        foreach ($adjustments as $adj) {
            $adj['starts_on'] = $startsOn;
            $adj['ends_on']   = $endsOn;

            foreach ($targets as $target) {
                foreach ($recipients as $recipient) {
                    $this->emit($ruleId, $target, $recipient, $adj, $rules);
                }
            }
        }
    }

    /**
     * A WholesaleX schedule date (stored Y-m-d, site timezone) or null.
     *
     * @param mixed $value
     */
    private function scheduleDate($value): ?string
    {
        $value = is_scalar($value) ? substr(trim((string) $value), 0, 10) : '';

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    /**
     * What the rule applies to → a list of [scope, object_id].
     *
     * @param array<string, mixed> $rule
     * @param array<int, string>   $warnings
     * @return array<int, array{0:string, 1:int}>
     */
    private function targets(array $rule, string $title, array &$warnings): array
    {
        $filter = (string) ($rule['product_filter'] ?? 'all_products');

        if ($filter === 'all_products') {
            return [[PriceRule::SCOPE_GLOBAL, 0]];
        }

        if ($filter === 'specific_products') {
            return array_map(
                static fn ($id) => [PriceRule::SCOPE_PRODUCT, $id],
                $this->itemValues($rule['products'] ?? [])
            );
        }

        if ($filter === 'specific_categories') {
            return array_map(
                static fn ($id) => [PriceRule::SCOPE_CATEGORY, $id],
                $this->itemValues($rule['categories'] ?? [])
            );
        }

        $warnings[] = sprintf(
            /* translators: 1: rule name, 2: filter type */
            __('WholesaleX rule "%1$s" targets by %2$s, which is not supported yet — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
            $title,
            $filter
        );

        return [];
    }

    /**
     * Who the rule is for → a list of recipient descriptors:
     *   ['group' => source_role_slug] | ['group' => '*'] | ['customer' => user_id]
     *
     * @param array<string, mixed>  $rule
     * @param array<string, string> $roles
     * @param array<int, string>    $warnings
     * @return array<int, array<string, mixed>>
     */
    private function recipients(array $rule, array $roles, string $title, array &$warnings): array
    {
        $filter = (string) ($rule['user_role_filter'] ?? 'all_b2b');

        // "Everyone" variants fan out to every imported B2B group.
        if (in_array($filter, ['all', 'all_users', 'all_b2b'], true)) {
            return [['group' => '*']];
        }

        if ($filter === 'specific_roles') {
            $out = [];

            foreach ($this->itemValues($rule['user_roles'] ?? [], 'string') as $slug) {
                if (isset($roles[$slug])) {
                    $out[] = ['group' => (string) $slug];
                }
            }

            if (empty($out)) {
                $warnings[] = sprintf(
                    /* translators: %s: rule name */
                    __('WholesaleX rule "%s" targets only roles that were not imported — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $title
                );
            }

            return $out;
        }

        if ($filter === 'specific_users') {
            return array_map(
                static fn ($id) => ['customer' => (int) $id],
                $this->itemValues($rule['specific_users'] ?? [])
            );
        }

        $warnings[] = sprintf(
            /* translators: 1: rule name, 2: filter type */
            __('WholesaleX rule "%1$s" is for "%2$s", which is not mapped — skipped.', 'softminal-b2b-wholesale-for-woocommerce'),
            $title,
            $filter
        );

        return [];
    }

    /**
     * Regular adjustment + quantity tiers → [type, value, min_qty] rows.
     *
     * @param array<string, mixed> $rule
     * @return array<int, array{type:string, value:float, min_qty:int}>
     */
    private function adjustments(array $rule): array
    {
        $out = [];

        // A wholesale_pricing rule keeps its amount under `regular`; a
        // product_discount rule keeps it under `product_discount`.
        $block   = ($rule['rule_type'] ?? '') === 'product_discount' ? 'product_discount' : 'regular';
        $regular = is_array($rule[$block] ?? null) ? $rule[$block] : [];
        if (($regular['amount'] ?? '') !== '') {
            $out[] = [
                'type'    => $this->mapType((string) ($regular['amount_type'] ?? 'percentage')),
                'value'   => (float) $regular['amount'],
                'min_qty' => 1,
            ];
        }

        foreach ((array) ($rule['tiers'] ?? []) as $tier) {
            if (!is_array($tier) || ($tier['amount'] ?? '') === '') {
                continue;
            }

            $out[] = [
                'type'    => $this->mapType((string) ($tier['amount_type'] ?? 'percentage')),
                'value'   => (float) $tier['amount'],
                'min_qty' => max(1, (int) ($tier['min_qty'] ?? 1)),
            ];
        }

        return $out;
    }

    private function mapType(string $amountType): string
    {
        switch ($amountType) {
            case 'amount':
                return PriceRule::TYPE_AMOUNT_OFF;
            case 'fixed':
                return PriceRule::TYPE_FIXED;
            case 'percentage':
            default:
                return PriceRule::TYPE_PERCENT;
        }
    }

    /**
     * @param array{0:string, 1:int}          $target
     * @param array<string, mixed>            $recipient
     * @param array{type:string, value:float, min_qty:int} $adj
     * @param array<int, array<string, mixed>> $rules
     */
    private function emit(string $ruleId, array $target, array $recipient, array $adj, array &$rules): void
    {
        [$scope, $objectId] = $target;

        $key = 'whx:' . $ruleId . ':' . $scope . ':' . $objectId . ':q' . $adj['min_qty'] . ':' . $adj['type'];

        if (isset($recipient['customer'])) {
            // A single-user rule maps to our store-wide customer scope, so it
            // cannot also narrow to one product/category.
            if ($scope !== PriceRule::SCOPE_GLOBAL) {
                return;
            }

            $rules[] = [
                'source_key'      => $key . ':user:' . $recipient['customer'],
                'source_group_id' => null,
                'customer_id'     => (int) $recipient['customer'],
                'scope'           => PriceRule::SCOPE_CUSTOMER,
                'object_id'       => (int) $recipient['customer'],
                'type'            => $adj['type'],
                'value'           => $adj['value'],
                'min_qty'         => $adj['min_qty'],
                'starts_on'       => $adj['starts_on'] ?? null,
                'ends_on'         => $adj['ends_on'] ?? null,
            ];
            return;
        }

        $rules[] = [
            'source_key'      => $key,
            'source_group_id' => $recipient['group'],
            'customer_id'     => null,
            'scope'           => $scope,
            'object_id'       => $objectId,
            'type'            => $adj['type'],
            'value'           => $adj['value'],
            'min_qty'         => $adj['min_qty'],
            'starts_on'       => $adj['starts_on'] ?? null,
            'ends_on'         => $adj['ends_on'] ?? null,
        ];
    }

    /**
     * Pull integer/string values out of WholesaleX's MultiSelect {name, value}
     * item lists (it also tolerates a plain scalar list).
     *
     * @param mixed  $items
     * @param string $cast 'int' | 'string'
     * @return array<int, int|string>
     */
    private function itemValues($items, string $cast = 'int'): array
    {
        $out = [];

        foreach ((array) $items as $item) {
            $value = is_array($item) ? ($item['value'] ?? null) : $item;

            if ($value === null || $value === '') {
                continue;
            }

            $out[] = $cast === 'string' ? (string) $value : (int) $value;
        }

        return array_values(array_filter($out, static fn ($v) => $v !== 0 && $v !== ''));
    }
}
