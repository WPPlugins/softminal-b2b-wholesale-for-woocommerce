<?php

namespace SoftminalB2B\Framework\Http\Middleware;

use SoftminalB2B\Framework\Contracts\Middleware;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Throttles the public license endpoints (verify / deactivate-site).
 *
 * Caps requests per license key and, optionally, per client IP within a rolling window using WP
 * transients (object cache when available). The per-key cap is the important one — an attacker
 * targets a specific key. The per-IP cap defaults to OFF because this server usually sits behind a
 * proxy/CDN where REMOTE_ADDR is shared, so a global IP cap would throttle all customers together;
 * enable it via the `smb2b_license_rate_limit_ip` filter only where real client IPs are available.
 */
class RateLimitMiddleware implements Middleware
{
    private const WINDOW = HOUR_IN_SECONDS;

    public function handle(\WP_REST_Request $request)
    {
        $limitPerKey = (int) apply_filters('smb2b_license_rate_limit_key', 60);
        $limitPerIp  = (int) apply_filters('smb2b_license_rate_limit_ip', 0);

        $key = strtoupper(sanitize_text_field((string) ($request->get_param('key') ?? '')));
        // Only a value shaped like a license key gets a bucket: random junk must not be
        // able to write an unbounded number of transients (wp_options rows when there is
        // no persistent object cache). Filterable for plugins with other key formats.
        $shape = (string) apply_filters('smb2b_license_rate_limit_key_pattern', '/^[A-Z0-9_-]{8,80}$/');
        if ($key !== '' && $shape !== '' && !preg_match($shape, $key)) {
            $key = '';
        }
        if ($limitPerKey > 0 && $key !== '' && self::exceeded('smb2b_rl_k_' . md5($key), $limitPerKey)) {
            return self::tooMany();
        }

        $ip = self::clientIp();
        if ($limitPerIp > 0 && $ip !== '' && self::exceeded('smb2b_rl_i_' . md5($ip), $limitPerIp)) {
            return self::tooMany();
        }

        return true;
    }

    /**
     * Increment the bucket's counter and report whether it is now over the limit.
     */
    private static function exceeded(string $bucket, int $limit): bool
    {
        $count = (int) get_transient($bucket);
        if ($count >= $limit) {
            return true;
        }
        set_transient($bucket, $count + 1, self::WINDOW);
        return false;
    }

    private static function clientIp(): string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    private static function tooMany(): \WP_Error
    {
        return new \WP_Error('rate_limited', 'Too many requests. Please try again later.', ['status' => 429]);
    }
}
