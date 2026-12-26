<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('partner_withdrawals', function (Blueprint $table) {
            $table->string('method', 20)->nullable();
            $table->text('account_details')->nullable();
            $table->boolean('allocation_legacy')->default(false);
        });
        DB::table('partner_withdrawals')->where('status', 'paid')->update(['allocation_legacy' => true]);
        Schema::create('seller_payout_allocation_states', function (Blueprint $table) {
            $table->foreignId('seller_id')->primary()->constrained()->cascadeOnDelete();
            $table->bigInteger('legacy_remaining_cents')->default(0);
            $table->timestamps();
        });
        Schema::create('seller_payout_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained()->cascadeOnDelete();
            $table->foreignId('withdrawal_id')->nullable()->constrained('partner_withdrawals')->nullOnDelete();
            $table->string('row_key', 100);
            $table->string('kind', 20);
            $table->bigInteger('amount_cents');
            $table->timestamps();
            $table->index(['seller_id', 'row_key']);
        });
        DB::table('partner_withdrawals')->where('status', 'requested')->whereNotNull('partner_payout_account_id')
            ->orderBy('id')->chunkById(100, function ($withdrawals): void {
                foreach ($withdrawals as $withdrawal) {
                    $account = DB::table('partner_payout_accounts')->where('id', $withdrawal->partner_payout_account_id)->first();
                    if (! $account) continue;
                    DB::table('partner_withdrawals')->where('id', $withdrawal->id)->update([
                        'method' => $account->provider,
                        'account_details' => json_encode(['provider' => $account->provider, 'account' => $account->account, 'holder' => $account->holder, 'bank' => $account->bank, 'branch' => $account->branch], JSON_THROW_ON_ERROR),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_payout_allocations');
        Schema::dropIfExists('seller_payout_allocation_states');
        Schema::table('partner_withdrawals', fn (Blueprint $table) => $table->dropColumn(['method', 'account_details', 'allocation_legacy']));
    }
};
