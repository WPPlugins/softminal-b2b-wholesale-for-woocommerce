<?php

namespace SoftminalB2B;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema owner for the whole suite.
 *
 * Core runs every migration, including the Pro add-on's tables — Pro never
 * migrates, which removes core<->Pro migration ordering as a failure mode.
 */
class Install
{
    private static $wpdb;
    private static $charset_collate;

    private const VERSION_OPTION = 'smb2b_db_version';
    private const SEED_OPTION    = 'smb2b_registration_seeded';
    private const MSG_REPAIR_OPTION = 'smb2b_messages_created_at_repaired';
    private const PASSWORD_SCRUB_OPTION = 'smb2b_registration_passwords_scrubbed';
    private const FILE_RENAME_OPTION = 'smb2b_registration_files_renamed';

    private static function init(): void
    {
        global $wpdb;
        self::$wpdb = $wpdb;
        self::$charset_collate = $wpdb->get_charset_collate();
    }

    public static function activate(): void
    {
        self::init();

        $previous = (string) get_option(self::VERSION_OPTION, '');

        if (!self::createTables()) {
            wp_die(esc_html__('Could not install B2B Suite tables. Please check your error logs.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        self::seedDefaultForm();
        self::runVersionSteps($previous);

        update_option(self::VERSION_OPTION, SMB2B_DB_VERSION);

        // Register the My Account endpoints then flush rewrite rules once, so
        // their pretty URLs resolve without a manual permalink save.
        \SoftminalB2B\Storefront\PurchaseListsAccount::registerEndpoint();
        \SoftminalB2B\Storefront\MessageCentre::registerEndpoint();
        flush_rewrite_rules();
    }

    /**
     * Runs on every load so a plugin updated via file copy (no activation hook)
     * still gets its schema brought forward.
     */
    public static function maybeUpgrade(): void
    {
        $previous = (string) get_option(self::VERSION_OPTION, '');

        if ($previous === SMB2B_DB_VERSION) {
            return;
        }

        self::init();

        if (self::createTables()) {
            self::seedDefaultForm();
            self::repairMessageTimestamps();
            self::scrubStoredPasswords();
            self::renameStoredRegistrationFiles();
            self::runVersionSteps($previous);
            update_option(self::VERSION_OPTION, SMB2B_DB_VERSION);
        }
    }

    /**
     * One-time data steps for an existing install moving past a version.
     * $previous is empty on a fresh install, where there is nothing to move.
     */
    private static function runVersionSteps(string $previous): void
    {
        if ($previous === '') {
            return;
        }

        // DB 1.12.0 starts enforcing whole-order rules (minimum/maximum order
        // value and item count). Until now they were stored but never applied
        // (shown as "Not enforced"), so enforcing existing ones on update
        // could suddenly block checkouts. Pause them instead; the merchant
        // switches each one on when ready.
        if (version_compare($previous, '1.12.0', '<')) {
            $table = self::tableName('quantity_rules');
            // $table is a plugin-owned identifier from tableName(), not user input.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            self::$wpdb->query(self::$wpdb->prepare("UPDATE `{$table}` SET active = 0 WHERE scope = %s", 'global'));
        }
    }

    /**
     * One-time clean-up (DB 1.13.1). A "Password" field on a registration form
     * used to be saved with the applicant's other answers in `smb2b_business`
     * user meta — in plain text, visible in the admin and the data export —
     * instead of becoming the account password. New submissions no longer store
     * it; this removes the copies already saved.
     *
     * A key counts as a password when a current form declares it with the
     * password field type, or when it is the key the builder gives such a field
     * (`password`, `confirm_password`, optionally numbered), which also covers
     * forms that have since been edited or deleted. Guarded by an option so the
     * scan runs once.
     */
    private static function scrubStoredPasswords(): void
    {
        if (get_option(self::PASSWORD_SCRUB_OPTION)) {
            return;
        }

        $keys = [];

        foreach (\SoftminalB2B\Models\RegistrationForm::all() as $form) {
            foreach (\SoftminalB2B\Registration\FormSchema::fieldsOf((array) $form->form_schema) as $field) {
                if (($field['type'] ?? '') === 'password' && !empty($field['key'])) {
                    $keys[(string) $field['key']] = true;
                }
            }
        }

        $userIds = get_users([
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time clean-up on upgrade.
            'meta_key' => \SoftminalB2B\Registration\Applicant::META_BUSINESS,
            'fields'   => 'ID',
        ]);

        foreach ($userIds as $userId) {
            $business = get_user_meta((int) $userId, \SoftminalB2B\Registration\Applicant::META_BUSINESS, true);

            if (!is_array($business)) {
                continue;
            }

            $changed = false;

            foreach (array_keys($business) as $key) {
                if (isset($keys[(string) $key]) || preg_match('/^(confirm_)?password(_\d+)?$/', (string) $key)) {
                    unset($business[$key]);
                    $changed = true;
                }
            }

            if ($changed) {
                update_user_meta((int) $userId, \SoftminalB2B\Registration\Applicant::META_BUSINESS, $business);
            }
        }

        // Marked done only once the scan has finished, so a run that was cut
        // short is retried on the next upgrade check.
        update_option(self::PASSWORD_SCRUB_OPTION, 1, false);
    }

    /**
     * One-time step (DB 1.13.2). Files applicants uploaded with their
     * registration used to be stored under a short random prefix plus their own
     * file name. On servers that ignore `.htaccess` (nginx) the folder is
     * web-reachable, so the name is the only thing keeping a file private.
     * New uploads get a 160-bit random name; this gives existing files one too
     * and updates the path saved with each application. Guarded by an option
     * and marked done only after the scan, so an interrupted run is retried.
     */
    private static function renameStoredRegistrationFiles(): void
    {
        if (get_option(self::FILE_RENAME_OPTION)) {
            return;
        }

        $metaKey = \SoftminalB2B\Registration\Applicant::META_BUSINESS;

        $userIds = get_users([
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time step on upgrade.
            'meta_key' => $metaKey,
            'fields'   => 'ID',
        ]);

        foreach ($userIds as $userId) {
            $business = get_user_meta((int) $userId, $metaKey, true);

            if (!is_array($business)) {
                continue;
            }

            $changed = false;

            foreach ($business as $key => $value) {
                if (!is_array($value)) {
                    continue;
                }

                foreach ($value as $i => $file) {
                    $path = is_array($file) && isset($file['path']) && is_string($file['path']) ? $file['path'] : '';

                    if ($path === '' || \SoftminalB2B\Registration\FileStorage::hasRandomName($path)) {
                        continue;
                    }

                    $renamed = \SoftminalB2B\Registration\FileStorage::rename($path);

                    if ($renamed !== null) {
                        $business[$key][$i]['path'] = $renamed;
                        $changed = true;
                    }
                }
            }

            if ($changed) {
                update_user_meta((int) $userId, $metaKey, $business);
            }
        }

        update_option(self::FILE_RENAME_OPTION, 1, false);
    }

    /**
     * One-time repair for message rows written before created_at was fillable on
     * the Message model: their created_at persisted as the 0000-00-00 zero
     * default, so the UI showed a zero date. The true send time is
     * unrecoverable, so approximate it from the parent conversation's created_at
     * (keeping the thread in order); anything with no usable conversation time is
     * stamped now so nothing renders as a zero date. Idempotent — it only ever
     * touches zeroed rows — and guarded by an option so the scan runs once.
     */
    private static function repairMessageTimestamps(): void
    {
        if (get_option(self::MSG_REPAIR_OPTION)) {
            return;
        }

        global $wpdb;

        $messages      = self::tableName('messages');
        $conversations = self::tableName('conversations');
        $zero          = '0000-00-00 00:00:00';

        // Table names bound via the %i identifier placeholder (WP 6.2+; the
        // plugin requires 6.5), values via %s — nothing is interpolated raw.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i m
                    JOIN %i c ON c.id = m.conversation_id
                    SET m.created_at = c.created_at
                  WHERE m.created_at = %s
                    AND c.created_at <> %s',
                $messages,
                $conversations,
                $zero,
                $zero
            )
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET created_at = %s WHERE created_at = %s',
                $messages,
                current_time('mysql'),
                $zero
            )
        );

        update_option(self::MSG_REPAIR_OPTION, current_time('mysql'), false);
    }

