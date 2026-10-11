<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The half of the configuration that lives in FluentCRM's own Integrations
 * panel (default lists, default tags, contact status, enabled flag). Stored
 * in FluentCRM's fc_meta like every other provider's, so it sits with the
 * CRM's data rather than ours.
 */
class SyncSettings
{
    public const OPTION = '_smb2b_sync_settings';

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        $defaults = [
            'tags'           => [],
            'lists'          => [],
            'contact_status' => 'subscribed',
            'is_enabled'     => false,
            'synced_at'      => '',
            'synced_count'   => 0,
        ];

        $stored = fluentcrm_get_option(self::OPTION, []);
        $settings = wp_parse_args(is_array($stored) ? $stored : [], $defaults);

        $settings['tags']       = array_map('intval', (array) $settings['tags']);
        $settings['lists']      = array_map('intval', (array) $settings['lists']);
        $settings['is_enabled'] = (bool) $settings['is_enabled'];

        return $settings;
    }

    /**
     * @param array<string, mixed> $changes
     */
    public static function update(array $changes): void
    {
        $settings = array_merge(self::all(), $changes);

        fluentcrm_update_option(self::OPTION, $settings);
    }

    /** Whether the merchant has run the first sync (or re-enabled syncing) in FluentCRM. */
    public static function enabled(): bool
    {
        return self::all()['is_enabled'];
    }

    public static function contactStatus(): string
    {
        $status = (string) self::all()['contact_status'];

        return in_array($status, fluentcrm_subscriber_editable_statuses(), true) ? $status : 'subscribed';
    }
}
