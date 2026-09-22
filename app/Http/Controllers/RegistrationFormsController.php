<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\RegistrationForm;
use SoftminalB2B\Registration\Applicant;
use SoftminalB2B\Registration\FormSchema;
use SoftminalB2B\Registration\FormRenderer;
use SoftminalB2B\Registration\FileStorage;

/**
 * CRUD for the registration form builder (FEATURES C1). Admin-only — the route
 * group already enforces `manage_woocommerce`.
 *
 * The request/response contract uses `schema` for the field document; the model
 * column is `form_schema` (SCHEMA is a reserved MySQL word), and the mapping is
 * contained entirely here so the API and the Vue builder stay clean.
 */
class RegistrationFormsController extends Controller
{
    public function index(\WP_REST_Request $request, $params = [])
    {
        $forms = [];

        foreach (RegistrationForm::all() as $form) {
            $forms[] = $this->present($form);
        }

        return $this->success(['forms' => $forms]);
    }

    public function show(\WP_REST_Request $request, $params = [])
    {
        $form = RegistrationForm::find((int) ($params['id'] ?? 0));

        if (!$form) {
            return $this->notFound(__('That registration form no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        return $this->success(['form' => $this->present($form)]);
    }

    public function store(\WP_REST_Request $request, $params = [])
    {
        $title = sanitize_text_field((string) $request->get_param('title'));

        if ($title === '') {
            return $this->error(__('Give the form a name, like "Wholesale signup".', 'softminal-b2b-wholesale-for-woocommerce'), 422);
        }

        $schemaInput = (array) $request->get_param('schema');
        $errors = FormSchema::validate($schemaInput);

        if ($errors !== []) {
            return $this->error(implode(' ', $errors), 422);
        }

        $isDefault = (bool) $request->get_param('is_default');

        $form = RegistrationForm::create([
            'title'       => $title,
            'slug'        => RegistrationForm::uniqueSlug($title),
            'form_schema' => FormSchema::normalize($schemaInput),
            'role_key'    => $this->sanitizeRoleKey($request->get_param('role_key')),
            'group_id'    => $this->sanitizeGroupId($request->get_param('group_id')),
            'is_default'  => $isDefault,
            'active'      => $request->get_param('active') === null ? true : (bool) $request->get_param('active'),
        ]);

        if ($isDefault) {
            RegistrationForm::setDefault((int) $form->id);
            $form = RegistrationForm::find((int) $form->id);
        }

        return $this->success(
            ['form' => $this->present($form)],
            __('Form created.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    public function update(\WP_REST_Request $request, $params = [])
    {
        $id   = (int) ($params['id'] ?? 0);
        $form = RegistrationForm::find($id);

        if (!$form) {
            return $this->notFound(__('That registration form no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $attributes = [];

        if ($request->get_param('title') !== null) {
            $title = sanitize_text_field((string) $request->get_param('title'));

            if ($title === '') {
                return $this->error(__('The form still needs a name.', 'softminal-b2b-wholesale-for-woocommerce'), 422);
            }

            $attributes['title'] = $title;
            $attributes['slug']  = RegistrationForm::uniqueSlug($title, $id);
        }

        if ($request->get_param('schema') !== null) {
            $schemaInput = (array) $request->get_param('schema');
            $errors = FormSchema::validate($schemaInput);

            if ($errors !== []) {
                return $this->error(implode(' ', $errors), 422);
            }

            $attributes['form_schema'] = FormSchema::normalize($schemaInput);
        }

        if ($request->get_param('role_key') !== null) {
            $attributes['role_key'] = $this->sanitizeRoleKey($request->get_param('role_key'));
        }

        if ($request->get_param('group_id') !== null) {
            $attributes['group_id'] = $this->sanitizeGroupId($request->get_param('group_id'));
        }

        if ($request->get_param('active') !== null) {
            $attributes['active'] = (bool) $request->get_param('active');
        }

        $makeDefault = $request->get_param('is_default') !== null && (bool) $request->get_param('is_default');

        if ($request->get_param('is_default') !== null && !$makeDefault) {
            // A merchant can't unset the default directly — that would leave the
            // shortcode with no form. They set a *different* form as default
            // instead, which clears this one. So ignore a false here unless a
            // default already exists elsewhere.
            $attributes['is_default'] = $form->is_default && !$this->anotherDefaultExists($id) ? true : false;
        }

        if ($attributes !== []) {
            RegistrationForm::update($id, $attributes);
        }

        if ($makeDefault) {
            RegistrationForm::setDefault($id);
        }

        return $this->success(
            ['form' => $this->present(RegistrationForm::find($id))],
            __('Form saved.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    /**
     * Deleting the default form would leave the bare shortcode/block with no
     * form to render, so it's blocked until another form is made default.
     */
    public function destroy(\WP_REST_Request $request, $params = [])
    {
        $id   = (int) ($params['id'] ?? 0);
        $form = RegistrationForm::find($id);

        if (!$form) {
            return $this->notFound(__('That registration form no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if ($form->is_default) {
            return $this->error(
                __('This is the default form. Make another form the default before deleting this one.', 'softminal-b2b-wholesale-for-woocommerce'),
                422
            );
        }

        $form->delete();

        return $this->success(null, __('Form deleted.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    /**
     * Copy a form — a fast start for a role-specific variant. The copy is never
     * the default and gets its own unique slug.
     */
    public function duplicate(\WP_REST_Request $request, $params = [])
    {
        $id     = (int) ($params['id'] ?? 0);
        $source = RegistrationForm::find($id);

        if (!$source) {
            return $this->notFound(__('That registration form no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        /* translators: %s: source form title */
        $title = sprintf(__('%s (copy)', 'softminal-b2b-wholesale-for-woocommerce'), (string) $source->title);

        $copy = RegistrationForm::create([
            'title'       => $title,
            'slug'        => RegistrationForm::uniqueSlug($title),
            'form_schema' => is_array($source->form_schema) ? $source->form_schema : [],
            'role_key'    => $source->role_key,
            'group_id'    => $source->group_id !== null ? (int) $source->group_id : null,
            'is_default'  => false,
            'active'      => (bool) $source->active,
        ]);

        return $this->success(
            ['form' => $this->present($copy)],
            __('Form duplicated.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    /**
     * Render the (possibly-unsaved) schema to the real storefront HTML + CSS so
     * the builder's preview shows the actual output, not a mock. Uses the same
     * FormRenderer/FieldTypeRegistry the storefront uses, so the two can't drift.
     */
    public function preview(\WP_REST_Request $request, $params = [])
    {
        $schema = FormSchema::normalize((array) $request->get_param('schema'));

        $html = FormRenderer::render($schema, ['previewing' => true]);

        return $this->success([
            'html' => $html,
            'css'  => \SoftminalB2B\Registration\RegistrationForm::inlineCss(),
            'js'   => FormRenderer::conditionalJs(),
        ]);
    }

    /**
     * Stream one applicant's uploaded file to an admin. Capability is enforced
     * by the route (`manage_woocommerce`); the file itself is resolved from the
     * applicant's stored business meta so a caller can't request an arbitrary
     * path. Protected-directory storage + a nonce'd URL are Phase 4/6 hardening;
     * this endpoint is the gated read those build on.
     */
    public function downloadFile(\WP_REST_Request $request, $params = [])
    {
        $userId = (int) ($params['userId'] ?? 0);
        $key    = sanitize_key((string) ($params['key'] ?? ''));

        if ($userId <= 0 || $key === '') {
            return $this->error(__('Invalid file request.', 'softminal-b2b-wholesale-for-woocommerce'), 422);
        }

        $business = Applicant::business($userId);
        $entry = $business[$key] ?? null;

        // Files are stored as a list of {path,name,mime} in protected storage.
        // `?i=` selects one when a field allows multiple uploads.
        $index = absint($request->get_param('i'));
        $file = null;

        if (is_array($entry) && isset($entry[$index]) && is_array($entry[$index]) && isset($entry[$index]['path'])) {
            $file = $entry[$index];
        } elseif (is_array($entry) && isset($entry[0]['path'])) {
            $file = $entry[0];
        }

        if ($file === null) {
            return $this->notFound(__('No uploaded file for that applicant.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $path = FileStorage::pathFor((string) $file['path']);

        if (!$path || !file_exists($path)) {
            return $this->notFound(__('The uploaded file could not be found.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $mime = (string) ($file['mime'] ?? '') ?: 'application/octet-stream';
        $downloadName = (string) ($file['name'] ?? basename($path));

        // Gated binary stream. We hand the bytes to the admin directly and stop
        // WordPress from continuing the REST response.
        nocache_headers();
        header('Content-Type: ' . $mime);
        // Force a download and stop the browser from sniffing the bytes into an
        // executable type (belt-and-braces alongside the attachment disposition).
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . basename($downloadName) . '"');
        header('Content-Length: ' . (string) filesize($path));

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
        readfile($path);
        exit;
    }

    private function anotherDefaultExists(int $exceptId): bool
    {
        $existing = RegistrationForm::where('is_default', 1)->get();

        foreach ($existing as $form) {
            if ((int) $form->id !== $exceptId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $value
     */
    private function sanitizeRoleKey($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return sanitize_key((string) $value);
    }

    /**
     * @param mixed $value
     */
    private function sanitizeGroupId($value): ?int
    {
        $id = absint($value);

        return $id > 0 ? $id : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(RegistrationForm $form): array
    {
        return [
            'id'         => (int) $form->id,
            'title'      => (string) $form->title,
            'slug'       => (string) $form->slug,
            'schema'     => is_array($form->form_schema) ? $form->form_schema : [],
            'role_key'   => $form->role_key !== null ? (string) $form->role_key : null,
            'group_id'   => $form->group_id !== null ? (int) $form->group_id : null,
            'is_default' => (bool) $form->is_default,
            'active'     => (bool) $form->active,
            'created_at' => $form->created_at,
            'updated_at' => $form->updated_at,
        ];
    }
}
