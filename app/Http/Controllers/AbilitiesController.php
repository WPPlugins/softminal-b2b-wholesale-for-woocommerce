<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Abilities\Connect;
use SoftminalB2B\Abilities\Status;
use SoftminalB2B\Models\AbilityLog;

/**
 * Settings → AI Connect. Switches save through /settings; this reports state,
 * runs the Connect steps (Connect checks each step's own capability) and
 * reads the activity log.
 */
class AbilitiesController extends Controller
{
    public function status(\WP_REST_Request $request, $params = [])
    {
        return $this->success(Status::snapshot());
    }

    public function installAdapter(\WP_REST_Request $request, $params = [])
    {
        return $this->respond(Connect::installAdapter(), __('MCP Adapter installed and activated.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    public function createAgent(\WP_REST_Request $request, $params = [])
    {
        return $this->respond(Connect::createAgent((bool) $request->get_param('woo_access')), __('AI agent created.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    public function updateAgent(\WP_REST_Request $request, $params = [])
    {
        return $this->respond(Connect::setWooAccess((bool) $request->get_param('woo_access')), __('Saved.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    public function removeAgent(\WP_REST_Request $request, $params = [])
    {
        return $this->respond(Connect::removeAgent(), __('AI agent removed. Every connection stopped working.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    public function addConnection(\WP_REST_Request $request, $params = [])
    {
        $result = Connect::addConnection((string) $request->get_param('name'));

        if (is_wp_error($result)) {
            return $this->error($result->get_error_message(), 422);
        }

        return $this->success(['connection' => $result, 'status' => Status::snapshot()], __('Connection created. Copy the setup now — the password is shown only once.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    public function revokeConnection(\WP_REST_Request $request, $params = [])
    {
        return $this->respond(Connect::revoke(sanitize_text_field((string) ($params['uuid'] ?? ''))), __('Connection revoked.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    public function disconnectAll(\WP_REST_Request $request, $params = [])
    {
        return $this->respond(Connect::disconnectAll(), __('Every connection revoked.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    /**
     * The activity log for the admin: full inputs and changes (the merchant is
     * entitled to them; Decision 19), newest first.
     */
    public function log(\WP_REST_Request $request, $params = [])
    {
        $page    = max(1, (int) $request->get_param('page'));
        $perPage = min(100, max(1, (int) ($request->get_param('per_page') ?: 20)));
        $query   = AbilityLog::query();

        $status = sanitize_key((string) $request->get_param('status'));
        if ($status !== '') {
            $query = $query->andWhere('status', '=', $status);
        }

        $ability = sanitize_text_field((string) $request->get_param('ability'));
        if ($ability !== '') {
            $query = $query->andWhere('ability', '=', $ability);
        }

        // Reads are noise next to changes unless asked for.
        if (!$request->get_param('include_reads') && $status === '') {
            $query = $query->andWhere('status', '!=', AbilityLog::STATUS_READ);
        }

        $result = $query->orderBy('id', 'DESC')->paginate($perPage, $page);
        $rows   = [];

        foreach ($result['data'] as $row) {
            $actor  = $row->actor_id ? get_userdata((int) $row->actor_id) : null;
            $rows[] = [
                'id'              => (int) $row->id,
                'ability'         => (string) $row->ability,
                'actor'           => $actor ? (string) $actor->display_name : '',
                'connection_uuid' => (string) $row->connection_uuid,
                'channel'         => (string) $row->channel,
                'status'          => (string) $row->status,
                'summary'         => (string) $row->output_summary,
                'input'           => $row->input,
                'changes'         => $row->changes,
                'item_count'      => (int) $row->item_count,
                'created_at'      => Status::iso((string) $row->created_at),
            ];
        }

        return $this->success([
            'items'    => $rows,
            'total'    => (int) $result['meta']['total'],
            'page'     => $page,
            'per_page' => $perPage,
        ]);
    }

    /**
     * @param bool|\WP_User|\WP_Error $result
     */
    private function respond($result, string $message)
    {
        if (is_wp_error($result)) {
            return $this->error($result->get_error_message(), $result->get_error_code() === 'forbidden' ? 403 : 422);
        }

        return $this->success(['status' => Status::snapshot()], $message);
    }
}
