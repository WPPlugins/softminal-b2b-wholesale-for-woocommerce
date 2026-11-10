<?php

namespace SoftminalB2B\Services;

if (!defined('ABSPATH')) {
    exit;
}

class Settings
{
    /**
     * Keys are stored as options prefixed with `smb2b_`.
     * Defaults encode the locked product decisions — change them there first.
     */
    private static $defaults = [
        // Catalog visibility / price hiding (week 4)
        'hide_prices_for_guests'     => 'no',
        'hide_prices_message'        => '',
        'hide_add_to_cart_for_guests' => 'no',

        // Registration + approval (week 5)
        'registration_enabled'       => 'yes',
        'registration_auto_approve'  => 'no',
        'registration_default_group' => 0,

        // Optional CAPTCHA for the registration form (opt-in per form). The
        // privacy-first default is honeypot + min-fill; these keys activate a
        // provider only when both are set.
        'captcha_recaptcha_site'     => '',
        'captcha_recaptcha_secret'   => '',
        'captcha_turnstile_site'     => '',
        'captcha_turnstile_secret'   => '',

        // Pricing display (week 2-3)
        'price_display_suffix'       => '',
        // Ex/Inc VAT storefront switch (1.2.0) — ON unless the merchant
        // turns it off; a default here keeps the settings screen and the
        // runtime in agreement without any seeding code.
        'tax_toggle_enabled'         => 'yes',
        'show_savings_badge'         => 'yes',
        // B2B tax display: 'store' follows the store's own setting (WooCommerce →
        // Tax), 'excl' / 'incl' fixes it for B2B customers. Retail is never
        // affected. Default '' so upgrading changes nothing on screen.
        'tax_display_b2b'            => 'store',

        // Bulk order form (week 6) — display controls
        'bulk_order_page_size'       => 25,
        'bulk_order_show_thumbnails' => 'yes',
        'bulk_order_show_sku'        => 'yes',
        'bulk_order_show_categories' => 'yes',
        'bulk_order_show_savings'    => 'yes',
        'bulk_order_enable_paste'    => 'yes',
        'bulk_order_enable_lists'    => 'yes',
        'bulk_order_density'         => 'comfortable',
        'bulk_order_pager_align'     => 'center',
        'bulk_order_sticky_bar'      => 'yes',
        'bulk_order_hide_oos'        => 'no',
        'bulk_order_intro'           => '',
        // Empty = match the active theme's primary colour (see the storefront
        // CSS var fallback); a hex overrides it store-wide.
        'bulk_order_accent'          => '',

        // Uninstall: keep everything by default. Removing non-financial data is
        // one opt-in; removing the credit ledger too is a second, because
        // merchants may be legally required to retain accounting records.
        'remove_data_on_uninstall'   => 'no',
        'remove_financial_data'      => 'no',

        // Net terms & credit (G) — behaviour is Pro, but core owns the schema
        // (as it does the credit tables). Default ON: pause new on-account
        // orders while a company has an overdue invoice.
        'net_terms_block_overdue'    => 'yes',

        // Setup wizard (week 7)
        'setup_complete'             => 'no',

        // PDF invoices (week 6, G4)
        'invoices_enabled'           => 'yes',
        'invoice_template'           => 'classic',
        'invoice_business_name'      => '',
        'invoice_business_address'   => '',
        'invoice_business_vat'       => '',
        'invoice_business_email'     => '',
        'invoice_logo_id'            => 0,
        'invoice_footer_note'        => '',
        'invoice_attach_emails'      => 'customer_completed_order',

        // Integrations — FluentCRM bridge. Everything defaults to "off" or
        // "safe": the bridge never syncs until the merchant turns it on, and
        // automations can never change B2B accounts until write-back is on.
        'crm_integration_enabled'    => 'no',
        'crm_allow_writeback'        => 'no',
        'crm_tag_prefix'             => 'B2B',
        'crm_tag_groups'             => 'yes',
        'crm_tag_status'             => 'yes',
        'crm_tag_company'            => 'yes',
        'crm_tag_credit_hold'        => 'yes',
        'crm_sync_companies'         => 'yes',

        // AI Connect: reads on; writes, destructive actions and customer data
        // off until the merchant opts in; every write previewed first.
        'abilities_enabled'             => 'yes',
        'abilities_write_enabled'       => 'no',
        'abilities_destructive_enabled' => 'no',
        'abilities_require_confirm'     => 'yes',
        'abilities_pii_enabled'         => 'no',
        'abilities_log_retention_days'  => 90,
    ];

