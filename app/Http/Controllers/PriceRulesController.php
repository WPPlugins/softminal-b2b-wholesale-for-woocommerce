<?php

namespace SoftminalB2B\Http\Controllers;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Http\Controllers\Concerns\VendorOwnedRules;
use SoftminalB2B\Import\PriceRuleCsv;
use SoftminalB2B\Models\PriceRule;
use SoftminalB2B\Pricing\PriceRulePresenter;
use SoftminalB2B\Support\Tier;
use SoftminalB2B\Support\Trash;

class PriceRulesController extends Controller
{
    use VendorOwnedRules;

    public function index(\WP_REST_Request $request, $params = [])
    {
        $page    = max(1, (int) $request->get_param('page'));
        $perPage = min(100, max(1, (int) ($request->get_param('per_page') ?: 20)));
        $trashed = (bool) $request->get_param('trashed');

        // A self-service vendor sees only their own rules; the admin sees all.
        $query = $this->scopeToVendor(PriceRule::query());

        if ($trashed) {
            $query = $query->onlyTrashed();
        }

        $groupId = $request->get_param('group_id');

        if ($groupId !== null && $groupId !== '') {
            $query = $query->andWhere('group_id', '=', (int) $groupId);
        }

        $scope = sanitize_key((string) $request->get_param('scope'));

        if ($scope !== '' && in_array($scope, PriceRule::scopes(), true)) {
            $query = $query->andWhere('scope', '=', $scope);
        }

        $active = $request->get_param('active');

        if ($active !== null && $active !== '') {
            $query = $query->andWhere('active', '=', (int) (bool) $active);
        }

        $result    = $query->orderBy($trashed ? 'deleted_at' : 'priority', 'DESC')->paginate($perPage, $page);
        $presented = PriceRulePresenter::presentPage($result['data']);

        if ($trashed) {
            foreach ($result['data'] as $i => $rule) {
                $presented[$i]['trashed_at'] = $rule->deleted_at;
                $presented[$i]['purges_at']  = Trash::purgesAt($rule->deleted_at);
            }
        }

        $data = [
            'rules'       => $presented,
            'total'       => (int) $result['meta']['total'],
            'page'        => (int) $result['meta']['current_page'],
            'per_page'    => (int) $result['meta']['per_page'],
            'scopes'      => PriceRulePresenter::scopeOptions(),
            'types'       => PriceRulePresenter::typeOptions(),
            'tier'        => Tier::toArray(),
            'trash_count' => $this->scopeToVendor(PriceRule::query())->onlyTrashed()->count(),
        ];

        if ($trashed) {
            $data['retention_days'] = Trash::retentionDays();
        }

        return $this->success($data);
    }

