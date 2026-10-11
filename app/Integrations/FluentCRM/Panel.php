<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Install;
use SoftminalB2B\Menu;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Support\Tier;

/**
 * The B2B view of a contact inside FluentCRM — a "B2B" tab on the contact,
 * a compact sidebar widget, and (when FluentCRM's Companies module is on) a
 * "B2B" tab on the CRM company. Read-only: sales reps who live in the CRM
 * see tier, application state, company, credit and open quotes without
 * leaving it, with deep links into our admin for anyone allowed there.
 *
 * FluentCRM renders `content_html` raw, so every value is escaped here.
 */
class Panel
{
    public const SECTION = 'smb2b';

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered || !function_exists('FluentCrmApi')) {
            return;
        }

        self::$registered = true;

        $extender = FluentCrmApi('extender');
        $extender->addProfileSection(self::SECTION, __('B2B', 'softminal-b2b-wholesale-for-woocommerce'), [self::class, 'contactSection']);
        $extender->addContactWidget([self::class, 'widget'], 20);

        if (Companies::available()) {
            $extender->addCompanyProfileSection(self::SECTION, __('B2B', 'softminal-b2b-wholesale-for-woocommerce'), [self::class, 'companySection']);
        }
    }

    // ---------------------------------------------------------------- contact

    /**
     * @param array<string, mixed> $content
     * @param object               $subscriber FluentCrm\App\Models\Subscriber
     * @return array<string, mixed>
     */
    public static function contactSection($content, $subscriber)
    {
        $content['heading'] = __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce');

        $payload = self::payloadFor($subscriber);

        if (!$payload) {
            $content['content_html'] = self::note(__('This contact is not linked to a customer account, so there is no B2B profile to show.', 'softminal-b2b-wholesale-for-woocommerce'));
            return $content;
        }

        $html = self::styles();

        $html .= self::block(__('Account', 'softminal-b2b-wholesale-for-woocommerce'), [
            __('Customer group', 'softminal-b2b-wholesale-for-woocommerce')     => $payload['group']['name'] ?? __('None (retail pricing)', 'softminal-b2b-wholesale-for-woocommerce'),
            __('Application', 'softminal-b2b-wholesale-for-woocommerce')        => self::applicationLine($payload['approval']),
            __('Company', 'softminal-b2b-wholesale-for-woocommerce')            => self::companyLine($payload['company']),
        ]);

        if (!empty($payload['business'])) {
            $rows = [];
            foreach ($payload['business'] as $key => $value) {
                if (is_scalar($value) && trim((string) $value) !== '') {
                    $rows[ucfirst(str_replace('_', ' ', (string) $key))] = (string) $value;
                }
            }
            if ($rows) {
                $html .= self::block(__('Business details', 'softminal-b2b-wholesale-for-woocommerce'), $rows);
            }
        }

        if (!empty($payload['credit'])) {
            $html .= self::block(__('Credit', 'softminal-b2b-wholesale-for-woocommerce'), self::creditRows($payload['credit']));
        }

        if (Tier::isPro() && !empty($payload['quotes'])) {
            $html .= self::block(__('Quotes', 'softminal-b2b-wholesale-for-woocommerce'), self::quoteRows($payload['quotes']));
        }

        $html .= self::links($payload);

        $content['content_html'] = $html;

        return $content;
    }

    /**
     * The compact sidebar card: group, status, company, available credit.
     *
     * @param object $subscriber
     * @return array<string, string>|null
     */
    public static function widget($subscriber)
    {
        $payload = self::payloadFor($subscriber);

        if (!$payload) {
            return null;
        }

        $lines = [];

        $lines[] = sprintf(
            '<strong>%s</strong> %s',
            esc_html__('Group:', 'softminal-b2b-wholesale-for-woocommerce'),
            esc_html($payload['group']['name'] ?? __('None', 'softminal-b2b-wholesale-for-woocommerce'))
        );

        if ($status = SmartCodes::statusLabel($payload['approval']['status'] ?? null)) {
            $lines[] = sprintf('<strong>%s</strong> %s', esc_html__('Application:', 'softminal-b2b-wholesale-for-woocommerce'), esc_html($status));
        }

        if (!empty($payload['company']['name'])) {
            $lines[] = sprintf('<strong>%s</strong> %s', esc_html__('Company:', 'softminal-b2b-wholesale-for-woocommerce'), esc_html($payload['company']['name']));
        }

        if (isset($payload['credit']['available'])) {
            $lines[] = sprintf(
                '<strong>%s</strong> %s%s',
                esc_html__('Available credit:', 'softminal-b2b-wholesale-for-woocommerce'),
                esc_html(DataProvider::money((float) $payload['credit']['available'])),
                !empty($payload['credit']['on_hold']) ? ' <span style="color:#b32d2e">' . esc_html__('(on hold)', 'softminal-b2b-wholesale-for-woocommerce') . '</span>' : ''
            );
        }

        if (!empty($payload['quotes']['open_count'])) {
            $lines[] = sprintf(
                '<strong>%s</strong> %s',
                esc_html__('Open quotes:', 'softminal-b2b-wholesale-for-woocommerce'),
                esc_html((string) (int) $payload['quotes']['open_count'])
            );
        }

        return [
            'title'   => __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce'),
            'content' => '<div style="line-height:1.7">' . implode('<br>', $lines) . '</div>',
        ];
    }

    // ---------------------------------------------------------------- company

    /**
     * @param array<string, mixed> $content
     * @param object               $company FluentCrm\App\Models\Company
     * @return array<string, mixed>
     */
    public static function companySection($content, $company)
    {
        global $wpdb;

        $content['heading'] = __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce');

        $ourId = array_search((int) $company->id, array_map('intval', Companies::map()), true);

        if ($ourId === false) {
            $content['content_html'] = self::note(__('This company is not linked to a B2B company, so there is nothing to show.', 'softminal-b2b-wholesale-for-woocommerce'));
            return $content;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row($wpdb->prepare('SELECT id, name, vat_number, vat_status, group_id FROM %i WHERE id = %d', Install::tableName('companies'), (int) $ourId));

        if (!$row) {
            $content['content_html'] = self::note(__('The linked B2B company no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
            return $content;
        }

        $group = $row->group_id ? Group::find((int) $row->group_id) : null;

        $html = self::styles();
        $html .= self::block(__('Company', 'softminal-b2b-wholesale-for-woocommerce'), [
            __('Name', 'softminal-b2b-wholesale-for-woocommerce')           => (string) $row->name,
            __('Pricing group', 'softminal-b2b-wholesale-for-woocommerce')  => $group ? (string) $group->name : __('None (members keep their own group)', 'softminal-b2b-wholesale-for-woocommerce'),
            __('VAT number', 'softminal-b2b-wholesale-for-woocommerce')     => $row->vat_number ? (string) $row->vat_number . ' (' . (string) $row->vat_status . ')' : __('Not provided', 'softminal-b2b-wholesale-for-woocommerce'),
        ]);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $members = $wpdb->get_results($wpdb->prepare(
            'SELECT m.user_id, m.role, u.display_name, u.user_email FROM %i m INNER JOIN %i u ON u.ID = m.user_id WHERE m.company_id = %d ORDER BY u.display_name ASC',
            Install::tableName('company_users'),
            $wpdb->users,
            (int) $row->id
        ));

        if ($members) {
            $items = '';
            foreach ($members as $member) {
                $items .= sprintf(
                    '<li>%s <span class="smb2b-muted">&lt;%s&gt;</span> — %s</li>',
                    esc_html((string) $member->display_name),
                    esc_html((string) $member->user_email),
                    esc_html(SmartCodes::roleLabel((string) $member->role) ?? (string) $member->role)
                );
            }
            $html .= '<div class="smb2b-block"><h4>' . esc_html__('Members', 'softminal-b2b-wholesale-for-woocommerce') . '</h4><ul class="smb2b-list">' . $items . '</ul></div>';

            $credit = DataProvider::forUser((int) $members[0]->user_id)['credit'] ?? null;
            if (!empty($credit)) {
                $html .= self::block(__('Credit', 'softminal-b2b-wholesale-for-woocommerce'), self::creditRows($credit));
            }
        }

        if (current_user_can('manage_woocommerce')) {
            $html .= '<p><a href="' . esc_url(Menu::url('companies')) . '" target="_blank" rel="noopener">' . esc_html__('Open in B2B Suite', 'softminal-b2b-wholesale-for-woocommerce') . ' ↗</a></p>';
        }

        $content['content_html'] = $html;

        return $content;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param object $subscriber
     * @return array<string, mixed>
     */
    private static function payloadFor($subscriber): array
    {
        $userId = (int) ($subscriber->user_id ?? 0);

        return $userId > 0 ? DataProvider::forUser($userId) : [];
    }

    /**
     * @param array<string, mixed> $approval
     */
    private static function applicationLine(array $approval): string
    {
        $label = SmartCodes::statusLabel($approval['status'] ?? null);

        if (!$label) {
            return __('Never applied', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $when = SmartCodes::date($approval['decided_at'] ?? null) ?: SmartCodes::date($approval['applied_at'] ?? null);

        if ($when) {
            /* translators: 1: status, 2: date */
            $label = sprintf(__('%1$s (%2$s)', 'softminal-b2b-wholesale-for-woocommerce'), $label, $when);
        }

        if (!empty($approval['reason'])) {
            $label .= ' — ' . (string) $approval['reason'];
        }

        return $label;
    }

    /**
     * @param array<string, mixed>|null $company
     */
    private static function companyLine(?array $company): string
    {
        if (!$company) {
            return __('None', 'softminal-b2b-wholesale-for-woocommerce');
        }

        $line = (string) $company['name'];

        if ($role = SmartCodes::roleLabel($company['role'] ?? null)) {
            $line .= ' — ' . $role;
        }

        if (!empty($company['vat_number'])) {
            $line .= ' · VAT ' . (string) $company['vat_number'];
        }

        return $line;
    }

    /**
     * @param array<string, mixed> $credit
     * @return array<string, string>
     */
    private static function creditRows(array $credit): array
    {
        $rows = [
            __('Credit limit', 'softminal-b2b-wholesale-for-woocommerce') => DataProvider::money((float) ($credit['limit'] ?? 0)),
            __('Payment terms', 'softminal-b2b-wholesale-for-woocommerce') => sprintf(
                /* translators: %d: days */
                _n('%d day', '%d days', (int) ($credit['terms_days'] ?? 0), 'softminal-b2b-wholesale-for-woocommerce'),
                (int) ($credit['terms_days'] ?? 0)
            ),
        ];

        if (array_key_exists('used', $credit)) {
            $rows[__('Owed', 'softminal-b2b-wholesale-for-woocommerce')]      = DataProvider::money((float) $credit['used']);
            $rows[__('Available', 'softminal-b2b-wholesale-for-woocommerce')] = DataProvider::money((float) $credit['available']);
        }

        if (!empty($credit['overdue_total'])) {
            $rows[__('Overdue', 'softminal-b2b-wholesale-for-woocommerce')] = sprintf(
                /* translators: 1: amount, 2: days */
                __('%1$s (oldest %2$d days late)', 'softminal-b2b-wholesale-for-woocommerce'),
                DataProvider::money((float) $credit['overdue_total']),
                (int) ($credit['oldest_invoice_days'] ?? 0)
            );
        }

        if (array_key_exists('on_hold', $credit)) {
            $rows[__('Credit hold', 'softminal-b2b-wholesale-for-woocommerce')] = $credit['on_hold']
                ? __('Yes — ordering on account is blocked', 'softminal-b2b-wholesale-for-woocommerce')
                : __('No', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $quotes
     * @return array<string, string>
     */
    private static function quoteRows(array $quotes): array
    {
        $rows = [__('Open quotes', 'softminal-b2b-wholesale-for-woocommerce') => (string) (int) ($quotes['open_count'] ?? 0)];

        if (!empty($quotes['latest'])) {
            $latest = $quotes['latest'];
            $line   = sprintf('#%d — %s, %s', (int) $latest['id'], (string) $latest['status'], DataProvider::money((float) $latest['total']));
            if ($expiry = SmartCodes::date($latest['expires_at'] ?? null)) {
                /* translators: %s: date */
                $line .= ' · ' . sprintf(__('expires %s', 'softminal-b2b-wholesale-for-woocommerce'), $expiry);
            }
            $rows[__('Latest quote', 'softminal-b2b-wholesale-for-woocommerce')] = $line;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function links(array $payload): string
    {
        $links = [];

        if (current_user_can('manage_woocommerce')) {
            $links[] = ['url' => Menu::url('customers'), 'label' => __('Customers in B2B Suite', 'softminal-b2b-wholesale-for-woocommerce')];
            if (!empty($payload['urls']['admin_company'])) {
                $links[] = ['url' => $payload['urls']['admin_company'], 'label' => __('Company in B2B Suite', 'softminal-b2b-wholesale-for-woocommerce')];
            }
            if (!empty($payload['quotes']['latest']['admin_url'])) {
                $links[] = ['url' => $payload['quotes']['latest']['admin_url'], 'label' => __('Quotes in B2B Suite', 'softminal-b2b-wholesale-for-woocommerce')];
            }
        }

        if (!$links) {
            return '';
        }

        $html = '<p class="smb2b-links">';
        foreach ($links as $link) {
            $html .= '<a href="' . esc_url((string) $link['url']) . '" target="_blank" rel="noopener">' . esc_html((string) $link['label']) . ' ↗</a> ';
        }

        return $html . '</p>';
    }

    /**
     * A titled definition list; keys and values are escaped here.
     *
     * @param array<string, string> $rows
     */
    private static function block(string $title, array $rows): string
    {
        $html = '<div class="smb2b-block"><h4>' . esc_html($title) . '</h4><dl class="smb2b-dl">';

        foreach ($rows as $label => $value) {
            $html .= '<dt>' . esc_html((string) $label) . '</dt><dd>' . esc_html((string) $value) . '</dd>';
        }

        return $html . '</dl></div>';
    }

    private static function note(string $text): string
    {
        return '<p class="smb2b-muted">' . esc_html($text) . '</p>';
    }

    private static function styles(): string
    {
        return '<style>'
            . '.smb2b-block{margin:0 0 18px}.smb2b-block h4{margin:0 0 8px;font-size:13px;text-transform:uppercase;letter-spacing:.04em;opacity:.7}'
            . '.smb2b-dl{display:grid;grid-template-columns:160px 1fr;gap:6px 16px;margin:0}.smb2b-dl dt{opacity:.7}.smb2b-dl dd{margin:0}'
            . '.smb2b-list{margin:0;padding-left:18px}.smb2b-muted{opacity:.7}.smb2b-links a{margin-right:14px}'
            . '</style>';
    }
}
