<?php

namespace SoftminalB2B\Integrations\FluentCRM\Actions;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Integrations\FluentCRM\Support\BaseB2BAction;
use SoftminalB2B\Models\Group;

/**
 * Move the customer into a pricing group, or out of their group back to
 * retail. Goes through Group::assignUser(), the same path as the admin, so
 * the change fires `smb2b_group_assigned` like any other.
 */
class ChangeGroup extends BaseB2BAction
{
    protected function key(): string
    {
        return 'change_group';
    }

    protected function title(): string
    {
        return __('Change customer group', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function description(): string
    {
        return __('Move the customer into a pricing group, or back to retail pricing.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function defaults(): array
    {
        return ['mode' => 'assign', 'group_id' => ''];
    }

    protected function fields(): array
    {
        return [
            'mode'     => [
                'type'    => 'radio',
                'label'   => __('Change', 'softminal-b2b-wholesale-for-woocommerce'),
                'options' => self::options([
                    'assign' => __('Move into a group', 'softminal-b2b-wholesale-for-woocommerce'),
                    'remove' => __('Remove from their group (retail pricing)', 'softminal-b2b-wholesale-for-woocommerce'),
                ]),
            ],
            'group_id' => [
                'type'        => 'option_selectors',
                'option_key'  => 'smb2b_groups',
                'is_multiple' => false,
                'label'       => __('Group', 'softminal-b2b-wholesale-for-woocommerce'),
                'placeholder' => __('Select a customer group', 'softminal-b2b-wholesale-for-woocommerce'),
                'dependency'  => [
                    'depends_on' => 'mode',
                    'operator'   => '=',
                    'value'      => 'assign',
                ],
            ],
        ];
    }

    protected function perform(int $userId, array $settings)
    {
        $current = Group::forUser($userId);

        if (($settings['mode'] ?? 'assign') === 'remove') {
            if (!$current) {
                return new \WP_Error('smb2b_no_change', __('The customer is not in a group, so there was nothing to remove.', 'softminal-b2b-wholesale-for-woocommerce'));
            }

            Group::assignUser($userId, null);

            return sprintf(
                /* translators: %s: group name */
                __('Removed from “%s” (now retail pricing)', 'softminal-b2b-wholesale-for-woocommerce'),
                (string) $current->name
            );
        }

        $groupId = (int) ($settings['group_id'] ?? 0);
        $group   = $groupId > 0 ? Group::find($groupId) : null;

        if (!$group) {
            return new \WP_Error('smb2b_no_group', __('No customer group is chosen in this step, or it no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if ($current && (int) $current->id === (int) $group->id) {
            return new \WP_Error('smb2b_no_change', __('The customer is already in that group.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if (!Group::assignUser($userId, (int) $group->id)) {
            return new \WP_Error('smb2b_assign_failed', __('The group could not be changed.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        return sprintf(
            /* translators: 1: new group, 2: previous group */
            __('Moved into “%1$s” (was %2$s)', 'softminal-b2b-wholesale-for-woocommerce'),
            (string) $group->name,
            $current ? '“' . (string) $current->name . '”' : __('no group', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }
}
