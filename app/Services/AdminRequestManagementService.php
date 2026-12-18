<?php

namespace App\Services;

use App\Models\CustomerRequest;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class AdminRequestManagementService
{
    public function paginate(array $filters): LengthAwarePaginator
    {
        return CustomerRequest::query()
            ->when(request()->user()?->role === 'staff', fn ($query) => $query->where('assigned_user_id', request()->user()->id))
            ->with(['service:id,name_en,name_gu', 'requestServices.service:id,name_en,name_gu', 'requestServices.workScopes', 'dispatches'])
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q->where('reference_no', 'like', "%{$term}%")->orWhere('file_number', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%")->orWhere('mobile', 'like', "%{$term}%")->orWhere('property_village', 'like', "%{$term}%")->orWhere('village', 'like', "%{$term}%")->orWhere('survey_numbers', 'like', "%{$term}%")->orWhere('khata_number', 'like', "%{$term}%")->orWhereHas('requestServices.service', fn ($service) => $service->where('name_en', 'like', "%{$term}%")->orWhere('name_gu', 'like', "%{$term}%"))))
            ->when($filters['village'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('property_village', 'like', "%{$v}%")->orWhere('village', 'like', "%{$v}%")->orWhere('revenue_village', 'like', "%{$v}%")))
            ->when($filters['survey_number'] ?? null, fn ($q, $v) => $q->where('survey_numbers', 'like', "%{$v}%"))
            ->when($filters['khata_number'] ?? null, fn ($q, $v) => $q->where('khata_number', 'like', "%{$v}%"))
            ->when($filters['processing_stage'] ?? null, fn ($q, $v) => $q->whereHas('processing', fn ($processing) => $processing->where('processing_stage', $v)))
            ->when($filters['overdue'] ?? false, fn ($q) => $q->whereDate('estimated_completion_date', '<', today())->whereNotIn('status', ['completed', 'dispatched', 'delivered', 'closed', 'archived', 'rejected']))
            ->when(($filters['queue'] ?? null) === 'pending_approval', fn ($q) => $q->whereIn('status', ['received', 'under_review', 'need_documents']))
            ->when($filters['source'] ?? null, fn ($q, $v) => $q->where('request_origin', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['processing_state'] ?? null, function ($q, $v): void {
                if ($v === 'not_started') {
                    $q->whereHas('requestServices.workScopes', fn ($s) => $s->where('status', 'pending'))->whereDoesntHave('requestServices.workScopes', fn ($s) => $s->whereIn('status', ['in_progress', 'completed', 'not_required', 'cancelled']));
                }
                if ($v === 'in_progress') {
                    $q->whereHas('requestServices.workScopes', fn ($s) => $s->whereIn('status', ['pending', 'in_progress']))->whereHas('requestServices.workScopes', fn ($s) => $s->whereIn('status', ['in_progress', 'completed', 'not_required', 'cancelled']));
                }
                if ($v === 'ready') {
                    $q->whereHas('requestServices.workScopes')->whereDoesntHave('requestServices.workScopes', fn ($s) => $s->whereIn('status', ['pending', 'in_progress']))->whereNotIn('status', ['completed', 'dispatched', 'delivered', 'closed']);
                }
                if ($v === 'completed') {
                    $q->whereIn('status', ['completed', 'dispatched', 'delivered', 'closed']);
                }
            })
            ->when($filters['dispatch_state'] ?? null, function ($q, $state): void {
                if ($state === 'pending') {
                    $q->where('status', 'completed')->whereDoesntHave('dispatches', fn ($d) => $d->whereIn('dispatch_status', ['dispatched', 'in_transit', 'delivered', 'collected']));
                }
                if ($state === 'dispatched') {
                    $q->whereHas('dispatches', fn ($d) => $d->where('dispatch_status', 'dispatched'));
                }
                if ($state === 'in_transit') {
                    $q->whereHas('dispatches', fn ($d) => $d->where('dispatch_status', 'in_transit'));
                }
                if ($state === 'delivered') {
                    $q->whereHas('dispatches', fn ($d) => $d->whereIn('dispatch_status', ['delivered', 'collected']));
                }
                if ($state === 'ready_to_close') {
                    $q->where('status', 'delivered')->whereHas('dispatches', fn ($d) => $d->whereIn('dispatch_status', ['delivered', 'collected']))->whereDoesntHave('dispatches', fn ($d) => $d->whereIn('dispatch_status', ['prepared', 'not_dispatched', 'dispatched', 'in_transit', 'failed_returned']));
                }
                if ($state === 'closed') {
                    $q->where('status', 'closed');
                }
                if ($state === 'failed_returned') {
                    $q->whereHas('dispatches', fn ($d) => $d->where('dispatch_status', 'failed_returned'));
                }
            })
            ->when($filters['service_id'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('service_id', $v)->orWhereHas('requestServices', fn ($s) => $s->where('service_id', $v))))
            ->when($filters['date_from'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($filters['date_to'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->latest()->paginate(20)->withQueryString();
    }

    public function load(CustomerRequest $request): CustomerRequest
    {
        return $request->load([
            'service',
            'requestServices.service',
            'requestServices.decidedBy:id,name',
            'requestServices.addedBy:id,name',
            'requestServices.workScopes.updatedBy:id,name',
            'requestServices.workScopes.history' => fn ($q) => $q->with('changedBy:id,name')->latest(),
            'requestServices.service.defaultWorkScopes',
            'documents.requiredDocument',
            'finalDocuments' => fn ($q) => $q->with('uploadedBy:id,name')->withCount('deliveries')->latest(),
            'finalDocumentDeliveries' => fn ($q) => $q->with(['documents:id,original_name', 'initiatedBy:id,name'])->latest(),
            'statusHistory' => fn ($q) => $q->with('changedBy:id,name')->latest(),
            'dispatches' => fn ($q) => $q->with(['performedBy:id,name', 'updatedBy:id,name', 'proofs', 'history.changedBy:id,name'])->latest('dispatch_date'),
            'processing.fileInCharge:id,name',
            'assignedUser:id,name,role,is_active',
            'assignedBy:id,name',
            'assignmentHistory' => fn ($q) => $q->with(['previousAssignee:id,name', 'assignee:id,name', 'assignedBy:id,name'])->latest('assigned_at'),
            'contactChangeHistory' => fn ($q) => $q->with('changedBy:id,name')->latest('changed_at'),
            'processingHistory' => fn ($q) => $q->with('changedBy:id,name')->latest(),
            'caseActionHistory' => fn ($q) => $q->with('performedBy:id,name')->latest(),
            'revenueEntries' => fn ($q) => $q->with(['documents', 'history.changedBy:id,name'])->oldest(),
            'revenueEntryHistory' => fn ($q) => $q->with('changedBy:id,name')->latest(),
        ]);
    }
}
