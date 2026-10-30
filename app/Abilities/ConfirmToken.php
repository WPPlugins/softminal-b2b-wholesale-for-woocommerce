<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Preview-then-commit (Decisions 5, 15, 32). A write's preview returns a
 * token; the commit must present it. The token is an HMAC over the ability,
 * the exact input, the actor, a fingerprint of the rows the write touches,
 * and an expiry — stateless, nothing stored:
 *
 * - change any input field and it no longer matches;
 * - another user can't replay it;
 * - if someone edits a touched row after the preview, the fingerprint moves
 *   and the commit gets a fresh preview instead of a blind write.
 */
class ConfirmToken
{
    public const TTL = 10 * MINUTE_IN_SECONDS;

    /**
     * @param array<string, mixed> $input The input without the dry_run / confirm_token envelope.
     */
    public static function issue(string $ability, array $input, int $actorId, string $fingerprint): string
    {
        $expires = time() + self::TTL;

        return $expires . '.' . self::mac($ability, $input, $actorId, $fingerprint, $expires);
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function verify(string $token, string $ability, array $input, int $actorId, string $fingerprint): bool
    {
        if (!preg_match('/^(\d+)\.([a-f0-9]{64})$/', $token, $m)) {
            return false;
        }

        $expires = (int) $m[1];

        if ($expires < time()) {
            return false;
        }

        return hash_equals(self::mac($ability, $input, $actorId, $fingerprint, $expires), $m[2]);
    }

    public static function expiresAt(string $token): ?string
    {
        $expires = (int) strtok($token, '.');

        return $expires > 0 ? gmdate('c', $expires) : null;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function mac(string $ability, array $input, int $actorId, string $fingerprint, int $expires): string
    {
        $payload = implode('|', [$ability, self::canonical($input), $actorId, $fingerprint, $expires]);

        return hash_hmac('sha256', $payload, wp_salt('nonce'));
    }

    /**
     * Key order mustn't matter, list order must: `{a,b}` and `{b,a}` are the
     * same input, `[1,2]` and `[2,1]` are not.
     *
     * @param mixed $value
     */
    private static function canonical($value): string
    {
        return (string) wp_json_encode(self::sortKeys($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function sortKeys($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map([self::class, 'sortKeys'], $value);
    }
}
