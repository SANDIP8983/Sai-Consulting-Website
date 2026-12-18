<?php

namespace Tests\Feature\Admin;

use App\Models\CustomerRequest;
use App\Models\GovernmentChargeType;
use App\Models\Service;
use App\Models\User;
use App\Models\WorkScopeItem;
use Database\Seeders\CentralRequiredDocumentsSeeder;
use Database\Seeders\GovernmentChargeTypeSeeder;
use Database\Seeders\SaleDeedServiceConfigurationSeeder;
use Database\Seeders\ServiceCommercialConfigurationSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConfigurableServiceBillingArchitectureTest extends TestCase
{
    use RefreshDatabase;

    public function test_sale_deed_replacement_is_configuration_driven_and_historical_service_remains(): void
    {
        $this->seed([ServiceSeeder::class, ServiceCommercialConfigurationSeeder::class, CentralRequiredDocumentsSeeder::class, SaleDeedServiceConfigurationSeeder::class, GovernmentChargeTypeSeeder::class]);

        $old = Service::query()->where('slug', 'sale-deed')->sole();
        $agricultural = Service::query()->where('slug', 'agricultural-land-sale-deed')->sole();
        $nonAgricultural = Service::query()->where('slug', 'non-agricultural-property-sale-deed')->sole();

        $this->assertFalse($old->is_active);
        $this->assertFalse($old->available_online);
        $this->assertTrue($agricultural->is_active);
        $this->assertTrue($nonAgricultural->is_active);
        $this->assertSame(['7-12-extract', '8-a-extract'], $agricultural->activeRequiredDocuments()->where('requirement_type', 'any_one_required')->with('commonDocument')->get()->pluck('commonDocument.code')->sort()->values()->all());
        $this->assertSame(['assessment-register-village-form-2', 'property-card'], $nonAgricultural->activeRequiredDocuments()->where('requirement_type', 'any_one_required')->with('commonDocument')->get()->pluck('commonDocument.code')->sort()->values()->all());

        $historical = CustomerRequest::query()->create(['reference_no' => 'SC/2026/900001', 'service_id' => $old->id, 'name' => 'Historical', 'mobile' => '9999999999', 'status' => 'closed']);
        $this->assertSame('Sale Deed', $historical->service->name_en);
        $this->get(route('request.create'))->assertOk()->assertSee('Agricultural Land Sale Deed')->assertSee('Non-Agricultural Property Sale Deed')->assertDontSee('>Sale Deed<', false);
    }

    public function test_admin_can_configure_future_service_scope_documents_and_applicable_add_ons(): void
    {
        $admin = User::factory()->create();
        $scope = WorkScopeItem::query()->create(['name_en' => 'Future Work', 'name_gu' => 'Future Work', 'normalized_name' => 'future-work', 'is_active' => true]);
        $addOn = Service::query()->create(['name_en' => 'Future Add-on', 'name_gu' => 'Future Add-on', 'slug' => 'future-add-on', 'service_fee' => 500, 'gst_rate' => 18, 'is_active' => true]);

        $this->actingAs($admin)->post(route('admin.services.store'), [
            'name_en' => 'Future Arbitrary Service', 'name_gu' => 'ભાવિ સેવા', 'service_fee' => 1000, 'gst_rate' => 18,
            'estimated_days' => 6, 'sort_order' => 1, 'is_active' => 1, 'available_online' => 1,
            'work_scope_item_ids' => [$scope->id], 'add_on_service_ids' => [$addOn->id],
            'documents' => [['name_en' => 'Future Property Record', 'name_gu' => 'ભાવિ મિલકત રેકોર્ડ', 'requirement_type' => 'any_one_required', 'sort_order' => 1]],
        ])->assertSessionHasNoErrors();

        $service = Service::query()->where('name_en', 'Future Arbitrary Service')->sole();
        $this->assertTrue($service->defaultWorkScopes()->whereKey($scope->id)->exists());
        $this->assertTrue($service->activeAvailableAddOns()->whereKey($addOn->id)->exists());
        $this->assertSame('any_one_required', $service->activeRequiredDocuments()->sole()->requirement_type);
        $this->get(route('request.create'))->assertSee('Future Arbitrary Service');
    }

    public function test_retired_charge_master_cannot_change_historical_configuration(): void
    {
        $type = GovernmentChargeType::query()->create(['name_en' => 'Certified Copy Fee', 'default_amount' => 100, 'sort_order' => 1, 'is_active' => true]);
        $this->actingAs(User::factory()->create())->put('/admin/government-charge-types/'.$type->id, ['default_amount' => 250])->assertNotFound();
        $this->assertSame(100.0, (float) $type->fresh()->default_amount);
        $this->get(route('admin.services.create'))->assertOk()->assertDontSee('Government Charge')->assertDontSee('service_fee');
    }
}
