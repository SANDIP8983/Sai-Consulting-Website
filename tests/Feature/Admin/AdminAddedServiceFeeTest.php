<?php

namespace Tests\Feature\Admin;

use App\Models\CustomerRequest;
use App\Models\Service;
use App\Models\User;
use App\Models\WorkScopeItem;
use Database\Seeders\WorkScopeItemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAddedServiceFeeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkScopeItemSeeder::class);
    }

    public static function additions(): array
    {
        return [
            'no pricing' => [[]],
            'obsolete fee override' => [['professional_fee' => 1234]],
            'obsolete tax override' => [['gst_rate' => 10, 'government_charges' => 1000]],
            'obsolete discount' => [['discount_value' => 100]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('additions')]
    public function test_configured_add_on_never_copies_or_accepts_pricing(array $obsolete): void
    {
        [$request, $primary] = $this->requestCase();
        $admin = User::factory()->create();
        $service = $this->service('Title review', 2000);
        $this->actingAs($admin)->post(route('admin.requests.services.add', $request), [
            'service_id' => $service->id, 'internal_note' => 'Internal only', ...$obsolete,
        ])->assertSessionHasNoErrors();
        $added = $request->requestServices()->where('is_admin_added', true)->sole();
        $this->assertSame($service->id, $added->service_id);
        $this->assertSame($admin->id, $added->added_by);
        $this->assertSame('0.00', $added->professional_fee);
        $this->assertNull($added->original_professional_fee);
        $this->assertSame('0.00', $added->gst_rate);
        $this->assertSame('0.00', $added->government_charges);
        $this->assertNull($added->government_charges_snapshot);
        $this->assertSame('2000.00', $service->fresh()->service_fee);
        $this->assertSame($request->reference_no, $request->fresh()->reference_no);
        $this->assertSame(['service_id' => $service->id], $added->approvalHistory()->sole()->pricing_snapshot);
        $this->decideServices($admin, $request, $primary, $added);
        $this->patch(route('admin.requests.approve', $request), ['payment_required' => false])->assertSessionHasNoErrors();
        $this->assertSame('awaiting_staff_assignment', $request->fresh()->status);
        $this->assertNull($request->fresh()->billing);
        $this->post(route('request.track.lookup'), ['reference_no' => $request->reference_no, 'mobile' => $request->mobile])
            ->assertOk()->assertSee('Title review')->assertDontSee('Internal only')->assertDontSee('2,000.00')
            ->assertDontSee('Professional Fee')->assertDontSee('3,500.00');
    }

    public function test_unmapped_service_cannot_be_added_even_with_an_amount(): void
    {
        [$case, $primary] = $this->requestCase();
        $extra = $this->service('Unmapped', 500);
        $primary->service->availableAddOns()->detach($extra->id);
        $this->actingAs(User::factory()->create())->post(route('admin.requests.services.add', $case),
            ['service_id' => $extra->id, 'professional_fee' => 500])->assertSessionHasErrors('service_id');
        $this->assertSame(1, $case->requestServices()->count());
    }

    public function test_staff_cannot_add_services_or_change_prior_financial_snapshots(): void
    {
        [$case, $primary] = $this->requestCase();
        $staff = User::factory()->create(['role' => 'staff']);
        $case->update(['assigned_user_id' => $staff->id]);
        $extra = $this->service('Other', 100);
        $this->actingAs($staff)->post(route('admin.requests.services.add', $case), ['service_id' => $extra->id])->assertForbidden();
        $this->assertSame('3500.00', $primary->fresh()->professional_fee);
        $this->assertSame(1, $case->requestServices()->count());
    }

    public function test_duplicate_inactive_and_cross_request_edits_are_rejected_but_unapproved_add_on_can_be_removed(): void
    {
        [$request] = $this->requestCase();
        [$otherRequest] = $this->requestCase('SC/2026/810002', 'Other Primary Service');
        $admin = User::factory()->create();
        $service = $this->service('Unique Added', 1000);
        $inactive = $this->service('Inactive Added', 1000, false);
        $payload = ['service_id' => $service->id, 'professional_fee' => 1000];
        $this->actingAs($admin)->post(route('admin.requests.services.add', $request), $payload)->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.requests.services.add', $request), $payload)->assertSessionHasErrors('service_id');
        $this->actingAs($admin)->post(route('admin.requests.services.add', $request), ['service_id' => $inactive->id, 'professional_fee' => 1000])->assertSessionHasErrors('service_id');
        $added = $request->requestServices()->where('service_id', $service->id)->sole();
        $this->delete(route('admin.requests.services.remove', [$otherRequest, $added]))->assertNotFound();
        $added->update(['status' => 'approved']);
        $this->actingAs($admin)->delete(route('admin.requests.services.remove', [$request, $added]))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('request_services', ['id' => $added->id]);
    }

    public function test_base_service_is_not_removable_through_the_add_on_action(): void
    {
        [$case, $primary] = $this->requestCase();
        $this->actingAs(User::factory()->create())->delete(route('admin.requests.services.remove', [$case, $primary]))->assertSessionHasErrors('service');
        $this->assertSame($primary->id, $case->requestServices()->sole()->id);
    }

    private function requestCase(string $reference = 'SC/2026/810001', string $primaryName = 'Primary Service'): array
    {
        $service = $this->service($primaryName, 3500);
        $request = CustomerRequest::query()->create(['reference_no' => $reference, 'service_id' => $service->id, 'name' => 'Fee Customer', 'mobile' => '9999999999', 'request_origin' => 'online', 'status' => 'under_review', 'payment_status' => 'not_required', 'amount_due' => 0, 'last_status_changed_at' => now()]);
        $row = $request->requestServices()->create(['service_id' => $service->id, 'service_name_en_snapshot' => $service->name_en, 'service_name_gu_snapshot' => $service->name_gu, 'professional_fee' => 3500, 'original_professional_fee' => 3500, 'gst_rate' => 18, 'status' => 'under_review']);

        return [$request, $row];
    }

    private function decideServices(User $admin, CustomerRequest $request, $primary, $added): void
    {
        $primaryScope = WorkScopeItem::query()->where('name_en', 'Drafting')->sole();
        $addedScope = WorkScopeItem::query()->where('name_en', 'Document Review')->sole();
        $this->actingAs($admin)->patch(route('admin.requests.case-planning.save', $request), ['services' => [
            $primary->id => ['decision' => 'approved', 'work_scope_ids' => [$primaryScope->id]],
            $added->id => ['decision' => 'approved', 'work_scope_ids' => [$addedScope->id]],
        ]])->assertSessionHasNoErrors();
    }

    private function service(string $name, float $fee, bool $active = true): Service
    {
        $service = Service::query()->create(['name_en' => $name, 'name_gu' => $name, 'slug' => str($name)->slug().'-'.fake()->unique()->numberBetween(1, 99999), 'service_fee' => $fee, 'gst_rate' => 18, 'estimated_days' => 5, 'is_active' => $active, 'available_online' => true, 'available_offline' => true]);
        Service::query()->whereKeyNot($service->id)->get()->each(fn (Service $base) => $base->availableAddOns()->syncWithoutDetaching($service->id));

        return $service;
    }
}
