<?php

namespace SoftminalB2B\Abilities\Rules;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Concerns\BuildsRules;
use SoftminalB2B\Abilities\Preview;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Abilities\WriteAbility;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Pricing\PriceRulePresenter;

class UpdatePriceRule extends WriteAbility
{
    use BuildsRules;

    protected bool $idempotent = true;

    public function name(): string
    {
        return 'update-price-rule';
    }

    public function label(): string
    {
        return __('Change a price rule', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Changes one price rule — only the fields you give change; pause or resume it with active. The preview shows the rule before and after and what it would do. Preview first with dry_run, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        $fields = self::ruleSchema()['properties'];

        return ['rule_id' => Schema::id('The rule, from list-price-rules.')] + $fields;
    }

    protected function required(): array
    {
        return ['rule_id'];
    }

    protected function plan(array $input)
    {
        $rule = PriceRule::find((int) $input['rule_id']);

        if (!$rule || $rule->scope === PriceRule::SCOPE_VENDOR) {
            return $this->notFound(__('That price rule does not exist.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $current = [
            'group_id'  => $rule->group_id,
            'scope'     => $rule->scope,
            'object_id' => (int) $rule->object_id,
            'type'      => $rule->type,
            'value'     => (float) $rule->value,
            'min_qty'   => (int) $rule->min_qty,
            'max_qty'   => $rule->max_qty === null ? null : (int) $rule->max_qty,
            'priority'  => (int) $rule->priority,
            'active'    => (bool) $rule->active,
        ];

        $changes = array_diff_key($input, ['rule_id' => 1]);

        // A new target by name replaces the old target id.
        if (!empty($changes['object_name'])) {
            unset($current['object_id']);
        }

        $built = $this->buildRule(array_merge($current, $changes));

        if (is_string($built)) {
            return new \WP_Error('invalid_input', $built);
        }

        $preview = Preview::rule($built);

        return [
            'summary' => __('Would update the price rule.', 'softminal-b2b-wholesale-for-woocommerce') . ' ' . $preview['summary'],
            'items'   => [[
                'rule_id'           => (int) $rule->id,
                'before'            => PriceRulePresenter::present($rule),
                'after'             => $built,
                'affected_products' => $preview['affected_products'],
                'sample'            => $preview['sample'],
            ]],
            'state'   => (string) $rule->updated_at,
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $item   = $plan['items'][0];
        $before = PriceRule::find($item['rule_id'])->toArray();

        PriceRule::update($item['rule_id'], $item['after']);
        do_action('smb2b_pricing_data_changed');

        $after = PriceRule::find($item['rule_id']);

        return [
            'summary' => __('Updated the price rule.', 'softminal-b2b-wholesale-for-woocommerce'),
            'items'   => [['rule_id' => $item['rule_id'], 'rule' => PriceRulePresenter::present($after)]],
            'changes' => [['rule_id' => $item['rule_id'], 'before' => $before, 'after' => $after->toArray()]],
        ];
    }
}
