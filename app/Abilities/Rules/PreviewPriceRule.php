<?php

namespace SoftminalB2B\Abilities\Rules;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Ability;
use SoftminalB2B\Abilities\Concerns\BuildsRules;
use SoftminalB2B\Abilities\Preview;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Pricing\PriceRulePresenter;

class PreviewPriceRule extends Ability
{
    use BuildsRules;

    public function name(): string
    {
        return 'preview-price-rule';
    }

    public function label(): string
    {
        return __('Preview a price rule', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Shows what a price rule would do without creating it: how many products it reaches and before → after prices for a sample. It looks at this rule alone — other rules may still win for a given customer; use resolve-price for what a shopper will actually pay. Use it to explore options with the merchant before create-price-rules.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function inputSchema(): array
    {
        $schema = self::ruleSchema();
        $schema['type'] = 'object';

        return $schema;
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'applies_to'        => ['type' => 'string'],
                'affected_products' => ['type' => ['integer', 'null']],
                'sample'            => ['type' => 'array', 'items' => ['type' => 'object']],
                'summary'           => ['type' => 'string'],
            ],
        ];
    }

    protected function execute(array $input)
    {
        $built = $this->buildRule($input);

        if (is_string($built)) {
            return new \WP_Error('invalid_input', $built);
        }

        return ['applies_to' => PriceRulePresenter::objectLabel($built['scope'], (int) $built['object_id'])] + Preview::rule($built);
    }
}
