<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Models\OrderStoreGroup;
use App\Models\ReferralRewardRecovery;
use App\Services\WalletBalanceService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReferralRewardConcurrencyTest extends TestCase
{
    public function test_concurrent_deliveries_award_only_one_referral_reward(): void
    {
        if (getenv('NEXF229_CONCURRENCY_TEST') !== '1' || DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'nexf_229_test') $this->markTestSkipped('Runs only on the explicitly configured isolated MariaDB test database.');
        $suffix = bin2hex(random_bytes(6));
        $referrer = Customer::create(['name' => 'Referrer', 'email' => "once-referrer-{$suffix}@example.test", 'password' => 'password123']);
        $buyer = Customer::create(['name' => 'Buyer', 'email' => "once-buyer-{$suffix}@example.test", 'password' => 'password123']);
        $orders = collect(['a', 'b'])->map(fn ($tag) => Order::create(['order_number' => "ONCE-{$suffix}-{$tag}", 'customer_id' => $buyer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']));
        $barrier = sys_get_temp_dir()."/nexf229-once-{$suffix}";
        $worker = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
while (!file_exists($argv[1])) usleep(1000);
app(App\Services\WalletLedgerService::class)->referralReward(App\Models\Customer::findOrFail($argv[2]), App\Models\Order::findOrFail($argv[3]), 50);
PHP;
        $processes = [];
        try {
            foreach ($orders as $order) {
                $process = proc_open([PHP_BINARY, '-r', $worker, $barrier, (string) $referrer->id, (string) $order->id], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
                $this->assertIsResource($process); fclose($pipes[0]); $processes[] = [$process, $pipes];
            }
            touch($barrier);
            foreach ($processes as [$process, $pipes]) {
                $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
                $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
                $this->assertSame(0, proc_close($process), $stdout.$stderr);
            }
            $this->assertSame(1, CustomerWalletTransaction::where('customer_id', $referrer->id)->where('kind', 'referral_reward')->count());
            $this->assertEquals(50, app(WalletBalanceService::class)->balance($referrer->id));
        } finally {
            if (is_file($barrier)) unlink($barrier);
            CustomerWalletTransaction::where('customer_id', $referrer->id)->delete();
            foreach ($orders as $order) $order->forceDelete();
            $referrer->delete(); $buyer->delete();
        }
    }

    public function test_cashback_correction_and_future_reward_do_not_make_wallet_negative(): void
    {
        if (getenv('NEXF229_CONCURRENCY_TEST') !== '1' || DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'nexf_229_test') $this->markTestSkipped('Runs only on the explicitly configured isolated MariaDB test database.');
        $suffix = bin2hex(random_bytes(6));
        $customer = Customer::create(['name' => 'Buyer', 'email' => "cashback-race-{$suffix}@example.test", 'password' => 'password123']);
        $order = Order::create(['order_number' => "CASHBACK-RACE-{$suffix}", 'customer_id' => $customer->id, 'status' => 'delivered', 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $order->forceFill(['cashback_policy' => ['enabled' => true, 'percent' => 10, 'min' => 0, 'max' => 0]])->save();
        $future = Order::create(['order_number' => "CASHBACK-FUTURE-{$suffix}", 'customer_id' => $customer->id, 'status' => 'delivered', 'subtotal' => 200, 'total' => 200, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        OrderStoreGroup::create(['order_id' => $order->id, 'number' => "CASHBACK-RACE-{$suffix}-NEXF", 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 1000, 'shipping_charge' => 0, 'delivery_result' => 'partial', 'collected_amount' => 400]);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'cashback', 'bucket' => 'reward', 'amount' => 70, 'source_key' => "race-cashback-{$suffix}", 'description' => 'Cashback']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'spend', 'bucket' => 'reward', 'amount' => 70, 'description' => 'Spent']);
        $barrier = sys_get_temp_dir()."/nexf229-cashback-{$suffix}";
        $worker = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
while (!file_exists($argv[1])) usleep(1000);
if ($argv[2] === 'correct') app(App\Services\WalletRewardService::class)->reconcileCashback(App\Models\Order::findOrFail($argv[3]));
else app(App\Services\WalletLedgerService::class)->cashback(App\Models\Customer::findOrFail($argv[4]), App\Models\Order::findOrFail($argv[5]), 20);
PHP;
        $processes = [];
        try {
            foreach (['correct', 'reward'] as $mode) {
                $process = proc_open([PHP_BINARY, '-r', $worker, $barrier, $mode, (string) $order->id, (string) $customer->id, (string) $future->id], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
                $this->assertIsResource($process);
                fclose($pipes[0]);
                $processes[] = [$process, $pipes];
            }
            touch($barrier);
            foreach ($processes as [$process, $pipes]) {
                $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
                $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
                $this->assertSame(0, proc_close($process), $stdout.$stderr);
            }
            $this->assertEquals(0, app(WalletBalanceService::class)->balance($customer->id));
            $recovery = DB::table('cashback_recoveries')->where('order_id', $order->id)->first();
            $this->assertEquals(30, $recovery->target_amount);
            $this->assertEquals(20, (float) $recovery->recovered_reward + (float) $recovery->recovered_withdrawable);
        } finally {
            if (is_file($barrier)) unlink($barrier);
            CustomerWalletTransaction::where('customer_id', $customer->id)->delete();
            DB::table('cashback_recoveries')->where('customer_id', $customer->id)->delete();
            OrderStoreGroup::where('order_id', $order->id)->delete();
            $order->forceDelete(); $future->forceDelete(); $customer->delete();
        }
    }

    public function test_concurrent_checkout_reserves_previous_balance_once(): void
    {
        if (getenv('NEXF229_CONCURRENCY_TEST') !== '1' || DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'nexf_229_test') {
            $this->markTestSkipped('Runs only on the explicitly configured isolated MariaDB test database.');
        }
        $suffix = bin2hex(random_bytes(6));
        $customer = Customer::create(['name' => 'Buyer', 'email' => "debt-race-{$suffix}@example.test", 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'refund_correction', 'bucket' => 'reward', 'amount' => 100, 'description' => 'Debt']);
        $barrier = sys_get_temp_dir()."/nexf229-debt-{$suffix}";
        $worker = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
while (!file_exists($argv[1])) usleep(1000);
Illuminate\Support\Facades\DB::transaction(function () use ($argv) {
    $customer = App\Models\Customer::query()->whereKey($argv[2])->lockForUpdate()->firstOrFail();
    Illuminate\Support\Facades\DB::table('payment_methods')->count();
    $debt = app(App\Services\PreviousBalanceService::class)->availableToCollect($customer->id, true);
    App\Models\Order::create(['order_number' => 'DEBT-RACE-'.$argv[3], 'customer_id' => $customer->id, 'status' => 'pending', 'subtotal' => 100, 'total' => 100, 'previous_balance' => $debt, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
});
PHP;
        $processes = [];
        try {
            foreach (['a', 'b'] as $mode) {
                $process = proc_open([PHP_BINARY, '-r', $worker, $barrier, (string) $customer->id, $suffix.$mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
                $this->assertIsResource($process);
                fclose($pipes[0]);
                $processes[] = [$process, $pipes];
            }
            touch($barrier);
            foreach ($processes as [$process, $pipes]) {
                $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
                $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
                $this->assertSame(0, proc_close($process), $stdout.$stderr);
            }
            $this->assertSame(2, Order::where('customer_id', $customer->id)->count());
            $this->assertEquals(100, Order::where('customer_id', $customer->id)->sum('previous_balance'));
        } finally {
            if (is_file($barrier)) unlink($barrier);
            CustomerWalletTransaction::where('customer_id', $customer->id)->delete();
            Order::where('customer_id', $customer->id)->forceDelete();
            $customer->delete();
        }
    }

    public function test_referral_reversal_and_future_reward_do_not_double_spend(): void
    {
        if (getenv('NEXF229_CONCURRENCY_TEST') !== '1' || DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'nexf_229_test') {
            $this->markTestSkipped('Runs only on the explicitly configured isolated MariaDB test database.');
        }
        $suffix = bin2hex(random_bytes(6));
        $referrer = Customer::create(['name' => 'Referrer', 'email' => "race-referrer-{$suffix}@example.test", 'password' => 'password123']);
        $buyer = Customer::create(['name' => 'Buyer', 'email' => "race-buyer-{$suffix}@example.test", 'password' => 'password123']);
        $order = Order::create(['order_number' => "RACE-{$suffix}", 'customer_id' => $buyer->id, 'status' => 'cancelled', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $future = Order::create(['order_number' => "FUTURE-{$suffix}", 'customer_id' => $referrer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Referrer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        OrderStoreGroup::create(['order_id' => $order->id, 'number' => "RACE-{$suffix}-NEXF", 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 100, 'shipping_charge' => 0, 'delivery_result' => 'not_received']);
        CustomerWalletTransaction::create(['customer_id' => $referrer->id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'referral_reward', 'bucket' => 'reward', 'amount' => 50, 'source_key' => "race-referral-{$suffix}", 'description' => 'Referral']);
        CustomerWalletTransaction::create(['customer_id' => $referrer->id, 'type' => 'debit', 'kind' => 'spend', 'bucket' => 'reward', 'amount' => 30, 'description' => 'Spent']);
        $barrier = sys_get_temp_dir()."/nexf229-race-{$suffix}";
        $worker = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
while (!file_exists($argv[1])) usleep(1000);
if ($argv[2] === 'recover') Illuminate\Support\Facades\DB::transaction(function () use ($argv) {
    $order = App\Models\Order::query()->lockForUpdate()->findOrFail($argv[3]);
    $order->storeGroups()->count();
    app(App\Services\ReferralRewardRecoveryService::class)->reconcile($order);
}, 3);
else app(App\Services\WalletLedgerService::class)->cashback(App\Models\Customer::findOrFail($argv[4]), App\Models\Order::findOrFail($argv[5]), 25);
PHP;
        $processes = [];
        try {
            foreach (['recover', 'reward'] as $mode) {
                $process = proc_open([PHP_BINARY, '-r', $worker, $barrier, $mode, (string) $order->id, (string) $referrer->id, (string) $future->id], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
                $this->assertIsResource($process);
                fclose($pipes[0]);
                $processes[] = [$process, $pipes];
            }
            touch($barrier);
            foreach ($processes as [$process, $pipes]) {
                $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
                $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
                $this->assertSame(0, proc_close($process), $stdout.$stderr);
            }
            $this->assertEquals(0, app(WalletBalanceService::class)->balance($referrer->id));
            $recovery = ReferralRewardRecovery::where('order_id', $order->id)->firstOrFail();
            $this->assertEquals(45, (float) $recovery->recovered_reward + (float) $recovery->recovered_withdrawable);
            $this->assertEquals(50, $recovery->target_amount);
        } finally {
            if (is_file($barrier)) unlink($barrier);
            CustomerWalletTransaction::whereIn('customer_id', [$referrer->id, $buyer->id])->delete();
            ReferralRewardRecovery::where('order_id', $order->id)->delete();
            OrderStoreGroup::where('order_id', $order->id)->delete();
            $order->forceDelete(); $future->forceDelete();
            $referrer->delete(); $buyer->delete();
        }
    }
}
