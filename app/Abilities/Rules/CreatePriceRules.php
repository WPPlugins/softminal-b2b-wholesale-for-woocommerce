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

class CreatePriceRules extends WriteAbility
{
    use BuildsRules;

    public function name(): string
    {
        return 'create-price-rules';
    }

    public function label(): string
    {
        return __('Create price rules', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Creates one or more price rules (up to 50) for customer groups or single customers: a percentage off, an amount off, or a fixed price, on the whole shop, a category, a tag, a product or for one customer, optionally only within a quantity range. Name the target with object_name (SKU, product name, category, or customer email) if you don\'t know its id. The preview shows how many products each rule reaches with before → after examples; if any rule is invalid nothing is created. Rules are created one by one, so a failure part-way is reported per rule. Preview first with dry_run, show the merchant, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        return [
            'rules' => ['type' => 'array', 'minItems' => 1, 'maxItems' => Schema::MAX_PER_PAGE, 'items' => self::ruleSchema()],
        ];
    }

    protected function required(): array
    {
        return ['rules'];
    }

    protected function plan(array $input)
    {
        $items  = [];
        $errors = [];

        foreach (array_values((array) $input['rules']) as $i => $rule) {
            $built = $this->buildRule((array) $rule);

            if (is_string($built)) {
                $errors[] = ['index' => $i, 'error' => $built];
                continue;
            }

            $preview = Preview::rule($built);
            $items[] = [
                'index'             => $i,
                'rule'              => $built,
                'applies_to'        => PriceRulePresenter::objectLabel($built['scope'], (int) $built['object_id']),
                'affected_products' => $preview['affected_products'],
                'sample'            => $preview['sample'],
                'summary'           => $preview['summary'],
            ];
        }

        return [
            'summary' => sprintf(
                /* translators: %d: number of rules */
                _n('Would create %d price rule.', 'Would create %d price rules.', count($items), 'softminal-b2b-wholesale-for-woocommerce'),
                count($items)
            ) . ($items ? ' ' . $items[0]['summary'] : ''),
            'items'   => $items,
            'errors'  => $errors,
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $items   = [];
        $changes = [];

        foreach ($plan['items'] as $item) {
            $rule = PriceRule::create($item['rule']);

            if ($rule && $rule->id) {
                $items[]   = ['index' => $item['index'], 'ok' => true, 'rule' => PriceRulePresenter::present($rule)];
                $changes[] = ['rule_id' => (int) $rule->id, 'before' => null, 'after' => $rule->toArray()];
            } else {
                $items[] = ['index' => $item['index'], 'ok' => false, 'error' => __('Could not be saved.', 'softminal-b2b-wholesale-for-woocommerce')];
            }
        }

        $made = count($changes);

        return [
            'summary' => sprintf(
                /* translators: %d: number of rules */
                _n('Created %d price rule.', 'Created %d price rules.', $made, 'softminal-b2b-wholesale-for-woocommerce'),
                $made
            ),
            'items'   => $items,
            'changes' => $changes,
        ];
    }
}
