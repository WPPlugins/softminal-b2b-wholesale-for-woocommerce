<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\CartDiscountRule;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Support\Schedule;
use SoftminalB2B\Support\Tier;
use SoftminalB2B\Support\Trash;

/**
 * Admin CRUD for cart discounts (roadmap G3). Free: one subtotal tier per
 * rule. Pro: several tiers, and the item-count and weight bases.
 */
class CartDiscountsController extends Controller
{
    public function index(\WP_REST_Request $request, $params = [])
    {
        $trashed = (bool) $request->get_param('trashed');
        $query   = CartDiscountRule::query();

        if ($trashed) {
            $query = $query->onlyTrashed();
        }

        $groups = [];
        foreach (Group::all() as $group) {
            $groups[(int) $group->id] = (string) $group->name;
        }

        $rules = [];
        foreach ($query->orderBy($trashed ? 'deleted_at' : 'id', 'DESC')->get() as $rule) {
            $row = $this->present($rule, $groups);

            if ($trashed) {
                $row['trashed_at'] = $rule->deleted_at;
                $row['purges_at']  = Trash::purgesAt($rule->deleted_at);
            }

            $rules[] = $row;
        }

        $data = [
            'rules'       => $rules,
            'tier'        => Tier::toArray(),
            'weight_unit' => (string) get_option('woocommerce_weight_unit', 'kg'),
            'trash_count' => CartDiscountRule::query()->onlyTrashed()->count(),
        ];

        if ($trashed) {
            $data['retention_days'] = Trash::retentionDays();
        }

        return $this->success($data);
    }

