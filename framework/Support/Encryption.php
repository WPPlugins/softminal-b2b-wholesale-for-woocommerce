<?php

namespace SoftminalB2B\Framework\Support;

if (!defined('ABSPATH')) {
    exit;
}

class Encryption
{
    private const CIPHER = 'aes-256-cbc';

    private static function getEncryptionKey(): string
    {
        if (!defined('AUTH_KEY') || !defined('SECURE_AUTH_KEY')) {
            throw new \Exception('WordPress security keys not defined');
        }

        return hash('sha256', AUTH_KEY . SECURE_AUTH_KEY);
    }

    public static function encrypt(string $data): string
    {
        if (!function_exists('openssl_encrypt')) {
            throw new \Exception('OpenSSL extension is not available.');
        }

        $availableCiphers = openssl_get_cipher_methods();
        $cipherLower = strtolower(self::CIPHER);
        $cipherToUse = self::CIPHER;
        $cipherFound = false;

        foreach ($availableCiphers as $availableCipher) {
            if (strtolower($availableCipher) === $cipherLower) {
                $cipherFound = true;
                $cipherToUse = $availableCipher;
                break;
            }
        }

        if (!$cipherFound) {
            throw new \Exception('Cipher ' . esc_html(self::CIPHER) . ' is not available.');
        }

        $key = self::getEncryptionKey();
        $ivLength = openssl_cipher_iv_length($cipherToUse);
        $iv = openssl_random_pseudo_bytes($ivLength);
        $encrypted = openssl_encrypt($data, $cipherToUse, $key, 0, $iv);

        if ($encrypted === false) {
            throw new \Exception('Encryption failed.');
        }

        return base64_encode($encrypted . '::' . bin2hex($iv));
    }

    public static function decrypt(string $data): string
    {
        if (!function_exists('openssl_decrypt')) {
            throw new \Exception('OpenSSL extension is not available.');
        }

        $availableCiphers = openssl_get_cipher_methods();
        $cipherLower = strtolower(self::CIPHER);
        $cipherToUse = self::CIPHER;
        foreach ($availableCiphers as $availableCipher) {
            if (strtolower($availableCipher) === $cipherLower) {
                $cipherToUse = $availableCipher;
                break;
            }
        }

        $key = self::getEncryptionKey();
        $decoded = base64_decode($data);

        if ($decoded === false) {
            throw new \Exception('Failed to decode encrypted data');
        }

        list($encrypted, $iv_hex) = explode('::', $decoded, 2);
        $iv = hex2bin($iv_hex);

        if ($iv === false) {
            throw new \Exception('Failed to decode IV');
        }

        $decrypted = openssl_decrypt($encrypted, $cipherToUse, $key, 0, $iv);

        if ($decrypted === false) {
            throw new \Exception('Decryption failed');
        }

        return $decrypted;
    }
}
