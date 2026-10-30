<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;
use SoftminalB2B\Registration\Applicant;
use SoftminalB2B\Registration\RegistrationPresenter;
use SoftminalB2B\Services\Settings;

/**
 * The approval queue (FEATURES C2). Approve or reject one applicant or many,
 * because a shop that opens registration publicly gets batches, not singles.
 */
class RegistrationsController extends Controller
{
    public function index(\WP_REST_Request $request, $params = [])
    {
        $status  = sanitize_key((string) $request->get_param('status')) ?: Applicant::STATUS_PENDING;
        $page    = max(1, (int) $request->get_param('page'));
        $perPage = min(100, max(1, (int) ($request->get_param('per_page') ?: 20)));
        $search  = sanitize_text_field((string) $request->get_param('search'));

        $allowed = [Applicant::STATUS_PENDING, Applicant::STATUS_APPROVED, Applicant::STATUS_REJECTED];

        if (!in_array($status, $allowed, true)) {
            $status = Applicant::STATUS_PENDING;
        }

        $query = Applicant::search($status, $page, $perPage, $search);

        return $this->success([
            'applicants'    => RegistrationPresenter::presentPage($query->get_results()),
            'total'         => (int) $query->get_total(),
            'page'          => $page,
            'per_page'      => $perPage,
            'status'        => $status,
            'pending_count' => Applicant::countPending(),
            'fields'        => RegistrationPresenter::fieldLabels(),
            // The group an approval should default to — the one new applicants
            // are configured to join — so the approve dialog pre-selects it
            // rather than whichever group happens to sort first.
            'default_group' => (int) Settings::get('registration_default_group'),
        ]);
    }

    public function approve(\WP_REST_Request $request, $params = [])
    {
        $groupId = $request->get_param('group_id');
        $groupId = ($groupId === null || $groupId === '' || (int) $groupId === 0) ? null : (int) $groupId;

        if ($groupId !== null && !Group::find($groupId)) {
            return $this->notFound(__('That customer group no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $userIds  = $this->userIds($request, $params);
        $approved = 0;

        foreach ($userIds as $userId) {
            // Only act on applicants who are actually waiting, so a repeated
            // click cannot re-send a welcome email to someone already approved.
            if (!Applicant::isPending($userId)) {
                continue;
            }

            if (Applicant::approve($userId, $groupId)) {
                $approved++;
            }
        }

        if ($approved === 0) {
            return $this->error(__('Nothing to approve — those applications have already been decided.', 'softminal-b2b-wholesale-for-woocommerce'), 422);
        }

        return $this->success(
            ['approved' => $approved, 'pending_count' => Applicant::countPending()],
            sprintf(
                /* translators: %d: number of applicants */
                _n('%d application approved. They have been emailed.', '%d applications approved. They have been emailed.', $approved, 'softminal-b2b-wholesale-for-woocommerce'),
                $approved
            )
        );
    }

    public function reject(\WP_REST_Request $request, $params = [])
    {
        $reason   = sanitize_textarea_field((string) $request->get_param('reason'));
        $userIds  = $this->userIds($request, $params);
        $rejected = 0;

        foreach ($userIds as $userId) {
            if (!Applicant::isPending($userId)) {
                continue;
            }

            if (Applicant::reject($userId, $reason)) {
                $rejected++;
            }
        }

        if ($rejected === 0) {
            return $this->error(__('Nothing to reject — those applications have already been decided.', 'softminal-b2b-wholesale-for-woocommerce'), 422);
        }

        return $this->success(
            ['rejected' => $rejected, 'pending_count' => Applicant::countPending()],
            sprintf(
                /* translators: %d: number of applicants */
                _n('%d application rejected.', '%d applications rejected.', $rejected, 'softminal-b2b-wholesale-for-woocommerce'),
                $rejected
            )
        );
    }

    /**
     * Accepts either a single id in the route or a list in the body, so one
     * handler serves the row buttons and the bulk action.
     *
     * @return array<int, int>
     */
    private function userIds(\WP_REST_Request $request, array $params): array
    {
        $single = (int) ($params['id'] ?? 0);

        if ($single > 0) {
            return [$single];
        }

        return array_values(array_filter(array_map('absint', (array) $request->get_param('user_ids'))));
    }

}
