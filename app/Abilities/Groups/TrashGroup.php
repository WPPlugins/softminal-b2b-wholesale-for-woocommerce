<?php

namespace SoftminalB2B\Abilities\Groups;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Abilities\WriteAbility;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;

class TrashGroup extends WriteAbility
{
    protected bool $destructive = true;

    public function name(): string
    {
        return 'trash-group';
    }

    public function label(): string
    {
        return __('Move a customer group to the Trash', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Moves a customer group to the Trash. Its customers go back to normal (retail) prices straight away and its price rules go to the Trash with it. restore-group brings the group, those customers and those rules back; the Trash empties itself after 30 days. Preview first with dry_run, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        return ['group_id' => Schema::id('The group, from list-groups.')];
    }

    protected function required(): array
    {
        return ['group_id'];
    }

    protected function plan(array $input)
    {
        $group = Group::find((int) $input['group_id']);

        if (!$group) {
            return $this->notFound(__('That customer group does not exist or is already in the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $members = Group::memberCount((int) $group->id);
        $rules   = PriceRule::where('group_id', (int) $group->id)->count();

        return [
            'summary' => sprintf(
                /* translators: 1: group name, 2: number of customers, 3: number of price rules */
                __('Would move "%1$s" to the Trash: %2$d customers go back to retail prices and %3$d price rules go to the Trash with it.', 'softminal-b2b-wholesale-for-woocommerce'),
                $group->name,
                $members,
                $rules
            ),
            'items'   => [['group_id' => (int) $group->id, 'name' => (string) $group->name, 'customers' => $members, 'rules' => $rules]],
            'state'   => [(string) $group->updated_at, $members, $rules],
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $group  = Group::find($plan['items'][0]['group_id']);
        $before = $group->toArray();
        $result = $group->trash();

        if ($result === null) {
            return new \WP_Error('failed', __('The group could not be moved to the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        return [
            'summary' => sprintf(
                /* translators: 1: group name, 2: number of customers, 3: number of price rules */
                __('Moved "%1$s" to the Trash: %2$d customers are back on retail prices and %3$d price rules went with it.', 'softminal-b2b-wholesale-for-woocommerce'),
                $before['name'],
                $result['members'],
                $result['rules']
            ),
            'items'   => [$plan['items'][0]],
            'changes' => [['group_id' => (int) $before['id'], 'before' => $before, 'after' => Group::findWithTrashed((int) $before['id'])?->toArray()]],
        ];
    }
}
