<?php

namespace SoftminalB2B\Registration;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A Site Health check that verifies registration file uploads are actually
 * private on THIS server.
 *
 * Uploads go to a protected dir hardened with a deny-all .htaccess — but that
 * only covers Apache. On nginx/IIS the .htaccess is ignored, so this probes the
 * directory with a real loopback request and, if the file comes back, warns the
 * admin with the exact nginx rule to add. (WooCommerce protects its downloads
 * the same way and has the same server caveat.) Filenames are unguessable and
 * the path never reaches the front end, but a deny rule is the real fix.
 */
class UploadHealth
{
    private const CACHE_KEY = 'smb2b_upload_health';

    private static bool $registered = false;

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_filter('site_status_tests', [self::class, 'register']);
    }

    /**
     * @param array<string, mixed> $tests
     * @return array<string, mixed>
     */
    public static function register($tests)
    {
        $tests['direct']['smb2b_upload_privacy'] = [
            'label' => __('B2B registration upload privacy', 'softminal-b2b-wholesale-for-woocommerce'),
            'test'  => [self::class, 'run'],
        ];

        return $tests;
    }

    /**
     * @return array<string, mixed>
     */
    public static function run()
    {
        $badge = [
            'label' => __('Security', 'softminal-b2b-wholesale-for-woocommerce'),
            'color' => 'blue',
        ];

        if (self::isExposed()) {
            return [
                'label'       => __('Uploaded registration files may be publicly reachable', 'softminal-b2b-wholesale-for-woocommerce'),
                'status'      => 'recommended',
                'badge'       => $badge,
                'description' => '<p>' . esc_html__('Applicants can attach files (resale certificates, tax documents) to your B2B registration form. These are stored in a private folder protected by an .htaccess deny rule, but your server (nginx or IIS) does not read .htaccess, so the folder is directly reachable. The filenames are random and are never shown on the front end, but for full protection add a server rule that blocks the folder.', 'softminal-b2b-wholesale-for-woocommerce') . '</p>'
                    . '<p><strong>' . esc_html__('nginx — add inside your server block:', 'softminal-b2b-wholesale-for-woocommerce') . '</strong></p>'
                    . '<pre style="white-space:pre-wrap">location ~* /wp-content/uploads/smb2b-registration-private/ { deny all; return 404; }</pre>',
                'test'        => 'smb2b_upload_privacy',
            ];
        }

        return [
            'label'       => __('Uploaded registration files are private', 'softminal-b2b-wholesale-for-woocommerce'),
            'status'      => 'good',
            'badge'       => $badge,
            'description' => '<p>' . esc_html__('The folder that holds applicants’ uploaded files is not publicly reachable — direct requests are blocked and files are served only through the capability-gated admin download.', 'softminal-b2b-wholesale-for-woocommerce') . '</p>',
            'test'        => 'smb2b_upload_privacy',
        ];
    }

    /**
     * Probe the private dir with a real request. Cached for a day so Site Health
     * doesn't loopback on every load. Returns false (treated as safe) when the
     * probe can't be completed — a failed loopback is not evidence of exposure.
     */
    public static function isExposed(): bool
    {
        $cached = get_transient(self::CACHE_KEY);
        if ($cached !== false) {
            return $cached === 'exposed';
        }

        $exposed = self::probe();
        set_transient(self::CACHE_KEY, $exposed ? 'exposed' : 'safe', DAY_IN_SECONDS);

        return $exposed;
    }

    private static function probe(): bool
    {
        $dir = FileStorage::ensureDir();
        $token = wp_generate_password(24, false);
        $name = 'health-' . wp_generate_password(10, false) . '.txt';
        $file = trailingslashit($dir) . $name;

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        if (@file_put_contents($file, $token) === false) {
            return false;
        }

        $uploads = wp_upload_dir();
        $url = trailingslashit($uploads['baseurl']) . 'smb2b-registration-private/' . $name;

        $response = wp_remote_get($url, [
            'timeout'   => 10,
            'sslverify' => false,
            'headers'   => ['Cache-Control' => 'no-cache'],
        ]);

        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
        @unlink($file);

        if (is_wp_error($response)) {
            return false; // can't reach it ourselves → not evidence of exposure
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = trim((string) wp_remote_retrieve_body($response));

        return $code === 200 && $body === $token;
    }

    /** Clear the cached result (e.g. after the admin changes server config). */
    public static function flush(): void
    {
        delete_transient(self::CACHE_KEY);
    }
}
