<?php

namespace SoftminalB2B\Registration;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Protected storage for registration file uploads (resale certs, tax docs).
 *
 * WholesaleX saves these as ordinary public attachments — guessable URLs for
 * sensitive documents. We store them in a private uploads subdir hardened with
 * a deny-all .htaccess and a randomised filename, and serve them only through
 * the capability-gated download endpoint. The file is never a media-library
 * attachment, so it is never publicly linkable.
 *
 * NGINX NOTE: the .htaccess only protects Apache. On nginx, add a matching deny
 * for the directory, e.g.:
 *   location ~* /wp-content/uploads/smb2b-registration-private/ { deny all; }
 * Without it nginx WILL serve a stored file to anyone holding its exact URL, so
 * the stored name is 160 random bits (see uniqueName) and is never sent to a
 * browser: that, not the deny rule, is what keeps a file private everywhere.
 * Site Health (UploadHealth) tells the merchant when the folder is reachable.
 */
class FileStorage
{
    private const DIR = 'smb2b-registration-private';

    /** Absolute path to the protected directory (created + hardened on demand). */
    public static function ensureDir(): string
    {
        $uploads = wp_upload_dir();
        $dir = trailingslashit($uploads['basedir']) . self::DIR;

        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        $htaccess = trailingslashit($dir) . '.htaccess';
        if (!file_exists($htaccess)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
        }

        $index = trailingslashit($dir) . 'index.php';
        if (!file_exists($index)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents($index, "<?php\n// Silence is golden.\n");
        }

        return $dir;
    }