    public function store(\WP_REST_Request $request, $params = [])
    {
        $validated = $this->validateRule($request);

        if (is_string($validated)) {
            return $this->error($validated, 422);
        }

        $rule = CartDiscountRule::create($validated);
        do_action('smb2b_pricing_data_changed');

        return $this->success(['rule' => $this->present($rule)], __('Cart discount saved.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    public function update(\WP_REST_Request $request, $params = [])
    {
        $id   = (int) ($params['id'] ?? 0);
        $rule = CartDiscountRule::find($id);

        if (!$rule) {
            return $this->notFound(__('That cart discount no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $validated = $this->validateRule($request);

        if (is_string($validated)) {
            return $this->error($validated, 422);
        }

        CartDiscountRule::update($id, $validated);
        do_action('smb2b_pricing_data_changed');

        return $this->success(['rule' => $this->present(CartDiscountRule::find($id))], __('Cart discount saved.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    public function destroy(\WP_REST_Request $request, $params = [])
    {
        $rule = CartDiscountRule::find((int) ($params['id'] ?? 0));

        if (!$rule) {
            return $this->notFound(__('That cart discount no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if (!$rule->delete()) {
            return $this->error(__('The cart discount could not be deleted. Please try again.', 'softminal-b2b-wholesale-for-woocommerce'), 500);
        }

        do_action('smb2b_pricing_data_changed');

        return $this->success(null, __('Cart discount moved to the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    public function restore(\WP_REST_Request $request, $params = [])
    {
        $rule = CartDiscountRule::findWithTrashed((int) ($params['id'] ?? 0));

        if (!$rule || !$rule->trashed()) {
            return $this->notFound(__('That cart discount is not in the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if (!$rule->restore()) {
            return $this->error(__('This discount belongs to a group that is in the Trash. Restore the group first.', 'softminal-b2b-wholesale-for-woocommerce'), 409);
        }

        do_action('smb2b_pricing_data_changed');

        return $this->success(['rule' => $this->present(CartDiscountRule::find((int) $rule->id))], __('Cart discount restored.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    public function forceDestroy(\WP_REST_Request $request, $params = [])
    {
        $rule = CartDiscountRule::findWithTrashed((int) ($params['id'] ?? 0));

        if (!$rule || !$rule->trashed()) {
            return $this->notFound(__('That cart discount is not in the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if (!$rule->forceDelete()) {
            return $this->error(__('The cart discount could not be deleted. Please try again.', 'softminal-b2b-wholesale-for-woocommerce'), 500);
        }

        do_action('smb2b_pricing_data_changed');

        return $this->success(null, __('Cart discount deleted permanently.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    /**
     * @return array<string, mixed>|string
     */
    private function validateRule(\WP_REST_Request $request)
    {
        $basis = sanitize_key((string) $request->get_param('basis')) ?: CartDiscountRule::BASIS_SUBTOTAL;

        if (!in_array($basis, CartDiscountRule::bases(), true)) {
            return __('Choose what the discount is based on.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if (!Tier::isPro() && !in_array($basis, CartDiscountRule::freeBases(), true)) {
            return __('Discounts by item count or weight are part of Pro. The free version discounts by cart subtotal.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $groupId = $request->get_param('group_id');
        $groupId = ($groupId === null || $groupId === '' || (int) $groupId === 0) ? null : (int) $groupId;

        if ($groupId !== null && !Group::find($groupId)) {
            return __('That customer group no longer exists.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $tiers = [];

        foreach ((array) $request->get_param('tiers') as $tier) {
            if (!is_array($tier)) {
                continue;
            }

            $type  = sanitize_key((string) ($tier['type'] ?? ''));
            $min   = (float) wc_format_decimal((string) ($tier['min'] ?? ''));
            $value = (float) wc_format_decimal((string) ($tier['value'] ?? ''));

            if (!in_array($type, [CartDiscountRule::TYPE_PERCENT, CartDiscountRule::TYPE_AMOUNT], true)) {
                return __('Each tier needs a percentage or an amount off.', 'softminal-b2b-wholesale-for-woocommerce');
            }

            if ($min <= 0) {
                return __('Each tier needs a starting point above zero.', 'softminal-b2b-wholesale-for-woocommerce');
            }

            if ($value <= 0 || ($type === CartDiscountRule::TYPE_PERCENT && $value > 100)) {
                return __('A tier’s discount must be more than 0 (and at most 100%).', 'softminal-b2b-wholesale-for-woocommerce');
            }

            $tiers[] = ['min' => round($min, 4), 'type' => $type, 'value' => round($value, 4)];
        }

        if (!$tiers) {
            return __('Add at least one tier.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        if (count($tiers) > 1 && !Tier::isPro()) {
            return __('Several tiers in one discount are part of Pro. The free version has one tier per discount.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $mins = array_column($tiers, 'min');
        if (count($mins) !== count(array_unique(array_map('strval', $mins)))) {
            return __('Two tiers start at the same point. Give each tier its own starting point.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        usort($tiers, static fn ($a, $b) => $a['min'] <=> $b['min']);

        $schedule = Schedule::fromRequest($request->get_param('starts_on'), $request->get_param('ends_on'));

        if (is_string($schedule)) {
            return $schedule;
        }

        return [
            'title'     => sanitize_text_field((string) $request->get_param('title')),
            'group_id'  => $groupId,
            'basis'     => $basis,
            'tiers'     => $tiers,
            'active'    => $request->get_param('active') === null ? 1 : (int) (bool) $request->get_param('active'),
            'starts_on' => $schedule[0],
            'ends_on'   => $schedule[1],
        ];
    }

    /**
     * @param array<int, string>|null $groups
     * @return array<string, mixed>
     */
    private function present(CartDiscountRule $rule, ?array $groups = null): array
    {
        $gid = $rule->group_id === null ? null : (int) $rule->group_id;

        if ($gid !== null && $groups === null) {
            $group  = Group::find($gid);
            $groups = $group ? [$gid => (string) $group->name] : [];
        }

        $tiers = [];
        foreach ($rule->sortedTiers() as $tier) {
            $tiers[] = $tier + [
                'min_html'   => $rule->basis === CartDiscountRule::BASIS_SUBTOTAL ? self::money($tier['min']) : null,
                'value_html' => $tier['type'] === CartDiscountRule::TYPE_AMOUNT ? self::money($tier['value']) : null,
            ];
        }

        return [
            'id'         => (int) $rule->id,
            'title'      => (string) $rule->title,
            'group_id'   => $gid,
            'group_name' => $gid === null
                ? __('All B2B customers', 'softminal-b2b-wholesale-for-woocommerce')
                : ($groups[$gid] ?? __('(deleted group)', 'softminal-b2b-wholesale-for-woocommerce')),
            'basis'      => (string) $rule->basis,
            'tiers'      => $tiers,
            'active'     => (bool) $rule->active,
            'starts_on'  => $rule->starts_on ?: null,
            'ends_on'    => $rule->ends_on ?: null,
            'schedule'   => Schedule::state($rule),
            // A Pro-only rule on a free install doesn't apply.
            'enforced'   => Tier::isPro() || (in_array((string) $rule->basis, CartDiscountRule::freeBases(), true) && count($tiers) <= 1),
        ];
    }

    private static function money(float $amount): string
    {
        return html_entity_decode(wp_strip_all_tags(wc_price($amount)), ENT_QUOTES, 'UTF-8');
    }
}
