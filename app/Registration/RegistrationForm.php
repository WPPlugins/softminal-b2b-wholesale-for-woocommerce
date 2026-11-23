<?php

namespace SoftminalB2B\Registration;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Services\Settings;
use SoftminalB2B\Storefront\ViewAsCustomer;
use SoftminalB2B\Models\RegistrationForm as RegistrationFormModel;
use SoftminalB2B\Registration\Fields\FieldTypeRegistry;

/**
 * The B2B signup form (FEATURES C1), available as a shortcode and a block.
 *
 * The business fields are part of the free version deliberately: a wholesale
 * signup that cannot capture a company name or tax ID is the top complaint
 * against B2BKing's free tier.
 */
class RegistrationForm
{
    public const SHORTCODE = 'smb2b_registration';
    private const NONCE    = 'smb2b_register';

    /** Query var that renders a saved form on a front-end page (admin preview). */
    public const PREVIEW_QUERY = 'smb2b-form-preview';

    /** Hidden field a human never fills in, and the time the form was built. */
    private const HONEYPOT   = 'smb2b_website_url';
    private const TIMESTAMP  = 'smb2b_form_time';
    private const MIN_SECONDS = 3;

    private static bool $registered = false;

    /** @var array<int, string> */
    private static array $errors = [];

    private static bool $submitted = false;

    /** Relative paths of the uploads stored during the current submission. */
    private static array $storedFiles = [];

    /** A password typed into a builder Password field, held only until the account is created. */
    private static string $chosenPassword = '';

    public static function init(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        // Feed the saved builder form through the legacy `smb2b_registration_fields`
        // seam so Applicant::fields(), the storefront view and Registrations.vue
        // all see the builder's fields with no other code change.
        FormSchema::boot();

        // GDPR export/erase for registration fields + uploaded files.
        Privacy::init();

        // Site Health check: verify uploaded files aren't publicly reachable
        // (the .htaccess only covers Apache; warn nginx/IIS admins).
        UploadHealth::init();

        // Available as both the [smb2b_registration] shortcode and a real
        // Gutenberg block (smb2b/registration-form) — the block renders the
        // built form via a PHP render_callback (WholesaleX's block render_callback
        // returns '' — a dead placeholder; ours renders the real form).
        add_shortcode(self::SHORTCODE, [self::class, 'render']);
        add_action('init', [self::class, 'registerBlock']);

        // Admin "Preview" opens ?smb2b-form-preview=ID in a new tab — a real
        // front-end page showing the form exactly as applicants see it. Runs
        // before handleSubmission so it short-circuits the normal request.
        add_action('template_redirect', [self::class, 'maybeRenderPreview'], 5);

        // Handled on `template_redirect` so a successful signup can redirect
        // before any output is sent.
        add_action('template_redirect', [self::class, 'handleSubmission']);
    }

