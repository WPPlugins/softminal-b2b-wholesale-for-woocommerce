<?php

namespace SoftminalB2B\Abilities\Store;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Secrets;
use SoftminalB2B\Abilities\WriteAbility;
use SoftminalB2B\Services\Settings;

class UpdateSettings extends WriteAbility
{
    protected bool $idempotent = true;

    /**
     * Never changeable by an assistant (Decision 21): its own permissions,
     * anything that destroys data on uninstall, the CRM bridge's write-back
     * trust, CAPTCHA config, and the uploaded invoice logo.
     */
    private const DENY_PREFIXES = ['abilities_', 'crm_', 'captcha_'];
    private const DENY_KEYS     = ['remove_data_on_uninstall', 'remove_financial_data', 'invoice_logo_id'];

    public function name(): string
    {
        return 'update-settings';
    }

    public function label(): string
    {
        return __('Change B2B settings', 'softminal-b2b-wholesale-for-woocommerce');
    }

    public function description(): string
    {
        return __('Changes B2B Suite settings (read them first with get-settings for the keys and types). AI Connect\'s own permissions, data-removal options, CRM and CAPTCHA settings can\'t be changed this way. Preview first with dry_run, show the merchant the before → after, then commit with the confirm_token.', 'softminal-b2b-wholesale-for-woocommerce');
    }

    protected function fields(): array
    {
        return [
            'settings' => ['type' => 'object', 'description' => 'key => new value', 'minProperties' => 1, 'maxProperties' => 30],
        ];
    }

    protected function required(): array
    {
        return ['settings'];
    }

    /**
     * @return array<string, string> key => type
     */
    public static function writable(): array
    {
        $keys = array_filter(Settings::editable(), static function ($type, $key) {
            foreach (self::DENY_PREFIXES as $prefix) {
                if (str_starts_with($key, $prefix)) {
                    return false;
                }
            }

            return !in_array($key, self::DENY_KEYS, true) && !Secrets::isSecret($key);
        }, ARRAY_FILTER_USE_BOTH);

        /**
         * The settings AI Connect's update-settings may change.
         *
         * @param array<string, string> $keys key => type
         */
        $keys = (array) apply_filters('smb2b_ability_settings_whitelist', $keys);

        // An assistant may not widen its own gate, whatever a filter adds.
        return array_filter($keys, static fn ($key) => !str_starts_with((string) $key, 'abilities_'), ARRAY_FILTER_USE_KEY);
    }

    protected function plan(array $input)
    {
        $writable = self::writable();
        $items    = [];
        $errors   = [];
        $state    = [];

        foreach ((array) $input['settings'] as $key => $value) {
            $key = (string) $key;

            if (!isset($writable[$key])) {
                $errors[] = ['key' => $key, 'error' => __('This setting doesn\'t exist or can\'t be changed by an assistant.', 'softminal-b2b-wholesale-for-woocommerce')];
                continue;
            }

            $type   = $writable[$key];
            $before = Settings::typed($key, $type);
            $stored = Settings::sanitize($value, $type);
            $after  = $type === 'bool' ? $stored === 'yes' : ($type === 'int' ? (int) $stored : (string) $stored);

            $state[$key] = $before;
            $items[]     = ['key' => $key, 'before' => $before, 'after' => $after, 'changes' => $before !== $after];
        }

        $changing = count(array_filter($items, static fn ($i) => $i['changes']));

        return [
            'summary' => sprintf(
                /* translators: %d: number of settings */
                _n('Would change %d setting.', 'Would change %d settings.', $changing, 'softminal-b2b-wholesale-for-woocommerce'),
                $changing
            ),
            'items'   => $items,
            'errors'  => $errors,
            'state'   => $state,
        ];
    }

    protected function apply(array $input, array $plan)
    {
        $writable = self::writable();
        $changes  = [];

        foreach ($plan['items'] as $item) {
            if (!$item['changes']) {
                continue;
            }

            Settings::set($item['key'], Settings::sanitize($input['settings'][$item['key']], $writable[$item['key']]));
            $changes[] = ['key' => $item['key'], 'before' => $item['before'], 'after' => $item['after']];
        }

        return [
            'summary' => sprintf(
                /* translators: %d: number of settings */
                _n('Changed %d setting.', 'Changed %d settings.', count($changes), 'softminal-b2b-wholesale-for-woocommerce'),
                count($changes)
            ),
            'items'   => $plan['items'],
            'changes' => $changes,
        ];
    }
}
