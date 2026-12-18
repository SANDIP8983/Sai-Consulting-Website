@php($caseLocked = !$customerRequest->canPlan())
<div class="card border-0 shadow-sm mb-4"><div class="card-header bg-white"><h2 class="h5 mb-0">Case Planning & Approval</h2></div><div class="card-body">
<div class="row g-3 mb-4">@foreach([['Reference Number',$customerRequest->reference_no],['Customer',$customerRequest->name],['Mobile',$customerRequest->mobile],['Request Source',$customerRequest->isOffline()?'Offline':'Online'],['Selected Services',$customerRequest->requestServices->count()],['Current Status',str($customerRequest->status)->headline()],['Payment Status',str($paymentState)->replace('_',' ')->headline()],['File Number',$customerRequest->file_number ?: 'Not assigned']] as [$label,$value])<div class="col-6 col-lg-3"><small class="text-muted d-block">{{ $label }}</small><strong>{{ $value }}</strong></div>@endforeach</div>
@if($caseLocked)<p class="text-muted mb-0">Service decisions are closed for this request.</p>@else
<form method="POST" action="{{ route('admin.requests.case-planning.save',$customerRequest) }}">@csrf @method('PATCH')<div class="accordion" id="case-services">
@foreach($customerRequest->requestServices as $selectedService)
@php($savedScopes=$selectedService->workScopes)
@php($suggested=$savedScopes->isNotEmpty() ? $savedScopes->whereNotNull('work_scope_item_id')->pluck('work_scope_item_id')->all() : $selectedService->service->defaultWorkScopes->pluck('id')->all())
@php($decision=old("services.{$selectedService->id}.decision",in_array($selectedService->status,['approved','rejected','under_review'],true)?$selectedService->status:'under_review'))
<div class="accordion-item"><h3 class="accordion-header"><button class="accordion-button {{ $loop->first?'':'collapsed' }}" type="button" data-bs-toggle="collapse" data-bs-target="#case-service-{{ $selectedService->id }}"><span><strong>{{ $selectedService->service_name_en_snapshot ?: $selectedService->service->name_en }}</strong> <span class="badge text-bg-{{ $selectedService->isAddOn() ? 'warning' : 'primary' }}">{{ $selectedService->isAddOn() ? 'Additional Service' : 'Base Service' }}</span><small class="d-block text-muted">{{ $selectedService->service_name_gu_snapshot ?: $selectedService->service->name_gu }}</small></span></button></h3><div id="case-service-{{ $selectedService->id }}" class="accordion-collapse collapse {{ $loop->first?'show':'' }}" data-bs-parent="#case-services"><div class="accordion-body">
<div class="row g-3"><div class="col-md-4"><label class="form-label">Decision</label><select name="services[{{ $selectedService->id }}][decision]" class="form-select" required><option value="under_review" @selected($decision==='under_review')>Keep Under Review</option><option value="approved" @selected($decision==='approved')>Accept</option><option value="rejected" @selected($decision==='rejected')>Reject</option></select></div><div class="col-md-8"><label class="form-label">Decision / Rejection Note</label><textarea name="services[{{ $selectedService->id }}][decision_notes]" class="form-control" rows="2">{{ old("services.{$selectedService->id}.decision_notes",$selectedService->decision_notes) }}</textarea><div class="form-text">Required when rejected. Internal only.</div></div></div>
<div class="mt-3"><label class="form-label">Customer-visible decision message (optional)</label><input name="services[{{ $selectedService->id }}][customer_decision_message]" value="{{ old("services.{$selectedService->id}.customer_decision_message",$selectedService->customer_decision_message) }}" class="form-control" maxlength="500"></div>
<div class="mt-4"><div class="d-flex flex-wrap align-items-center gap-2"><h4 class="h6 mb-0">Included Work Scope</h4><span class="badge text-bg-primary">Included</span></div><p class="small text-muted mt-1 mb-2">Choose the work to include in this service.</p><div class="row g-2">@foreach($workScopeItems as $scope)@php($saved=$savedScopes->firstWhere('work_scope_item_id',$scope->id))<div class="col-md-6"><div class="border rounded p-2 h-100"><label class="form-check"><input class="form-check-input" type="checkbox" name="services[{{ $selectedService->id }}][work_scope_ids][]" value="{{ $scope->id }}" @checked(in_array($scope->id,old("services.{$selectedService->id}.work_scope_ids",$suggested),true))><span class="form-check-label"><strong>{{ $scope->name_en }}</strong><small class="d-block text-muted">{{ $scope->name_gu }}</small></span></label></div></div>@endforeach</div></div>
<div class="row g-3 mt-2"><div class="col-md-6"><label class="form-label">Custom work item (optional)</label><input name="services[{{ $selectedService->id }}][custom_work_item]" value="{{ old("services.{$selectedService->id}.custom_work_item",$savedScopes->firstWhere('is_custom',true)?->name_en_snapshot) }}" class="form-control"></div><div class="col-md-6"><label class="form-label">Internal scope note</label><input name="services[{{ $selectedService->id }}][internal_note]" value="{{ old("services.{$selectedService->id}.internal_note",$savedScopes->first()?->internal_note) }}" class="form-control"></div></div>
</div></div></div>@endforeach</div><button class="btn btn-primary mt-3">Save Case Planning</button></form>
<h3 class="h5 mt-4">Additional Services · વધારાની સેવાઓ</h3>
@if($availableServices->isNotEmpty())
    <form method="POST" action="{{ route('admin.requests.services.add',$customerRequest) }}" class="row g-3 align-items-end">
        @csrf
        <div class="col-md-5">
            <label for="add-service-id" class="form-label">Service</label>
            <select id="add-service-id" name="service_id" class="form-select" required>
                <option value="">Select an additional service</option>
                @foreach($availableServices as $service)
                    <option value="{{ $service->id }}" @selected((int)old('service_id')===$service->id)>{{ $service->name_en }} / {{ $service->name_gu }}{{ $service->estimated_days ? ' · '.$service->estimated_days.' days' : '' }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-4"><label for="add-service-note" class="form-label">Internal Note (optional)</label>
            <input id="add-service-note" name="internal_note" value="{{ old('internal_note') }}" maxlength="2000" class="form-control">
        </div>
        <div class="col-md-3"><button class="btn btn-outline-primary">Add to Same Request</button></div>
    </form>
@endif
@foreach($customerRequest->requestServices->where('is_admin_added', true) as $item)
    <form method="POST" action="{{ route('admin.requests.services.remove', [$customerRequest, $item]) }}" class="mt-2">
        @csrf @method('DELETE')
        <button class="btn btn-sm btn-outline-danger">Remove {{ $item->service_name_en_snapshot }}</button>
    </form>
@endforeach
<form method="POST" action="{{ route('admin.requests.case-planning.reject',$customerRequest) }}" class="mt-2">@csrf @method('PATCH')<button class="btn btn-outline-danger btn-sm">Reject Case (all services rejected)</button></form>@endif
</div></div>