    /**
     * Render a saved form on a real front-end page for the admin preview. Gated
     * by manage_woocommerce (only staff can preview); the form is shown but its
     * submit is disabled, so previewing never creates an account.
     */
    public static function maybeRenderPreview(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, capability-gated preview.
        if (!isset($_GET[self::PREVIEW_QUERY])) {
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_die(
                esc_html__('You do not have permission to preview this form.', 'softminal-b2b-wholesale-for-woocommerce'),
                '',
                ['response' => 403]
            );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $id = absint($_GET[self::PREVIEW_QUERY]);

        self::enqueueStyles();
        self::enqueueConditionalScript();

        get_header();

        echo '<div class="smb2b-register-preview" style="max-width:720px;margin:40px auto;padding:0 20px;">';
        // Rendered markup is escaped by each field handler.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo self::render(['id' => $id, 'preview' => true]);
        echo '</div>';

        get_footer();
        exit;
    }

    /**
     * Register the dynamic block. Its front-end output is the real form (via the
     * render_callback); the editor half (inserter + form-picker) lives in
     * resources/storefront/blocks-editor.js.
     */
    public static function registerBlock(): void
    {
        if (!function_exists('register_block_type')) {
            return;
        }

        register_block_type('smb2b/registration-form', [
            'title'           => __('B2B registration form', 'softminal-b2b-wholesale-for-woocommerce'),
            'category'        => 'woocommerce',
            'icon'            => 'id-alt',
            'description'     => __('The signup form you built, for new trade customers.', 'softminal-b2b-wholesale-for-woocommerce'),
            'render_callback' => [self::class, 'renderBlock'],
            'attributes'      => [
                'form_id' => ['type' => 'number', 'default' => 0],
            ],
            'supports'        => ['html' => false],
        ]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public static function renderBlock($attributes = []): string
    {
        $id = isset($attributes['form_id']) ? (int) $attributes['form_id'] : 0;

        return self::render(['id' => $id]);
    }

    /**
     * Forms for the block's picker: id, title, whether it's the default.
     *
     * @return array<int, array{id:int, title:string, is_default:bool}>
     */
    public static function formOptions(): array
    {
        $options = [];

        foreach (RegistrationFormModel::all() as $form) {
            $options[] = [
                'id'         => (int) $form->id,
                'title'      => (string) $form->title,
                'is_default' => (bool) $form->is_default,
            ];
        }

        return $options;
    }

    public static function handleSubmission(): void
    {
        if (empty($_POST['smb2b_register_submit'])) {
            return;
        }

        self::$submitted = true;

        $nonce = isset($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';

        if (!wp_verify_nonce($nonce, self::NONCE)) {
            self::$errors[] = __('That form has expired. Please try again.', 'softminal-b2b-wholesale-for-woocommerce');
            return;
        }

        if (Settings::get('registration_enabled') !== 'yes') {
            self::$errors[] = __('Trade account applications are closed at the moment.', 'softminal-b2b-wholesale-for-woocommerce');
            return;
        }

        if (is_user_logged_in()) {
            self::$errors[] = __('You are already signed in.', 'softminal-b2b-wholesale-for-woocommerce');
            return;
        }

        if (!self::passesSpamChecks()) {
            // Deliberately vague: telling a bot which check it failed helps it.
            self::$errors[] = __('We could not process that form. Please try again.', 'softminal-b2b-wholesale-for-woocommerce');
            return;
        }

        // Account fields are schema fields now, keyed user_email / first_name /
        // last_name (so they post as smb2b_user_email etc.).
        // Scalar-only: an array here (`smb2b_user_email[]=x`) must not reach the
        // sanitizers, which expect strings.
        $email = isset($_POST['smb2b_user_email']) && is_scalar($_POST['smb2b_user_email']) ? sanitize_email(wp_unslash((string) $_POST['smb2b_user_email'])) : '';
        $first = isset($_POST['smb2b_first_name']) && is_scalar($_POST['smb2b_first_name']) ? sanitize_text_field(wp_unslash((string) $_POST['smb2b_first_name'])) : '';
        $last  = isset($_POST['smb2b_last_name']) && is_scalar($_POST['smb2b_last_name']) ? sanitize_text_field(wp_unslash((string) $_POST['smb2b_last_name'])) : '';

        // The form decides the group on approval, the required fields and the
        // CAPTCHA, so the posted id is only accepted for a form that is switched
        // on AND was actually rendered to this visitor (its signature is only
        // ever printed inside that form). Otherwise a visitor could pick a
        // deactivated or privately-placed form by changing the hidden id.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
        $formId = isset($_POST['smb2b_form_id']) ? absint($_POST['smb2b_form_id']) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
        $formSig = isset($_POST['smb2b_form_sig']) && is_scalar($_POST['smb2b_form_sig']) ? sanitize_text_field(wp_unslash((string) $_POST['smb2b_form_sig'])) : '';

        if (!self::isSubmittableForm($formId, $formSig)) {
            self::$errors[] = __('That form has expired. Please try again.', 'softminal-b2b-wholesale-for-woocommerce');
            return;
        }

        $schema = FormSchema::ensureAccountFields(self::activeForm($formId) ? (array) self::activeForm($formId)->form_schema : []);

        // Email is mandatory — it creates the account.
        if (!is_email($email)) {
            self::$errors[] = __('Please enter a valid email address.', 'softminal-b2b-wholesale-for-woocommerce');
        } elseif (email_exists($email)) {
            self::$errors[] = __('An account already exists with that email address.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // First name is required only if the merchant kept it required (it can be
        // made optional or removed entirely in the builder).
        $firstField = FormSchema::findField($schema, 'first_name');
        if ($firstField !== null && !empty($firstField['required']) && $first === '') {
            self::$errors[] = __('Please enter your first name.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // Optional CAPTCHA (verified only when the form opts in and keys are set).
        $captchaProvider = Captcha::providerFor($schema);
        if ($captchaProvider !== 'none' && !Captcha::verify($captchaProvider)) {
            self::$errors[] = __('Please complete the CAPTCHA and try again.', 'softminal-b2b-wholesale-for-woocommerce');
        }

        // Uploads are only written to disk once everything checked so far has
        // passed; a submission that is already failing (taken email, CAPTCHA)
        // is validated but stores nothing.
        self::$storedFiles    = [];
        self::$chosenPassword = '';
        $business             = self::collectBusinessFields($formId, empty(self::$errors));

        if (!empty(self::$errors)) {
            self::discardStoredFiles();
            return;
        }

        $userId = wp_insert_user([
            'user_login' => self::uniqueLogin($email),
            'user_email' => $email,
            // A password the applicant chose on the form becomes the account
            // password (and is never kept anywhere else); otherwise a random
            // one, replaced through the set-password link in the welcome email.
            'user_pass'  => self::$chosenPassword !== '' ? self::$chosenPassword : wp_generate_password(20),
            'first_name' => $first,
            'last_name'  => $last,
            'role'       => 'customer',
        ]);

        self::$chosenPassword = '';

        if (is_wp_error($userId)) {
            self::discardStoredFiles();
            self::$errors[] = $userId->get_error_message();
            return;
        }

        $usedForm = self::activeForm($formId);
        Applicant::markPending((int) $userId, $business, $usedForm ? (int) $usedForm->id : 0);

        if (Settings::get('registration_auto_approve') === 'yes') {
            // Merchant chose to skip manual review: approve immediately onto the
            // form's own group, else the configured default group (retail if
            // neither). approve() fires `smb2b_registration_approved`, so the
            // applicant gets the approval email with a set-password link
            // instead of a "we'll review it" one.
            Applicant::approve((int) $userId, Applicant::groupForApproval((int) $userId));
        } else {
            // The applicant has no password yet; the welcome email carries a reset
            // link so approval and password setup are one step for them.
            do_action('smb2b_registration_submitted', (int) $userId, $business);
        }

        // Redirect back to the page the form is on so its success notice shows.
        // The form self-posts, so wp_get_referer() returns false (WordPress
        // guards against a referer equal to the current request), which would
        // otherwise dump the applicant on the home page — where the shortcode,
        // and therefore the confirmation, does not exist. The queried page is
        // resolved by this point (template_redirect), and covers both the
        // shortcode and the block.
        $pageId = get_queried_object_id();
        $base   = $pageId ? get_permalink($pageId) : '';

        if (!$base) {
            $base = wp_get_referer() ?: home_url('/');
        }

        $redirect = add_query_arg('smb2b_registered', '1', $base);

        wp_safe_redirect($redirect);
        exit;
    }

    /**
     * Honeypot plus a minimum fill time. Both are silent to real users and
     * cost nothing; a captcha is offered as an option rather than a default
     * because it taxes every genuine applicant.
     */
    private static function passesSpamChecks(): bool
    {
        // Reached only after handle() has verified the nonce; these are spam
        // signals, cast/compared directly.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $honeypot = isset($_POST[self::HONEYPOT]) ? trim((string) wp_unslash($_POST[self::HONEYPOT])) : '';

        if ($honeypot !== '') {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $started = isset($_POST[self::TIMESTAMP]) ? (int) $_POST[self::TIMESTAMP] : 0;

        if ($started <= 0 || (time() - $started) < self::MIN_SECONDS) {
            return false;
        }

        /**
         * Lets a site add a captcha or another check without touching this
         * class.
         *
         * @param bool $passes
         */
        return (bool) apply_filters('smb2b_registration_spam_check', true);
    }

    /**
     * Process the submitted form's business fields through their type handlers:
     * sanitize, enforce required + conditional visibility server-side (a hidden
     * field is neither required nor stored), run file uploads into protected
     * storage. handleSubmission stays thin — per-type behaviour lives in the
     * handlers and this orchestrator, not in a giant switch.
     *
     * @return array<string, mixed> the smb2b_business map to persist
     */
    private static function collectBusinessFields(int $formId, bool $storeFiles = true): array
    {
        $form   = self::activeForm($formId);
        $schema = FormSchema::ensureAccountFields($form ? (array) $form->form_schema : []);
        $fields = FormSchema::fieldsOf($schema);

        // Pass 1: sanitize every non-file input, so conditional rules (which may
        // reference any field) evaluate against clean values.
        $values = [];
        foreach ($fields as $field) {
            $type    = (string) ($field['type'] ?? '');
            $handler = FieldTypeRegistry::get($type);
            $key     = (string) ($field['key'] ?? '');

            if (!$handler || !$handler->isInput() || $key === '' || $type === 'file') {
                continue;
            }

            $default = $type === 'checkbox' ? [] : '';
            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in handle(); handler sanitizes.
            $raw = isset($_POST['smb2b_' . $key]) ? wp_unslash($_POST['smb2b_' . $key]) : $default;
            $values[$key] = $handler->sanitize($raw, $field);
        }

        // Pass 2: validate + store only the fields actually visible on submit.
        $business = [];
        foreach ($fields as $field) {
            $type    = (string) ($field['type'] ?? '');
            $handler = FieldTypeRegistry::get($type);
            $key     = (string) ($field['key'] ?? '');

            if (!$handler || !$handler->isInput() || $key === '') {
                continue;
            }

            // Account fields (reserved keys) create the WP user — they are
            // handled in handleSubmission, not stored as business meta.
            if (in_array($key, FormSchema::RESERVED_KEYS, true)) {
                continue;
            }

            // Server-side conditional visibility (beats WholesaleX's client-only
            // check): a hidden field can't be required and isn't persisted.
            if (!ConditionalEvaluator::passes($field, $values)) {
                continue;
            }

            if ($type === 'file') {
                $stored = self::storeFileField($field, $key, $storeFiles);
                if ($stored !== null) {
                    $business[$key] = $stored;
                }
                continue;
            }

            $value = $values[$key] ?? '';
            $error = $handler->validate($value, $field);

            if ($error !== null) {
                self::$errors[] = $error;
                continue;
            }

            // A password is the account's credential, not business data: it is
            // handed to wp_insert_user() and never written to user meta, where
            // it would sit in plain text and show in the admin and exports.
            if ($type === 'password') {
                if ((string) $value !== '') {
                    self::$chosenPassword = (string) $value;
                }
                continue;
            }

            $business[$key] = $value;
        }

        return $business;
    }

    /**
     * Move a file field's upload(s) into protected storage. Returns a list of
     * `{path,name,mime}` (even for a single file), or null when nothing valid
     * was uploaded; validation errors are pushed to the form's error list.
     *
     * @param array<string, mixed> $field
     * @return array<int, array{path:string,name:string,mime:string}>|null
     */
    private static function storeFileField(array $field, string $key, bool $store = true): ?array
    {
        $rules    = isset($field['file']) && is_array($field['file']) ? $field['file'] : [];
        $required = !empty($field['required']);

        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in handle(); the upload is validated (type/size/move) in FileStorage::store().
        $raw = isset($_FILES['smb2b_' . $key]) ? $_FILES['smb2b_' . $key] : null;
        $entries = self::normalizeFilesArray($raw);

        if ($entries === []) {
            if ($required) {
                $label = (string) ($field['label'] ?? '');
                /* translators: %s: field label */
                self::$errors[] = sprintf(__('Please upload %s.', 'softminal-b2b-wholesale-for-woocommerce'), $label !== '' ? strtolower($label) : __('a file', 'softminal-b2b-wholesale-for-woocommerce'));
            }
            return null;
        }

        if (empty($rules['multiple'])) {
            $entries = array_slice($entries, 0, 1);
        }

        // The submission is already failing: nothing may be written to disk.
        if (!$store) {
            return null;
        }

        $stored = [];
        foreach ($entries as $entry) {
            $result = FileStorage::store($entry, $rules);
            if (is_wp_error($result)) {
                self::$errors[] = $result->get_error_message();
                continue;
            }
            $stored[] = $result;

            if (!empty($result['path'])) {
                self::$storedFiles[] = (string) $result['path'];
            }
        }

        return $stored === [] ? null : $stored;
    }

    /**
     * Flatten a $_FILES entry (single or `name[]` multiple) to a list of
     * per-file arrays, dropping empty slots.
     *
     * @param mixed $files
     * @return array<int, array<string, mixed>>
     */
    private static function normalizeFilesArray($files): array
    {
        if (!is_array($files) || !isset($files['name'])) {
            return [];
        }

        if (is_array($files['name'])) {
            $out = [];
            foreach ($files['name'] as $i => $name) {
                if ($name === '' || ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $out[] = [
                    'name'     => $name,
                    'type'     => $files['type'][$i] ?? '',
                    'tmp_name' => $files['tmp_name'][$i] ?? '',
                    'error'    => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                    'size'     => $files['size'][$i] ?? 0,
                ];
            }
            return $out;
        }

        if ($files['name'] === '' || ($files['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return [];
        }

        return [$files];
    }

    private static function uniqueLogin(string $email): string
    {
        $base  = sanitize_user(current(explode('@', $email)), true) ?: 'b2b';
        $login = $base;
        $i     = 2;

        while (username_exists($login)) {
            $login = $base . $i;
            $i++;
        }

        return $login;
    }

    /**
     * @param array<string, mixed> $atts
     */
    public static function render($atts = []): string
    {
        // WordPress passes '' (not an array) to a shortcode with no attributes.
        $atts = is_array($atts) ? $atts : [];

        // Preview mode (admin, new-tab): render the form itself, skipping the
        // logged-in / pending / closed notices so staff always see the fields.
        $previewing = !empty($atts['preview']);

        // Store staff, and anyone using "View shop as: a guest", see the form
        // itself (submit disabled) instead of the "already signed in" dead end.
        $staffPreview = !$previewing && is_user_logged_in()
            && (ViewAsCustomer::isGuestPreview() || current_user_can('manage_woocommerce'));

        if ($staffPreview) {
            $previewing = true;
        }

        if (!$previewing && is_user_logged_in()) {
            $userId = get_current_user_id();

            if (Applicant::isPending($userId)) {
                return self::notice(
                    __('Your trade account application is with us and we will email you when it is reviewed.', 'softminal-b2b-wholesale-for-woocommerce'),
                    'info'
                );
            }

            return self::notice(__('You are already signed in.', 'softminal-b2b-wholesale-for-woocommerce'), 'info');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display flag after redirect.
        if (!$previewing && !self::$submitted && isset($_GET['smb2b_registered'])) {
            return self::notice(
                __('Thanks — your application is in. We will email you once it has been reviewed.', 'softminal-b2b-wholesale-for-woocommerce'),
                'success'
            );
        }

        if (!$previewing && Settings::get('registration_enabled') !== 'yes') {
            return self::notice(__('Trade account applications are closed at the moment.', 'softminal-b2b-wholesale-for-woocommerce'), 'info');
        }

        self::enqueueStyles();
        self::enqueueConditionalScript();

        $formId   = isset($atts['id']) ? (int) $atts['id'] : 0;
        $form     = self::activeForm($formId);
        $schema   = FormSchema::ensureAccountFields($form ? (array) $form->form_schema : []);
        $formDbId = $form ? (int) $form->id : 0;

        // Optional CAPTCHA (opt-in per form, active only when its keys are set).
        $captchaProvider = Captcha::providerFor($schema);
        if ($captchaProvider !== 'none') {
            Captcha::enqueueScript($captchaProvider);
        }

        ob_start();
        include __DIR__ . '/views/form.php';
        $html = (string) ob_get_clean();

        if ($staffPreview) {
            $html = self::notice(__('Preview: this is what visitors see. Submitting is turned off while you are signed in.', 'softminal-b2b-wholesale-for-woocommerce'), 'info') . $html;
        }

        return $html;
    }

    /**
     * The form to render/validate: an explicit id (block/shortcode attribute) or
     * the store's default. Returns null only if nothing is seeded yet.
     */
    /**
     * A per-form value printed only inside that form's markup. It is constant
     * (safe on cached pages) and can't be computed without the site's salts, so
     * holding it proves the form was shown to the visitor.
     */
    public static function formSignature(int $formId): string
    {
        return wp_hash('smb2b_register_form|' . $formId, 'nonce');
    }

    /**
     * Whether a posted form id may be submitted against. Every id, 0 included,
     * must carry the signature printed in its own markup; a real form must also
     * exist and be switched on.
     *
     * 0 is only ever rendered when the store has no active form (render()
     * prints the default form's real id otherwise), so an unsigned 0 is a
     * visitor swapping a stricter placed form for the laxer fallback.
     */
    private static function isSubmittableForm(int $formId, string $signature): bool
    {
        if ($formId <= 0) {
            return hash_equals(self::formSignature(0), $signature);
        }

        $form = RegistrationFormModel::find($formId);

        return $form
            && !empty($form->active)
            && hash_equals(self::formSignature($formId), $signature);
    }

    /**
     * Remove the uploads of a submission that did not become an account.
     */
    private static function discardStoredFiles(): void
    {
        foreach (self::$storedFiles as $relative) {
            FileStorage::delete($relative);
        }

        self::$storedFiles = [];
    }

    public static function activeForm(int $formId = 0): ?RegistrationFormModel
    {
        if ($formId > 0) {
            $form = RegistrationFormModel::find($formId);
            if ($form) {
                return $form;
            }
        }

        return RegistrationFormModel::defaultForm();
    }

    /**
     * The vanilla-JS conditional toggler, printed inline like the styles. No
     * bundle, no framework — progressive enhancement over the server render.
     */
    private static function enqueueConditionalScript(): void
    {
        wp_register_script('smb2b-registration', false, [], SMB2B_VERSION, true);
        wp_enqueue_script('smb2b-registration');
        wp_add_inline_script('smb2b-registration', FormRenderer::conditionalJs());
    }

    /**
     * The form's minimal, theme-agnostic styling. Registered as a src-less
     * handle and attached as inline CSS, so it is enqueued the WordPress way
     * rather than echoed in a <style> tag. Only loaded when the form renders.
     */
    public static function enqueueStyles(): void
    {
        wp_register_style('smb2b-registration', false, [], SMB2B_VERSION);
        wp_enqueue_style('smb2b-registration');
        wp_add_inline_style('smb2b-registration', self::inlineCss());
    }

    /**
     * The form's minimal, theme-agnostic CSS as a string. Shared by the
     * storefront enqueue and the admin preview endpoint so what a merchant sees
     * in the builder is exactly what applicants see. Scoped to .smb2b-register
     * with its own token palette, so it never inherits the theme's form styling.
     */
    public static function inlineCss(): string
    {
        $css = "
.smb2b-register {
  --r-pri:var(--wp--preset--color--primary, #6D5EF5); --r-ring:color-mix(in srgb, var(--r-pri) 35%, transparent); --r-fg:#18181B; --r-muted:#71717A;
  --r-border:#D9D9E0; --r-card:#fff; --r-ok:#16A34A; --r-ok-weak:#E7F6EC;
  --r-err:#B91C1C; --r-err-weak:#FDECEC; --r-info:#1D4ED8; --r-info-weak:#EAF1FE;
  max-width:620px; color:var(--r-fg);
  font-family:'Inter',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;
}
.smb2b-register *{box-sizing:border-box;}
.smb2b-register__row{display:flex;gap:16px;flex-wrap:wrap;}
.smb2b-register__row .smb2b-register__field{flex:1 1 200px;}
.smb2b-register__field{display:block;margin:0 0 18px;}
.smb2b-register__field label{display:block;font-weight:600;font-size:13.5px;margin-bottom:6px;color:var(--r-fg);}
.smb2b-register__field input,
.smb2b-register__field textarea{
  width:100%;display:block;font:inherit;font-size:14px;color:var(--r-fg);background:var(--r-card);
  border:1px solid var(--r-border);border-radius:9px;padding:11px 12px;
  -webkit-appearance:none;appearance:none;box-shadow:none;transition:border-color .1s,box-shadow .1s;
}
.smb2b-register__field textarea{min-height:110px;resize:vertical;line-height:1.5;}
.smb2b-register__field input:focus,
.smb2b-register__field textarea:focus{outline:none;border-color:var(--r-pri);box-shadow:0 0 0 3px var(--r-ring);}
.smb2b-register__field input::placeholder,
.smb2b-register__field textarea::placeholder{color:var(--r-muted);}
.smb2b-register__help{display:block;font-size:12.5px;color:var(--r-muted);margin-top:6px;}
.smb2b-register__hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;}
.smb2b-register__actions{margin:24px 0 0;}
.smb2b-register button[type=\"submit\"]{
  display:inline-flex;align-items:center;justify-content:center;gap:8px;
  height:48px;padding:0 24px;border:none;border-radius:11px;cursor:pointer;
  font:inherit;font-size:15px;font-weight:600;color:#fff;background:var(--r-pri);
  -webkit-appearance:none;appearance:none;box-shadow:0 6px 16px -6px var(--r-ring);
  transition:filter .1s;
}
.smb2b-register button[type=\"submit\"]:hover{filter:brightness(1.06);}
.smb2b-register button[type=\"submit\"]:disabled{opacity:.5;cursor:not-allowed;filter:none;}
.smb2b-notice{padding:12px 16px;border-radius:9px;margin-bottom:18px;font-size:13.5px;}
.smb2b-notice--error{background:var(--r-err-weak);color:var(--r-err);}
.smb2b-notice--success{background:var(--r-ok-weak);color:var(--r-ok);}
.smb2b-notice--info{background:var(--r-info-weak);color:var(--r-info);}
.smb2b-notice ul{margin:6px 0 0;padding-left:18px;}";

        // Share the storefront accent colour (set under Settings → Bulk order
        // form). Only --r-pri needs setting; the focus ring derives from it.
        // Empty = match the theme's own colour, not ours.
        $stored = (string) Settings::get('bulk_order_accent', '');
        $accent = $stored !== '' ? sanitize_hex_color($stored) : \SoftminalB2B\Support\ThemeColor::accent();
        if ($accent) {
            $css .= "\n.smb2b-register{--r-pri:{$accent};}";
        }

        // Builder-only affordances (labels for choice groups, layout blocks) —
        // harmless on the storefront, needed for the richer field set.
        $css .= "
.smb2b-register__field--required label::after{content:' *';color:var(--r-err);}
.smb2b-register__choice{display:flex;align-items:center;gap:8px;font-size:14px;margin:6px 0;font-weight:400;}
.smb2b-register__choice input{width:auto;display:inline-block;margin:0;}
.smb2b-register__consent{display:flex;align-items:flex-start;gap:8px;font-size:14px;}
.smb2b-register__consent input{width:auto;margin-top:3px;}
.smb2b-register select{width:100%;font:inherit;font-size:14px;color:var(--r-fg);background:var(--r-card);border:1px solid var(--r-border);border-radius:9px;padding:11px 12px;-webkit-appearance:none;appearance:none;}
.smb2b-register select:focus{outline:none;border-color:var(--r-pri);box-shadow:0 0 0 3px var(--r-ring);}
.smb2b-register__field--labels-left{display:grid;grid-template-columns:130px 1fr;column-gap:14px;row-gap:4px;align-items:start;}
.smb2b-register__field--labels-left>label{grid-column:1;margin:0;padding-top:11px;}
.smb2b-register__field--labels-left>*:not(label){grid-column:2;}
.smb2b-register__field--labels-hidden>label{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0;}
.smb2b-register__actions--center{text-align:center;}
.smb2b-register__actions--right{text-align:right;}
.smb2b-register__actions--full button[type=\"submit\"]{width:100%;}
.smb2b-register__heading{font-size:17px;font-weight:700;margin:8px 0 2px;}
.smb2b-register__paragraph{font-size:13.5px;color:var(--r-muted);margin:2px 0 8px;}
.smb2b-register__divider{border:none;border-top:1px solid var(--r-border);margin:6px 0 16px;}";

        return $css;
    }

    /**
     * @return array<int, string>
     */
    public static function errors(): array
    {
        return self::$errors;
    }

    public static function nonceField(): string
    {
        return wp_nonce_field(self::NONCE, '_wpnonce', true, false);
    }

    /**
     * Loosely-sanitized business values from a failed submit, so the redisplayed
     * form keeps what the applicant typed. Keyed by field key (no `smb2b_`
     * prefix); core account fields and control fields are excluded. The real,
     * per-type sanitize/validate happens in collectBusinessFields — this is for
     * repopulating the view only, and every handler re-escapes on render.
     *
     * @return array<string, mixed>
     */
    public static function postedValues(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- values are only re-displayed; the submit handler verifies the nonce.
        if (empty($_POST['smb2b_register_submit'])) {
            return [];
        }

        // Only control fields are skipped; account + business fields all
        // repopulate (they are schema fields rendered from these values).
        $skip = ['register_submit', 'form_time', 'website_url', 'form_id'];
        $out = [];

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handleSubmission(); values only re-displayed.
        foreach ($_POST as $name => $value) {
            if (!is_string($name) || strpos($name, 'smb2b_') !== 0) {
                continue;
            }

            $key = rtrim(substr($name, 6), '[]');
            if ($key === '' || in_array($key, $skip, true)) {
                continue;
            }

            $out[$key] = is_array($value)
                ? array_map('sanitize_text_field', wp_unslash($value))
                : sanitize_text_field(wp_unslash($value));
        }

        return $out;
    }

    public static function honeypotName(): string
    {
        return self::HONEYPOT;
    }

    public static function timestampName(): string
    {
        return self::TIMESTAMP;
    }

    private static function notice(string $message, string $type): string
    {
        return sprintf(
            '<div class="smb2b-notice smb2b-notice--%s">%s</div>',
            esc_attr($type),
            esc_html($message)
        );
    }
}
