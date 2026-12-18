<?php

namespace Tests\Feature\Admin;

use App\Models\CustomerRequest;
use App\Models\Service;
use App\Models\User;
use App\Models\WorkScopeItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaidAddOnWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_base_scope_and_unpriced_add_on_are_preserved_on_approval(): void
    {
        $admin = User::factory()->create();
        $included = $this->scope('Initial Review');
        $addOnWork = $this->scope('Title Verification');
        $base = $this->service('Sale Deed', 1999, [$included]);
        $addOn = $this->service('Title Verification', 2499, [$addOnWork]);
        $base->availableAddOns()->attach($addOn);
        [$request, $baseRow] = $this->requestWithBase($base);

        $this->approve($admin, $request, $baseRow);
        $this->actingAs($admin)->post(route('admin.requests.services.add', $request), [
            'service_id' => $addOn->id,
            'internal_note' => 'Request-specific title review',
        ])->assertSessionHasNoErrors();
        $addOnRow = $request->requestServices()->where('service_id', $addOn->id)->sole();
        $this->approve($admin, $request, $addOnRow);

        $this->assertSame('1999.00', $baseRow->fresh()->professional_fee);
        $this->assertSame('0.00', $addOnRow->fresh()->professional_fee);
        $this->assertSame([$included->id], $baseRow->workScopes()->pluck('work_scope_item_id')->all());
        $this->assertSame([$addOnWork->id], $addOnRow->workScopes()->pluck('work_scope_item_id')->all());
        $this->actingAs($admin)->patch(route('admin.requests.approve', $request), ['payment_required' => true])->assertSessionHasNoErrors();
        $this->assertNull($request->fresh()->billing);
        $this->delete(route('admin.requests.services.remove', [$request, $addOnRow]))->assertSessionHasErrors('case');
        $this->assertSame(2, $request->requestServices()->count());
    }

    public function test_additional_services_can_be_removed_before_approval(): void
    {
        $admin = User::factory()->create();
        $base = $this->service('Base Service', 1000, [$this->scope('Base Work')]);
        $first = $this->service('GARVI Work', 500);
        $second = $this->service('Registration Preparation', 700);
        $base->availableAddOns()->attach([$first->id, $second->id]);
        [$request, $baseRow] = $this->requestWithBase($base);
        $this->approve($admin, $request, $baseRow);

        foreach ([$first, $second] as $service) {
            $this->actingAs($admin)->post(route('admin.requests.services.add', $request), ['service_id' => $service->id])->assertSessionHasNoErrors();
            $this->approve($admin, $request, $request->requestServices()->where('service_id', $service->id)->sole());
        }

        $this->actingAs($admin)->post(route('admin.requests.services.add', $request), ['service_id' => $first->id])
            ->assertSessionHasErrors('service_id');

        $firstRow = $request->requestServices()->where('service_id', $first->id)->sole();
        $this->actingAs($admin)->delete(route('admin.requests.services.remove', [$request, $firstRow]))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('request_services', ['id' => $firstRow->id]);

        $this->actingAs($admin)->patch(route('admin.requests.approve', $request), ['payment_required' => true])->assertSessionHasNoErrors();
        $this->assertSame(2, $request->requestServices()->count());
        $this->assertNull($request->fresh()->billing);
    }

    public function test_operational_add_on_adds_only_unique_checklist_work_and_percentage_remains_correct(): void
    {
        $admin = User::factory()->create();
        $shared = $this->scope('Initial Review');
        $unique = $this->scope('Final Title Report');
        $base = $this->service('Sale Deed', 1999, [$shared]);
        $addOn = $this->service('Title Report', 2499, [$shared, $unique]);
        $base->availableAddOns()->attach($addOn);
        [$request, $baseRow] = $this->requestWithBase($base);
        $this->actingAs($admin)->post(route('admin.requests.services.add', $request), ['service_id' => $addOn->id])->assertSessionHasNoErrors();
        $addOnRow = $request->requestServices()->where('service_id', $addOn->id)->sole();
        $this->approve($admin, $request, $addOnRow);
        $this->approve($admin, $request, $baseRow);

        $this->assertSame([$shared->id], $baseRow->workScopes()->pluck('work_scope_item_id')->all());
        $this->assertSame([$unique->id], $addOnRow->workScopes()->pluck('work_scope_item_id')->all());
        $this->assertDatabaseCount('request_service_work_scopes', 2);

        $baseRow->workScopes()->first()->update(['status' => 'completed']);
        $this->actingAs($admin)->get(route('admin.requests.show', $request))
            ->assertOk()
            ->assertSee('50%')
            ->assertSee('Title Report')
            ->assertSee('Included Work Scope')
            ->assertSee('Additional Services')
            ->assertDontSee('Additional Charge');
    }

    public function test_multi_service_request_with_add_on_can_proceed_without_payment(): void
    {
        $admin = User::factory()->create();
        $first = $this->service('Sale Deed', 1999, [$this->scope('Draft')]);
        $second = $this->service('Legal Consulting', 1499, [$this->scope('Guidance')]);
        $addOn = $this->service('Token Booking', 399);
        $first->availableAddOns()->attach($addOn);
        [$request, $firstRow] = $this->requestWithBase($first);
        $secondRow = $request->requestServices()->create($this->serviceSnapshot($second));
        $this->approve($admin, $request, $firstRow);
        $this->approve($admin, $request, $secondRow);
        $this->actingAs($admin)->post(route('admin.requests.services.add', $request), ['service_id' => $addOn->id])->assertSessionHasNoErrors();
        $this->approve($admin, $request, $request->requestServices()->where('service_id', $addOn->id)->sole());

        $this->actingAs($admin)->patch(route('admin.requests.approve', $request), ['payment_required' => false])->assertSessionHasNoErrors();
        $this->assertSame(3, $request->requestServices()->where('status', 'approved')->count());
        $this->assertSame('not_required', $request->fresh()->paymentState());
    }

    public function test_paid_or_closed_historical_request_cannot_gain_or_remove_add_ons(): void
    {
        $admin = User::factory()->create();
        $base = $this->service('Historical Base', 1000);
        $addOn = $this->service('Historical Add-on', 500);
        [$request] = $this->requestWithBase($base, ['status' => 'closed', 'payment_status' => 'received', 'closed_at' => now()]);
        $existing = $request->requestServices()->create([...$this->serviceSnapshot($addOn), 'is_admin_added' => true, 'added_by' => $admin->id, 'status' => 'approved']);

        $this->actingAs($admin)->post(route('admin.requests.services.add', $request), ['service_id' => $addOn->id])->assertSessionHasErrors('case');
        $this->actingAs($admin)->delete(route('admin.requests.services.remove', [$request, $existing]))->assertSessionHasErrors('case');
        $this->assertDatabaseHas('request_services', ['id' => $existing->id]);
    }

    private function approve(User $admin, CustomerRequest $request, $row): void
    {
        $this->actingAs($admin)->patch(route('admin.requests.services.decision', [$request, $row]), ['decision' => 'approved'])->assertSessionHasNoErrors();
    }

    private function scope(string $name): WorkScopeItem
    {
        $key = str($name)->slug().'-'.fake()->unique()->numerify('######');

        return WorkScopeItem::query()->create(['name_en' => $name, 'name_gu' => $name, 'normalized_name' => $key, 'is_active' => true]);
    }

    private function service(string $name, float $fee, array $scopes = []): Service
    {
        $suffix = fake()->unique()->numerify('######');
        $service = Service::query()->create(['name_en' => $name, 'name_gu' => $name, 'slug' => str($name)->slug().'-'.$suffix, 'service_fee' => $fee, 'gst_rate' => 18, 'estimated_days' => 4, 'is_active' => true]);
        foreach ($scopes as $order => $scope) {
            $service->defaultWorkScopes()->attach($scope->id, ['is_default' => true, 'display_order' => $order + 1]);
        }

        return $service;
    }

    private function requestWithBase(Service $service, array $attributes = []): array
    {
        $request = CustomerRequest::query()->create(['reference_no' => 'SC/2026/'.fake()->unique()->numerify('######'), 'case_planning_version' => CustomerRequest::CURRENT_CASE_PLANNING_VERSION, 'service_id' => $service->id, 'name' => 'Add-on Customer', 'mobile' => '9999999999', 'status' => 'received', 'payment_status' => 'not_required', ...$attributes]);
        $row = $request->requestServices()->create($this->serviceSnapshot($service));

        return [$request, $row];
    }

    private function serviceSnapshot(Service $service): array
    {
        return ['service_id' => $service->id, 'service_name_en_snapshot' => $service->name_en, 'service_name_gu_snapshot' => $service->name_gu, 'professional_fee' => $service->service_fee, 'original_professional_fee' => $service->service_fee, 'gst_rate' => $service->gst_rate, 'estimated_days' => $service->estimated_days, 'status' => 'received'];
    }
}
