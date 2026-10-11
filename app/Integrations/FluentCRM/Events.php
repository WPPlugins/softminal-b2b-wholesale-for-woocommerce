<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Turns our domain events into the normalised `smb2b_crm_{event}` actions
 * that the FluentCRM triggers listen to — one array payload each, so every
 * trigger reads a known shape and the source hooks' arg quirks are absorbed
 * here once. Mirrors Pro's Webhooks\Dispatcher.
 *
 * dispatch() also keeps the contact current *before* the trigger fires, so a
 * funnel always starts with the tags and company already in place, and it
 * is the one place the loop guard and the staff rule apply: a write-back
 * action in flight never re-triggers, and a staff account never syncs.
 */
class Events
{
    public const PREFIX        = 'smb2b_crm_';
    public const RESYNC_ACTION = 'smb2b_crm_resync';

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_action('smb2b_registration_submitted', static function ($userId, $business = []) {
            self::dispatch('registration_submitted', [
                'user_id'  => (int) $userId,
                'business' => is_array($business) ? $business : [],
            ]);
        }, 10, 2);

        add_action('smb2b_registration_approved', static function ($userId, $groupId = null) {
            self::dispatch('registration_approved', [
                'user_id'  => (int) $userId,
                'group_id' => $groupId ? (int) $groupId : null,
            ]);
        }, 10, 2);

        add_action('smb2b_registration_rejected', static function ($userId, $reason = '') {
            self::dispatch('registration_rejected', [
                'user_id' => (int) $userId,
                'reason'  => (string) $reason,
            ]);
        }, 10, 2);

        add_action('smb2b_group_assigned', static function ($userId, $groupId, $previousGroupId) {
            self::dispatch('group_changed', [
                'user_id'           => (int) $userId,
                'group_id'          => $groupId !== null ? (int) $groupId : null,
                'previous_group_id' => $previousGroupId !== null ? (int) $previousGroupId : null,
                'direction'         => self::direction($groupId !== null ? (int) $groupId : null, $previousGroupId !== null ? (int) $previousGroupId : null),
            ]);
        }, 10, 3);

        add_action(self::RESYNC_ACTION, [self::class, 'resync']);
    }

    /**
     * Sync the contact, then fire `smb2b_crm_{event}` with the payload.
     *
     * @param array<string, mixed> $payload Must carry `user_id`.
     */
    public static function dispatch(string $event, array $payload): void
    {
        $userId = (int) ($payload['user_id'] ?? 0);

        if ($userId <= 0 || !self::eligible($userId)) {
            return;
        }

        DataProvider::flush($userId);
        Contact::sync($userId);

        $payload['event'] = $event;

        /**
         * Fires for a B2B event the FluentCRM bridge has normalised, after the
         * contact was synced. Pro and add-ons fire their own through
         * Events::dispatch(); the FluentCRM triggers listen here.
         *
         * @param array<string, mixed> $payload
         */
        do_action('smb2b_crm_' . $event, $payload); // literal of self::PREFIX, so linters see the prefix
    }

    /**
     * Re-sync one customer's contact (tags, company) without any trigger —
     * for state that changes without a per-user event, like a credit hold.
     */
    public static function resync($userId): void
    {
        $userId = (int) $userId;

        if ($userId <= 0 || !self::eligible($userId)) {
            return;
        }

        DataProvider::flush($userId);
        Contact::sync($userId);
    }

    public static function direction(?int $to, ?int $from): string
    {
        if ($to === $from) {
            return 'unchanged';
        }

        if ($from === null) {
            return 'assigned';
        }

        if ($to === null) {
            return 'removed';
        }

        return 'moved';
    }

    private static function eligible(int $userId): bool
    {
        if (Contact::$suppress) {
            return false;
        }

        // Staff accounts are never customers to the CRM — the admin "check a
        // price" preview moves an admin between groups, for instance.
        return !user_can($userId, 'manage_woocommerce');
    }
}
