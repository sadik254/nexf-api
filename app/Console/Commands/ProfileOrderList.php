<?php

namespace App\Console\Commands;

use App\Http\Controllers\OrderController;
use App\Models\Admin;
use App\Models\Seller;
use Illuminate\Console\Command;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProfileOrderList extends Command
{
    protected $signature = 'orders:profile-list {--admin= : Admin ID} {--seller= : Seller ID} {--per-page=100 : Orders per page, maximum 100}';
    protected $description = 'Measure a single order-list controller response without printing order data or SQL bindings';

    public function handle(): int
    {
        if (($this->option('admin') === null) === ($this->option('seller') === null)) {
            $this->error('Provide exactly one of --admin or --seller.');
            return self::FAILURE;
        }
        $perPage = filter_var($this->option('per-page'), FILTER_VALIDATE_INT);
        if ($perPage === false || $perPage < 1 || $perPage > 100) {
            $this->error('The page size must be between 1 and 100.');
            return self::FAILURE;
        }
        $isAdmin = $this->option('admin') !== null;
        $actor = $isAdmin ? Admin::find($this->option('admin')) : Seller::find($this->option('seller'));
        if (! $actor) {
            $this->error('Account not found.');
            return self::FAILURE;
        }
        $request = Request::create($isAdmin ? '/api/admin/orders' : '/api/seller/orders', 'GET', ['per_page' => $perPage]);
        $request->setUserResolver(fn () => $actor);
        $queryCount = 0;
        $queryTime = 0.0;
        $slowest = 0.0;
        DB::listen(function (QueryExecuted $query) use (&$queryCount, &$queryTime, &$slowest): void {
            $queryCount++;
            $queryTime += $query->time;
            $slowest = max($slowest, $query->time);
        });
        $started = hrtime(true);
        $controller = app(OrderController::class);
        $response = $isAdmin ? $controller->indexAdmin($request) : $controller->indexSeller($request);
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;
        $body = $response->getData(true);
        $this->line('Scope: '.($isAdmin ? 'admin' : 'seller'));
        $this->line('Orders returned: '.count($body['data'] ?? []));
        $this->line('Controller and JSON encoding: '.number_format($elapsedMs, 2).' ms');
        $this->line('Database queries: '.$queryCount);
        $this->line('Database query time: '.number_format($queryTime, 2).' ms');
        $this->line('Slowest query: '.number_format($slowest, 2).' ms');
        $this->line('Response size: '.strlen($response->getContent()).' bytes');
        $this->line('HTTP middleware, network and browser time are not included.');
        return self::SUCCESS;
    }
}
