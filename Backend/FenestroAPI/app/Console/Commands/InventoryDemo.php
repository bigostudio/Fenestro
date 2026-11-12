<?php

namespace App\Console\Commands;

use App\Models\OrderManagement\InventoryProfile;
use App\Models\OrderManagement\InventoryUsage;
use App\Models\OrderManagement\Order;
use App\Models\OrderManagement\StatementSend;
use App\Support\OrderManagement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Development/test-only demo data for the Inventory → project filter (2026-11-12).
 *
 *   php artisan inventory:demo           add (or reset) the inventory-filter demo set
 *   php artisan inventory:demo --remove  delete ONLY this demo set
 *
 * - Refuses to run when APP_ENV=production.
 * - Only touches records whose code starts with PV-DEMO-INV- (projects, profiles and their usage rows);
 *   real records and the other demo data (orders:demo, demo:data) are never read, changed or deleted.
 *   (`orders:demo --remove` removes every PV-DEMO-* record, so it removes this set too.)
 * - Idempotent: re-running resets the same records instead of adding duplicates.
 * - Projects are PROJECT COMPLETED and fully paid (kept out of Production Readiness, CNS, the TV display
 *   and Receivables), confirmed 8 months ago (outside the 6-month Analytics charts); names carry [DEMO].
 *   Each uses its own GST rate. Phone numbers are fictional.
 *
 * Scenarios (select these projects in Inventory → Projects):
 *   single project   PV-DEMO-INV-01 uses FRAME 10, SASH 8, MULLION 4
 *   shared materials PV-DEMO-INV-01, -02 and -03 all use FRAME (10 + 15 + 5)
 *   no requirements  PV-DEMO-INV-04
 *   shortage         SASH: stock 12, required by 01 + 02 = 14
 *   surplus          FRAME: stock 40, required by 01 + 02 + 03 = 30 (also BEAD: 20 vs 10)
 *   exact stock      MULLION: stock 9, required by 01 + 03 = 9
 */
class InventoryDemo extends Command
{
    public const PREFIX = 'PV-DEMO-INV-';

    protected $signature = 'inventory:demo {--remove : Delete this inventory demo set instead of adding it}';

    protected $description = 'Add or remove the [DEMO] projects and profiles for testing the Inventory project filter (never in production)';

    /** [suffix, customer, project, phone, sft, rate, GST %] */
    public static function projects(): array
    {
        return [
            ['01', 'NANDINI HEGDE', 'INV TEST – LAKEVIEW TOWER A', '9000000201', 820, 1450, 18],
            ['02', 'PRAKASH KAMATH', 'INV TEST – HILLSIDE VILLAS', '9000000202', 1240, 1380, 12],
            ['03', 'SHALINI DESAI', 'INV TEST – RIVERFRONT OFFICE', '9000000203', 460, 1520, 28],
            ['04', 'GOPAL RAO', 'INV TEST – NO MATERIALS YET', '9000000204', 300, 1400, 5],
        ];
    }

    /** [suffix, item, unit, base stock, unit cost, [project suffix => quantity]] */
    public static function profiles(): array
    {
        return [
            ['FRAME', 'INV TEST – OUTER FRAME PROFILE 60 MM', 'LENGTHS', 40, 210, ['01' => 10, '02' => 15, '03' => 5]],
            ['SASH', 'INV TEST – SLIDING SASH PROFILE', 'LENGTHS', 12, 190, ['01' => 8, '02' => 6]],
            ['MULLION', 'INV TEST – MULLION PROFILE', 'LENGTHS', 9, 175, ['01' => 4, '03' => 5]],
            ['BEAD', 'INV TEST – GLAZING BEAD', 'LENGTHS', 20, 60, ['02' => 7, '03' => 3]],
        ];
    }

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Refusing to touch demo data: APP_ENV is production.');

