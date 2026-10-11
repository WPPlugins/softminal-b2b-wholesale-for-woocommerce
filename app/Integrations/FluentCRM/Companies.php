<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Services\Settings;
use SoftminalB2B\Support\Tier;

/**
 * Maps our B2B companies onto FluentCRM's (experimental) Companies and keeps
 * contacts attached to the right one. Our id → CRM id lives in a FluentCRM
 * option so the pairing survives either side being renamed.
 *
 * FluentCRM's Companies::createOrUpdate() matches by *name* when no id is
 * given, so after the first pairing we always send the mapped id; on first
 * contact an existing CRM company with the same name is adopted rather than
 * duplicated.
 */
class Companies
{
    public const MAP_OPTION = '_smb2b_company_map';

    public static function available(): bool
    {
        return Tier::isPro()
            && Settings::get('crm_sync_companies', 'yes') === 'yes'
            && self::moduleReady();
    }

    /**
     * FluentCRM's Companies module is on AND its tables exist. The module is
     * experimental: switching it on through FluentCRM's settings screen runs
     * the migration that creates `fc_companies`, but the option can also be
     * set without it (an import, a CLI), and then every company query — ours
     * and FluentCRM's own — fatals. A sync must never take a checkout or an
     * approval down with it, so the table is checked, once per request.
     */
    public static function moduleReady(): bool
    {
        static $ready = null;

        if ($ready !== null) {
            return $ready;
        }

        if (!class_exists(\FluentCrm\App\Services\Helper::class) || !\FluentCrm\App\Services\Helper::isCompanyEnabled()) {
            return $ready = false;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'fc_companies';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $ready = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table);
    }

    /**
     * Attach the contact to the CRM company for their B2B company (creating
     * or adopting it), and detach them from any other company of ours.
     *
     * @param object                    $subscriber FluentCrm\App\Models\Subscriber
     * @param array<string, mixed>|null $company    The payload's company block, or null when they have none.
     */
    public static function sync(object $subscriber, ?array $company): void
    {
        $map   = self::map();
        $crmId = $company ? self::crmIdFor($company, $map) : null;
        $ours  = array_map('intval', array_values($map));

        $current = [];
        foreach ($subscriber->companies ?? [] as $row) {
            $current[] = (int) $row->id;
        }

        // Leave companies we did not create alone; only ours are managed.
        $stale = array_values(array_diff(array_intersect($current, $ours), $crmId ? [$crmId] : []));
        if ($stale) {
            $subscriber->detachCompanies($stale);
        }

        if ($crmId && !in_array($crmId, $current, true)) {
            FluentCrmApi('companies')->attachContactsByIds([(int) $subscriber->id], [$crmId]);
        }

        // The primary company shown on the contact. Only replace it when it
        // is empty or one of ours, so a merchant-chosen primary stays.
        $primary = (int) ($subscriber->company_id ?? 0);
        if ($crmId && $primary !== $crmId && ($primary === 0 || in_array($primary, $ours, true))) {
            $subscriber->company_id = $crmId;
            $subscriber->save();
        } elseif (!$crmId && $primary && in_array($primary, $ours, true)) {
            $subscriber->company_id = null;
            $subscriber->save();
        }
    }

    /**
     * @param array<string, mixed> $company
     * @param array<int|string, int> $map
     */
    private static function crmIdFor(array $company, array &$map): ?int
    {
        $ourId = (int) ($company['id'] ?? 0);
        $name  = trim((string) ($company['name'] ?? ''));

        if ($ourId <= 0 || $name === '') {
            return null;
        }

        $data = [
            'name'        => $name,
            'description' => self::description($company),
        ];

        $mapped = isset($map[$ourId]) ? (int) $map[$ourId] : 0;

        if ($mapped > 0 && \FluentCrm\App\Models\Company::where('id', $mapped)->first()) {
            $data['id'] = $mapped;
        } else {
            $existing = \FluentCrm\App\Models\Company::where('name', $name)->first();
            if ($existing) {
                $data['id'] = (int) $existing->id;
            }
        }

        $crm = FluentCrmApi('companies')->createOrUpdate($data);

        if (!$crm) {
            return null;
        }

        if ($mapped !== (int) $crm->id) {
            $map[$ourId] = (int) $crm->id;
            fluentcrm_update_option(self::MAP_OPTION, $map);
        }

        return (int) $crm->id;
    }

    /**
     * @param array<string, mixed> $company
     */
    private static function description(array $company): string
    {
        $parts = [];

        if (!empty($company['vat_number'])) {
            $parts[] = sprintf(
                /* translators: %s: VAT number */
                __('VAT: %s', 'softminal-b2b-wholesale-for-woocommerce'),
                (string) $company['vat_number']
            );
        }

        $parts[] = __('Synced from B2B Suite for WooCommerce.', 'softminal-b2b-wholesale-for-woocommerce');

        return implode(' ', $parts);
    }

    /**
     * @return array<int|string, int>
     */
    public static function map(): array
    {
        $map = fluentcrm_get_option(self::MAP_OPTION, []);

        return is_array($map) ? $map : [];
    }
}
