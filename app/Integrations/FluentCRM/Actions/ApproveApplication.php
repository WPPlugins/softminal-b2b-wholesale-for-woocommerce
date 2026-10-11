<?php

namespace SoftminalB2B\Integrations\FluentCRM\Actions;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Integrations\FluentCRM\Support\BaseB2BAction;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Registration\Applicant;
use SoftminalB2B\Registration\Emails;

/**
 * Approve the contact's B2B application into a group — the hands-off
 * onboarding step. Goes through Applicant::approve(), the same path as the
 * Applications screen, so pricing, counters and hooks behave identically.
 * A rejected applicant is never approved by an automation.
 */
class ApproveApplication extends BaseB2BAction
{
    protected function key(): string
    {
        return 'approve_application';
    }

    protected function title(): string
    {
        return __('Approve B2B application', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function description(): string
    {
        return __('Approve the customer for B2B pricing in the chosen group.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function defaults(): array
    {
        return [
            'group_id'          => '',
            'who'               => 'pending',
            'send_email'        => 'yes',
        ];
    }

    protected function fields(): array
    {
        return [
            'group_id'   => [
                'type'        => 'option_selectors',
                'option_key'  => 'smb2b_groups',
                'is_multiple' => false,
                'label'       => __('Approve into group', 'softminal-b2b-wholesale-for-woocommerce'),
                'placeholder' => __('Select a customer group', 'softminal-b2b-wholesale-for-woocommerce'),
            ],
            'who'        => [
                'type'    => 'radio',
                'label'   => __('Who can be approved', 'softminal-b2b-wholesale-for-woocommerce'),
                'options' => self::options([
                    'pending'      => __('Only customers with a pending B2B application', 'softminal-b2b-wholesale-for-woocommerce'),
                    'pending_none' => __('Pending applicants, and customers who never applied (e.g. signed up through another form)', 'softminal-b2b-wholesale-for-woocommerce'),
                ]),
                'inline_help' => __('Rejected applicants are never approved by an automation.', 'softminal-b2b-wholesale-for-woocommerce'),
            ],
            'send_email' => [
                'type'        => 'yes_no_check',
                'label'       => '',
                'check_label' => __('Send the customer the usual approval email', 'softminal-b2b-wholesale-for-woocommerce'),
            ],
        ];
    }

    protected function perform(int $userId, array $settings)
    {
        $groupId = (int) ($settings['group_id'] ?? 0);
        $group   = $groupId > 0 ? Group::find($groupId) : null;

        if (!$group) {
            return new \WP_Error('smb2b_no_group', __('No customer group is chosen in this step, or it no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $status = Applicant::statusOf($userId);

        if ($status === Applicant::STATUS_APPROVED) {
            return new \WP_Error('smb2b_already', __('The customer is already approved.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if ($status === Applicant::STATUS_REJECTED) {
            return new \WP_Error('smb2b_rejected', __('The customer’s application was rejected; automations never overturn that.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if ($status === null && ($settings['who'] ?? 'pending') !== 'pending_none') {
            return new \WP_Error('smb2b_not_applied', __('The customer has not applied for B2B, and this step only approves pending applications.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $silence = ($settings['send_email'] ?? 'yes') !== 'yes';

        if ($silence) {
            remove_action('smb2b_registration_approved', [Emails::class, 'onApproved'], 10);
        }

        try {
            $approved = Applicant::approve($userId, (int) $group->id);
        } finally {
            if ($silence) {
                add_action('smb2b_registration_approved', [Emails::class, 'onApproved'], 10, 2);
            }
        }

        if (!$approved) {
            return new \WP_Error('smb2b_approve_failed', __('The application could not be approved.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        return sprintf(
            /* translators: %s: group name */
            __('Approved into “%s”', 'softminal-b2b-wholesale-for-woocommerce'),
            (string) $group->name
        ) . ($silence ? ' ' . __('(no email sent)', 'softminal-b2b-wholesale-for-woocommerce') : '');
    }
}