    public function store(\WP_REST_Request $request, $params = [])
    {
        $validation = $this->validateRule($request);

        if (is_string($validation)) {
            return $this->error($validation, 422);
        }

        $rule = PriceRule::create($this->withVendorOwner($validation));

        return $this->success(
            ['rule' => PriceRulePresenter::present($rule)],
            __('Price rule saved.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    public function update(\WP_REST_Request $request, $params = [])
    {
        $id   = (int) ($params['id'] ?? 0);
        $rule = PriceRule::find($id);

        // A vendor may only touch their own rules; hide others as "not found".
        if (!$rule || !$this->mayManageRule($rule)) {
            return $this->notFound(__('That price rule no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        $validation = $this->validateRule($request);

        if (is_string($validation)) {
            return $this->error($validation, 422);
        }

        PriceRule::update($id, $this->withVendorOwner($validation));

        return $this->success(
            ['rule' => PriceRulePresenter::present(PriceRule::find($id))],
            __('Price rule saved.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    public function destroy(\WP_REST_Request $request, $params = [])
    {
        $id   = (int) ($params['id'] ?? 0);
        $rule = PriceRule::find($id);

        if (!$rule || !$this->mayManageRule($rule)) {
            return $this->notFound(__('That price rule no longer exists.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        // A vendor's own rule is removed outright (Decision 37); every other
        // rule goes to the Trash.
        $isVendorRule = $rule->scope === PriceRule::SCOPE_VENDOR;

        if (!$rule->delete()) {
            return $this->error(__('The price rule could not be deleted. Please try again.', 'softminal-b2b-wholesale-for-woocommerce'), 500);
        }

        return $this->success(
            null,
            $isVendorRule
                ? __('Price rule deleted.', 'softminal-b2b-wholesale-for-woocommerce')
                : __('Price rule moved to the Trash.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    public function restore(\WP_REST_Request $request, $params = [])
    {
        $rule = PriceRule::findWithTrashed((int) ($params['id'] ?? 0));

        if (!$rule || !$rule->trashed() || !$this->mayManageRule($rule)) {
            return $this->notFound(__('That price rule is not in the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if (!$rule->restore()) {
            return $this->error(__('This rule belongs to a group that is in the Trash. Restore the group to bring its rules back.', 'softminal-b2b-wholesale-for-woocommerce'), 409);
        }

        return $this->success(
            ['rule' => PriceRulePresenter::present(PriceRule::find((int) $rule->id))],
            __('Price rule restored.', 'softminal-b2b-wholesale-for-woocommerce')
        );
    }

    /**
     * Every live price rule as CSV (free). Returned as text in JSON so the
     * admin screen downloads it as a file through the nonce-carrying API.
     */
    public function exportCsv(\WP_REST_Request $request, $params = [])
    {
        return $this->success([
            'filename' => 'b2b-price-rules-' . wp_date('Y-m-d') . '.csv',
            'csv'      => PriceRuleCsv::export(),
        ]);
    }

    /**
     * Check a price-rule CSV, or apply it when `commit` is true (Pro). The
     * screen always previews first; nothing is written without commit.
     */
    public function importCsv(\WP_REST_Request $request, $params = [])
    {
        if (!Tier::isPro()) {
            return $this->error(__('Importing price rules from a CSV is part of Pro. Exporting is free.', 'softminal-b2b-wholesale-for-woocommerce'), 403);
        }

        $csv    = (string) $request->get_param('csv');
        $commit = (bool) $request->get_param('commit');

        $result = PriceRuleCsv::import($csv, $commit);

        return $this->success(
            $result,
            $commit
                ? sprintf(
                    /* translators: 1: rules added, 2: rules updated */
                    __('Imported: %1$d added, %2$d updated.', 'softminal-b2b-wholesale-for-woocommerce'),
                    $result['created'],
                    $result['updated']
                )
                : ''
        );
    }

    /**
     * Permanently delete a rule that is already in the Trash.
     */
    public function forceDestroy(\WP_REST_Request $request, $params = [])
    {
        $rule = PriceRule::findWithTrashed((int) ($params['id'] ?? 0));

        if (!$rule || !$rule->trashed() || !$this->mayManageRule($rule)) {
            return $this->notFound(__('That price rule is not in the Trash.', 'softminal-b2b-wholesale-for-woocommerce'));
        }

        if (!$rule->forceDelete()) {
            return $this->error(__('The price rule could not be deleted. Please try again.', 'softminal-b2b-wholesale-for-woocommerce'), 500);
        }

        return $this->success(null, __('Price rule deleted permanently.', 'softminal-b2b-wholesale-for-woocommerce'));
    }

    /**
     * The shared validator plus the one check only a request can make: a
     * self-service vendor may price only their own catalogue (no-op for the
     * admin).
     *
     * @return array<string, mixed>|string Attributes, or an error message.
     */
    private function validateRule(\WP_REST_Request $request): array|string
    {
        $validation = PriceRule::validate($request->get_params());

        if (is_string($validation)) {
            return $validation;
        }

        return $this->vendorScopeError($validation['scope'], $validation['object_id']) ?? $validation;
    }

}
