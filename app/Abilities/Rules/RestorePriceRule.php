<?php

namespace SoftminalB2B\Abilities\Rules;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Abilities\WriteAbility;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Pricing\PriceRulePresenter;

class RestorePriceRule extends WriteAbility
{
    protected bool $idempotent = true;

    public function name(): string
    {
        return 'restore-price-rule';
    }

    public function label(): string
    {
        return __('Restore a price rule from the Trash', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Brings a trashed price rule back so it prices again. A rule whose group is itself in the Trash comes back with restore-group instead. Find trashed rules with list-price-rules and include_trashed. Preview first with dry_run, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        return ['rule_id' => Schema::id('The trashed rule.')];
    }

    protected function required(): array
    {
        return ['rule_id'];
    }

    protected function plan(array $input)
    {
        $rule = PriceRule::findWithTrashed((int) $input['rule_id']);

        if (!$rule || !$rule->trashed()) {
            return $this->notFound(__('That price rule is not in the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if ($rule->group_id && !Group::find((int) $rule->group_id)) {
            return new \WP_Error('group_trashed', __('This rule\'s group is in the Trash. Restore the group with restore-group to bring its rules back.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $presented = PriceRulePresenter::present($rule);

        return [
            'summary' => sprintf(
                /* translators: %s: what the rule applies to */
                __('Would restore the price rule on "%s"; it starts pricing again straight away.', 'softminal-b2b-wholesale-for-woocommerce'),
                $presented['object_label']
            ),
            'items'   => [$presented],
            'state'   => (string) $rule->deleted_at,
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $rule   = PriceRule::findWithTrashed((int) $plan['items'][0]['id']);
        $before = $rule->toArray();

        if (!$rule->restore()) {
            return new \WP_Error('failed', __('The price rule could not be restored.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        return [
            'summary' => __('Restored the price rule.', 'softminal-b2b-wholesale-for-woocommerce'),
            'items'   => $plan['items'],
            'changes' => [['rule_id' => (int) $before['id'], 'before' => $before, 'after' => PriceRule::find((int) $before['id'])?->toArray()]],
        ];
    }
}
