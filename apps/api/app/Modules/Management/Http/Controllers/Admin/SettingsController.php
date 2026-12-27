<?php

declare(strict_types=1);

namespace App\Modules\Management\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Management\Models\ApprovalPolicy;
use App\Modules\Management\Services\ApprovalWorkflow;
use App\Modules\Management\Services\SettingsRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** System settings (database-backed, validated against the registry) and the approval policies. */
final class SettingsController
{
    public function __construct(private readonly SettingsRegistry $settings) {}

    public function index(): JsonResponse
    {
        return ApiResponse::ok(['groups' => $this->settings->all()]);
    }

    public function update(Request $request, string $group): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user();
        $values = $request->input('values');
        if (! is_array($values) || $values === []) {
            throw ApiException::make('validation.failed', 'Send the values to change.', 422, ['errors' => ['values' => ['Required.']]]);
        }
        $changed = $this->settings->update($group, $values, $staff);

        return ApiResponse::ok(['changed' => $changed, 'groups' => $this->settings->all()]);
    }

    public function policies(): JsonResponse
    {
        $labels = ['wallet.credit' => 'Grant account credit', 'quotation.send' => 'Send a custom quotation', 'reseller.apply_discount' => 'Apply a reseller discount to contract prices'];
        $defaults = ['wallet.credit' => 'wallets.adjust', 'quotation.send' => 'quotes.manage', 'reseller.apply_discount' => 'resellers.manage'];
        $rows = ApprovalPolicy::query()->get()->keyBy('action');

        return ApiResponse::ok(['policies' => collect(ApprovalWorkflow::ACTIONS)->map(fn ($a) => ['action' => $a, 'label' => $labels[$a], 'default_permission' => $defaults[$a],
            'configured' => $rows->has($a), 'enabled' => (bool) ($rows[$a]->enabled ?? false), 'approver_permission' => $rows[$a]->approver_permission ?? $defaults[$a], 'threshold_amount' => $rows[$a]->threshold_amount ?? null,
            'threshold_currency' => $rows[$a]->threshold_currency ?? null, 'expires_hours' => $rows[$a]->expires_hours ?? 72])->all()]);
    }

    public function savePolicy(Request $request, string $action): JsonResponse
    {
        abort_unless(in_array($action, ApprovalWorkflow::ACTIONS, true), 404);
        $d = $request->validate(['enabled' => ['required', 'boolean'], 'approver_permission' => ['required', 'string', 'exists:permissions,name'],
            'threshold_amount' => ['nullable', 'numeric', 'min:0'], 'threshold_currency' => ['nullable', 'required_with:threshold_amount', Rule::in((array) config('nelsis.money.enabled_currencies'))], 'expires_hours' => ['required', 'integer', 'min:1', 'max:720']]);
        $labels = ['wallet.credit' => 'Grant account credit', 'quotation.send' => 'Send a custom quotation', 'reseller.apply_discount' => 'Apply a reseller discount'];
        $p = ApprovalPolicy::query()->find($action) ?? new ApprovalPolicy(['action' => $action, 'label' => $labels[$action]]);
        $p->forceFill(['action' => $action, 'label' => $labels[$action], 'enabled' => $d['enabled'], 'approver_permission' => $d['approver_permission'], 'threshold_amount' => $d['threshold_amount'] ?? null,
            'threshold_currency' => ($d['threshold_amount'] ?? null) === null ? null : $d['threshold_currency'], 'expires_hours' => $d['expires_hours']])->save();

        return $this->policies();
    }
}
