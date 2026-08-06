<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Compat\Multilingual;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Support\Tier;

class PriceRulesController extends Controller
{
    /**
     * Every price-rule scope is available in Free. The pricing Resolver runs
     * entirely in the free plugin and already resolves all of these — global,
     * product, category, tag and per-customer — so none of them may be locked.
     * (Pro sells company accounts, net terms, quoting and the rest of the B2B
     * suite, not scope depth.)
     */
    private const FREE_SCOPES = [
        PriceRule::SCOPE_GLOBAL,
        PriceRule::SCOPE_PRODUCT,
        PriceRule::SCOPE_CATEGORY,
        PriceRule::SCOPE_TAG,
        PriceRule::SCOPE_CUSTOMER,
    ];

    public function index(\WP_REST_Request $request, $params = [])
    {
        $page    = max(1, (int) $request->get_param('page'));
        $perPage = min(100, max(1, (int) ($request->get_param('per_page') ?: 20)));

        $query = PriceRule::query();

        $groupId = $request->get_param('group_id');

        if ($groupId !== null && $groupId !== '') {
            $query = $query->andWhere('group_id', '=', (int) $groupId);
        }

        $scope = sanitize_key((string) $request->get_param('scope'));

        if ($scope !== '' && in_array($scope, PriceRule::scopes(), true)) {
            $query = $query->andWhere('scope', '=', $scope);
        }

        $active = $request->get_param('active');

        if ($active !== null && $active !== '') {
            $query = $query->andWhere('active', '=', (int) (bool) $active);
        }

        $result = $query->orderBy('priority', 'DESC')->paginate($perPage, $page);

        $presented = [];

        foreach ($result['data'] as $rule) {
            $presented[] = $this->present($rule);
        }

        return $this->success([
            'rules'    => $presented,
            'total'    => (int) $result['meta']['total'],
            'page'     => (int) $result['meta']['current_page'],
            'per_page' => (int) $result['meta']['per_page'],
            'scopes'   => $this->scopeOptions(),
            'types'    => $this->typeOptions(),
            'tier'     => Tier::toArray(),
        ]);
    }

    public function store(\WP_REST_Request $request, $params = [])
    {
        $validation = $this->validateRule($request);

        if (is_string($validation)) {
            return $this->error($validation, 422);
        }

        $rule = PriceRule::create($validation);

        return $this->success(
            ['rule' => $this->present($rule)],
            __('Price rule saved.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    public function update(\WP_REST_Request $request, $params = [])
    {
        $id   = (int) ($params['id'] ?? 0);
        $rule = PriceRule::find($id);

        if (!$rule) {
            return $this->notFound(__('That price rule no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $validation = $this->validateRule($request);

        if (is_string($validation)) {
            return $this->error($validation, 422);
        }

        PriceRule::update($id, $validation);

        return $this->success(
            ['rule' => $this->present(PriceRule::find($id))],
            __('Price rule saved.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    public function destroy(\WP_REST_Request $request, $params = [])
    {
        $id   = (int) ($params['id'] ?? 0);
        $rule = PriceRule::find($id);

        if (!$rule) {
            return $this->notFound(__('That price rule no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $rule->delete();

        return $this->success(null, __('Price rule deleted.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    /**
     * @return array<string, mixed>|string Attributes, or an error message.
     */
    private function validateRule(\WP_REST_Request $request)
    {
        $scope = sanitize_key((string) $request->get_param('scope'));

        if (!in_array($scope, PriceRule::scopes(), true)) {
            return __('Choose what this rule applies to.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $type = sanitize_key((string) $request->get_param('type'));

        if (!in_array($type, PriceRule::types(), true)) {
            return __('Choose whether this is a percentage, an amount off, or a fixed price.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $value = (float) $request->get_param('value');

        if ($value < 0) {
            return __('The value cannot be negative.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if ($type === PriceRule::TYPE_PERCENT && $value > 100) {
            return __('A percentage discount cannot be more than 100%.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $groupId = $request->get_param('group_id');
        $groupId = ($groupId === null || $groupId === '') ? null : (int) $groupId;

        // Customer rules are group-independent; everything else needs a group.
        if ($scope === PriceRule::SCOPE_CUSTOMER) {
            $groupId = null;
        } elseif ($groupId === null || !Group::find($groupId)) {
            return __('Choose which customer group this rule applies to.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $objectId = (int) $request->get_param('object_id');

        if ($scope !== PriceRule::SCOPE_GLOBAL && $objectId <= 0) {
            return __('Choose what this rule applies to.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // Store the default-language id so the rule is language-agnostic: it
        // then applies whichever translation the shopper is viewing.
        if ($scope === PriceRule::SCOPE_PRODUCT) {
            $objectId = Multilingual::productId($objectId);
        } elseif ($scope === PriceRule::SCOPE_CATEGORY) {
            $objectId = Multilingual::termId($objectId, 'product_cat');
        } elseif ($scope === PriceRule::SCOPE_TAG) {
            $objectId = Multilingual::termId($objectId, 'product_tag');
        }

        $minQty = max(1, (int) ($request->get_param('min_qty') ?: 1));
        $maxQty = $request->get_param('max_qty');
        $maxQty = ($maxQty === null || $maxQty === '') ? null : (int) $maxQty;

        if ($maxQty !== null && $maxQty < $minQty) {
            return __('The maximum quantity must be higher than the minimum.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return [
            'group_id'  => $groupId,
            'scope'     => $scope,
            'object_id' => $scope === PriceRule::SCOPE_GLOBAL ? 0 : $objectId,
            'type'      => $type,
            'value'     => $value,
            'min_qty'   => $minQty,
            'max_qty'   => $maxQty,
            'priority'  => (int) $request->get_param('priority'),
            'active'    => $request->get_param('active') === null ? 1 : (int) (bool) $request->get_param('active'),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function scopeOptions(): array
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
                // Every scope is available in Free.
                'pro'   => false,
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function typeOptions(): array
    {
        return [
            ['value' => PriceRule::TYPE_PERCENT, 'label' => __('Percentage off', 'softminal-b2b-wholesale-for-woocommerce')],
            ['value' => PriceRule::TYPE_AMOUNT_OFF, 'label' => __('Amount off', 'softminal-b2b-wholesale-for-woocommerce')],
            ['value' => PriceRule::TYPE_FIXED, 'label' => __('Fixed price', 'softminal-b2b-wholesale-for-woocommerce')],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present($rule): array
    {
        $scope    = (string) $rule->scope;
        $objectId = (int) $rule->object_id;
        $group    = $rule->group_id ? Group::find((int) $rule->group_id) : null;

        return [
            'id'          => (int) $rule->id,
            'group_id'    => $rule->group_id === null ? null : (int) $rule->group_id,
            'group_name'  => $group ? $group->name : null,
            'scope'       => $scope,
            'object_id'   => $objectId,
            'object_label' => $this->objectLabel($scope, $objectId),
            'type'        => (string) $rule->type,
            'value'       => (float) $rule->value,
            'min_qty'     => (int) $rule->min_qty,
            'max_qty'     => $rule->max_qty === null ? null : (int) $rule->max_qty,
            'priority'    => (int) $rule->priority,
            'active'      => (bool) $rule->active,
        ];
    }

    private function objectLabel(string $scope, int $objectId): string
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
                return ($term && !is_wp_error($term)) ? $term->name : __('(deleted term)', 'softminal-b2b-wholesale-for-woocommerce');

            case PriceRule::SCOPE_CUSTOMER:
                $user = get_userdata($objectId);
                return $user ? $user->display_name : __('(deleted customer)', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return '';
    }
}
