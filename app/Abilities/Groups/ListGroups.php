<?php

namespace SoftminalB2B\Abilities\Groups;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Ability;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;

class ListGroups extends Ability
{
    public function name(): string
    {
        return 'list-groups';
    }

    public function label(): string
    {
        return __('List customer groups', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Lists the B2B customer groups (wholesale tiers) with how many customers and price rules each has. Customers not in any group are retail and pay normal prices. Use the group id from here with the other group and price-rule abilities.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function inputSchema(): array
    {
        return [
            'type'                 => 'object',
            'default'              => [],
            'properties'           => [
                'include_trashed' => ['type' => 'boolean', 'default' => false, 'description' => 'Also list groups in the Trash (they price nobody until restored).'],
            ] + Schema::paginationInput(),
            'additionalProperties' => false,
        ];
    }

    public function outputSchema(): array
    {
        return Schema::listOutput([
            'type'       => 'object',
            'properties' => [
                'id'               => ['type' => 'integer'],
                'name'             => ['type' => 'string'],
                'slug'             => ['type' => 'string'],
                'member_count'     => ['type' => 'integer'],
                'rule_count'       => ['type' => 'integer'],
                'description'      => ['type' => 'string'],
                'disallow_coupons' => ['type' => 'boolean'],
                'trashed'          => ['type' => 'boolean'],
            ],
        ]);
    }

    protected function execute(array $input)
    {
        $members = Group::memberSummary(0);
        $rules   = PriceRule::countsByGroup();
        $items   = [];

        $groups = !empty($input['include_trashed']) ? Group::query()->withTrashed()->get() : Group::all();

        foreach ($groups as $group) {
            $id       = (int) $group->id;
            $settings = is_array($group->settings) ? $group->settings : [];

            $items[] = [
                'id'               => $id,
                'name'             => (string) $group->name,
                'slug'             => (string) $group->slug,
                'member_count'     => $members[$id]['total'] ?? 0,
                'rule_count'       => $rules[$id] ?? 0,
                'description'      => (string) ($settings['description'] ?? ''),
                'disallow_coupons' => !empty($settings['disallow_coupons']),
                'trashed'          => $group->trashed(),
            ];
        }

        return Schema::paginate($items, $input);
    }
}
