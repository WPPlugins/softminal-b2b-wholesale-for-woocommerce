<?php

namespace SoftminalB2B\Abilities\Rules;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Ability;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Pricing\PriceRulePresenter;

class ListPriceRules extends Ability
{
    public function name(): string
    {
        return 'list-price-rules';
    }

    public function label(): string
    {
        return __('List price rules', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Lists price rules, highest priority first, optionally for one group, one kind of target (global = the whole shop, category, tag, product, or customer = one person), or only active / paused ones. Each rule says what it applies to, the price change (percent off, amount off, or a fixed price) and the quantity range. When several rules match a product the most specific wins: customer, then product, then category or tag, then the whole shop. Use resolve-price to see what a customer actually pays.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function inputSchema(): array
    {
        return Schema::input([
            'group_id'        => Schema::id('Only rules for this group.'),
            'scope'           => ['type' => 'string', 'enum' => PriceRule::scopes()],
            'active'          => ['type' => 'boolean', 'description' => 'true for active rules only, false for paused only.'],
            'include_trashed' => ['type' => 'boolean', 'default' => false, 'description' => 'Also list rules in the Trash (they never apply).'],
        ] + Schema::paginationInput());
    }

    public function outputSchema(): array
    {
        return Schema::listOutput([
            'type'       => 'object',
            'properties' => [
                'id'           => ['type' => 'integer'],
                'group_id'     => ['type' => ['integer', 'null']],
                'group_name'   => ['type' => ['string', 'null']],
                'scope'        => ['type' => 'string'],
                'object_id'    => ['type' => 'integer'],
                'object_label' => ['type' => 'string'],
                'type'         => ['type' => 'string'],
                'value'        => ['type' => 'number'],
                'min_qty'      => ['type' => 'integer'],
                'max_qty'      => ['type' => ['integer', 'null']],
                'priority'     => ['type' => 'integer'],
                'active'       => ['type' => 'boolean'],
                'trashed'      => ['type' => 'boolean'],
            ],
        ]);
    }

    protected function execute(array $input)
    {
        $page    = max(1, (int) ($input['page'] ?? 1));
        $perPage = min(Schema::MAX_PER_PAGE, max(1, (int) ($input['per_page'] ?? 20)));
        $query   = PriceRule::query();

        if (!empty($input['include_trashed'])) {
            $query = $query->withTrashed();
        }

        if (!empty($input['group_id'])) {
            $query = $query->andWhere('group_id', '=', (int) $input['group_id']);
        }

        if (!empty($input['scope'])) {
            $query = $query->andWhere('scope', '=', (string) $input['scope']);
        }

        if (array_key_exists('active', $input)) {
            $query = $query->andWhere('active', '=', (int) (bool) $input['active']);
        }

        $result = $query->orderBy('priority', 'DESC')->paginate($perPage, $page);
        $items  = PriceRulePresenter::presentPage($result['data']);

        foreach ($result['data'] as $i => $rule) {
            $items[$i]['trashed'] = $rule->trashed();
        }

        return [
            'items'    => $items,
            'total'    => (int) $result['meta']['total'],
            'page'     => (int) $result['meta']['current_page'],
            'per_page' => (int) $result['meta']['per_page'],
        ];
    }
}
