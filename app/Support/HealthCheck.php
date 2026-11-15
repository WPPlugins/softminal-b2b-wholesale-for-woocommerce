<?php

namespace SoftminalB2B\Support;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Install;
use SoftminalB2B\Models\Group;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Services\Settings;

/**
 * The store check (roadmap P7): finds setups that look fine but don't work —
 * rules that can never apply, customers who silently pay retail, a sign-up
 * nobody can reach. Each problem comes with one line of explanation and a
 * link to the screen that fixes it. Shown on the Dashboard and as one test on
 * WordPress's Site Health screen.
 *
 * Every check is one cheap query or a settings read; nothing loops products.
 */
class HealthCheck
{
    public const WARNING = 'warning';
    public const INFO    = 'info';

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_filter('site_status_tests', [self::class, 'registerSiteHealth']);
    }

    /**
     * Every problem found, warnings first.
     *
     * @return array<int, array{key: string, severity: string, title: string, action: array{label: string, path?: string, url?: string}}>
     */
    public static function run(): array
    {
        $issues = array_merge(
            self::groupChecks(),
            self::orphanedPriceRules(),
            self::quantityRuleChecks(),
            self::registrationChecks(),
            self::endedSchedules(),
            self::deliveryChecks()
        );

        /**
         * Filter the store check's findings. Add-ons can append their own
         * {key, severity, title, action} entries.
         *
         * @param array<int, array<string, mixed>> $issues
         */
        $issues = (array) apply_filters('smb2b_health_checks', $issues);

        usort($issues, static fn ($a, $b) => ($a['severity'] === self::WARNING ? 0 : 1) <=> ($b['severity'] === self::WARNING ? 0 : 1));

        return $issues;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function groupChecks(): array
    {
        $issues  = [];
        $members = Group::memberSummary(1);
        $rules   = PriceRule::countsByGroup();

        foreach (Group::all() as $group) {
            $id    = (int) $group->id;
            $count = (int) ($members[$id]['total'] ?? 0);
            $ruleCount = (int) ($rules[$id] ?? 0);

            if ($count > 0 && $ruleCount === 0) {
                $issues[] = self::issue(
                    'group_no_rules_' . $id,
                    self::WARNING,
                    sprintf(
                        /* translators: 1: group name, 2: number of customers */
                        _n('“%1$s” has %2$d customer but no price rules, so they pay retail prices.', '“%1$s” has %2$d customers but no price rules, so they pay retail prices.', $count, 'softminal-b2b-wholesale-for-woocommerce'),
                        (string) $group->name,
                        $count
                    ),
                    __('Add a price rule', 'softminal-b2b-wholesale-for-woocommerce'),
                    '/price-rules'
                );
            } elseif ($count === 0 && $ruleCount > 0) {
                $issues[] = self::issue(
                    'group_no_members_' . $id,
                    self::INFO,
                    sprintf(
                        /* translators: %s: group name */
                        __('“%s” has price rules but no customers yet, so its prices apply to nobody.', 'softminal-b2b-wholesale-for-woocommerce'),
                        (string) $group->name
                    ),
                    __('Add customers', 'softminal-b2b-wholesale-for-woocommerce'),
                    '/groups'
                );
            }
        }

        return $issues;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function orphanedPriceRules(): array
    {
        $count = self::orphanCount('price_rules', ['product', 'category', 'tag', 'customer']);

        if ($count === 0) {
            return [];
        }

        return [self::issue(
            'orphaned_price_rules',
            self::WARNING,
            sprintf(
                /* translators: %d: number of rules */
                _n('%d price rule targets a product, category, tag or customer that was deleted, so it never applies.', '%d price rules target a product, category, tag or customer that was deleted, so they never apply.', $count, 'softminal-b2b-wholesale-for-woocommerce'),
                $count
            ),
            __('Review price rules', 'softminal-b2b-wholesale-for-woocommerce'),
            '/price-rules'
        )];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function quantityRuleChecks(): array
    {
        global $wpdb;

        $issues = [];
        $table  = Install::tableName('quantity_rules');

        // $table is a plugin-owned identifier from Install::tableName(), not user input.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $duplicates = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM (
                SELECT 1 FROM `{$table}`
                WHERE active = 1 AND deleted_at IS NULL AND scope IN ('product', 'category')
                GROUP BY scope, object_id, COALESCE(group_id, 0)
                HAVING COUNT(*) > 1
            ) AS dupes"
        );
        // phpcs:enable

        if ($duplicates > 0) {
            $issues[] = self::issue(
                'duplicate_quantity_rules',
                self::WARNING,
                sprintf(
                    /* translators: %d: number of products or categories */
                    _n('%d product or category has more than one quantity rule for the same customers. Only one of them applies.', '%d products or categories have more than one quantity rule for the same customers. Only one of each applies.', $duplicates, 'softminal-b2b-wholesale-for-woocommerce'),
                    $duplicates
                ),
                __('Review order quantities', 'softminal-b2b-wholesale-for-woocommerce'),
                '/quantity-rules'
            );
        }

        $orphans = self::orphanCount('quantity_rules', ['product', 'category']);

        if ($orphans > 0) {
            $issues[] = self::issue(
                'orphaned_quantity_rules',
                self::INFO,
                sprintf(
                    /* translators: %d: number of rules */
                    _n('%d quantity rule targets a deleted product or category.', '%d quantity rules target a deleted product or category.', $orphans, 'softminal-b2b-wholesale-for-woocommerce'),
                    $orphans
                ),
                __('Review order quantities', 'softminal-b2b-wholesale-for-woocommerce'),
                '/quantity-rules'
            );
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $paused = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}` WHERE scope = 'global' AND active = 0 AND deleted_at IS NULL");

        if ($paused > 0) {
            $issues[] = self::issue(
                'paused_order_rules',
                self::INFO,
                sprintf(
                    /* translators: %d: number of rules */
                    _n('%d order minimum is paused. Imported order minimums were paused when B2B Suite started enforcing them; switch on the ones you want.', '%d order minimums are paused. Imported order minimums were paused when B2B Suite started enforcing them; switch on the ones you want.', $paused, 'softminal-b2b-wholesale-for-woocommerce'),
                    $paused
                ),
                __('Review order minimums', 'softminal-b2b-wholesale-for-woocommerce'),
                '/quantity-rules'
            );
        }

        return $issues;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function registrationChecks(): array
    {
        $issues  = [];
        $hidden  = Settings::get('hide_prices_for_guests') === 'yes';
        $open    = Settings::get('registration_enabled') === 'yes';

        if ($hidden && !$open) {
            $issues[] = self::issue(
                'hidden_prices_no_signup',
                self::WARNING,
                __('Prices are hidden from guests, but trade sign-up is closed, so new buyers have no way to see prices.', 'softminal-b2b-wholesale-for-woocommerce'),
                __('Open sign-up', 'softminal-b2b-wholesale-for-woocommerce'),
                '/settings/general'
            );
        }

        if ($open && self::registrationPageId() === null) {
            $issues[] = self::issue(
                'no_registration_page',
                self::WARNING,
                __('Trade sign-up is open, but no published page has the registration form.', 'softminal-b2b-wholesale-for-woocommerce'),
                __('Set up the page', 'softminal-b2b-wholesale-for-woocommerce'),
                '/settings/pages'
            );
        }

        return $issues;
    }

    /**
     * Rules switched on whose end date has passed: harmless, but clutter.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function endedSchedules(): array
    {
        global $wpdb;

        $today = Schedule::today();
        $ended = 0;

        foreach (['price_rules', 'bogo_rules', 'cart_discount_rules'] as $table) {
            $name = Install::tableName($table);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $ended += (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$name}` WHERE active = 1 AND deleted_at IS NULL AND ends_on IS NOT NULL AND ends_on < %s", $today));
        }

        if ($ended === 0) {
            return [];
        }

        return [self::issue(
            'ended_schedules',
            self::INFO,
            sprintf(
                /* translators: %d: number of rules */
                _n('%d rule or deal has passed its end date and no longer applies. Move it to the Trash when you’re done with it.', '%d rules or deals have passed their end date and no longer apply. Move them to the Trash when you’re done with them.', $ended, 'softminal-b2b-wholesale-for-woocommerce'),
                $ended
            ),
            __('Review price rules', 'softminal-b2b-wholesale-for-woocommerce'),
            '/price-rules'
        )];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function deliveryChecks(): array
    {
        $issues = [];

        if (!MailHealth::hasSmtp()) {
            $issues[] = self::issue(
                'no_smtp',
                self::INFO,
                __('Approval, invoice and quote emails go through WordPress’s default mail, which many inboxes send to spam. A mail service plugin makes delivery reliable.', 'softminal-b2b-wholesale-for-woocommerce'),
                __('Browse mail plugins', 'softminal-b2b-wholesale-for-woocommerce'),
                null,
                admin_url('plugin-install.php?s=smtp&tab=search&type=term')
            );
        }

        if (class_exists(\SoftminalB2B\Abilities\Gate::class) && \SoftminalB2B\Abilities\Gate::enabled() && strpos(home_url(), 'https://') !== 0) {
            $issues[] = self::issue(
                'ai_connect_http',
                self::WARNING,
                __('AI Connect is on, but your site doesn’t use HTTPS, so its connection passwords travel unencrypted.', 'softminal-b2b-wholesale-for-woocommerce'),
                __('Open AI Connect', 'softminal-b2b-wholesale-for-woocommerce'),
                '/settings/ai-connect'
            );
        }

        return $issues;
    }

    /**
     * Live rules whose target no longer exists, for the given scopes.
     *
     * @param array<int, string> $scopes
     */
    private static function orphanCount(string $table, array $scopes): int
    {
        global $wpdb;

        $name  = Install::tableName($table);
        $count = 0;

        if (in_array('product', $scopes, true)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $count += (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$name}` r LEFT JOIN {$wpdb->posts} p ON p.ID = r.object_id AND p.post_type IN ('product', 'product_variation') WHERE r.scope = 'product' AND r.deleted_at IS NULL AND p.ID IS NULL");
        }

        foreach (['category' => 'product_cat', 'tag' => 'product_tag'] as $scope => $taxonomy) {
            if (in_array($scope, $scopes, true)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $count += (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$name}` r LEFT JOIN {$wpdb->term_taxonomy} t ON t.term_id = r.object_id AND t.taxonomy = %s WHERE r.scope = %s AND r.deleted_at IS NULL AND t.term_id IS NULL", $taxonomy, $scope));
            }
        }

        if (in_array('customer', $scopes, true)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $count += (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$name}` r LEFT JOIN {$wpdb->users} u ON u.ID = r.object_id WHERE r.scope = 'customer' AND r.deleted_at IS NULL AND u.ID IS NULL");
        }

        return $count;
    }

    /**
     * The id of any published page with the registration shortcode or block.
     */
    public static function registrationPageId(): ?int
    {
        foreach (['smb2b_registration', 'smb2b/registration-form'] as $needle) {
            $query = new \WP_Query([
                'post_type'      => 'page',
                'post_status'    => 'publish',
                'posts_per_page' => 1,
                'fields'         => 'ids',
                's'              => $needle,
                'no_found_rows'  => true,
            ]);

            if (!empty($query->posts)) {
                return (int) $query->posts[0];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function issue(string $key, string $severity, string $title, string $label, ?string $path, string $url = ''): array
    {
        $action = ['label' => $label];

        if ($path !== null) {
            $action['path'] = $path;
        }

        if ($url !== '') {
            $action['url'] = $url;
        }

        return ['key' => $key, 'severity' => $severity, 'title' => $title, 'action' => $action];
    }

    // ------------------------------------------------------------ Site Health

    /**
     * @param array<string, mixed> $tests
     * @return array<string, mixed>
     */
    public static function registerSiteHealth($tests)
    {
        $tests['direct']['smb2b_store_check'] = [
            'label' => __('B2B store check', 'softminal-b2b-wholesale-for-woocommerce'),
            'test'  => [self::class, 'siteHealth'],
        ];

        return $tests;
    }

    /**
     * @return array<string, mixed>
     */
    public static function siteHealth(): array
    {
        $warnings = array_values(array_filter(self::run(), static fn ($i) => $i['severity'] === self::WARNING));
        $badge    = ['label' => __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce'), 'color' => 'blue'];

        if (!$warnings) {
            return [
                'label'       => __('The B2B setup looks right', 'softminal-b2b-wholesale-for-woocommerce'),
                'status'      => 'good',
                'badge'       => $badge,
                'description' => '<p>' . esc_html__('B2B Suite found no rules that can’t apply and no customers paying retail by mistake.', 'softminal-b2b-wholesale-for-woocommerce') . '</p>',
                'test'        => 'smb2b_store_check',
            ];
        }

        $items = '';
        foreach ($warnings as $warning) {
            $items .= '<li>' . esc_html($warning['title']) . '</li>';
        }

        return [
            'label'       => __('The B2B setup has problems to fix', 'softminal-b2b-wholesale-for-woocommerce'),
            'status'      => 'recommended',
            'badge'       => $badge,
            'description' => '<ul>' . $items . '</ul>',
            'actions'     => sprintf(
                '<p><a href="%1$s">%2$s</a></p>',
                esc_url(\SoftminalB2B\Menu::url('')),
                esc_html__('Open the B2B Suite dashboard', 'softminal-b2b-wholesale-for-woocommerce')
            ),
            'test'        => 'smb2b_store_check',
        ];
    }
}
