<?php

if (!defined('ABSPATH')) {
    exit;
}

// Plugin Basic Information
define('SMB2B_VERSION', '1.4.0');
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

// 1.10.0: deleted_at on groups + price_rules (soft delete behind the admin
// Trash) and the ability_log table for AI Connect's audit trail.
// 1.9.1: one-time repair of messages.created_at rows written as the
// 0000-00-00 zero default before created_at was fillable on the Message model.
// 1.9.0: registration_forms table for the drag-and-drop registration form
// builder (FEATURES C1). On upgrade a default form mirroring the original 4
// business fields is seeded, so existing installs are unchanged.
// 1.8.0: owner_id/owner_type on price_rules + quantity_rules — nullable rule
// ownership for the Dokan bridge's later vendor self-service (admin-owned rules
// leave them NULL). Added now so Phase 5 needs no migration.
define('SMB2B_DB_VERSION', '1.10.0');

define('SMB2B_API_VERSION', 'v1');
define('SMB2B_API_NAMESPACE', 'smb2b/' . SMB2B_API_VERSION);

define('SMB2B_DEV_MODE', file_exists(SMB2B_DIR . '.dev'));

// Softminal Framework required constants (double underscore). The bundled,
// prefixed framework/ copy reads these (SMB2B__*); we mirror the single-underscore
// plugin constants above so table names, versioning and the REST namespace stay
// identical. Never remove the single-underscore constants — plugin code uses them.
define('SMB2B__VERSION', SMB2B_VERSION);
define('SMB2B__DIR', SMB2B_DIR);
define('SMB2B__TABLE_PREFIX', SMB2B_TABLE_PREFIX);
define('SMB2B__API_NAMESPACE', SMB2B_API_NAMESPACE);
