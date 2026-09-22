<?php

namespace SoftminalB2B\Registration;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Services\Settings;

/**
 * Optional CAPTCHA for the registration form (Google reCAPTCHA v2 or Cloudflare
 * Turnstile). The privacy-first default is honeypot + min-fill-time (no third
 * party); CAPTCHA is opt-in per form (schema settings.spam.captcha) and only
 * activates when the matching site + secret keys are configured.
 *
 * WholesaleX defaults to third-party reCAPTCHA; ours defaults to no third party
 * and treats CAPTCHA as a deliberate choice.
 */
class Captcha
{
    private const PROVIDERS = ['recaptcha', 'turnstile'];

    // The optional CAPTCHA feature (off by default) requires each provider's own
    // widget script and server-side verify endpoint — Google reCAPTCHA and
    // Cloudflare Turnstile cannot be self-hosted. This is the recognised anti-spam
    // exception to the "no offloading" rule, so the checker is silenced here only.
    // phpcs:disable PluginCheck.CodeAnalysis.Offloading.OffloadedContent
    private const SCRIPTS = [
        'recaptcha' => 'https://www.google.com/recaptcha/api.js',
        'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/api.js',
    ];

    private const VERIFY = [
        'recaptcha' => 'https://www.google.com/recaptcha/api/siteverify',
        'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
    ];
    // phpcs:enable PluginCheck.CodeAnalysis.Offloading.OffloadedContent

    private const TOKEN_FIELD = [
        'recaptcha' => 'g-recaptcha-response',
        'turnstile' => 'cf-turnstile-response',
    ];

    private const WIDGET_CLASS = [
        'recaptcha' => 'g-recaptcha',
        'turnstile' => 'cf-turnstile',
    ];

    /**
     * The provider a form should use — its configured choice, but only if that
     * provider's keys are set. Returns 'none' otherwise, so a half-configured
     * CAPTCHA never blocks signups.
     *
     * @param array<string, mixed> $schema
     */
    public static function providerFor(array $schema): string
    {
        $provider = (string) ($schema['settings']['spam']['captcha'] ?? 'none');

        if (!in_array($provider, self::PROVIDERS, true)) {
            return 'none';
        }

        return self::isConfigured($provider) ? $provider : 'none';
    }

    public static function isConfigured(string $provider): bool
    {
        $keys = self::keys($provider);

        return $keys['site'] !== '' && $keys['secret'] !== '';
    }

    /** @return array{site:string, secret:string} */
    public static function keys(string $provider): array
    {
        return [
            'site'   => (string) Settings::get('captcha_' . $provider . '_site', ''),
            'secret' => (string) Settings::get('captcha_' . $provider . '_secret', ''),
        ];
    }

    /** Enqueue the provider's widget script (async, deferred). */
    public static function enqueueScript(string $provider): void
    {
        if (!isset(self::SCRIPTS[$provider])) {
            return;
        }

        wp_enqueue_script(
            'smb2b-captcha-' . $provider,
            self::SCRIPTS[$provider],
            [],
            SMB2B_VERSION,
            ['strategy' => 'defer', 'in_footer' => true]
        );
    }

    /** The widget markup to place in the form. */
    public static function widget(string $provider): string
    {
        if (!isset(self::WIDGET_CLASS[$provider])) {
            return '';
        }

        $site = self::keys($provider)['site'];

        if ($site === '') {
            return '';
        }

        return '<div class="smb2b-register__field"><div class="' . esc_attr(self::WIDGET_CLASS[$provider])
            . '" data-sitekey="' . esc_attr($site) . '"></div></div>';
    }

    /**
     * Verify the submitted token against the provider. Returns true when the
     * provider confirms a human (or when no provider is active).
     */
    public static function verify(string $provider): bool
    {
        if (!in_array($provider, self::PROVIDERS, true)) {
            return true;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- registration nonce verified in handleSubmission().
        $token = isset($_POST[self::TOKEN_FIELD[$provider]]) ? sanitize_text_field(wp_unslash($_POST[self::TOKEN_FIELD[$provider]])) : '';

        if ($token === '') {
            return false;
        }

        $response = wp_remote_post(self::VERIFY[$provider], [
            'timeout' => 10,
            'body'    => [
                'secret'   => self::keys($provider)['secret'],
                'response' => $token,
                'remoteip' => self::clientIp(),
            ],
        ]);

        if (is_wp_error($response)) {
            // Can't reach the verifier — fail open so an outage doesn't lock out
            // legitimate applicants (honeypot + min-fill still guard the form).
            return true;
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        return is_array($body) && !empty($body['success']);
    }

    private static function clientIp(): string
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }
}
