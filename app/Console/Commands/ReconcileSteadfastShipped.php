<?php

namespace App\Console\Commands;

use App\Models\OrderStoreGroup;
use App\Services\SteadfastParcelResultService;
use App\Services\SteadfastService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReconcileSteadfastShipped extends Command
{
    protected $signature = 'courier:reconcile-shipped {--apply : Apply final courier results} {--invoice= : Check one exact courier invoice}';
    protected $description = 'Preview or reconcile shipped Steadfast parcels using their current courier status';

    public function handle(SteadfastService $courier, SteadfastParcelResultService $results): int
    {
        $counts = ['checked' => 0, 'final' => 0, 'applied' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];
        OrderStoreGroup::query()->where('status', 'shipped')->where(function ($query): void {
            $query->where('courier_provider', 'steadfast')->orWhere(function ($legacy): void {
                $legacy->whereNull('courier_provider')->whereHas('items', fn ($items) => $items->where('courier_provider', 'steadfast')
                    ->whereColumn('order_items.courier_consignment_id', 'order_store_groups.courier_consignment_id'));
            });
        })
            ->whereNotNull('courier_consignment_id')->where('courier_consignment_id', '<>', '')
            ->when($this->option('invoice'), fn ($query, $invoice) => $query->where('courier_invoice', $invoice))
            ->orderBy('id')->chunkById(100, function ($groups) use ($courier, $results, &$counts): void {
                foreach ($groups as $group) {
                    $label = $group->courier_invoice ?: $group->number;
                    try {
                        $fingerprint = $this->option('apply') ? $results->fingerprint($group) : null;
                        $checkedAt = CarbonImmutable::now('UTC');
                        $status = $courier->deliveryStatus($group);
                        $counts['checked']++;
                        if (! in_array($status, ['delivered', 'partial_delivered', 'cancelled'], true)) {
                            $this->line("{$label}: local {$group->status}; Steadfast {$status}; unchanged");
                            $counts['unchanged']++;
                            continue;
                        }
                        $counts['final']++;
                        if (! $this->option('apply')) {
                            $this->line("{$label}: local {$group->status}; Steadfast {$status}; preview only");
                            continue;
                        }
                        $outcome = $results->apply($group, ['status' => $status], null, $fingerprint, $checkedAt);
                        $counts[$outcome === 'applied' ? 'applied' : 'skipped']++;
                        $this->line("{$label}: local {$group->status}; Steadfast {$status}; {$outcome}");
                    } catch (\Throwable $exception) {
                        // Never log credentials, response bodies or exception messages.
                        Log::warning('Steadfast reconciliation could not check a parcel', ['store_group_id' => $group->id, 'exception' => get_class($exception)]);
                        $this->warn("{$label}: local {$group->status}; Steadfast unavailable; skipped");
                        $counts['failed']++;
                    } finally {
                        // Pace requests so a large run does not hit the courier all at once.
                        $delayMs = max(0, min(10000, (int) config('services.steadfast.reconcile_delay_ms', 1000)));
                        if ($delayMs > 0) usleep($delayMs * 1000);
                    }
                }
            });
        OrderStoreGroup::query()->where('status', 'shipped')->whereNull('courier_provider')
            ->whereNotNull('courier_consignment_id')->where('courier_consignment_id', '<>', '')
            ->whereDoesntHave('items', fn ($items) => $items->where('courier_provider', 'steadfast')
                ->whereColumn('order_items.courier_consignment_id', 'order_store_groups.courier_consignment_id'))
            ->when($this->option('invoice'), fn ($query, $invoice) => $query->where('courier_invoice', $invoice))
            ->orderBy('id')->chunkById(100, function ($groups) use (&$counts): void {
                foreach ($groups as $group) {
                    $this->warn(($group->courier_invoice ?: $group->number).': local shipped; courier provider unknown; skipped');
                    $counts['skipped']++;
                }
            });
        $this->line(($this->option('apply') ? 'Applied run: ' : 'Preview only: ').json_encode($counts));
        if ($this->option('apply')) Log::info('Steadfast shipped-parcel reconciliation finished', $counts);
        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
