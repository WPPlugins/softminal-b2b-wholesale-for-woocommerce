<?php

namespace SoftminalB2B\Abilities\Registrations;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Concerns\ResolvesCustomers;
use SoftminalB2B\Abilities\Schema;
use SoftminalB2B\Abilities\WriteAbility;
use SoftminalB2B\Registration\Applicant;

class RejectRegistration extends WriteAbility
{
    use ResolvesCustomers;

    protected bool $destructive = true;

    public function name(): string
    {
        return 'reject-registration';
    }

    public function label(): string
    {
        return __('Reject trade registrations', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Rejects up to 50 pending trade-account applications, with an optional reason the applicant sees in the rejection email. They keep a normal (retail) customer account. Only pending applications can be rejected. Preview first with dry_run, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        return [
            'user_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'minItems' => 1, 'maxItems' => Schema::MAX_PER_PAGE],
            'reason'   => ['type' => 'string', 'maxLength' => 500],
        ];
    }

    protected function required(): array
    {
        return ['user_ids'];
    }

    protected function plan(array $input)
    {
        [$users, $errors] = $this->resolveCustomers($input);
        $items = [];

        foreach ($users as $user) {
            if (!Applicant::isPending((int) $user->ID)) {
                $errors[] = ['user_id' => (int) $user->ID, 'error' => __('This application isn\'t pending.', 'softminal-b2b-wholesale-for-woocommerce')];
                continue;
            }

            $items[] = ['user_id' => (int) $user->ID, 'applicant' => $this->customerLabel($user)];
        }

        return [
            'summary' => sprintf(
                /* translators: %d: number of applicants */
                _n('Would reject %d application and email the applicant.', 'Would reject %d applications and email each applicant.', count($items), 'softminal-b2b-wholesale-for-woocommerce'),
                count($items)
            ),
            'items'   => $items,
            'errors'  => $errors,
            'state'   => array_column($items, 'user_id'),
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $reason  = sanitize_textarea_field((string) ($input['reason'] ?? ''));
        $items   = [];
        $changes = [];

        foreach ($plan['items'] as $item) {
            $ok      = Applicant::reject($item['user_id'], $reason);
            $items[] = $item + ['ok' => $ok];

            if ($ok) {
                $changes[] = ['user_id' => $item['user_id'], 'before' => ['status' => Applicant::STATUS_PENDING], 'after' => ['status' => Applicant::STATUS_REJECTED]];
            }
        }

        return [
            'summary' => sprintf(
                /* translators: %d: number of applicants */
                _n('Rejected %d application.', 'Rejected %d applications.', count($changes), 'softminal-b2b-wholesale-for-woocommerce'),
                count($changes)
            ),
            'items'   => $items,
            'changes' => $changes,
        ];
    }
}
