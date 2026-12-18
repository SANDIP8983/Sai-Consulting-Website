<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AddRequestServiceRequest;
use App\Http\Requests\Admin\CompletePlannedRequestRequest;
use App\Http\Requests\Admin\DecideRequestServiceRequest;
use App\Http\Requests\Admin\FilterCustomerRequestsRequest;
use App\Http\Requests\Admin\SaveCasePlanningRequest;
use App\Http\Requests\Admin\StoreOfflineCustomerRequestRequest;
use App\Http\Requests\Admin\StoreRequestRemarkRequest;
use App\Http\Requests\Admin\TransitionCustomerRequestRequest;
use App\Http\Requests\Admin\UpdateCustomerContactRequest;
use App\Http\Requests\Admin\UpdateRequestEstimateRequest;
use App\Http\Requests\Admin\UpdateWorkScopeStatusRequest;
use App\Models\CustomerRequest;
use App\Models\RequestService;
use App\Models\RequestServiceWorkScope;
use App\Models\Service;
use App\Models\User;
use App\Models\WorkScopeItem;
use App\Services\AdminRequestManagementService;
use App\Services\AdminRequestPresentationService;
use App\Services\CasePlanningService;
use App\Services\CustomerContactService;
use App\Services\DispatchManagementService;
use App\Services\FileDocumentProcessingService;
use App\Services\ProcessingChecklistService;
use App\Services\RequestWorkflowService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CustomerRequestController extends Controller
{
    public function __construct(
        private readonly AdminRequestManagementService $management,
        private readonly RequestWorkflowService $workflow,
        private readonly CasePlanningService $casePlanning,
        private readonly ProcessingChecklistService $checklist,
        private readonly AdminRequestPresentationService $presentation,
    ) {}

    public function index(FilterCustomerRequestsRequest $request): View
    {
        return view('admin.requests.index', ['requests' => $this->management->paginate($request->validated()), 'services' => Service::query()->orderBy('name_en')->get(['id', 'name_en']), 'statuses' => RequestWorkflowService::STATUSES]);
    }

    public function create(): View
    {
        return view('admin.requests.create', [
            'services' => Service::query()->where('is_active', true)->where('available_offline', true)->with('activeRequiredDocuments')->orderBy('sort_order')->orderBy('name_en')->get(),
        ]);
    }

    public function store(StoreOfflineCustomerRequestRequest $request): RedirectResponse
    {
        $customerRequest = $this->workflow->submitOffline(
            $request->safe()->except('documents'),
            $request->file('documents', []),
            $request->user(),
        );

        return to_route('admin.requests.show', $customerRequest)
            ->with('success', "Offline request {$customerRequest->reference_no} created successfully.");
    }

    public function show(CustomerRequest $customerRequest): View
    {
        $transitions = $customerRequest->usesChecklistWorkflow() ? [] : array_values(array_filter(
            $this->workflow->transitions($customerRequest),
            fn (string $status): bool => ! in_array($status, ['dispatched', 'delivered', 'closed'], true)
                && (! $customerRequest->processing || ! in_array($status, ['draft_in_progress', 'ready_for_verification', 'customer_approved', 'ready_for_registration', 'completed'], true)),
        ));

        $customerRequest = $this->management->load($customerRequest);

        return view('admin.requests.show', [
            'customerRequest' => $customerRequest,
            'transitions' => $transitions,
            'processingTransitions' => $customerRequest->processing ? app(FileDocumentProcessingService::class)->transitions($customerRequest->processing) : [],
            'fileInChargeUsers' => User::query()->where('is_active', true)->whereIn('role', ['admin', 'staff'])->orderBy('name')->get(['id', 'name']),
            'assignableUsers' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'role', 'is_active'])->filter(fn (User $user): bool => $user->hasPermission('processing.manage')),
            'workScopeItems' => WorkScopeItem::query()->operational()->where('is_active', true)->orderBy('display_order')->orderBy('name_en')->get(),
            'availableServices' => Service::query()->whereIn('id', function ($query) use ($customerRequest): void {
                $query->select('service_add_ons.add_on_service_id')->from('service_add_ons')->join('request_services', 'request_services.service_id', '=', 'service_add_ons.service_id')->where('request_services.request_id', $customerRequest->id)->where('request_services.is_admin_added', false)->where('service_add_ons.is_active', true);
            })->where('is_active', true)->whereNotIn('id', $customerRequest->requestServices->pluck('service_id'))->orderBy('name_en')->get(['id', 'name_en', 'name_gu', 'estimated_days']),
            'processingEligibility' => $this->checklist->eligibility($customerRequest),
            'dispatchEligibility' => app(DispatchManagementService::class)->eligibility($customerRequest),
            'closeEligibility' => app(DispatchManagementService::class)->closeEligibility($customerRequest),
            ...$this->presentation->detail($customerRequest, $transitions),
        ]);
    }

    public function transition(TransitionCustomerRequestRequest $request, CustomerRequest $customerRequest): RedirectResponse
    {
        $this->workflow->transition($customerRequest, $request->validated(), $request->user());

        return back()->with('success', 'Request status updated successfully.');
    }

    public function decideService(DecideRequestServiceRequest $request, CustomerRequest $customerRequest, RequestService $requestService): RedirectResponse
    {
        $this->workflow->decideService($customerRequest, $requestService, $request->validated(), $request->user());

        return back()->with('success', 'Service decision saved.');
    }

    public function saveCasePlanning(SaveCasePlanningRequest $request, CustomerRequest $customerRequest): RedirectResponse
    {
        $this->casePlanning->save($customerRequest, $request->validated('services'), $request->user());

        return back()->with('success', 'Case planning decisions and work scope saved.');
    }

    public function addService(AddRequestServiceRequest $request, CustomerRequest $customerRequest): RedirectResponse
    {
        $this->casePlanning->addService($customerRequest, (int) $request->validated('service_id'), $request->validated('internal_note'), $request->user());

        return back()->with('success', 'Additional service added without changing the request reference number.');
    }

    public function removeService(CustomerRequest $customerRequest, RequestService $requestService): RedirectResponse
    {
        $this->casePlanning->removeService($customerRequest, $requestService);

        return back()->with('success', 'Additional service removed.');
    }

    public function rejectCase(CustomerRequest $customerRequest): RedirectResponse
    {
        $this->casePlanning->rejectCase($customerRequest, request()->user());

        return back()->with('success', 'Case rejected. No file number was generated.');
    }

    public function completePlanned(CompletePlannedRequestRequest $request, CustomerRequest $customerRequest): RedirectResponse
    {
        if ($customerRequest->usesChecklistWorkflow()) {
            return back()->withErrors(['case' => 'Use Complete Case in Processing & Work Checklist.']);
        }
        $this->casePlanning->complete($customerRequest, $request->validated('remarks'), $request->user());

        return back()->with('success', 'Case marked completed. Only dispatch and delivery controls remain available.');
    }

    public function updateWorkScope(UpdateWorkScopeStatusRequest $request, CustomerRequest $customerRequest, RequestServiceWorkScope $workScope): RedirectResponse
    {
        if ($customerRequest->usesChecklistWorkflow()) {
            $this->checklist->update($customerRequest, $workScope, $request->validated(), $request->user());
        } else {
            $this->casePlanning->updateScope($customerRequest, $workScope, $request->validated());
        }

        return back()->with('success', 'Work-scope progress updated.');
    }

    public function updateContact(UpdateCustomerContactRequest $request, CustomerRequest $customerRequest, CustomerContactService $contacts): RedirectResponse
    {
        $contacts->update($customerRequest, $request->validated(), $request->user());

        return back()->with('success', 'Customer contact information updated successfully.');
    }

    public function approve(Request $request, CustomerRequest $customerRequest): RedirectResponse
    {
        $request->validate(['payment_required' => ['required', 'boolean']]);
        $this->workflow->approve($customerRequest, $request->boolean('payment_required'), $request->user());

        return back()->with('success', 'Request approved.');
    }

    public function estimate(UpdateRequestEstimateRequest $request, CustomerRequest $customerRequest): RedirectResponse
    {
        $this->workflow->updateEstimate($customerRequest, $request->validated('estimated_completion_date'));

        return back()->with('success', 'Estimated completion date updated.');
    }

    public function remark(StoreRequestRemarkRequest $request, CustomerRequest $customerRequest): RedirectResponse
    {
        $this->workflow->addRemark($customerRequest, $request->validated('remarks'), $request->boolean('is_visible_to_customer'), $request->user());

        return back()->with('success', 'Remark added successfully.');
    }

    public function confirmPayment(Request $request, CustomerRequest $customerRequest): RedirectResponse
    {
        $this->workflow->confirmPayment($customerRequest, $request->user());

        return back()->with('success', 'Payment received.');
    }
}