            return self::FAILURE;
        }

        return $this->option('remove') ? $this->remove() : $this->seed();
    }

    private function remove(): int
    {
        $orders = $profiles = $usages = 0;
        DB::transaction(function () use (&$orders, &$profiles, &$usages) {
            $usages = InventoryUsage::where('usage_key', 'like', self::PREFIX.'%')->delete();
            $ids = Order::where('code', 'like', self::PREFIX.'%')->pluck('id');
            StatementSend::whereIn('order_id', $ids)->delete();
            $orders = Order::where('code', 'like', self::PREFIX.'%')->get()->each->delete()->count();          // receipts cascade
            $profiles = InventoryProfile::where('code', 'like', self::PREFIX.'%')->get()->each->delete()->count(); // usages cascade
        });
        $this->info("Removed {$orders} inventory demo project(s), {$profiles} demo profile(s) and {$usages} demo usage row(s). Nothing else was touched.");

        return self::SUCCESS;
    }

    private function seed(): int
    {
        $today = now(config('cns.comm_reset.timezone', 'Asia/Kolkata'))->startOfDay();
        $confirmed = $today->copy()->subMonthsNoOverflow(8)->toDateString();
        $statuses = ['comm' => 'PROJECT COMPLETED', 'profile' => 'AVAILABLE', 'sizeqc' => 'YES', 'glass' => 'AVAILABLE',
            'prodHardware' => 'AVAILABLE', 'installHardware' => 'PACKED', 'docs' => 'SHARED', 'exceptions' => 'INFORMED', 'production' => 'PRODUCTION COMPLETED'];
        $defaults = [];
        foreach (OrderManagement::statuses() as $key => $s) {
            $defaults[$key] = $s['default'];
        }

        $added = 0;
        DB::transaction(function () use ($today, $confirmed, $statuses, $defaults, &$added) {
            foreach (self::projects() as [$n, $customer, $project, $phone, $sft, $rate, $gst]) {
                $order = Order::updateOrCreate(['code' => self::PREFIX.$n], [
                    'customer' => '[DEMO] '.$customer,
                    'project' => '[DEMO] '.$project,
                    'phone' => $phone,
                    'confirmed' => $confirmed,
                    'installation_date' => $today->copy()->subMonthsNoOverflow(6)->toDateString(),
                    'sft' => $sft, 'rate' => $rate, 'tax' => $gst,
                    'written_off' => 'No',
                    'remarks' => 'DEMO RECORD FOR THE INVENTORY PROJECT FILTER - NOT A REAL CUSTOMER',
                    'statuses' => OrderManagement::normaliseStatuses(array_merge($defaults, $statuses)),
                    'completed_at' => $today->copy()->subMonthsNoOverflow(6),
                    'last_comm_change' => $today->copy()->subMonthsNoOverflow(6),
                    'last_comm_reset' => null,
                ]);
                $added += $order->wasRecentlyCreated ? 1 : 0;
                // Fully paid in one receipt (the invoice amount, as the app calculates it), so the project is archived.
                $order->receipts()->delete();
                StatementSend::where('order_id', $order->id)->delete();
                $order->receipts()->create(['date' => $confirmed, 'amount' => $order->invoiceAmount(), 'notes' => 'DEMO FULL PAYMENT', 'position' => 0]);
            }

            foreach (self::profiles() as [$s, $item, $unit, $base, $cost, $uses]) {
                $profile = InventoryProfile::updateOrCreate(['code' => self::PREFIX.$s], [
                    'item' => '[DEMO] '.$item, 'unit' => $unit, 'base_stock' => $base, 'stock' => $base - array_sum($uses), 'unit_cost' => $cost,
                ]);
                $profile->usages()->delete();
                $profile->movements()->delete();
                foreach ($uses as $n => $qty) {
                    $profile->usages()->create(['usage_key' => self::PREFIX.$n, 'qty' => $qty]);
                }
            }
        });

        $this->info('Inventory demo ready: '.$added.' project(s) added, '.(count(self::projects()) - $added).' reset; '.count(self::profiles()).' demo profiles.');
        $this->table(['Profile', 'Base stock', 'Usage by project', 'Current stock'], collect(self::profiles())->map(fn ($p) => [
            self::PREFIX.$p[0], $p[3], collect($p[5])->map(fn ($q, $n) => self::PREFIX.$n.': '.$q)->implode(', '), $p[3] - array_sum($p[5]),
        ])->all());
        $this->line('Remove with: php artisan inventory:demo --remove');

        return self::SUCCESS;
    }
}
