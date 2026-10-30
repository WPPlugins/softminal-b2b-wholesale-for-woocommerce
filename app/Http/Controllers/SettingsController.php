<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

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
            $settings[$key] = Settings::typed($key, $type);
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

        foreach ($incoming as $key => $value) {
            if (!isset($editable[$key])) {
                continue;
            }

            Settings::set($key, Settings::sanitize($value, $editable[$key]));
            $saved[] = $key;
        }

        if (empty($saved)) {
            return $this->error(__('Nothing to save.', 'softminal-b2b-wholesale-for-woocommerce'), 422);
        }

        $settings = [];

        foreach (Settings::editable() as $key => $type) {
            $settings[$key] = Settings::typed($key, $type);
        }

        return $this->success(
            ['settings' => $settings],
            __('Settings saved.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }
}
