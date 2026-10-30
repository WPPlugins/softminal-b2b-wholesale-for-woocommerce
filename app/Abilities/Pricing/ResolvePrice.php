<?php

namespace SoftminalB2B\Abilities\Pricing;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Ability;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Pricing\Resolver;

class ResolvePrice extends Ability
{
    public function name(): string
    {
        return 'resolve-price';
    }

    public function label(): string
    {
        return __('Check what a customer pays', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Works out the price a customer pays for a product at a quantity, through the same pricing engine the shop uses, and explains in plain words which rule decided it. Leave user_id out for a retail (guest) price. Use this to answer "what does this customer pay for that?" or to check a rule does what was intended.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function inputSchema(): array
    {
        return Schema::input([
            'product_id'   => Schema::id('The product (for a variable product, also give variation_id).'),
            'variation_id' => Schema::id('The variation, for a variable product.'),
            'user_id'      => Schema::id('The customer; omit for a guest / retail price.'),
            'qty'          => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
        ], ['product_id']);
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'product'         => ['type' => 'string'],
                'qty'             => ['type' => 'integer'],
                'regular'         => Schema::money(),
                'price'           => Schema::money(),
                'savings_percent' => ['type' => 'number'],
                'decided_by'      => ['type' => 'string', 'description' => 'customer, company, group_product, group_taxonomy, vendor, group_global, quote, or woo (the normal shop price).'],
                'rule_id'         => ['type' => ['integer', 'null']],
                'explanation'     => ['type' => 'string'],
            ],
        ];
    }

    protected function execute(array $input)
    {
        $productId   = (int) $input['product_id'];
        $variationId = !empty($input['variation_id']) ? (int) $input['variation_id'] : null;
        $userId      = !empty($input['user_id']) ? (int) $input['user_id'] : null;
        $product     = wc_get_product($variationId ?: $productId);

        if (!$product) {
            return $this->notFound(__('That product does not exist.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if ($userId !== null && !get_userdata($userId)) {
            return $this->notFound(__('That customer does not exist.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $resolved = Resolver::resolve($productId, $variationId, $userId, max(1, (int) ($input['qty'] ?? 1)));

        return [
            'product'         => $product->get_name(),
            'qty'             => $resolved->qty(),
            'regular'         => $this->money($resolved->basePrice()),
            'price'           => $this->money($resolved->price()),
            'savings_percent' => round($resolved->savingsPercent(), 2),
            'decided_by'      => $resolved->source(),
            'rule_id'         => $resolved->ruleId(),
            'explanation'     => $resolved->explain(),
        ];
    }
}
