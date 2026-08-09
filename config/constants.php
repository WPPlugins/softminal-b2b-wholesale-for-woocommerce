<?php

if (!defined('ABSPATH')) {
    exit;
}

// Plugin Basic Information
define('SMB2B_VERSION', '1.2.0');
define('SMB2B_DIR', plugin_dir_path(dirname(__FILE__)));
define('SMB2B_URL', plugin_dir_url(dirname(__FILE__)));
define('SMB2B_PLUGIN_BASE', plugin_basename(dirname(__FILE__)));
define('SMB2B_PLUGIN_NAME', 'softminal-b2b-wholesale-for-woocommerce');

// Minimum supported platform versions (FEATURES H7). Enforced with a graceful
// admin notice, never a fatal.
define('SMB2B_MIN_PHP', '8.1');
define('SMB2B_MIN_WP', '6.5');
define('SMB2B_MIN_WC', '8.0');

// Database Tables
define('SMB2B_TABLE_PREFIX', 'smb2b_');

// Schema version — bump whenever includes/Install.php table definitions change.
// Core owns ALL migrations, including the Pro add-on's tables (IMPLEMENTATION §1).
define('SMB2B_DB_VERSION', '1.5.0');

// API Information — namespace is `smb2b/v1` per IMPLEMENTATION §2. This is a
// published contract once Pro ships; changing it later breaks integrations.
define('SMB2B_API_VERSION', 'v1');
define('SMB2B_API_NAMESPACE', 'smb2b/' . SMB2B_API_VERSION);

// Dev mode: auto-detect based on presence of a .dev file in the plugin root.
// Create a file named ".dev" in the plugin directory to enable Vite dev server.
// This file MUST NOT be shipped in production builds.
define('SMB2B_DEV_MODE', file_exists(SMB2B_DIR . '.dev'));
