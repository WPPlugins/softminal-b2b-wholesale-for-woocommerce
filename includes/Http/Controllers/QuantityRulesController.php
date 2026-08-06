<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Cart\QuantityRules;
use SoftminalB2B\Compat\Multilingual;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\QuantityRule;
use SoftminalB2B\Support\Tier;

class QuantityRulesController extends Controller
{
    public function index(\WP_REST_Request $request, $params = [])
    {
        $rules = [];

        foreach (QuantityRule::query()->orderBy('id', 'DESC')->get() as $rule) {
            $rules[] = $this->present($rule);
        }

        return $this->success([
            'rules'  => $rules,
            'scopes' => $this->scopeOptions(),
            'tier'   => Tier::toArray(),
        ]);
    }

    /**
     * The scope choices the dialog offers, each flagged whether it needs Pro so
     * the UI can lock it (with a crown) for free users.
     *
     * @return array<int, array<string, mixed>>
     */
    private function scopeOptions(): array
    {
        $labels = [
            QuantityRule::SCOPE_PRODUCT  => __('One product', 'softminal-b2b-wholesale-for-woocommerce'),
            QuantityRule::SCOPE_CATEGORY => __('A category', 'softminal-b2b-wholesale-for-woocommerce'),
        ];

        $free    = QuantityRule::freeScopes();
        $options = [];

        foreach ($labels as $value => $label) {
            $options[] = [
                'value' => $value,
                'label' => $label,
                'pro'   => !in_array($value, $free, true),
            ];
        }

        return $options;
    }

    public function store(\WP_REST_Request $request, $params = [])
    {
        $validated = $this->validateRule($request);

        if (is_string($validated)) {
            return $this->error($validated, 422);
        }

        $rule = QuantityRule::create($validated);
        $this->flush();

        return $this->success(
            ['rule' => $this->present($rule)],
            __('Quantity rule saved.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    public function update(\WP_REST_Request $request, $params = [])
    {
        $id   = (int) ($params['id'] ?? 0);
        $rule = QuantityRule::find($id);

        if (!$rule) {
            return $this->notFound(__('That quantity rule no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $validated = $this->validateRule($request);

        if (is_string($validated)) {
            return $this->error($validated, 422);
        }

        QuantityRule::update($id, $validated);
        $this->flush();

        return $this->success(
            ['rule' => $this->present(QuantityRule::find($id))],
            __('Quantity rule saved.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    public function destroy(\WP_REST_Request $request, $params = [])
    {
        $id   = (int) ($params['id'] ?? 0);
        $rule = QuantityRule::find($id);

        if (!$rule) {
            return $this->notFound(__('That quantity rule no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $rule->delete();
        $this->flush();

        return $this->success(null, __('Quantity rule deleted.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    /**
     * @return array<string, mixed>|string
     */
    private function validateRule(\WP_REST_Request $request)
    {
        $scope = sanitize_key((string) $request->get_param('scope')) ?: QuantityRule::SCOPE_PRODUCT;

        if (!in_array($scope, QuantityRule::scopes(), true)) {
            return __('Choose what this rule applies to.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if (!Tier::isPro() && !in_array($scope, QuantityRule::freeScopes(), true)) {
            if ($scope === QuantityRule::SCOPE_CATEGORY) {
                return __('Category quantity rules are part of Pro. The free version sets quantity rules per product.', 'softminal-b2b-wholesale-for-woocommerce');
            }

            return __('Order-wide minimums are part of Pro. The free version sets quantity rules per product.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $objectId = absint($request->get_param('object_id'));

        if ($scope === QuantityRule::SCOPE_PRODUCT) {
            if ($objectId <= 0 || !wc_get_product($objectId)) {
                return __('Choose which product this rule applies to.', 'softminal-b2b-wholesale-for-woocommerce');
            }
        } elseif ($scope === QuantityRule::SCOPE_CATEGORY) {
            $term = get_term($objectId, 'product_cat');

            if ($objectId <= 0 || !$term || is_wp_error($term)) {
                return __('Choose which category this rule applies to.', 'softminal-b2b-wholesale-for-woocommerce');
            }
        } else {
            $objectId = 0;
        }

        // Store the default-language id so the rule applies across translations.
        if ($scope === QuantityRule::SCOPE_PRODUCT) {
            $objectId = Multilingual::productId($objectId);
        } elseif ($scope === QuantityRule::SCOPE_CATEGORY) {
            $objectId = Multilingual::termId($objectId, 'product_cat');
        }

        $groupId = $request->get_param('group_id');
        $groupId = ($groupId === null || $groupId === '' || (int) $groupId === 0) ? null : (int) $groupId;

        if ($groupId !== null && !Group::find($groupId)) {
            return __('That customer group no longer exists.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $min  = $this->optionalInt($request->get_param('min_qty'));
        $max  = $this->optionalInt($request->get_param('max_qty'));
        $step = $this->optionalInt($request->get_param('step_qty'));

        if ($min === null && $max === null && $step === null) {
            return __('Set at least one of minimum, maximum or pack size.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if ($min !== null && $min < 1) {
            return __('The minimum must be at least 1.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if ($max !== null && $max < 1) {
            return __('The maximum must be at least 1.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if ($min !== null && $max !== null && $max < $min) {
            return __('The maximum must be higher than the minimum.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if ($step !== null && $step < 1) {
            return __('The pack size must be at least 1.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // A pack size that can never be met is worse than no rule at all: the
        // product simply becomes unbuyable with no explanation.
        if ($step !== null && $step > 1 && $min !== null && $max !== null && ($min + $step) > $max) {
            return __('That pack size leaves no valid quantity between the minimum and maximum.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return [
            'scope'           => $scope,
            'object_id'       => $objectId,
            'group_id'        => $groupId,
            'min_qty'         => $min,
            'max_qty'         => $max,
            'step_qty'        => $step,
            'min_order_value' => null,
            'active'          => $request->get_param('active') === null ? 1 : (int) (bool) $request->get_param('active'),
        ];
    }

    private function optionalInt($value): ?int
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }

        return (int) $value;
    }

    private function flush(): void
    {
        do_action('smb2b_pricing_data_changed');
        QuantityRules::flush();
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
            'id'           => (int) $rule->id,
            'scope'        => $scope,
            'object_id'    => $objectId,
            'object_label' => $this->objectLabel($scope, $objectId),
            'group_id'     => $rule->group_id === null ? null : (int) $rule->group_id,
            'group_name'   => $group ? $group->name : __('All customers', 'softminal-b2b-wholesale-for-woocommerce'),
            'min_qty'      => $rule->min_qty === null ? null : (int) $rule->min_qty,
            'max_qty'      => $rule->max_qty === null ? null : (int) $rule->max_qty,
            'step_qty'     => $rule->step_qty === null ? null : (int) $rule->step_qty,
            'active'       => (bool) $rule->active,
        ];
    }

    /**
     * Human label for what a rule targets, by scope.
     */
    private function objectLabel(string $scope, int $objectId): string
    {
        if ($scope === QuantityRule::SCOPE_CATEGORY) {
            $term = $objectId ? get_term($objectId, 'product_cat') : null;

            return ($term && !is_wp_error($term))
                ? $term->name
                : __('(deleted category)', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if ($scope === QuantityRule::SCOPE_PRODUCT) {
            $product = $objectId ? wc_get_product($objectId) : null;

            return $product ? $product->get_name() : __('(deleted product)', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return __('Whole order', 'softminal-b2b-wholesale-for-woocommerce');
    }
}
