<p class="mb-3">Payment status @include('admin.requests.partials.payment-badge', ['status' => $paymentState])</p>
@can('requests.approve')
    @if($customerRequest->canPlan())
        @unless($customerRequest->usesChecklistWorkflow())
            @foreach($customerRequest->requestServices as $item)
                <form method="POST" action="{{ route('admin.requests.services.decision', [$customerRequest, $item]) }}" class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    @csrf @method('PATCH')
                    <strong>{{ $item->service_name_en_snapshot ?: $item->service?->name_en }}</strong>
                    <input name="decision_notes" class="form-control form-control-sm" placeholder="Decision note" value="{{ $item->decision_notes }}">
                    <button name="decision" value="approved" class="btn btn-sm btn-success">Accept Service</button>
                    <button name="decision" value="rejected" class="btn btn-sm btn-outline-danger">Reject Service</button>
                </form>
            @endforeach
        @endunless
        @if($stickyActions['approve'])
            <form method="POST" action="{{ route('admin.requests.approve', $customerRequest) }}">
                @csrf @method('PATCH')
                <fieldset class="mb-3">
                    <legend class="h6">Payment Required</legend>
                    @foreach([1 => 'Yes', 0 => 'No'] as $value => $label)
                        <label class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="payment_required" value="{{ $value }}" required @checked((string)old('payment_required') === (string)$value)>
                            {{ $label }}
                        </label>
                    @endforeach
                    <div class="form-text">If you choose Yes, processing waits until an admin confirms payment.</div>
                    @error('payment_required')<div class="text-danger">{{ $message }}</div>@enderror
                </fieldset>
                <button class="btn btn-primary">Approve Request</button>
            </form>
        @else
            <p class="text-muted">Decide every selected service and accept at least one before approval.</p>
        @endif
    @endif
@endcan
@can('payments.manage')
    @if($stickyActions['mark_paid'])
        <form method="POST" action="{{ route('admin.requests.payment-received', $customerRequest) }}">
            @csrf @method('PATCH')
            <button class="btn btn-success">Mark Payment Received</button>
        </form>
    @endif
@endcan
