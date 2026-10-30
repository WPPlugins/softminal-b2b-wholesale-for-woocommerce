<?php

namespace SoftminalB2B\Abilities\Rules;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Abilities\WriteAbility;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Pricing\PriceRulePresenter;

class TrashPriceRule extends WriteAbility
{
    protected bool $destructive = true;

    public function name(): string
    {
        return 'trash-price-rule';
    }

    public function label(): string
    {
        return __('Move a price rule to the Trash', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Moves a price rule to the Trash: prices it set go back to normal straight away. restore-price-rule brings it back; the Trash empties itself after 30 days. To stop a rule for a while instead, use update-price-rule with active false. Preview first with dry_run, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        return ['rule_id' => Schema::id('The rule, from list-price-rules.')];
    }

    protected function required(): array
    {
        return ['rule_id'];
    }

    protected function plan(array $input)
    {
        $rule = PriceRule::find((int) $input['rule_id']);

        if (!$rule || $rule->scope === PriceRule::SCOPE_VENDOR) {
            return $this->notFound(__('That price rule does not exist or is already in the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $presented = PriceRulePresenter::present($rule);

        return [
            'summary' => sprintf(
                /* translators: %s: what the rule applies to */
                __('Would move the price rule on "%s" to the Trash; prices it set go back to normal.', 'softminal-b2b-wholesale-for-woocommerce'),
                $presented['object_label']
            ),
            'items'   => [$presented],
            'state'   => (string) $rule->updated_at,
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $rule   = PriceRule::find((int) $plan['items'][0]['id']);
        $before = $rule->toArray();

        if (!$rule->delete()) {
            return new \WP_Error('failed', __('The price rule could not be moved to the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        return [
            'summary' => __('Moved the price rule to the Trash.', 'softminal-b2b-wholesale-for-woocommerce'),
            'items'   => $plan['items'],
            'changes' => [['rule_id' => (int) $before['id'], 'before' => $before, 'after' => PriceRule::findWithTrashed((int) $before['id'])?->toArray()]],
        ];
    }
}
