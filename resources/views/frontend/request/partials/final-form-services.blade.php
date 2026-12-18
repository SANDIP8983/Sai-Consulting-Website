<section class="request-panel premium-card p-4 d-none" data-step="2">
    <h2>Select One or Multiple Services</h2>
    <div class="row g-3">
        @foreach($services as $service)
            <div class="col-md-6 col-xl-4">
                <label class="service-choice-card h-100">
                    <input type="checkbox" name="service_ids[]" value="{{ $service->id }}" class="service-choice-input" @checked(in_array((int) $service->id, $selectedIds ?? [], true))>
                    <strong>{{ $service->name_gu }}</strong><small>{{ $service->name_en }}</small>
                    <dl>
                        <div><dt>Estimated Days</dt><dd>{{ $service->estimated_days ?: 'After review' }}</dd></div>
                        <div><dt>Required Documents</dt><dd>{{ $service->activeRequiredDocuments->count() }}</dd></div>
                    </dl>
                </label>
            </div>
        @endforeach
    </div>
    <p class="small text-muted mt-2 mb-0">દર્શાવેલ સમય જરૂરી માહિતી અને દસ્તાવેજો ઉપલબ્ધ થયા પછીનો અંદાજિત કાર્ય સમય છે. કેસની પરિસ્થિતિ મુજબ સમયમાં ફેરફાર થઈ શકે છે.</p>
</section>
