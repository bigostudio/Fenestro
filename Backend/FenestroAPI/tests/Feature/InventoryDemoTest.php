<?php

namespace Tests\Feature;

use App\Console\Commands\InventoryDemo;
use App\Models\OrderManagement\InventoryProfile;
use App\Models\OrderManagement\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** inventory:demo — [DEMO] projects and profiles for the Inventory project filter; removable on their own. */
class InventoryDemoTest extends TestCase
{
    use RefreshDatabase;

    private function realRecords(): array
    {
        $real = Order::create(['code' => 'PV-2611-001', 'customer' => 'Real Customer', 'project' => 'Real Project', 'confirmed' => '2026-11-01',
            'sft' => 100, 'rate' => 1000, 'tax' => 18, 'written_off' => 'No', 'statuses' => ['comm' => 'QSHARE']]);
        $realProfile = InventoryProfile::create(['code' => 'REAL-PROFILE-1', 'item' => 'Real frame', 'base_stock' => 50, 'stock' => 45, 'unit_cost' => 100]);
        $realProfile->usages()->create(['usage_key' => 'PV-2611-001', 'qty' => 5]);
        $otherDemo = InventoryProfile::create(['code' => 'PV-DEMO-PROFILE-A', 'item' => '[DEMO] Existing demo profile', 'base_stock' => 5, 'stock' => 5, 'unit_cost' => 10]);

        return [$real, $realProfile, $otherDemo];
    }

    public function test_creates_the_scenarios_consistently_and_is_idempotent(): void
    {
        [$real, $realProfile, $otherDemo] = $this->realRecords();
        $this->artisan('inventory:demo')->assertSuccessful();
        $this->artisan('inventory:demo')->assertSuccessful(); // re-run resets, no duplicates

        $orders = Order::with('receipts')->where('code', 'like', InventoryDemo::PREFIX.'%')->orderBy('code')->get();
        $this->assertSame(['PV-DEMO-INV-01', 'PV-DEMO-INV-02', 'PV-DEMO-INV-03', 'PV-DEMO-INV-04'], $orders->pluck('code')->all());
        foreach ($orders as $o) {
            $this->assertStringStartsWith('[DEMO] ', $o->customer);
            $this->assertStringStartsWith('[DEMO] ', $o->project);
            $this->assertTrue($o->isCompleted() && $o->isArchived(), $o->code.' not completed/archived');
            $this->assertEquals(0.0, $o->outstanding(), $o->code.' not fully paid');
            $this->assertCount(1, $o->receipts);
        }
        $this->assertSame([18.0, 12.0, 28.0, 5.0], $orders->map(fn ($o) => (float) $o->tax)->all()); // each project its own GST

        $p = InventoryProfile::with('usages')->where('code', 'like', InventoryDemo::PREFIX.'%')->get()->keyBy('code');
        $this->assertCount(4, $p);
        $usage = fn (string $code) => $p[$code]->usages->pluck('qty', 'usage_key')->map(fn ($q) => (float) $q)->all();
        $this->assertEquals(['PV-DEMO-INV-01' => 10, 'PV-DEMO-INV-02' => 15, 'PV-DEMO-INV-03' => 5], $usage('PV-DEMO-INV-FRAME'));
        $this->assertSame(0, InventoryProfile::query()->whereIn('code', $p->keys())->whereHas('usages', fn ($q) => $q->where('usage_key', 'PV-DEMO-INV-04'))->count()); // no requirements

        // Scenario figures (Required = selected projects' usage; Available = current + Required; balance = Available − Required).
        $calc = function (string $code, array $sel) use ($p) {
            $current = $p[$code]->currentStock();
            $required = $p[$code]->usages->whereIn('usage_key', $sel)->sum(fn ($u) => (float) $u->qty);
            $available = max(0, $current + $required);

            return [$required, $available, $available - $required];
        };
        $this->assertEquals([14, 12, -2], $calc('PV-DEMO-INV-SASH', ['PV-DEMO-INV-01', 'PV-DEMO-INV-02']));                         // shortage
        $this->assertEquals([30, 40, 10], $calc('PV-DEMO-INV-FRAME', ['PV-DEMO-INV-01', 'PV-DEMO-INV-02', 'PV-DEMO-INV-03']));       // surplus
        $this->assertEquals([9, 9, 0], $calc('PV-DEMO-INV-MULLION', ['PV-DEMO-INV-01', 'PV-DEMO-INV-03']));                          // exact

        // Real and other demo records untouched.
        $this->assertSame([50.0, 45.0], [(float) $realProfile->fresh()->base_stock, (float) $realProfile->fresh()->stock]);
        $this->assertSame(1, $realProfile->usages()->count());
        $this->assertSame('Real Customer', $real->fresh()->customer);
        $this->assertSame(5.0, (float) $otherDemo->fresh()->base_stock);
    }

    public function test_remove_deletes_only_this_demo_set(): void
    {
        [$real, $realProfile, $otherDemo] = $this->realRecords();
        $this->artisan('inventory:demo')->assertSuccessful();
        $this->artisan('inventory:demo', ['--remove' => true])->assertSuccessful();

        $this->assertSame(0, Order::where('code', 'like', 'PV-DEMO-INV-%')->count());
        $this->assertSame(0, InventoryProfile::where('code', 'like', 'PV-DEMO-INV-%')->count());
        $this->assertSame(0, \App\Models\OrderManagement\InventoryUsage::where('usage_key', 'like', 'PV-DEMO-INV-%')->count());
        $this->assertNotNull($real->fresh());
        $this->assertNotNull($realProfile->fresh());
        $this->assertSame(1, $realProfile->usages()->count());
        $this->assertNotNull($otherDemo->fresh());
    }

    public function test_refuses_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->artisan('inventory:demo')->assertFailed();
        $this->assertSame(0, Order::count());
    }
}
