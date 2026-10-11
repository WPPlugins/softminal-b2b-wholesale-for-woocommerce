<?php

namespace SoftminalB2B\Integrations\FluentCRM\Triggers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Integrations\FluentCRM\Support\BaseB2BTrigger;

class GroupChanged extends BaseB2BTrigger
{
    protected function event(): string
    {
        return 'group_changed';
    }

    protected function label(): string
    {
        return __('Customer group changed', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function description(): string
    {
        return __('Starts when a customer is moved into, between, or out of pricing groups — tier upgrades, downgrades and removals.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function conditions(): array
    {
        return [
            'direction' => [
                'type'    => 'select',
                'label'   => __('Kind of change', 'softminal-b2b-wholesale-for-woocommerce'),
                'options' => self::options([
                    'any'      => __('Any change', 'softminal-b2b-wholesale-for-woocommerce'),
                    'assigned' => __('Given a group for the first time', 'softminal-b2b-wholesale-for-woocommerce'),
                    'moved'    => __('Moved from one group to another', 'softminal-b2b-wholesale-for-woocommerce'),
                    'removed'  => __('Removed from their group (back to retail)', 'softminal-b2b-wholesale-for-woocommerce'),
                ]),
            ],
            'to_group_ids' => [
                'type'        => 'option_selectors',
                'option_key'  => 'smb2b_groups',
                'is_multiple' => true,
                'label'       => __('Moved into these groups', 'softminal-b2b-wholesale-for-woocommerce'),
                'placeholder' => __('Any group', 'softminal-b2b-wholesale-for-woocommerce'),
                'inline_help' => __('Leave blank for any. Ignored for removals.', 'softminal-b2b-wholesale-for-woocommerce'),
            ],
            'from_group_ids' => [
                'type'        => 'option_selectors',
                'option_key'  => 'smb2b_groups',
                'is_multiple' => true,
                'label'       => __('Moved out of these groups', 'softminal-b2b-wholesale-for-woocommerce'),
                'placeholder' => __('Any group', 'softminal-b2b-wholesale-for-woocommerce'),
                'inline_help' => __('Leave blank for any. Ignored for first assignments.', 'softminal-b2b-wholesale-for-woocommerce'),
            ],
        ];
    }

    protected function conditionDefaults(): array
    {
        return ['direction' => 'any', 'to_group_ids' => [], 'from_group_ids' => []];
    }

    protected function matches(array $payload, array $conditions): bool
    {
        $direction = (string) ($conditions['direction'] ?? 'any');

        if ($direction !== 'any' && $direction !== (string) ($payload['direction'] ?? '')) {
            return false;
        }

        if (($payload['group_id'] ?? null) !== null && !self::selectedOrAny($conditions, 'to_group_ids', $payload['group_id'])) {
            return false;
        }

        if (($payload['previous_group_id'] ?? null) !== null && !self::selectedOrAny($conditions, 'from_group_ids', $payload['previous_group_id'])) {
            return false;
        }

        return true;
    }
}
