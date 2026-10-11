<?php

namespace SoftminalB2B\Integrations\FluentCRM\Triggers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Integrations\FluentCRM\Support\BaseB2BTrigger;

class RegistrationApproved extends BaseB2BTrigger
{
    protected function event(): string
    {
        return 'registration_approved';
    }

    protected function label(): string
    {
        return __('B2B application approved', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function description(): string
    {
        return __('Starts when an application is approved and the customer gets B2B pricing — the onboarding sequence.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function conditions(): array
    {
        return [
            'group_ids' => [
                'type'        => 'option_selectors',
                'option_key'  => 'smb2b_groups',
                'is_multiple' => true,
                'label'       => __('Approved into these groups', 'softminal-b2b-wholesale-for-woocommerce'),
                'placeholder' => __('Any group', 'softminal-b2b-wholesale-for-woocommerce'),
                'inline_help' => __('Leave blank to run for any group.', 'softminal-b2b-wholesale-for-woocommerce'),
            ],
        ];
    }

    protected function conditionDefaults(): array
    {
        return ['group_ids' => []];
    }

    protected function matches(array $payload, array $conditions): bool
    {
        return self::selectedOrAny($conditions, 'group_ids', $payload['group_id'] ?? '');
    }
}
