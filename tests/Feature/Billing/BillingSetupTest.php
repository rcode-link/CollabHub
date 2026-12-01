<?php

namespace Tests\Feature\Billing;

use App\Models\BillingItem;
use App\Models\Company;
use App\Models\Currency;
use App\Models\InvoiceData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class BillingSetupTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function customerPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Acme',
            'prefix' => 'ACM',
            'address' => 'Main St 1',
            'city' => 'Sarajevo',
            'zip' => '71000',
            'country' => 'BA',
            'currency_id' => Currency::factory()->create()->id,
            'default_vat_rate' => 17,
            'invoice_locale' => 'bs',
            'email' => 'billing@acme.test',
        ], $overrides);
    }

    public function test_currency_can_be_created_listed_and_deleted(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/currency', ['currency' => 'Euro', 'iso' => 'EUR', 'format' => '{amount} €'])->assertNoContent();
        $currency = Currency::where('iso', 'EUR')->firstOrFail();

        $this->getJson('/api/v1/currency')->assertOk()->assertJsonCount(1, 'data');

        $this->deleteJson("/api/v1/currency/{$currency->id}")->assertOk();
        $this->assertModelMissing($currency);
    }

    public function test_currency_name_must_be_unique(): void
    {
        $this->actingAsUser($this->companyAdmin());
        Currency::factory()->create(['currency' => 'EUR']);

        $this->postJson('/api/v1/currency', ['currency' => 'EUR', 'iso' => '€', 'format' => 'de_DE'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('currency');
    }

    public function test_billing_item_price_is_stored_in_cents(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/billing-items', ['title' => 'Consulting hour', 'price' => 80])->assertOk();

        $this->assertDatabaseHas('billing_items', ['title' => 'Consulting hour', 'price' => 8000]);
        $this->getJson('/api/v1/billing-items')->assertOk()->assertJsonPath('data.0.name', 'Consulting hour');
    }

    public function test_billing_item_can_be_deleted(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $item = BillingItem::factory()->create();

        $this->deleteJson("/api/v1/billing-items/{$item->id}")->assertOk();

        $this->assertModelMissing($item);
    }

    /**
     * BillingItem::updating multiplies price by 100 on every update, even when price is untouched.
     */
    #[Group('known-bug')]
    public function test_updating_billing_item_title_keeps_price(): void
    {
        $item = BillingItem::factory()->create(['price' => 50]);

        $item->update(['title' => 'Renamed']);

        $this->assertSame(5000, (int) $item->fresh()->price);
    }

    public function test_customer_company_can_be_created_viewed_and_updated(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/customers', $this->customerPayload())->assertOk();
        $customer = Company::where('name', 'Acme')->firstOrFail();
        $this->assertTrue((bool) $customer->is_costumer_company);

        $this->getJson("/api/v1/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.prefix', 'ACM')
            ->assertJsonPath('data.invoice_locale', 'bs');

        $this->putJson("/api/v1/customers/{$customer->id}", $this->customerPayload(['name' => 'Acme Ltd']))->assertNoContent();
        $this->assertSame('Acme Ltd', $customer->fresh()->name);
    }

    public function test_customer_index_lists_only_customers(): void
    {
        $this->actingAsUser($this->companyAdmin());
        Company::factory()->create(['is_costumer_company' => true, 'name' => 'Client']);

        $this->getJson('/api/v1/customers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Client');
    }

    public function test_customer_index_requires_billing_permission(): void
    {
        $this->actingAsUser($this->member());

        $this->getJson('/api/v1/customers')->assertForbidden();
    }

    public function test_customer_validation(): void
    {
        $this->actingAsUser($this->companyAdmin());
        Company::factory()->create(['is_costumer_company' => true, 'prefix' => 'ACM']);

        $this->postJson('/api/v1/customers', ['prefix' => 'ACM', 'invoice_locale' => 'de', 'default_vat_rate' => 150])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'prefix', 'address', 'currency_id', 'city', 'zip', 'country', 'invoice_locale', 'default_vat_rate']);
    }

    public function test_invoice_data_presets_crud(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/invoice/data', ['type' => 'unit', 'data' => ['label' => 'hour']])->assertOk();
        $this->postJson('/api/v1/invoice/data', ['type' => 'note', 'data' => ['text' => 'Thanks']])->assertOk();

        $this->getJson('/api/v1/invoice/data?type=unit')->assertOk()->assertJsonCount(1);

        $unit = InvoiceData::where('type', 'unit')->firstOrFail();
        $this->putJson("/api/v1/invoice/data/{$unit->id}", ['type' => 'unit', 'data' => ['label' => 'day']])->assertOk();
        $this->assertSame(['label' => 'day'], $unit->fresh()->data);

        $this->deleteJson("/api/v1/invoice/data/{$unit->id}")->assertOk();
        $this->assertModelMissing($unit);
    }

    public function test_invoice_data_type_is_validated(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/invoice/data', ['type' => 'colour'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('type');

        $this->getJson('/api/v1/invoice/data?type=colour')->assertUnprocessable();
    }
}
