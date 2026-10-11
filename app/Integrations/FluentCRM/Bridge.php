<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Services\Settings;
use SoftminalB2B\Support\Tier;

/**
 * The FluentCRM bridge entry point.
 *
 * Everything that extends a FluentCRM class is instantiated inside boot(),
 * which runs on FluentCRM's own `fluent_crm/after_init` — so with FluentCRM
 * absent nothing here ever asks the autoloader for a missing parent class.
 * boot() ends by firing `smb2b_crm_register`, the seam Pro (and add-ons)
 * use to register their own triggers, actions and data providers.
 */
class Bridge
{
    /** Fired once FluentCRM is ready and the core bridge has registered. */
    public const REGISTER_ACTION = 'smb2b_crm_register';

    /** The deep-integration provider key FluentCRM knows us by. */
    public const PROVIDER = 'smb2b';

    private static bool $registered = false;
    private static bool $booted     = false;

    public static function available(): bool
    {
        return defined('FLUENTCRM');
    }

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_action('fluent_crm/after_init', [self::class, 'boot']);
    }

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        // FluentCRM's funnel API is not formally versioned. If the base class
        // we build on is ever renamed, degrade to "not connected" rather than
        // fatal the merchant's admin.
        if (!class_exists(\FluentCrm\App\Services\Funnel\BaseTrigger::class)) {
            return;
        }

        self::$booted = true;

        // Our card in FluentCRM → Settings → Integrations, and the backfill.
        DeepIntegration::init();

        // Domain events → normalised smb2b_crm_* actions (syncing the contact
        // first), the lazy option lists, and the core triggers.
        Events::init();
        Options::init();
        Segments::init();
        Panel::init();
        new Triggers\RegistrationSubmitted();
        new Triggers\RegistrationApproved();
        new Triggers\RegistrationRejected();
        new Triggers\GroupChanged();

        // Write-back steps. Always registered so a saved funnel never loses a
        // step; each refuses at run time unless write-back is allowed.
        new Actions\ApproveApplication();
        new Actions\ChangeGroup();

        /**
         * Fires once the core FluentCRM bridge has registered, for Pro and
         * add-ons to register their own triggers, actions and data providers.
         * FluentCRM's API classes are safe to use from here on.
         */
        do_action('smb2b_crm_register'); // self::REGISTER_ACTION

        // After the seam, so Pro and add-ons have added their tag labels by
        // the time the group is handed to FluentCRM's picker.
        SmartCodes::init();
    }

    public static function isBooted(): bool
    {
        return self::$booted;
    }

    /**
     * What the settings screen needs to explain the current state: whether
     * FluentCRM (and its Pro) is installed, whether its experimental Companies
     * module is on, whether the bridge is enabled and actually running.
     *
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        $available = self::available();

        return [
            'available'         => $available,
            'version'           => $available && defined('FLUENTCRM_PLUGIN_VERSION') ? (string) FLUENTCRM_PLUGIN_VERSION : '',
            'pro_available'     => defined('FLUENTCAMPAIGN'),
            'companies_enabled' => $available && class_exists(\FluentCrm\App\Services\Helper::class)
                && \FluentCrm\App\Services\Helper::isCompanyEnabled(),
            // On, and its tables actually exist (see Companies::moduleReady()).
            'companies_ready'   => $available && Companies::moduleReady(),
            'enabled'           => Settings::get('crm_integration_enabled') === 'yes',
            'writeback'         => Settings::get('crm_allow_writeback') === 'yes',
            'booted'            => self::$booted,
            'sync_enabled'      => $available && function_exists('fluentcrm_get_option') ? SyncSettings::enabled() : false,
            'synced_at'         => $available && function_exists('fluentcrm_get_option') ? (string) (SyncSettings::all()['synced_at'] ?? '') : '',
            'synced_count'      => $available && function_exists('fluentcrm_get_option') ? (int) (SyncSettings::all()['synced_count'] ?? 0) : 0,
            'b2b_pro'           => Tier::isPro(),
            'settings_url'      => $available ? self::crmUrl('settings/integrations?selected_integration=' . self::PROVIDER) : '',
            'crm_settings_url'  => $available ? self::crmUrl('settings') : '',
        ];
    }

    /**
     * A link into FluentCRM's admin SPA (hash-routed).
     */
    private static function crmUrl(string $route): string
    {
        $base = function_exists('fluentcrm_menu_url_base')
            ? (string) fluentcrm_menu_url_base()
            : admin_url('admin.php?page=fluentcrm-admin#/');

        return rtrim($base, '/') . '/' . ltrim($route, '/');
    }
}