    /**
     * Which settings the admin screen may read and write, and how each one is
     * cleaned. Anything absent here is invisible to the API.
     */
    public const EDITABLE = [
        'hide_prices_for_guests'      => 'bool',
        'hide_add_to_cart_for_guests' => 'bool',
        'hide_prices_message'         => 'html',
        'registration_enabled'        => 'bool',
        'registration_auto_approve'   => 'bool',
        'registration_default_group'  => 'int',
        'captcha_recaptcha_site'      => 'text',
        'captcha_recaptcha_secret'    => 'text',
        'captcha_turnstile_site'      => 'text',
        'captcha_turnstile_secret'    => 'text',
        'price_display_suffix'        => 'text',
        'show_savings_badge'          => 'bool',
        'tax_toggle_enabled'          => 'bool',
        'tax_display_b2b'             => 'text',
        'bulk_order_page_size'        => 'int',
        'bulk_order_show_thumbnails'  => 'bool',
        'bulk_order_show_sku'         => 'bool',
        'bulk_order_show_categories'  => 'bool',
        'bulk_order_show_savings'     => 'bool',
        'bulk_order_enable_paste'     => 'bool',
        'bulk_order_enable_lists'     => 'bool',
        'bulk_order_density'          => 'text',
        'bulk_order_pager_align'      => 'text',
        'bulk_order_sticky_bar'       => 'bool',
        'bulk_order_hide_oos'         => 'bool',
        'bulk_order_intro'            => 'html',
        'bulk_order_accent'           => 'color',
        'remove_data_on_uninstall'    => 'bool',
        'remove_financial_data'       => 'bool',

        // PDF invoices (G4)
        'invoices_enabled'            => 'bool',
        'invoice_template'            => 'text',
        'invoice_business_name'       => 'text',
        'invoice_business_address'    => 'textarea',
        'invoice_business_vat'        => 'text',
        'invoice_business_email'      => 'email',
        'invoice_footer_note'         => 'textarea',
        'invoice_logo_id'             => 'int',
        'crm_integration_enabled'     => 'bool',
        'crm_allow_writeback'         => 'bool',
        'crm_tag_prefix'              => 'text',
        'crm_tag_groups'              => 'bool',
        'crm_tag_status'              => 'bool',
        'crm_tag_company'             => 'bool',
        'crm_tag_credit_hold'         => 'bool',
        'crm_sync_companies'          => 'bool',

        // AI Connect (Settings → AI Connect). update-settings can never touch
        // these: an assistant may not widen its own permissions (Decision 21).
        'abilities_enabled'             => 'bool',
        'abilities_write_enabled'       => 'bool',
        'abilities_destructive_enabled' => 'bool',
        'abilities_require_confirm'     => 'bool',
        'abilities_pii_enabled'         => 'bool',
        'abilities_log_retention_days'  => 'int',
    ];

    /**
     * The editable settings map (key => type) — what the admin API reads and
     * writes and what AI Connect's get-settings may show. Pro modules register
     * their own keys through the filter, so their settings save through the
     * one endpoint rather than each needing a bespoke route.
     *
     * @return array<string, string>
     */
    public static function editable(): array
    {
        /**
         * Filter the settings the admin API will read and write.
         *
         * @param array<string, string> $editable key => type (bool|int|text|textarea|email|html)
         */
        return (array) apply_filters('smb2b_editable_settings', self::EDITABLE);
    }

    /**
     * A stored setting cast to its editable type (bools are stored yes/no).
     *
     * @return mixed
     */
    public static function typed(string $key, string $type)
    {
        $value = self::get($key);

        switch ($type) {
            case 'bool':
                return $value === 'yes';
            case 'int':
                return (int) $value;
            default:
                return (string) $value;
        }
    }

    /**
     * Sanitise a value for its editable type — the admin API and AI Connect's
     * update-settings both save through this.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function sanitize($value, string $type)
    {
        switch ($type) {
            case 'bool':
                // Stored as yes/no so the values stay readable in wp_options.
                return ($value === true || $value === 'yes' || $value === 1 || $value === '1') ? 'yes' : 'no';

            case 'int':
                return absint($value);

            case 'email':
                return sanitize_email((string) $value);

            case 'textarea':
                return sanitize_textarea_field((string) $value);

            case 'color':
                // A hex colour like #6D5EF5, or empty to fall back to the default.
                $color = sanitize_hex_color((string) $value);
                return $color ?: '';

            case 'html':
                // The hidden-price message is merchant-authored copy that may
                // legitimately contain a link, so post-level HTML is allowed.
                return wp_kses_post((string) $value);

            default:
                return sanitize_text_field((string) $value);
        }
    }

    public static function get(string $key, $default = null)
    {
        $optionKey = SMB2B_TABLE_PREFIX . $key;
        $value = get_option($optionKey, null);

        if ($value === null) {
            return $default ?? (self::$defaults[$key] ?? null);
        }

        return $value;
    }

    public static function set(string $key, $value): bool
    {
        $currentValue = self::get($key);

        $normalizedCurrent = self::normalizeValueForComparison($currentValue);
        $normalizedNew = self::normalizeValueForComparison($value);

        if ($normalizedCurrent === $normalizedNew) {
            return true;
        }

        $optionKey = SMB2B_TABLE_PREFIX . $key;
        $result = update_option($optionKey, $value);

        if ($result === false) {
            $verifyValue = get_option($optionKey);
            $normalizedVerify = self::normalizeValueForComparison($verifyValue);
            return $normalizedVerify === $normalizedNew;
        }

        return true;
    }

    private static function normalizeValueForComparison($value)
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($value === '1' || $value === 1 || $value === true) {
            return '1';
        }
        if ($value === '0' || $value === 0 || $value === false || $value === '') {
            return '0';
        }
        // Arrays/objects must compare by content, not by "(string) $value"
        // (which collapses every array to "Array", making the change-detection
        // skip legitimately different array values — e.g. an updated id list).
        if (is_array($value) || is_object($value)) {
            return (string) wp_json_encode($value);
        }
        return (string) $value;
    }

    public static function all(): array
    {
        $settings = [];

        foreach (self::$defaults as $key => $default) {
            $settings[$key] = self::get($key);
        }

        return $settings;
    }

    public static function update(array $settings): bool
    {
        $allSuccess = true;
        $updatedCount = 0;

        foreach ($settings as $key => $value) {
            if (array_key_exists($key, self::$defaults)) {
                if (self::set($key, $value)) {
                    $updatedCount++;
                } else {
                    $allSuccess = false;
                }
            }
        }

        return $allSuccess || $updatedCount > 0;
    }
}
