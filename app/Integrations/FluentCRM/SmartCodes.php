<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Registration\Applicant;

/**
 * `{{smb2b.*}}` merge tags for FluentCRM emails — the piece that makes a
 * dunning or quote-chase automation writable: "your available credit is
 * {{smb2b.available_credit}}". Core registers the group and its own values;
 * Pro and add-ons add theirs through `smb2b_crm_smart_codes` and
 * `smb2b_crm_smart_code_value`, so a free install never shows a credit tag
 * it cannot fill. Every value is plain text (money through the wc_price
 * rule) because it lands inside email bodies and subject lines.
 */
class SmartCodes
{
    public const GROUP = 'smb2b';

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered || !function_exists('FluentCrmApi')) {
            return;
        }

        self::$registered = true;

        FluentCrmApi('extender')->addSmartCode(
            self::GROUP,
            __('B2B Suite', 'softminal-b2b-wholesale-for-woocommerce'),
            self::codes(),
            [self::class, 'resolve']
        );
    }

    /**
     * value key => picker label.
     *
     * @return array<string, string>
     */
    public static function codes(): array
    {
        $codes = [
            'group_name'       => __('Customer group', 'softminal-b2b-wholesale-for-woocommerce'),
            'approval_status'  => __('Application status', 'softminal-b2b-wholesale-for-woocommerce'),
            'company_name'     => __('Company name', 'softminal-b2b-wholesale-for-woocommerce'),
            'company_vat'      => __('Company VAT number', 'softminal-b2b-wholesale-for-woocommerce'),
            'company_role'     => __('Role in the company', 'softminal-b2b-wholesale-for-woocommerce'),
            'account_url'      => __('My Account link', 'softminal-b2b-wholesale-for-woocommerce'),
            'registration_url' => __('B2B registration page link', 'softminal-b2b-wholesale-for-woocommerce'),
            'price_list_url'   => __('Bulk order form link', 'softminal-b2b-wholesale-for-woocommerce'),
        ];

        /**
         * Filter the `{{smb2b.*}}` merge tags offered in FluentCRM's picker.
         * Pro adds the credit and quote tags; add your own here and resolve
         * them with `smb2b_crm_smart_code_value`.
         *
         * @param array<string, string> $codes value key => label
         */
        return (array) apply_filters('smb2b_crm_smart_codes', $codes);
    }

    /**
     * FluentCRM's callback: the value for one tag, or the tag's default.
     *
     * @param string $code         The full `{{smb2b.key|default}}` as written.
     * @param string $valueKey
     * @param string $defaultValue
     * @param object $subscriber   FluentCrm\App\Models\Subscriber
     * @return string
     */
    public static function resolve($code, $valueKey, $defaultValue, $subscriber)
    {
        $userId = (int) ($subscriber->user_id ?? 0);

        if ($userId <= 0) {
            return (string) $defaultValue;
        }

        $payload = DataProvider::forUser($userId);

        if (!$payload) {
            return (string) $defaultValue;
        }

        $value = self::coreValue((string) $valueKey, $payload);

        /**
         * Filter the resolved value of a `{{smb2b.*}}` merge tag. Receives
         * null when core has no value for the key; return a string to
         * provide one, or leave null to fall back to the tag's default.
         *
         * @param string|null          $value
         * @param string               $valueKey
         * @param array<string, mixed> $payload DataProvider::forUser()
         * @param object               $subscriber
         */
        $value = apply_filters('smb2b_crm_smart_code_value', $value, (string) $valueKey, $payload, $subscriber);

        return ($value === null || $value === '') ? (string) $defaultValue : (string) $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function coreValue(string $key, array $payload): ?string
    {
        switch ($key) {
            case 'group_name':
                return isset($payload['group']['name']) ? (string) $payload['group']['name'] : null;

            case 'approval_status':
                return self::statusLabel($payload['approval']['status'] ?? null);

            case 'company_name':
                return isset($payload['company']['name']) ? (string) $payload['company']['name'] : null;

            case 'company_vat':
                return !empty($payload['company']['vat_number']) ? (string) $payload['company']['vat_number'] : null;

            case 'company_role':
                return self::roleLabel($payload['company']['role'] ?? null);

            case 'account_url':
                return !empty($payload['urls']['account']) ? (string) $payload['urls']['account'] : null;

            case 'registration_url':
                return !empty($payload['urls']['registration']) ? (string) $payload['urls']['registration'] : null;

            case 'price_list_url':
                return !empty($payload['urls']['price_list']) ? (string) $payload['urls']['price_list'] : null;
        }

        return null;
    }

    public static function statusLabel(?string $status): ?string
    {
        switch ($status) {
            case Applicant::STATUS_PENDING:
                return __('Pending approval', 'softminal-b2b-wholesale-for-woocommerce');
            case Applicant::STATUS_APPROVED:
                return __('Approved', 'softminal-b2b-wholesale-for-woocommerce');
            case Applicant::STATUS_REJECTED:
                return __('Rejected', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return null;
    }

    public static function roleLabel(?string $role): ?string
    {
        switch ($role) {
            case 'admin':
                return __('Company admin', 'softminal-b2b-wholesale-for-woocommerce');
            case 'approver':
                return __('Order approver', 'softminal-b2b-wholesale-for-woocommerce');
            case 'buyer':
                return __('Buyer', 'softminal-b2b-wholesale-for-woocommerce');
        }

        return null;
    }

    /**
     * A date for an email, in the site's format; null when absent.
     */
    public static function date(?string $mysqlDate): ?string
    {
        if (!$mysqlDate) {
            return null;
        }

        $timestamp = strtotime($mysqlDate);

        return $timestamp ? (string) wp_date((string) get_option('date_format', 'Y-m-d'), $timestamp) : null;
    }
}
