<?php

namespace App\Services;

use App\Enums\NotificationMilestone;
use App\Models\CustomerRequest;
use App\Models\RequestService;
use App\Models\Service;
use App\Models\User;
use App\Services\Notifications\CustomerNotificationService;
use App\Support\PublicDocumentPolicy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RequestWorkflowService
{
    public const STATUSES = ['received', 'under_review', 'need_documents', 'approved', 'rejected', 'payment_pending', 'payment_received', 'awaiting_staff_assignment', 'in_progress', 'draft_in_progress', 'ready_for_verification', 'customer_approved', 'ready_for_registration', 'completed', 'dispatched', 'delivered', 'closed', 'archived'];

    private const TRANSITIONS = ['received' => ['under_review'], 'under_review' => ['need_documents', 'rejected'], 'need_documents' => ['under_review'], 'approved' => ['awaiting_staff_assignment', 'in_progress', 'draft_in_progress', 'ready_for_registration', 'completed'], 'payment_pending' => [], 'payment_received' => ['awaiting_staff_assignment', 'in_progress', 'draft_in_progress', 'ready_for_registration'], 'awaiting_staff_assignment' => ['in_progress', 'draft_in_progress', 'ready_for_registration'], 'in_progress' => ['completed'], 'draft_in_progress' => ['ready_for_verification'], 'ready_for_verification' => ['customer_approved', 'ready_for_registration'], 'customer_approved' => ['ready_for_registration'], 'ready_for_registration' => ['dispatched', 'completed'], 'completed' => ['dispatched'], 'dispatched' => ['completed', 'delivered'], 'delivered' => ['closed'], 'closed' => [], 'archived' => []];

    public function __construct(
        private readonly ReferenceNumberService $referenceNumbers,
        private readonly FileNumberService $fileNumbers,
        private readonly RequestChecklistInitializer $checklistInitializer,
        private readonly RequestDecisionNormalizer $decisionNormalizer,
        private readonly CustomerNotificationService $notifications,
        private readonly AdminNewRequestNotificationService $adminNotifications,
        private readonly BusinessCalendarService $calendar,
    ) {}

    public function transitions(CustomerRequest $request): array
    {
        $transitions = self::TRANSITIONS[$request->status] ?? [];
        if ($request->paymentState() === 'pending' || ($request->status === 'approved' && ! $request->canProceed())) {
            return [];
        }
        if (! ($request->processing?->requires_dispatch ?? $request->service?->requires_dispatch ?? true)) {
            $transitions = array_values(array_diff($transitions, ['dispatched']));
        }

        return $transitions;
    }

    /** @param array<string,mixed> $attributes @param array<int,UploadedFile> $files */
    public function submit(array $attributes, array $files): CustomerRequest
    {
        return $this->createRequest($attributes, $files, 'online', 'customer', null);
    }

    /** @param array<string,mixed> $attributes @param array<int,UploadedFile> $files */
    public function submitOffline(array $attributes, array $files, User $user): CustomerRequest
    {
        return $this->createRequest($attributes, $files, 'offline', 'admin', $user);
    }

    /** @param array<string,mixed> $attributes @param array<int,UploadedFile> $files */
    private function createRequest(array $attributes, array $files, string $origin, string $documentSource, ?User $user): CustomerRequest
    {
        return Cache::lock('requests:reference-number', 10)->block(5, function () use ($attributes, $files, $origin, $documentSource, $user): CustomerRequest {
            $storedPaths = [];

            try {
                return DB::transaction(function () use ($attributes, $files, $origin, $documentSource, $user, &$storedPaths): CustomerRequest {
                    $serviceIds = array_values(array_unique(array_map('intval', $attributes['service_ids'] ?? [$attributes['service_id']])));
                    $services = Service::query()->with(['activeRequiredDocuments'])->whereIn('id', $serviceIds)->get()->keyBy('id');
                    $availabilityColumn = $origin === 'offline' ? 'available_offline' : 'available_online';
                    if ($services->count() !== count($serviceIds) || collect($serviceIds)->contains(fn ($id) => ! $services[$id]->is_active || ! $services[$id]->{$availabilityColumn} || ($origin !== 'offline' && ! $services[$id]->show_on_public_website))) {
                        throw ValidationException::withMessages(['service_ids' => 'One or more selected services are not available for this request channel.']);
                    }
                    $orderedServices = collect($serviceIds)->map(fn ($id) => $services[$id]);
                    $service = $orderedServices->first();
                    $estimatedDays = $orderedServices->max('estimated_days');
                    $fingerprint = $origin === 'online' ? hash('sha256', implode('|', [strtolower(trim((string) ($attributes['name'] ?? ''))), $attributes['mobile'] ?? '', implode(',', $serviceIds), now()->format('Y-m-d-H-i')])) : null;
                    if ($fingerprint && CustomerRequest::query()->where('submission_fingerprint', $fingerprint)->exists()) {
                        throw ValidationException::withMessages(['request' => 'This request was already submitted. Please use the reference number from the success page.']);
                    }
                    $request = CustomerRequest::query()->create([
                        ...Arr::only($attributes, ['service_id', 'name', 'mobile', 'whatsapp', 'email', 'address', 'property_village', 'property_taluka', 'property_district', 'property_address_remarks', 'survey_numbers', 'khata_number', 'tp_number', 'final_plot_number', 'revenue_village', 'details']),
                        'service_id' => $service->id,
                        'reference_no' => $this->referenceNumbers->generate(),
                        'submission_fingerprint' => $fingerprint,
                        'address' => $attributes['address'] ?? null,
                        'request_origin' => $origin,
                        'case_planning_version' => CustomerRequest::CURRENT_CASE_PLANNING_VERSION,
                        'status' => 'received',
                        'estimated_completion_date' => $estimatedDays ? $this->calendar->addWorkingDays(now(BusinessCalendarService::TIMEZONE), $estimatedDays)->toDateString() : null,
                        'last_status_changed_at' => now(),
                    ]);

                    foreach ($orderedServices as $selectedService) {
                        $request->requestServices()->create([
                            'service_id' => $selectedService->id,
                            'service_name_en_snapshot' => $selectedService->name_en,
                            'service_name_gu_snapshot' => $selectedService->name_gu,
                            'estimated_days' => $selectedService->estimated_days,
                            'required_documents_snapshot' => $selectedService->activeRequiredDocuments->map->only(['id', 'name_en', 'name_gu', 'requirement_type', 'is_mandatory', 'sort_order'])->values()->all(),
                            'status' => 'received',
                        ]);
                    }

                    $this->history($request, null, 'received', 'Your request has been received.', true, $user?->id);
                    $this->notifications->afterCommit($request, NotificationMilestone::RequestReceived, 'request', $request->id);

                    $uploadedHashes = [];
                    $publicRestrictions = $origin === 'online'
                        ? PublicDocumentPolicy::restrictionsForServices($orderedServices)
                        : null;
                    $applicableDocuments = $origin === 'online'
                        ? $orderedServices->flatMap->activeRequiredDocuments->keyBy(fn ($document) => (string) $document->id)
                        : collect();
                    foreach ($files as $documentId => $file) {
                        $requiredDocument = $origin === 'online' ? $applicableDocuments->get((string) $documentId) : null;
                        if ($origin === 'online' && ! $requiredDocument) {
                            throw ValidationException::withMessages(['document_uploads' => 'One or more selected document types are invalid.']);
                        }
                        $hash = hash_file('sha256', $file->getRealPath());
                        if (in_array($hash, $uploadedHashes, true)) {
                            throw ValidationException::withMessages(['document_uploads' => 'The same document cannot be uploaded more than once.']);
                        }
                        $uploadedHashes[] = $hash;
                        if ($publicRestrictions) {
                            PublicDocumentPolicy::assertAcceptable($file, $publicRestrictions);
                            $storedName = Str::uuid().'.'.PublicDocumentPolicy::storageExtension($file);
                            $path = $file->storeAs("customer-requests/{$request->id}", $storedName, 'local');
                        } else {
                            $path = $file->store("customer-requests/{$request->id}", 'local');
                        }

                        if ($path === false) {
                            throw new \RuntimeException('A document could not be stored.');
                        }

                        $storedPaths[] = $path;
                        $request->documents()->create([
                            'service_required_document_id' => $requiredDocument?->id,
                            'file_name' => $publicRestrictions
                                ? PublicDocumentPolicy::safeDisplayName($file)
                                : $file->getClientOriginalName(),
                            'file_path' => $path,
                            'file_type' => $file->getMimeType(),
                            'file_size' => $file->getSize(),
                            'source' => $documentSource,
                        ]);
                    }

                    if ($origin === 'online') {
                        $this->adminNotifications->afterCommit($request);
                    }

                    return $request->load(['service', 'requestServices.service']);
                });
            } catch (\Throwable $exception) {
                Storage::disk('local')->delete($storedPaths);

                throw $exception;
            }
        });
    }

    /** @param array<string,mixed> $attributes */
    public function transition(CustomerRequest $request, array $attributes, User $user): void
    {
        DB::transaction(function () use ($request, $attributes, $user): void {
            $request = CustomerRequest::query()->lockForUpdate()->findOrFail($request->id);
            $to = $attributes['status'];
            $from = $request->status;
            if (! in_array($to, $this->transitions($request), true)) {
                throw ValidationException::withMessages(['status' => 'This status transition is not allowed.']);
            }
            if ($to === 'dispatched' && ! $request->dispatches()->where('dispatch_status', 'dispatched')->exists()) {
                throw ValidationException::withMessages(['status' => 'Record dispatch details before changing this status.']);
            }
            $request->update(['status' => $to, 'last_status_changed_at' => now()]);
            $this->history($request, $from, $to, $attributes['remarks'] ?? null, (bool) ($attributes['is_visible_to_customer'] ?? false), $user->id);
        });
    }

    public function updateEstimate(CustomerRequest $request, ?string $date): void
    {
        $request->update(['estimated_completion_date' => $date]);
    }

    public function decideService(CustomerRequest $request, RequestService $requestService, array $attributes, User $user): void
    {
        if ($requestService->request_id !== $request->id) {
            abort(404);
        }
        DB::transaction(function () use ($request, $requestService, $attributes, $user): void {
            $decision = $attributes['decision'];
            $lockedRequest = CustomerRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! $lockedRequest->canPlan()) {
                throw ValidationException::withMessages(['decision' => 'Service decisions are locked after approval.']);
            }
            $lockedService = RequestService::query()->lockForUpdate()->findOrFail($requestService->id);
            $lockedService->update([
                'status' => $decision,
                'approved_at' => $decision === 'approved' ? now() : null,
                'rejected_at' => $decision === 'rejected' ? now() : null,
                'decision_notes' => $attributes['decision_notes'] ?? null,
                'decided_by' => $user->id,
                'decided_at' => now(),
            ]);

            if ($decision === 'approved' && $lockedRequest->usesChecklistWorkflow()) {
                $this->checklistInitializer->snapshotConfiguredDefaults($lockedService, $user);
            } elseif ($decision === 'rejected' && $lockedRequest->usesChecklistWorkflow()) {
                $lockedService->workScopes()->delete();
            }
            $lockedRequest->unsetRelation('requestServices');
            $this->decisionNormalizer->normalize($lockedRequest, $user);
        });
    }

    public function approve(CustomerRequest $request, bool $paymentRequired, User $user): void
    {
        abort_unless($user->can('requests.approve'), 403);
        DB::transaction(function () use ($request, $paymentRequired, $user): void {
            $case = CustomerRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! $case->canPlan()) {
                throw ValidationException::withMessages(['payment_required' => 'This request is not awaiting approval.']);
            }
            $services = $case->requestServices()->lockForUpdate()->get();
            $case->setRelation('requestServices', $services);
            $accepted = $services->where('status', 'approved');
            if (($accepted->isEmpty() && ! $case->hasLegacyPrimaryService()) || $services->contains(fn ($row) => ! in_array($row->status, ['approved', 'rejected'], true)
                || ($case->usesChecklistWorkflow() && ! $row->decided_at))) {
                throw ValidationException::withMessages(['services' => 'Decide every service and accept at least one before approval.']);
            }
            if ($case->usesChecklistWorkflow() && $accepted->contains(fn ($row) => ! $row->isAddOn() && ! $row->workScopes()->exists())) {
                throw ValidationException::withMessages(['services' => 'Select a work item for each accepted base service.']);
            }

            $from = $case->status;
            if (in_array($from, ['received', 'need_documents'], true)) {
                $this->history($case, $from, 'under_review', 'Request moved to final review.', true, $user->id);
                $from = 'under_review';
            }
            if ($from !== 'approved') {
                $this->history($case, $from, 'approved', 'Request approved.', true, $user->id);
            }
            $this->fileNumbers->assign($case);
            $case->update([
                'case_approved_at' => now(), 'case_approved_by' => $user->id,
                'payment_required' => $paymentRequired,
                'payment_status' => $paymentRequired ? 'pending' : 'not_required',
                'status' => $paymentRequired ? 'payment_pending' : 'awaiting_staff_assignment',
                'last_status_changed_at' => now(),
            ]);
            $this->history($case, 'approved', $case->status, $paymentRequired ? 'Payment pending.' : 'Payment not required. Awaiting staff assignment.', true, $user->id);
            $this->notifications->afterCommit($case, NotificationMilestone::Accepted, 'request', $case->id);
        });
    }

    public function addRemark(CustomerRequest $request, string $remarks, bool $visible, User $user): void
    {
        DB::transaction(fn () => $this->history($request, $request->status, $request->status, $remarks, $visible, $user->id));
    }

    public function confirmPayment(CustomerRequest $request, User $user): void
    {
        abort_unless($user->can('payments.manage'), 403);
        DB::transaction(function () use ($request, $user): void {
            $case = CustomerRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! $case->canConfirmPayment()) {
                throw ValidationException::withMessages(['payment' => 'This request has no pending payment to confirm.']);
            }
            $from = $case->status;
            // Preserve the processing stage of an existing active case.
            $legacyReview = in_array($from, ['received', 'under_review', 'need_documents'], true);
            $advance = $legacyReview || in_array($from, ['approved', 'payment_pending'], true);
            $changes = [
                'payment_required' => true, 'payment_status' => 'received',
                'payment_received_at' => now(), 'payment_received_by' => $user->id,
            ];
            if ($legacyReview) {
                if ($from !== 'under_review') {
                    $this->history($case, $from, 'under_review', 'Request moved to final review.', true, $user->id);
                }
                $this->history($case, 'under_review', 'approved', 'Request approved.', true, $user->id);
                $this->history($case, 'approved', 'payment_pending', 'Payment pending.', true, $user->id);
                $changes += ['case_approved_at' => $case->case_approved_at ?? now(), 'case_approved_by' => $case->case_approved_by ?? $user->id];
                $from = 'payment_pending';
            }
            if ($advance) {
                $changes += ['status' => 'awaiting_staff_assignment', 'last_status_changed_at' => now()];
            }
            $case->update($changes);
            $this->history($case, $from, $advance ? 'payment_received' : $from, 'Payment received.', true, $user->id);
            if ($advance) {
                $this->history($case, 'payment_received', $case->status, 'Awaiting staff assignment.', true, $user->id);
            }
            $this->notifications->afterCommit($case, NotificationMilestone::PaymentReceived, 'request', $case->id);
        });
    }

    private function history(CustomerRequest $request, ?string $from, string $to, ?string $remarks, bool $visible, ?int $userId): void
    {
        $request->statusHistory()->create(['from_status' => $from, 'to_status' => $to, 'remarks' => $remarks, 'is_visible_to_customer' => $visible, 'changed_by' => $userId]);
    }
}
