<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Install;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Registration\Applicant;
use SoftminalB2B\Services\Settings;

/**
 * Our card in FluentCRM → Settings → Integrations, and the backfill it runs.
 *
 * FluentCRM's panel owns the default lists, tags and contact status and the
 * Sync / Re-sync / Disable buttons; it drives the backfill page by page
 * (`syncing_page`, `last_sync_id`) and loops while we report `has_more`. We
 * sync *B2B* customers only — anyone with an application, a group, or a
 * company membership — and leave retail shoppers to FluentCRM's own
 * WooCommerce sync.
 */
class DeepIntegration
{
    public const CURSOR_OPTION = '_smb2b_sync_cursor';
    public const COUNT_OPTION  = '_smb2b_sync_count';

    private const BATCH = 20;

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_filter('fluentcrm_deep_integration_providers', [self::class, 'provider'], 10, 2);
        add_filter('fluentcrm_deep_integration_save_' . Bridge::PROVIDER, [self::class, 'save'], 10, 2);
        add_filter('fluentcrm_deep_integration_sync_' . Bridge::PROVIDER, [self::class, 'sync'], 10, 2);
    }

    /**
     * @param array<string, mixed> $providers
     * @return array<string, mixed>
     */
    public static function provider($providers, $withFields = false)
    {
        $settings = SyncSettings::all();

        $providers[Bridge::PROVIDER] = [
            'title'       => __('B2B Suite for WooCommerce', 'softminal-b2b-wholesale-for-woocommerce'),
            'sub_title'   => __('Sync your wholesale customers with their customer group, application status and company, so you can segment campaigns and run automations on B2B events.', 'softminal-b2b-wholesale-for-woocommerce'),
            'sync_title'  => __('B2B customers are not synced with FluentCRM yet.', 'softminal-b2b-wholesale-for-woocommerce'),
            'sync_desc'   => __('Choose the defaults below and run the first sync. After that, customers stay in sync as applications are approved, groups change and companies are updated.', 'softminal-b2b-wholesale-for-woocommerce'),
            'sync_button' => __('Sync B2B Customers', 'softminal-b2b-wholesale-for-woocommerce'),
            'type'        => 'commerce',
            'is_enabled'  => Settings::get('crm_integration_enabled') === 'yes',
            'logo'        => SMB2B_URL . 'resources/images/icon-b2b-suite.svg',
            'settings'    => [
                'tags'           => $settings['tags'],
                'lists'          => $settings['lists'],
                'contact_status' => $settings['contact_status'],
                'is_enabled'     => $settings['is_enabled'],
            ],
        ];

        return $providers;
    }

    /**
     * Save (or disable) from FluentCRM's panel.
     *
     * @param mixed                $result
     * @param array<string, mixed> $config
     * @return array<string, mixed>|\WP_Error
     */
    public static function save($result, $config)
    {
        if (Settings::get('crm_integration_enabled') !== 'yes') {
            return self::notEnabled();
        }

        $changes = self::settingsFrom($config);

        if (($config['action'] ?? '') === 'disable') {
            $changes['is_enabled']  = false;
            $changes['disabled_at'] = current_time('mysql');
        }

        SyncSettings::update($changes);

        return [
            'message'  => ($config['action'] ?? '') === 'disable'
                ? __('Automatic syncing is off. Existing contacts and tags were left as they are.', 'softminal-b2b-wholesale-for-woocommerce')
                : __('Settings have been saved.', 'softminal-b2b-wholesale-for-woocommerce'),
            'settings' => SyncSettings::all(),
        ];
    }

    /**
     * One page of the backfill, driven by FluentCRM's panel.
     *
     * @param mixed                $result
     * @param array<string, mixed> $config
     * @return array<string, mixed>|\WP_Error
     */
    public static function sync($result, $config)
    {
        if (Settings::get('crm_integration_enabled') !== 'yes') {
            return self::notEnabled();
        }

        $settings = self::settingsFrom($config);
        SyncSettings::update($settings);
        $settings = SyncSettings::all();

        $page = max(1, (int) ($config['syncing_page'] ?? 1));

        if ($page === 1) {
            fluentcrm_update_option(self::CURSOR_OPTION, 0);
            fluentcrm_update_option(self::COUNT_OPTION, 0);
        }

        // Tag/list automation events during a bulk import would start a
        // funnel per contact; FluentCRM's own importers silence them the
        // same way.
        if (!defined('FLUENTCRM_DISABLE_TAG_LIST_EVENTS')) {
            define('FLUENTCRM_DISABLE_TAG_LIST_EVENTS', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- FluentCRM's own switch
        }

        $budget  = min(50, max(5, (int) fluentCrmMaxRunTime()));
        $started = time();
        $cursor  = (int) fluentcrm_get_option(self::CURSOR_OPTION, 0);
        $done    = (int) fluentcrm_get_option(self::COUNT_OPTION, 0);

        while ((time() - $started) < $budget) {
            $ids = self::userIdsAfter($cursor, self::BATCH);

            if (!$ids) {
                break;
            }

            foreach ($ids as $userId) {
                Contact::write($userId, $settings);
                $cursor = $userId;
                $done++;
            }

            fluentcrm_update_option(self::CURSOR_OPTION, $cursor);
            fluentcrm_update_option(self::COUNT_OPTION, $done);

            if (count($ids) < self::BATCH) {
                break;
            }
        }

        $total   = self::total();
        $hasMore = self::userIdsAfter($cursor, 1) !== [];

        if (!$hasMore) {
            SyncSettings::update([
                'is_enabled'   => true,
                'synced_at'    => current_time('mysql'),
                'synced_count' => $done,
            ]);
        }

        return [
            'syncing_status' => [
                'page_total'   => $total,
                'record_total' => $total,
                'has_more'     => $hasMore,
                'current_page' => min($done, $total),
                'next_page'    => $done + 1,
                'reload_page'  => !$hasMore,
                'last_sync_id' => $cursor,
            ],
        ];
    }

    /**
     * B2B customers in id order after the cursor: anyone with an application
     * status, a group, or a company membership.
     *
     * @return int[]
     */
    public static function userIdsAfter(int $afterUserId, int $limit): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ids = $wpdb->get_col($wpdb->prepare(
            'SELECT user_id FROM (
                SELECT user_id FROM %i WHERE meta_key IN (%s, %s)
                UNION
                SELECT user_id FROM %i
             ) b2b
             WHERE user_id > %d
             ORDER BY user_id ASC
             LIMIT %d',
            $wpdb->usermeta,
            Applicant::META_STATUS,
            Group::USER_META_KEY,
            Install::tableName('company_users'),
            $afterUserId,
            $limit
        ));

        return array_map('intval', $ids);
    }

    public static function total(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM (
                SELECT user_id FROM %i WHERE meta_key IN (%s, %s)
                UNION
                SELECT user_id FROM %i
             ) b2b',
            $wpdb->usermeta,
            Applicant::META_STATUS,
            Group::USER_META_KEY,
            Install::tableName('company_users')
        ));
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function settingsFrom(array $config): array
    {
        $status = sanitize_text_field((string) ($config['contact_status'] ?? 'subscribed'));

        return [
            'tags'           => array_values(array_filter(array_map('intval', (array) ($config['tags'] ?? [])))),
            'lists'          => array_values(array_filter(array_map('intval', (array) ($config['lists'] ?? [])))),
            'contact_status' => in_array($status, fluentcrm_subscriber_editable_statuses(), true) ? $status : 'subscribed',
        ];
    }

    private static function notEnabled(): \WP_Error
    {
        return new \WP_Error(
            'smb2b_crm_disabled',
            __('Turn on the FluentCRM integration under B2B Suite → Settings → Integrations first.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }
}
