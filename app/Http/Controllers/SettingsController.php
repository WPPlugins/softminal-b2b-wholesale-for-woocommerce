<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Access;
use SoftminalB2B\Abilities\Store\UpdateSettings;
use SoftminalB2B\Registration\RegistrationForm;
use SoftminalB2B\Services\Settings;
use SoftminalB2B\Support\Tier;

/**
 * Shop-wide B2B settings. Only keys declared in Settings::$defaults can be
 * written, so a stray field in a request can never create an option.
 */
class SettingsController extends Controller
{
    public function index(\WP_REST_Request $request, $params = [])
    {
        $settings = [];

        foreach (Settings::editable() as $key => $type) {
            $settings[$key] = self::forBrowser($key, Settings::typed($key, $type));
        }

        return $this->success([
            'settings' => $settings,
            'tier'     => Tier::toArray(),
            // The registration form's shortcode, so the settings screen can show
            // merchants exactly what to paste onto a page. Sourced from the form
            // so it can never drift from the real handle.
            'registration_shortcode' => '[' . RegistrationForm::SHORTCODE . ']',
        ]);
    }

    public function update(\WP_REST_Request $request, $params = [])
    {
        $incoming = (array) $request->get_param('settings');
        $editable = Settings::editable();
        $saved    = [];

        $refused  = false;

        foreach ($incoming as $key => $value) {
            if (!isset($editable[$key])) {
                continue;
            }

            if (!$this->mayChange((string) $key)) {
                $refused = true;
                continue;
            }

            // A stored secret goes to the browser masked; getting the mask back
            // means the field was left as it was.
            if (self::isSecret((string) $key) && $value === self::SECRET_MASK) {
                $saved[] = $key;
                continue;
            }

            Settings::set($key, Settings::sanitize($value, $editable[$key]));
            $saved[] = $key;
        }

        if (empty($saved)) {
            return $refused
                ? $this->error(__('You are not allowed to change those settings.', 'softminal-b2b-wholesale-for-woocommerce'), 403)
                : $this->error(__('Nothing to save.', 'softminal-b2b-wholesale-for-woocommerce'), 422);
        }

        $settings = [];

        foreach (Settings::editable() as $key => $type) {
            $settings[$key] = self::forBrowser($key, Settings::typed($key, $type));
        }

        return $this->success(
            ['settings' => $settings],
            __('Settings saved.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    /** What a stored secret looks like to the browser. */
    private const SECRET_MASK = '********';

    /** CAPTCHA secret keys: sent to the browser masked, never in full. */
    private static function isSecret(string $key): bool
    {
        return str_ends_with($key, '_secret');
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function forBrowser(string $key, $value)
    {
        return self::isSecret($key) && is_string($value) && $value !== '' ? self::SECRET_MASK : $value;
    }

    /**
     * Whether the caller may change one setting through this endpoint.
     *
     * The AI Connect switches decide what an AI assistant may do, and the
     * uninstall flags decide whether data is wiped, so both need a site
     * administrator — the same level that sets AI Connect up. And the AI agent
     * account itself (which can reach this endpoint when the merchant gives it
     * WooCommerce access) is held to exactly the settings its own
     * `update-settings` ability may write, so it can never widen its own
     * permissions by calling REST directly.
     */
    private function mayChange(string $key): bool
    {
        $user = wp_get_current_user();

        if ($user && in_array(Access::ROLE, (array) $user->roles, true)) {
            return array_key_exists($key, UpdateSettings::writable());
        }

        if (str_starts_with($key, 'abilities_') || in_array($key, ['remove_data_on_uninstall', 'remove_financial_data'], true)) {
            return current_user_can('manage_options');
        }

        return true;
    }
}
