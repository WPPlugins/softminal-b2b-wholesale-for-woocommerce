<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Keys an assistant never sees and the audit log never stores: CAPTCHA
 * secrets, licence keys, API keys, webhook secrets, tokens and passwords —
 * matched by name, so a setting a future version or Pro adds is covered
 * the day it appears.
 */
class Secrets
{
    public static function isSecret(string $key): bool
    {
        // A write preview's confirm_token is bound to one actor, one input and
        // ten minutes (ConfirmToken) — the assistant must get it back. A bare
        // `key` is a name, not a secret (update-settings lists each change as
        // {key, before, after}); `*_key` still counts.
        $secret = $key !== 'confirm_token'
            && (bool) preg_match('/(secret|password|passwd|token|api_key|apikey|license_key|licence_key|private_key|_key$)/i', $key);

        /**
         * Whether a settings or payload key holds a secret AI Connect must
         * never return or log.
         *
         * @param bool   $secret
         * @param string $key
         */
        return (bool) apply_filters('smb2b_ability_is_secret', $secret, $key);
    }

    /**
     * The value with every secret-named key removed, at any depth.
     *
     * @param array<mixed> $value
     * @return array<mixed>
     */
    public static function redact(array $value): array
    {
        $out = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && self::isSecret($key)) {
                continue;
            }

            $out[$key] = is_array($item) ? self::redact($item) : $item;
        }

        return $out;
    }
}
