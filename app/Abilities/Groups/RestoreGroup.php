<?php

namespace SoftminalB2B\Abilities\Groups;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Abilities\WriteAbility;
use SoftminalB2B\Models\Group;

class RestoreGroup extends WriteAbility
{
    protected bool $idempotent = true;

    public function name(): string
    {
        return 'restore-group';
    }

    public function label(): string
    {
        return __('Restore a customer group from the Trash', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Brings a trashed group back with the customers and price rules its trash took — customers who have since joined another group stay where they are. Use list-groups with include_trashed to find trashed groups. Preview first with dry_run, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        return ['group_id' => Schema::id('The trashed group.')];
    }

    protected function required(): array
    {
        return ['group_id'];
    }

    protected function plan(array $input)
    {
        $group = Group::findWithTrashed((int) $input['group_id']);

        if (!$group || !$group->trashed()) {
            return $this->notFound(__('That group is not in the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $settings = is_array($group->settings) ? $group->settings : [];
        $members  = count((array) ($settings[Group::TRASHED_MEMBERS] ?? []));
        $rules    = count((array) ($settings[Group::TRASHED_RULES] ?? []));

        return [
            'summary' => sprintf(
                /* translators: 1: group name, 2: number of customers, 3: number of price rules */
                __('Would restore "%1$s" with up to %2$d customers and %3$d price rules.', 'softminal-b2b-wholesale-for-woocommerce'),
                $group->name,
                $members,
                $rules
            ),
            'items'   => [['group_id' => (int) $group->id, 'name' => (string) $group->name, 'customers' => $members, 'rules' => $rules]],
            'state'   => (string) $group->deleted_at,
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $group  = Group::findWithTrashed($plan['items'][0]['group_id']);
        $before = $group->toArray();
        $result = $group->restoreGroup();

        if ($result === null) {
            return new \WP_Error('failed', __('The group could not be restored.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $summary = sprintf(
            /* translators: 1: group name, 2: number of customers, 3: number of price rules */
            __('Restored "%1$s" with %2$d customers and %3$d price rules.', 'softminal-b2b-wholesale-for-woocommerce'),
            $before['name'],
            $result['members'],
            $result['rules']
        );

        if (!$result['slug_restored']) {
            $summary .= ' ' . __('Another group now uses its old slug, so it has a new one.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return [
            'summary' => $summary,
            'items'   => [$plan['items'][0] + ['restored_customers' => $result['members'], 'restored_rules' => $result['rules']]],
            'changes' => [['group_id' => (int) $before['id'], 'before' => $before, 'after' => Group::find((int) $before['id'])?->toArray()]],
        ];
    }
}
