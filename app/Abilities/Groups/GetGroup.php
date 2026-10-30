<?php

namespace SoftminalB2B\Abilities\Groups;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Ability;
use SoftminalB2B\Abilities\Concerns\PresentsCustomers;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Customers\Directory;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Pricing\PriceRulePresenter;

class GetGroup extends Ability
{
    use PresentsCustomers;

    private const PREVIEW = 10;

    public function name(): string
    {
        return 'get-group';
    }

    public function label(): string
    {
        return __('Get a customer group', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('One customer group with its settings, how many customers are in it (and the first few of them), and every price rule it has. Use find-customers with this group id to page through all of its customers.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function inputSchema(): array
    {
        return Schema::input(['group_id' => Schema::id('The group id, from list-groups.')], ['group_id']);
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'               => ['type' => 'integer'],
                'name'             => ['type' => 'string'],
                'slug'             => ['type' => 'string'],
                'description'      => ['type' => 'string'],
                'disallow_coupons' => ['type' => 'boolean'],
                'member_count'     => ['type' => 'integer'],
                'members'          => ['type' => 'array', 'items' => self::customerSchema()],
                'rules'            => ['type' => 'array', 'items' => ['type' => 'object']],
            ],
        ];
    }

    protected function execute(array $input)
    {
        $group = Group::find((int) $input['group_id']);

        if (!$group) {
            return $this->notFound(__('That customer group does not exist.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $id       = (int) $group->id;
        $settings = is_array($group->settings) ? $group->settings : [];
        $members  = Group::previewMembers($id, self::PREVIEW);
        $stats    = Directory::orderStats(array_map(static fn (\WP_User $u) => (int) $u->ID, $members));
        $names    = [$id => (string) $group->name];

        return [
            'id'               => $id,
            'name'             => (string) $group->name,
            'slug'             => (string) $group->slug,
            'description'      => (string) ($settings['description'] ?? ''),
            'disallow_coupons' => !empty($settings['disallow_coupons']),
            'member_count'     => Group::memberCount($id),
            'members'          => array_map(fn (\WP_User $u) => $this->customerRow($u, $stats, $names), $members),
            'rules'            => PriceRulePresenter::presentPage(PriceRule::where('group_id', $id)->orderBy('priority', 'DESC')->get()),
        ];
    }
}
