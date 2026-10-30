<?php

namespace SoftminalB2B\Abilities\Customers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Concerns\ResolvesCustomers;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Abilities\WriteAbility;
use SoftminalB2B\Models\Group;

class AssignCustomerGroup extends WriteAbility
{
    use ResolvesCustomers;

    protected bool $idempotent = true;

    public function name(): string
    {
        return 'assign-customer-group';
    }

    public function label(): string
    {
        return __('Move customers to a group', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Moves up to 50 customers into a customer group, or back to normal retail prices with group_id null. Their prices change straight away. Give user_ids, emails, or both; staff accounts are refused. If any customer is invalid nothing changes. Preview first with dry_run, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        return [
            'user_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'maxItems' => Schema::MAX_PER_PAGE],
            'emails'   => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'email'], 'maxItems' => Schema::MAX_PER_PAGE],
            'group_id' => ['type' => ['integer', 'null'], 'minimum' => 1, 'description' => 'The group; null moves them to retail.'],
        ];
    }

    protected function required(): array
    {
        return ['group_id'];
    }

    protected function plan(array $input)
    {
        $groupId = $input['group_id'] === null ? null : (int) $input['group_id'];
        $group   = $groupId ? Group::find($groupId) : null;

        if ($groupId && !$group) {
            return $this->notFound(__('That customer group does not exist.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        [$users, $errors] = $this->resolveCustomers($input);

        if (count($users) + count($errors) > Schema::MAX_PER_PAGE) {
            return new \WP_Error('too_many', sprintf(
                /* translators: %d: maximum number of customers */
                __('Move at most %d customers at once.', 'softminal-b2b-wholesale-for-woocommerce'),
                Schema::MAX_PER_PAGE
            ));
        }

        $names = [];
        foreach (Group::all() as $g) {
            $names[(int) $g->id] = (string) $g->name;
        }

        $items = [];
        $state = [];

        foreach ($users as $user) {
            $from = (int) get_user_meta($user->ID, Group::USER_META_KEY, true) ?: null;

            $state[(int) $user->ID] = $from;
            $items[] = [
                'user_id'  => (int) $user->ID,
                'customer' => $this->customerLabel($user),
                'from'     => $from ? ($names[$from] ?? (string) $from) : __('Retail', 'softminal-b2b-wholesale-for-woocommerce'),
                'to'       => $group ? (string) $group->name : __('Retail', 'softminal-b2b-wholesale-for-woocommerce'),
                'changes'  => $from !== $groupId,
            ];
        }

        $moving = count(array_filter($items, static fn ($i) => $i['changes']));

        return [
            'summary' => sprintf(
                /* translators: 1: number of customers, 2: group name or "Retail" */
                _n('Would move %1$d customer to %2$s.', 'Would move %1$d customers to %2$s.', $moving, 'softminal-b2b-wholesale-for-woocommerce'),
                $moving,
                $group ? (string) $group->name : __('retail prices', 'softminal-b2b-wholesale-for-woocommerce')
            ),
            'items'   => $items,
            'errors'  => $errors,
            'state'   => $state,
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $groupId = $input['group_id'] === null ? null : (int) $input['group_id'];
        $items   = [];
        $changes = [];

        foreach ($plan['items'] as $item) {
            if (!$item['changes']) {
                $items[] = $item + ['ok' => true];
                continue;
            }

            $before = $plan['state'][$item['user_id']] ?? null;
            $ok     = Group::assignUser($item['user_id'], $groupId);

            $items[] = $item + ['ok' => $ok];

            if ($ok) {
                $changes[] = ['user_id' => $item['user_id'], 'before' => ['group_id' => $before], 'after' => ['group_id' => $groupId]];
            }
        }

        return [
            'summary' => sprintf(
                /* translators: %d: number of customers */
                _n('Moved %d customer.', 'Moved %d customers.', count($changes), 'softminal-b2b-wholesale-for-woocommerce'),
                count($changes)
            ),
            'items'   => $items,
            'changes' => $changes,
        ];
    }
}
