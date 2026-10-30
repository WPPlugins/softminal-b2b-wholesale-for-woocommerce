<?php

namespace SoftminalB2B\Abilities\Registrations;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Concerns\ResolvesCustomers;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Abilities\WriteAbility;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Registration\Applicant;
use SoftminalB2B\Services\Settings;

class ApproveRegistration extends WriteAbility
{
    use ResolvesCustomers;

    public function name(): string
    {
        return 'approve-registration';
    }

    public function label(): string
    {
        return __('Approve trade registrations', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Approves up to 50 pending trade-account applications and puts them in a customer group (the store\'s default group for new applicants if you don\'t give one). Each approved customer is sent the approval email and gets trade prices straight away. Only pending applications can be approved. Preview first with dry_run, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        return [
            'user_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'minItems' => 1, 'maxItems' => Schema::MAX_PER_PAGE],
            'group_id' => Schema::id('The group to approve them into; defaults to the store\'s default group.'),
        ];
    }

    protected function required(): array
    {
        return ['user_ids'];
    }

    protected function plan(array $input)
    {
        $groupId = (int) ($input['group_id'] ?? 0) ?: (int) Settings::get('registration_default_group');
        $group   = $groupId ? Group::find($groupId) : null;

        if (!$group) {
            return new \WP_Error('no_group', __('Give a group_id: the store has no default group for new applicants.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        [$users, $errors] = $this->resolveCustomers($input);
        $items = [];
        $state = [];

        foreach ($users as $user) {
            if (!Applicant::isPending((int) $user->ID)) {
                $errors[] = ['user_id' => (int) $user->ID, 'error' => __('This application isn\'t pending.', 'softminal-b2b-wholesale-for-woocommerce')];
                continue;
            }

            $state[(int) $user->ID] = Applicant::statusOf((int) $user->ID);
            $items[] = ['user_id' => (int) $user->ID, 'applicant' => $this->customerLabel($user), 'group' => (string) $group->name];
        }

        return [
            'summary' => sprintf(
                /* translators: 1: number of applicants, 2: group name */
                _n('Would approve %1$d application into %2$s and email the customer.', 'Would approve %1$d applications into %2$s and email each customer.', count($items), 'softminal-b2b-wholesale-for-woocommerce'),
                count($items),
                $group->name
            ),
            'items'   => $items,
            'errors'  => $errors,
            'state'   => [$groupId, $state],
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $groupId = (int) $plan['state'][0];
        $items   = [];
        $changes = [];

        foreach ($plan['items'] as $item) {
            $ok      = Applicant::approve($item['user_id'], $groupId);
            $items[] = $item + ['ok' => $ok];

            if ($ok) {
                $changes[] = ['user_id' => $item['user_id'], 'before' => ['status' => Applicant::STATUS_PENDING], 'after' => ['status' => Applicant::STATUS_APPROVED, 'group_id' => $groupId]];
            }
        }

        return [
            'summary' => sprintf(
                /* translators: %d: number of applicants */
                _n('Approved %d application.', 'Approved %d applications.', count($changes), 'softminal-b2b-wholesale-for-woocommerce'),
                count($changes)
            ),
            'items'   => $items,
            'changes' => $changes,
        ];
    }
}
