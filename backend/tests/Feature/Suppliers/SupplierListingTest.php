<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Suppliers\SupplierPermissions as P;
use PHPUnit\Framework\Attributes\Test;

class SupplierListingTest extends SupplierTestCase
{
    /**
     * Four suppliers: Alpha (local, credit, active), Beta (manufacturer, cash on delivery, draft),
     * Shenzhen (foreign, USD advance payment, inactive), Delta (distributor, credit, rejected).
     *
     * @return array<string, string> key => ulid
     */
    private function seedSuppliers(): array
    {
        $admin = $this->supplierAdmin();
        $this->actingAs($admin);
        $ids = [];
        $ids['alpha'] = $this->active($admin, $this->register($admin, ['name' => 'Alpha Motors', 'business_registration_number' => 'AM-1', 'city' => 'Colombo']));
        $ids['beta'] = $this->register($admin, [
            'name' => 'Beta Brakes', 'supplier_type' => 'manufacturer', 'business_registration_number' => 'BB-2', 'city' => 'Kandy',
            'terms' => $this->terms(['payment_terms_type' => 'cash_on_delivery', 'credit_period_days' => null, 'credit_limit' => null]),
        ]);
        $foreignId = $this->postJson('/api/v1/suppliers', $this->foreignPayload())->assertCreated()->json('data.id');
        $ids['shenzhen'] = $this->active($admin, $foreignId);
        $this->postJson("/api/v1/suppliers/{$ids['shenzhen']}/deactivate", ['reason' => 'Ended'])->assertOk();
        $ids['delta'] = $this->register($admin, ['name' => 'Delta Filters', 'supplier_type' => 'distributor', 'business_registration_number' => null, 'city' => 'Galle']);
        $this->submitted($admin, $ids['delta']);
        $this->postJson("/api/v1/suppliers/{$ids['delta']}/reject", ['reason' => 'Incomplete paperwork'])->assertOk();

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<string>
     */
    private function names(array $query): array
    {
        return array_column($this->getJson('/api/v1/suppliers?'.http_build_query($query + ['sort' => 'name', 'per_page' => 50]))->assertOk()->json('data'), 'name');
    }

    #[Test]
    public function the_list_searches_by_code_name_registration_number_and_contact(): void
    {
        $this->seedSuppliers();

        $this->assertSame(['Alpha Motors'], $this->names(['search' => 'alpha']));
        $this->assertSame(['Alpha Motors'], $this->names(['search' => 'AM-1']));
        $this->assertSame(['Alpha Motors'], $this->names(['search' => 'SUP-00001']));
        $this->assertSame(['Shenzhen Parts Co'], $this->names(['search' => '91440300']));
        $this->assertSame([], $this->names(['search' => 'nothing-matches']));
        $this->assertCount(4, $this->names([]));
    }

    #[Test]
    public function every_documented_filter_works_alone_and_combined(): void
    {
        $this->seedSuppliers();

        $this->assertSame(['Alpha Motors'], $this->names(['filter' => ['status' => 'active']]));
        $this->assertSame(['Shenzhen Parts Co'], $this->names(['filter' => ['status' => 'inactive']]));
        $this->assertSame(['Alpha Motors'], $this->names(['filter' => ['is_active' => 'true']]));
        $this->assertSame(['Delta Filters'], $this->names(['filter' => ['status' => 'rejected']]));
        $this->assertSame(['Beta Brakes'], $this->names(['filter' => ['supplier_type' => 'manufacturer']]));
        $this->assertSame(['Shenzhen Parts Co'], $this->names(['filter' => ['country_code' => 'cn']]));
        $this->assertSame(['Beta Brakes'], $this->names(['filter' => ['city' => 'kandy']]));
        $this->assertSame(['Alpha Motors'], $this->names(['filter' => ['code' => 'SUP-00001']]));
        $this->assertSame(['Beta Brakes'], $this->names(['filter' => ['name' => 'brakes']]));
        $this->assertSame(['Alpha Motors'], $this->names(['filter' => ['registration_number' => 'AM-']]));
        $this->assertSame(['Shenzhen Parts Co'], $this->names(['filter' => ['locality' => 'foreign']]));
        $this->assertSame(['Alpha Motors', 'Beta Brakes', 'Delta Filters'], $this->names(['filter' => ['locality' => 'local']]));
        $this->assertSame(['Shenzhen Parts Co'], $this->names(['filter' => ['currency' => 'usd']]));
        $this->assertSame(['Alpha Motors', 'Delta Filters'], $this->names(['filter' => ['payment_terms' => 'credit']]));
        $this->assertSame(['Alpha Motors', 'Delta Filters'], $this->names(['filter' => ['credit' => 'true']]));
        $this->assertSame(['Beta Brakes', 'Shenzhen Parts Co'], $this->names(['filter' => ['credit' => 'false']]));
        $this->assertCount(4, $this->names(['filter' => ['created_from' => '2020-01-01', 'created_to' => '2099-12-31']]));
        $this->assertSame([], $this->names(['filter' => ['created_from' => '2099-01-01']]));
        $this->assertCount(4, $this->names(['filter' => ['updated_from' => '2020-01-01', 'updated_to' => '2099-12-31']]));
        $this->assertSame(['Alpha Motors'], $this->names(['filter' => ['credit' => 'true', 'status' => 'active', 'locality' => 'local']]));
        $this->assertSame([], $this->names(['filter' => ['credit' => 'true', 'country_code' => 'CN']]));
    }

    #[Test]
    public function unsupported_filters_and_sorts_are_refused(): void
    {
        $this->seedSuppliers();
        $this->getJson('/api/v1/suppliers?filter[password]=x')->assertStatus(422);
        $this->getJson('/api/v1/suppliers?sort=internal_description')->assertStatus(422);
    }

    #[Test]
    public function sorting_and_pagination_are_deterministic(): void
    {
        $this->seedSuppliers();

        $this->assertSame(['Shenzhen Parts Co', 'Delta Filters', 'Beta Brakes', 'Alpha Motors'], $this->names(['sort' => '-name']));
        $this->assertSame(['Alpha Motors', 'Beta Brakes', 'Delta Filters', 'Shenzhen Parts Co'], $this->names(['sort' => 'name']));
        $this->assertSame('LK', $this->getJson('/api/v1/suppliers?sort=-country_code&per_page=1')->json('data.0.country_code'));
        $this->assertSame('CN', $this->getJson('/api/v1/suppliers?sort=country_code&per_page=1')->json('data.0.country_code'));

        $page = $this->getJson('/api/v1/suppliers?sort=name&per_page=2&page=2')->assertOk();
        $this->assertSame(['Delta Filters', 'Shenzhen Parts Co'], array_column($page->json('data'), 'name'));
        $page->assertJsonPath('meta.pagination.total', 4)->assertJsonPath('meta.pagination.current_page', 2);
    }

    #[Test]
    public function filtering_by_commercial_terms_needs_the_terms_permission(): void
    {
        $this->seedSuppliers();
        $viewer = $this->userWithPermissions([P::VIEW]);

        $this->actingAs($viewer)->getJson('/api/v1/suppliers?filter[currency]=USD')->assertForbidden();
        $this->actingAs($viewer)->getJson('/api/v1/suppliers?filter[credit]=true')->assertForbidden();
        $this->actingAs($viewer)->getJson('/api/v1/suppliers?filter[status]=active')->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function the_list_shows_only_this_organizations_suppliers(): void
    {
        $this->seedSuppliers();
        $this->foreignSupplier($this->otherOrganization());

        $this->assertCount(4, $this->names([]));
    }

    #[Test]
    public function the_dashboard_summary_counts_without_financial_figures(): void
    {
        $this->seedSuppliers();

        $viewer = $this->userWithPermissions([P::VIEW]);
        $data = $this->actingAs($viewer)->getJson('/api/v1/suppliers/summary')->assertOk()->json('data');

        $this->assertSame(4, $data['total']);
        $this->assertSame(1, $data['active']);
        $this->assertSame(1, $data['inactive']);
        $this->assertSame(1, $data['rejected']);
        $this->assertSame(0, $data['pending_approval']);
        $this->assertSame(3, $data['local']);
        $this->assertSame(1, $data['foreign']);
        $this->assertSame(['local' => 1, 'foreign' => 1, 'manufacturer' => 1, 'distributor' => 1, 'import_agent' => 0, 'other' => 0], $data['by_type']);
        $this->assertNull($data['credit_suppliers']);
        $this->assertCount(4, $data['recent']);
        $this->assertArrayNotHasKey('current_terms', $data['recent'][0]);
    }

    #[Test]
    public function reports_need_their_permission_and_agree_with_the_list_filters(): void
    {
        $this->seedSuppliers();

        $this->actingAs($this->userWithPermissions([P::VIEW]))->getJson('/api/v1/suppliers/reports/summary')->assertForbidden();
        $this->actingAs($this->userWithPermissions([P::VIEW_REPORTS]))->getJson('/api/v1/suppliers/reports/summary')->assertForbidden();

        $reporter = $this->userWithPermissions([P::VIEW, P::VIEW_REPORTS]);
        $this->actingAs($reporter);

        $summary = $this->getJson('/api/v1/suppliers/reports/summary')->assertOk()->json('data');
        $this->assertSame(4, $summary['total']);
        $this->assertNull($summary['credit_suppliers'], 'Credit counts need suppliers.view_terms.');
        $this->assertSame([['country_code' => 'LK', 'total' => 3], ['country_code' => 'CN', 'total' => 1]], $summary['by_country']);

        $withTerms = $this->userWithPermissions([P::VIEW, P::VIEW_REPORTS, P::VIEW_TERMS]);
        $this->assertSame(2, $this->actingAs($withTerms)->getJson('/api/v1/suppliers/reports/summary')->json('data.credit_suppliers'));

        // The same filters give the same population in the list, the summary and the listing totals.
        $filter = ['filter' => ['locality' => 'local', 'status' => 'active']];
        $this->actingAs($reporter);
        $list = $this->getJson('/api/v1/suppliers?'.http_build_query($filter));
        $report = $this->getJson('/api/v1/suppliers/reports/summary?'.http_build_query($filter));
        $listing = $this->getJson('/api/v1/suppliers/reports/listing?'.http_build_query($filter + ['per_page' => 1]));
        $this->assertSame($list->json('meta.pagination.total'), $report->json('data.total'));
        $this->assertSame($list->json('meta.pagination.total'), $listing->json('meta.totals.suppliers'));
        $this->assertSame(1, $listing->json('meta.totals.suppliers'));

        // Totals cover every matching row, not only the page.
        $this->getJson('/api/v1/suppliers/reports/listing?per_page=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.totals.suppliers', 4)->assertJsonPath('meta.totals.by_status.active', 1);

        $status = $this->getJson('/api/v1/suppliers/reports/status')->assertOk()->json('data');
        $this->assertSame(4, $status['total']);
        $this->assertSame(['draft' => 1, 'pending_approval' => 0, 'approved' => 0, 'rejected' => 1, 'active' => 1, 'inactive' => 1], $status['by_status']);

        $matrix = $this->getJson('/api/v1/suppliers/reports/type-country')->assertOk()->json('data.rows');
        $this->assertContains(['supplier_type' => 'foreign', 'country_code' => 'CN', 'total' => 1, 'active' => 0], $matrix);
        $this->assertContains(['supplier_type' => 'local', 'country_code' => 'LK', 'total' => 1, 'active' => 1], $matrix);
    }

    #[Test]
    public function report_filters_are_validated_like_list_filters(): void
    {
        $this->seedSuppliers();
        $reporter = $this->userWithPermissions([P::VIEW, P::VIEW_REPORTS]);
        $this->actingAs($reporter)->getJson('/api/v1/suppliers/reports/summary?filter[bogus]=1')->assertStatus(422);
        $this->actingAs($reporter)->getJson('/api/v1/suppliers/reports/summary?filter[currency]=USD')->assertForbidden();
    }
}