    public static function tableName(string $table): string
    {
        global $wpdb;
        return $wpdb->prefix . SMB2B_TABLE_PREFIX . $table;
    }

    /**
     * Every table the suite owns, in dependency-free order (all FKs are logical).
     *
     * @return string[]
     */
    public static function tables(): array
    {
        return [
            'groups',
            'price_rules',
            'quantity_rules',
            'bogo_rules',
            'cart_discount_rules',
            'companies',
            'company_users',
            'invitations',
            'quotes',
            'quote_items',
            'quote_messages',
            'credit_accounts',
            'credit_transactions',
            'purchase_lists',
            'conversations',
            'messages',
            'registration_forms',
            'ability_log',
        ];
    }

    private static function createTables(): bool
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        try {
            foreach (self::schema() as $query) {
                dbDelta($query);
            }
        } catch (\Exception $e) {
            return false;
        }

        return self::verifyTables();
    }

    /**
     * dbDelta is whitespace- and format-sensitive: two spaces after PRIMARY KEY,
     * one column definition per line, no backticks around the table name.
     *
     * @return string[]
     */
    private static function schema(): array
    {
        $charset = self::$charset_collate;
        $p = self::$wpdb->prefix . SMB2B_TABLE_PREFIX;

        $sql = [];

        $sql[] = "CREATE TABLE {$p}groups (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(191) NOT NULL,
            slug VARCHAR(191) NOT NULL,
            settings LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            deleted_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY slug (slug)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}price_rules (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_id BIGINT UNSIGNED NULL,
            scope VARCHAR(20) NOT NULL,
            object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            type VARCHAR(20) NOT NULL,
            value DECIMAL(15,4) NOT NULL,
            min_qty INT UNSIGNED NOT NULL DEFAULT 1,
            max_qty INT UNSIGNED NULL,
            priority INT NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            owner_id BIGINT UNSIGNED NULL,
            owner_type VARCHAR(20) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            deleted_at DATETIME NULL,
            starts_on DATE NULL,
            ends_on DATE NULL,
            PRIMARY KEY  (id),
            KEY resolution (group_id, scope, object_id, min_qty),
            KEY customer_lookup (scope, object_id),
            KEY owner (owner_type, owner_id)
        ) {$charset};";

        // Added in DB 1.1.0. Order quantity constraints (FEATURES A5) are a
        // separate concern from pricing, so they get their own table rather
        // than overloading price_rules, whose index is tuned for the
        // resolution hot path.
        $sql[] = "CREATE TABLE {$p}quantity_rules (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_id BIGINT UNSIGNED NULL,
            scope VARCHAR(20) NOT NULL,
            object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            min_qty INT UNSIGNED NULL,
            max_qty INT UNSIGNED NULL,
            step_qty INT UNSIGNED NULL,
            min_order_value DECIMAL(15,4) NULL,
            max_order_value DECIMAL(15,4) NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            owner_id BIGINT UNSIGNED NULL,
            owner_type VARCHAR(20) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            deleted_at DATETIME NULL,
            PRIMARY KEY  (id),
            KEY lookup (group_id, scope, object_id),
            KEY object_id (object_id),
            KEY owner (owner_type, owner_id),
            KEY deleted_at (deleted_at)
        ) {$charset};";

        // Added in DB 1.2.0. Buy-X-get-Y promotions (competitive gap feature).
        // Reward lives on its own line item in the cart, so this table only
        // needs to describe the trigger and the reward, not touch pricing. Free
        // creates product-scope rules; buy_type/category is recognised so Pro
        // can add category triggers and cross-product gifts. reward_scope and
        // reward_product_id (DB 1.3.0) carry Pro's cross-product and cheapest
        // rewards; Free always uses 'same' (more of the trigger product).
        $sql[] = "CREATE TABLE {$p}bogo_rules (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            title VARCHAR(191) NOT NULL DEFAULT '',
            buy_type VARCHAR(20) NOT NULL DEFAULT 'product',
            buy_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            buy_qty INT UNSIGNED NOT NULL DEFAULT 1,
            reward_type VARCHAR(20) NOT NULL DEFAULT 'free',
            reward_qty INT UNSIGNED NOT NULL DEFAULT 1,
            reward_value DECIMAL(15,4) NOT NULL DEFAULT 0,
            reward_scope VARCHAR(20) NOT NULL DEFAULT 'same',
            reward_product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            group_id BIGINT UNSIGNED NULL,
            repeat_reward TINYINT(1) NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            deleted_at DATETIME NULL,
            starts_on DATE NULL,
            ends_on DATE NULL,
            PRIMARY KEY  (id),
            KEY lookup (active, buy_type, buy_id),
            KEY group_id (group_id),
            KEY deleted_at (deleted_at)
        ) {$charset};";

        // Added in DB 1.13.0 (roadmap G3): cart-level discounts. `basis` is
        // what the tiers measure (subtotal, quantity or weight); `tiers` is a
        // JSON list of {min, type, value}. group_id NULL = every B2B customer.
        $sql[] = "CREATE TABLE {$p}cart_discount_rules (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            title VARCHAR(191) NOT NULL DEFAULT '',
            group_id BIGINT UNSIGNED NULL,
            basis VARCHAR(20) NOT NULL DEFAULT 'subtotal',
            tiers LONGTEXT NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            starts_on DATE NULL,
            ends_on DATE NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            deleted_at DATETIME NULL,
            PRIMARY KEY  (id),
            KEY group_id (group_id),
            KEY active (active),
            KEY deleted_at (deleted_at)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}companies (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(191) NOT NULL,
            vat_number VARCHAR(32) NULL,
            vat_status VARCHAR(20) NOT NULL DEFAULT 'unchecked',
            vat_checked_at DATETIME NULL,
            group_id BIGINT UNSIGNED NULL,
            billing LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY group_id (group_id)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}company_users (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            company_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            role VARCHAR(20) NOT NULL DEFAULT 'buyer',
            spend_limit_order DECIMAL(15,4) NULL,
            spend_limit_month DECIMAL(15,4) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY company_user (company_id, user_id),
            KEY user_id (user_id)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}invitations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            company_id BIGINT UNSIGNED NOT NULL,
            email VARCHAR(191) NOT NULL,
            role VARCHAR(20) NOT NULL DEFAULT 'buyer',
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            accepted_at DATETIME NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token_hash (token_hash),
            KEY company_id (company_id)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}quotes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            company_id BIGINT UNSIGNED NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            expires_at DATETIME NULL,
            order_id BIGINT UNSIGNED NULL,
            conversation_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY conversation_id (conversation_id),
            KEY expiry_cron (status, expires_at)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}quote_items (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            quote_id BIGINT UNSIGNED NOT NULL,
            product_id BIGINT UNSIGNED NOT NULL,
            variation_id BIGINT UNSIGNED NULL,
            quantity INT UNSIGNED NOT NULL DEFAULT 1,
            requested_price DECIMAL(15,4) NULL,
            offered_price DECIMAL(15,4) NULL,
            PRIMARY KEY  (id),
            KEY quote_id (quote_id)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}quote_messages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            quote_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            message TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY quote_id (quote_id)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$p}credit_accounts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            company_id BIGINT UNSIGNED NOT NULL,
            credit_limit DECIMAL(15,4) NOT NULL DEFAULT 0,
            terms_days INT UNSIGNED NOT NULL DEFAULT 30,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY company_id (company_id)
        ) {$charset};";

        // Append-only ledger (FEATURES G2) — never UPDATE or DELETE rows here.
        $sql[] = "CREATE TABLE {$p}credit_transactions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            account_id BIGINT UNSIGNED NOT NULL,
            type VARCHAR(20) NOT NULL,
            amount DECIMAL(15,4) NOT NULL,
            order_id BIGINT UNSIGNED NULL,
            refund_id BIGINT UNSIGNED NULL,
            due_date DATE NULL,
            note VARCHAR(255) NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY statements (account_id, due_date),
            KEY order_id (order_id)
        ) {$charset};";

        // Added in DB 1.4.0. Saved purchase lists (FEATURES F1 reorder). Items
        // are a JSON array of {product_id, variation_id, quantity} — a list is
        // always read and written as a whole snapshot, so a child table would be
        // needless joins. Reorder re-prices live, so no price is stored here.
        // company_id (DB 1.5.0): NULL = personal; set = shared with that
        // company, visible to every member (Pro concept, core owns the schema).
        $sql[] = "CREATE TABLE {$p}purchase_lists (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            company_id BIGINT UNSIGNED NULL,
            name VARCHAR(191) NOT NULL,
            items LONGTEXT NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY user_lookup (user_id),
            KEY company_lookup (company_id)
        ) {$charset};";

        // Added in DB 1.6.0. Built-in Communication & Negotiations
        // ([[project-messaging-feature]]). A conversation is a buyer<->shop
        // thread that optionally anchors to an order/product/quote (anchor_type
        // + anchor_id; empty = general). Read state is two cursors — one per
        // side — holding the id of the last message that side has seen, so
        // "unread" is a pure id comparison with no per-message flags. The
        // denormalised last_message_* columns keep the inbox list sortable and
        // the unread test cheap without touching the messages table. company_id
        // (Pro) makes the thread readable by every member of that company;
        // Free always leaves it NULL. Quote threads migrate onto these tables
        // later (one message model) — quote_messages stays until they do.
        $sql[] = "CREATE TABLE {$p}conversations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            subject VARCHAR(191) NOT NULL DEFAULT '',
            buyer_id BIGINT UNSIGNED NOT NULL,
            company_id BIGINT UNSIGNED NULL,
            anchor_type VARCHAR(20) NOT NULL DEFAULT '',
            anchor_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'open',
            last_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            last_author_type VARCHAR(10) NOT NULL DEFAULT '',
            last_message_at DATETIME NULL,
            buyer_last_read_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            shop_last_read_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY buyer_lookup (buyer_id),
            KEY company_lookup (company_id),
            KEY inbox (status, last_message_at)
        ) {$charset};";

        // author_type is 'buyer', 'shop', or 'system' (status transitions and
        // other events write a system line into the thread so the read cursors
        // cover events as well as chat — the thread doubles as an audit trail).
        $sql[] = "CREATE TABLE {$p}messages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            conversation_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            author_type VARCHAR(10) NOT NULL DEFAULT 'buyer',
            body TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY thread (conversation_id, id)
        ) {$charset};";

        // Added in DB 1.9.0. Registration form builder (FEATURES C1). Each row is
        // one saved form; the whole field layout lives in the form_schema JSON
        // document (column is `form_schema`, not `schema` — SCHEMA is a reserved
        // MySQL keyword and dbDelta does not backtick column names). is_default
        // marks the form the bare shortcode/block renders; role_key/group_id let
        // a store target role- or group-specific forms without a migration.
        $sql[] = "CREATE TABLE {$p}registration_forms (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            title VARCHAR(191) NOT NULL DEFAULT '',
            slug VARCHAR(191) NOT NULL DEFAULT '',
            form_schema LONGTEXT NULL,
            role_key VARCHAR(191) NULL,
            group_id BIGINT UNSIGNED NULL,
            is_default TINYINT(1) NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY active (active),
            KEY slug (slug)
        ) {$charset};";

        // Added in DB 1.10.0 (with `deleted_at` on groups and price_rules, the
        // soft delete behind the Trash). AI Connect's audit log: one row per
        // ability write, dry run or refusal, and per read while PII mode is on.
        // `changes` holds per-item before/after JSON; secrets are redacted
        // before a row is written.
        $sql[] = "CREATE TABLE {$p}ability_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ability VARCHAR(80) NOT NULL,
            actor_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            connection_uuid CHAR(36) NULL,
            channel VARCHAR(16) NOT NULL DEFAULT 'rest',
            status VARCHAR(16) NOT NULL,
            input LONGTEXT NULL,
            output_summary TEXT NULL,
            changes LONGTEXT NULL,
            item_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY ability_created (ability, created_at),
            KEY actor_id (actor_id),
            KEY created_at (created_at)
        ) {$charset};";

        return $sql;
    }

    /**
     * Seed one default registration form mirroring the original four business
     * fields, so an upgraded install reproduces today's form exactly. Guarded by
     * a row-count check, so it runs at most once regardless of how many times
     * activate()/maybeUpgrade() fire — no duplicate defaults.
     */
    private static function seedDefaultForm(): void
    {
        // Atomic once-guard: add_option() writes against the unique option_name
        // index, so of two concurrent upgrade requests only the first succeeds
        // (the option didn't exist); the loser gets false and bails, which is
        // what stops the double-seed a plain COUNT check raced on.
        if (!add_option(self::SEED_OPTION, current_time('mysql'), '', false)) {
            return;
        }

        $table = self::tableName('registration_forms');

        // Backstop for installs seeded before this option existed: never add a
        // second default on top of rows already there.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $existing = (int) self::$wpdb->get_var("SELECT COUNT(*) FROM {$table}");

        if ($existing > 0) {
            return;
        }

        $now = current_time('mysql');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        self::$wpdb->insert($table, [
            'title'       => __('Default registration', 'softminal-b2b-wholesale-for-woocommerce'),
            'slug'        => 'default',
            'form_schema' => wp_json_encode(\SoftminalB2B\Models\RegistrationForm::defaultSchema()),
            'role_key'    => null,
            'group_id'    => null,
            'is_default'  => 1,
            'active'      => 1,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }

    /**
     * dbDelta reports success even when a CREATE silently fails, so confirm
     * each table actually landed before we record the version.
     */
    private static function verifyTables(): bool
    {
        foreach (self::tables() as $table) {
            $name = self::tableName($table);

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $found = self::$wpdb->get_var( self::$wpdb->prepare('SHOW TABLES LIKE %s', $name) );

            if ($found !== $name) {
                return false;
            }
        }

        return true;
    }

    public static function deactivate(): void
    {
        // Schema and data survive deactivation by design — only scheduled work stops.
    }

    /**
     * Fallback for the registered uninstall hook. The canonical path is
     * uninstall.php, which WordPress prefers and which stops this from firing;
     * both delegate to the same place so the behaviour cannot diverge.
     */
    public static function uninstall(): void
    {
        \SoftminalB2B\Services\Uninstaller::run();
    }
}