    /** Permanently delete a stored file (used by the GDPR eraser). */
    public static function delete(string $relative): bool
    {
        $path = self::pathFor($relative);

        if ($path === null || !file_exists($path)) {
            return false;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
        return @unlink($path);
    }

    /** Absolute path for a stored relative path (validated to stay in-dir). */
    public static function pathFor(string $relative): ?string
    {
        $uploads = wp_upload_dir();
        $base = trailingslashit($uploads['basedir']) . self::DIR;
        $full = trailingslashit($uploads['basedir']) . ltrim($relative, '/');

        $realBase = realpath($base);
        $realFull = realpath($full);

        // Never serve anything outside the protected dir, whatever the input.
        // Compare against the base *plus a separator* so a sibling directory
        // sharing the name as a prefix (e.g. "…-private-x") can't slip through.
        if (
            $realBase === false
            || $realFull === false
            || ($realFull !== $realBase && strpos($realFull, $realBase . DIRECTORY_SEPARATOR) !== 0)
        ) {
            return null;
        }

        return $realFull;
    }

    /**
     * Validate and move one uploaded file into the protected dir.
     *
     * @param array<string, mixed> $file  a single $_FILES entry
     * @param array<string, mixed> $rules the field's `file` config
     * @return array{path:string, name:string, mime:string}|\WP_Error
     */
    public static function store(array $file, array $rules)
    {
        if (!isset($file['tmp_name']) || $file['tmp_name'] === '' || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return new \WP_Error('smb2b_upload', __('The file could not be uploaded.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $maxBytes = max(1, (int) ($rules['maxSize'] ?? 5)) * 1024 * 1024;
        if ((int) ($file['size'] ?? 0) > $maxBytes) {
            /* translators: %d: max size in MB */
            return new \WP_Error('smb2b_upload', sprintf(__('That file is too large (max %d MB).', 'softminal-b2b-wholesale-for-woocommerce'), (int) ($rules['maxSize'] ?? 5)));
        }

        self::ensureDir();

        require_once ABSPATH . 'wp-admin/includes/file.php';

        $overrides = [
            'test_form'                => false,
            'unique_filename_callback' => [self::class, 'uniqueName'],
        ];

        // Restrict to the field's allowed extensions; wp_handle_upload validates
        // the real file type against this map (falls back to WP defaults).
        $mimes = self::allowedMimes($rules);
        if ($mimes !== null) {
            $overrides['mimes'] = $mimes;
        }

        // Redirect the upload into the protected dir for this call only.
        add_filter('upload_dir', [self::class, 'redirectUploadDir']);
        $result = wp_handle_upload($file, $overrides);
        remove_filter('upload_dir', [self::class, 'redirectUploadDir']);

        if (!is_array($result) || !empty($result['error']) || empty($result['file'])) {
            $message = is_array($result) && !empty($result['error'])
                ? (string) $result['error']
                : __('That file type is not allowed.', 'softminal-b2b-wholesale-for-woocommerce');

            return new \WP_Error('smb2b_upload', $message);
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
        @chmod($result['file'], 0640);

        return [
            'path' => self::DIR . '/' . basename((string) $result['file']),
            'name' => sanitize_file_name((string) ($file['name'] ?? 'upload')),
            'mime' => (string) ($result['type'] ?? 'application/octet-stream'),
        ];
    }

    /**
     * `upload_dir` filter: point WordPress's upload handling at the protected
     * subdir. Added only around the wp_handle_upload() call.
     *
     * @param array<string, mixed> $dirs
     * @return array<string, mixed>
     */
    public static function redirectUploadDir(array $dirs): array
    {
        $sub = '/' . self::DIR;

        $dirs['path']   = $dirs['basedir'] . $sub;
        $dirs['url']    = $dirs['baseurl'] . $sub;
        $dirs['subdir'] = $sub;

        return $dirs;
    }

    /**
     * Unique filename callback. The stored name is 160 random bits plus the
     * (already validated) extension, and nothing of the applicant's own file
     * name — which is kept in the application record instead.
     *
     * This is the protection that holds everywhere: the `.htaccess` deny rule
     * only works on Apache, so on nginx a stored file is served to anyone who
     * has its exact URL. A name this long can't be guessed or enumerated, and
     * it is never sent to a browser (downloads go through the admin-only REST
     * route), so in practice only the server knows it.
     */
    public static function uniqueName(string $dir, string $name, string $ext): string
    {
        return self::randomName($ext);
    }

    private static function randomName(string $ext): string
    {
        $ext = strtolower(preg_replace('/[^A-Za-z0-9.]/', '', $ext));
        $ext = $ext !== '' && $ext[0] !== '.' ? '.' . $ext : $ext;

        return bin2hex(random_bytes(20)) . $ext;
    }

    /** Whether a stored relative path already uses the long random name. */
    public static function hasRandomName(string $relative): bool
    {
        return (bool) preg_match('/^[a-f0-9]{40}(\.[a-z0-9]+)?$/', basename($relative));
    }

    /**
     * Give an already-stored file a long random name (files saved by older
     * versions had a short prefix plus the applicant's file name). Returns the
     * new relative path, or null when the file is missing or can't be renamed.
     */
    public static function rename(string $relative): ?string
    {
        $path = self::pathFor($relative);

        if ($path === null || !is_file($path)) {
            return null;
        }

        $ext  = pathinfo($path, PATHINFO_EXTENSION);
        $name = self::randomName($ext !== '' ? '.' . $ext : '');

        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
        if (!@rename($path, trailingslashit(dirname($path)) . $name)) {
            return null;
        }

        return self::DIR . '/' . $name;
    }

    /**
     * Map the field's allowed extensions to a mimes list for wp_handle_upload,
     * or null to use WordPress's default allow-list.
     *
     * @param array<string, mixed> $rules
     * @return array<string, string>|null
     */
    private static function allowedMimes(array $rules): ?array
    {
        $types = isset($rules['types']) && is_array($rules['types'])
            ? array_map('strtolower', array_map('strval', $rules['types']))
            : [];

        if ($types === []) {
            return null;
        }

        $out = [];

        foreach (wp_get_mime_types() as $pattern => $mime) {
            $exts = explode('|', $pattern);

            foreach ($types as $type) {
                if (in_array($type, $exts, true)) {
                    $out[$pattern] = $mime;
                    break;
                }
            }
        }

        return $out !== [] ? $out : null;
    }
}
