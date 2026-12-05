<?php

// Tracing overhead on a workload shaped like id-backend's POST /orders/checkout
// (CheckoutOrderHandler): validate, create the order in a transaction with 8 items,
// apply a coupon, take 2 payments, finish (stock events, billing) and run 3 sync jobs.
// Queries are real (sqlite in memory), so the span count matches what a trace would hold.
// Run: php bench/checkout.php           (all modes, comparison table)
//      php bench/checkout.php <mode>    (one mode, JSON line)

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/bootstrap.php';

ini_set('memory_limit', '2G');

use Blackbox\Http\Middleware\TraceRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Monolog\Handler\NullHandler;

class SyncStockJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public string $orderId) {}

    public function handle(): void
    {
        DB::table('stock_movements')->where('order_id', $this->orderId)->count();
        DB::table('orders')->where('id', $this->orderId)->update(['synced' => 1]);
    }
}

if (! isset($argv[1])) {
    $rows = [];
    foreach (BENCH_MODES as $mode) {
        fwrite(STDERR, "== $mode\n");
        $out = [];
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$mode.' 2>&1', $out, $code);
        $json = array_values(array_filter($out, fn ($l) => $l !== '' && $l[0] === '{'));
        if ($code !== 0 || ! $json) {
            fwrite(STDERR, implode("\n", $out)."\n");
            exit(1);
        }
        $rows[$mode] = json_decode($json[0], true);
    }
    $base = $rows['off']['p50'];
    printf("PHP %s | queries/request: %d | iterations: %d\n\n", PHP_VERSION, $rows['off']['queries'], $rows['off']['iterations']);
    printf("%-10s %10s %10s %10s %12s %10s %10s\n", 'mode', 'p50 µs', 'p95 µs', 'mean µs', 'Δ p50 vs off', 'Δ %', 'flush µs');
    foreach (BENCH_MODES as $mode) {
        $r = $rows[$mode];
        printf("%-10s %10.0f %10.0f %10.0f %12s %10s %10s\n", $mode, $r['p50'], $r['p95'], $r['mean'],
            $mode === 'off' ? '-' : sprintf('%+.0f', $r['p50'] - $base),
            $mode === 'off' ? '-' : sprintf('%+.1f%%', ($r['p50'] - $base) / $base * 100),
            $r['flush'] === null ? '-' : sprintf('%.0f', $r['flush']));
    }
    exit(0);
}

$mode = $argv[1];
[$app, $provider, $path] = bench_boot($mode, 'blackbox-bench-checkout');
$app['config']->set('queue.default', 'sync');
$app['config']->set('logging.default', 'null');
$app['config']->set('logging.channels.null', ['driver' => 'monolog', 'handler' => NullHandler::class]);

// Schema and seed data.
Schema::create('stores', fn ($t) => $t->string('id')->primary());
Schema::create('settings', function ($t) {
    $t->increments('id');
    $t->string('store_id');
    $t->string('key');
    $t->string('value');
});
Schema::create('customers', function ($t) {
    $t->increments('id');
    $t->string('name');
    $t->string('document');
});
Schema::create('permissions', function ($t) {
    $t->increments('id');
    $t->integer('user_id');
    $t->string('name');
});
Schema::create('registers', function ($t) {
    $t->increments('id');
    $t->string('store_id');
    $t->boolean('open');
});
Schema::create('products', function ($t) {
    $t->increments('id');
    $t->string('store_id');
    $t->string('name');
    $t->decimal('price');
    $t->integer('stock');
});
Schema::create('modifiers', function ($t) {
    $t->increments('id');
    $t->integer('product_id');
    $t->string('name');
});
Schema::create('orders', function ($t) {
    $t->string('id')->primary();
    $t->string('store_id');
    $t->integer('customer_id');
    $t->string('status');
    $t->decimal('total');
    $t->decimal('paid')->default(0);
    $t->integer('correlative')->nullable();
    $t->boolean('synced')->default(false);
});
Schema::create('order_items', function ($t) {
    $t->increments('id');
    $t->string('order_id');
    $t->integer('product_id');
    $t->integer('qty');
    $t->decimal('price');
});
Schema::create('stock_movements', function ($t) {
    $t->increments('id');
    $t->string('order_id');
    $t->integer('product_id');
    $t->integer('qty');
});
Schema::create('payments', function ($t) {
    $t->increments('id');
    $t->string('order_id');
    $t->string('method');
    $t->decimal('amount');
});
Schema::create('payment_methods', function ($t) {
    $t->increments('id');
    $t->string('code');
});
Schema::create('coupons', function ($t) {
    $t->increments('id');
    $t->string('code');
    $t->decimal('discount');
    $t->integer('used')->default(0);
});
Schema::create('coupon_redemptions', function ($t) {
    $t->increments('id');
    $t->string('order_id');
    $t->integer('coupon_id');
});
Schema::create('billing_documents', function ($t) {
    $t->increments('id');
    $t->string('order_id');
    $t->string('series');
    $t->integer('number');
});
Schema::create('sequences', function ($t) {
    $t->string('name')->primary();
    $t->integer('value');
});

DB::table('stores')->insert(['id' => 'store-1']);
foreach (['currency' => 'PEN', 'igv' => '18', 'stock_control' => '1'] as $k => $v) {
    DB::table('settings')->insert(['store_id' => 'store-1', 'key' => $k, 'value' => $v]);
}
DB::table('customers')->insert(array_map(fn ($i) => ['name' => "Cliente $i", 'document' => (string) (10000000 + $i)], range(1, 50)));
DB::table('permissions')->insert([['user_id' => 7, 'name' => 'orders.create'], ['user_id' => 7, 'name' => 'orders.finish']]);
DB::table('registers')->insert(['store_id' => 'store-1', 'open' => true]);
DB::table('products')->insert(array_map(fn ($i) => ['store_id' => 'store-1', 'name' => "Producto $i", 'price' => 10 + $i % 40, 'stock' => 1_000_000], range(1, 200)));
DB::table('modifiers')->insert(array_map(fn ($i) => ['product_id' => $i, 'name' => 'Extra'], range(1, 200)));
DB::table('payment_methods')->insert([['code' => 'cash'], ['code' => 'card']]);
DB::table('coupons')->insert(['code' => 'PROMO10', 'discount' => 5]);
DB::table('sequences')->insert(['name' => 'order', 'value' => 0]);

$queries = 0;
$app['events']->listen(QueryExecuted::class, function () use (&$queries) {
    $queries++;
});

$workload = function (Request $request) {
    // Validation (CPU only; the real rules also hit the DB).
    $data = Validator::make($request->json()->all(), [
        'customer_id' => 'required|integer', 'items' => 'required|array|min:1', 'items.*.product_id' => 'required|integer',
        'items.*.qty' => 'required|integer|min:1', 'payments' => 'array', 'payments.*.payment.method' => 'string', 'payments.*.payment.amount' => 'numeric', 'finish' => 'boolean',
    ])->validate();

    // Phase 1: create. Context lookups, product reads, then the transactional write.
    DB::table('stores')->where('id', 'store-1')->first();
    DB::table('settings')->where('store_id', 'store-1')->get();
    DB::table('customers')->where('id', $data['customer_id'])->first();
    DB::table('permissions')->where('user_id', 7)->get();
    DB::table('registers')->where('store_id', 'store-1')->where('open', true)->first();

    $ids = array_column($data['items'], 'product_id');
    $products = DB::table('products')->whereIn('id', $ids)->get()->keyBy('id');
    foreach ($data['items'] as $item) {
        DB::table('modifiers')->where('product_id', $item['product_id'])->get();
        DB::table('products')->where('id', $item['product_id'])->value('stock');
    }

    $orderId = (string) Str::uuid();
    $total = 0;
    DB::transaction(function () use ($data, $products, $orderId, &$total) {
        $correlative = DB::table('sequences')->where('name', 'order')->value('value') + 1;
        DB::table('sequences')->where('name', 'order')->update(['value' => $correlative]);
        foreach ($data['items'] as $item) {
            $total += $products[$item['product_id']]->price * $item['qty'];
        }
        DB::table('orders')->insert(['id' => $orderId, 'store_id' => 'store-1', 'customer_id' => $data['customer_id'],
            'status' => 'created', 'total' => $total, 'correlative' => $correlative]);
        foreach ($data['items'] as $item) {
            DB::table('order_items')->insert(['order_id' => $orderId, 'product_id' => $item['product_id'], 'qty' => $item['qty'], 'price' => $products[$item['product_id']]->price]);
            DB::table('products')->where('id', $item['product_id'])->decrement('stock', $item['qty']);
            DB::table('stock_movements')->insert(['order_id' => $orderId, 'product_id' => $item['product_id'], 'qty' => -$item['qty']]);
        }
        DB::table('orders')->where('id', $orderId)->update(['total' => $total]);
    });
    Log::info('order created', ['order' => $orderId, 'items' => count($data['items']), 'total' => $total]);

    // Coupon phase.
    $coupon = DB::table('coupons')->where('code', 'PROMO10')->first();
    DB::table('coupon_redemptions')->insert(['order_id' => $orderId, 'coupon_id' => $coupon->id]);
    DB::table('coupons')->where('id', $coupon->id)->increment('used');
    DB::table('orders')->where('id', $orderId)->update(['total' => $total - $coupon->discount]);
    Log::info('coupon applied', ['order' => $orderId, 'coupon' => 'PROMO10']);

    // Payment phase: two payments.
    foreach ($data['payments'] as $payment) {
        DB::table('payment_methods')->where('code', $payment['payment']['method'])->first();
        DB::table('payments')->insert(['order_id' => $orderId, 'method' => $payment['payment']['method'], 'amount' => $payment['payment']['amount']]);
        DB::table('orders')->where('id', $orderId)->increment('paid', $payment['payment']['amount']);
    }
    Log::info('order paid', ['order' => $orderId]);

    // Finish: reload, billing document, stock events, background work.
    $order = DB::table('orders')->where('id', $orderId)->first();
    DB::table('order_items')->where('order_id', $orderId)->get();
    DB::transaction(function () use ($orderId) {
        DB::table('orders')->where('id', $orderId)->update(['status' => 'finished']);
        $number = DB::table('sequences')->where('name', 'order')->value('value');
        DB::table('billing_documents')->insert(['order_id' => $orderId, 'series' => 'B001', 'number' => $number]);
    });
    foreach ($data['items'] as $item) {
        DB::table('stock_movements')->where('order_id', $orderId)->where('product_id', $item['product_id'])->first();
    }
    for ($i = 0; $i < 3; $i++) {
        SyncStockJob::dispatch($orderId);
    }
    Log::info('order finished', ['order' => $orderId, 'correlative' => $order->correlative]);

    return new Response(json_encode(['stage' => 'finished', 'data' => ['order' => $orderId, 'correlative' => $order->correlative]]), 201, ['Content-Type' => 'application/json']);
};

mt_srand(7);
$route = new Route('POST', 'api/v6/orders/checkout', fn () => null);
$headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.str_repeat('x', 40), 'HTTP_X_SESSION_ID' => 'sess-1', 'HTTP_I_STORE' => 'store-1'];
$make = function () use ($route, $headers) {
    $items = array_map(fn () => ['product_id' => mt_rand(1, 200), 'qty' => mt_rand(1, 3)], range(1, 8));
    $request = Request::create('/api/v6/orders/checkout', 'POST', [], [], [], $headers, json_encode([
        'customer_id' => mt_rand(1, 50), 'items' => $items, 'finish' => true,
        'payments' => [['payment' => ['method' => 'cash', 'amount' => 20]], ['payment' => ['method' => 'card', 'amount' => 30]]],
    ]));
    $request->setRouteResolver(fn () => $route);

    return $request;
};

$middleware = $app->make(TraceRequest::class);
$iterations = $mode === 'sdk-flush' ? 200 : 500;

for ($i = 0; $i < 30; $i++) {
    $r = $make();
    $middleware->terminate($r, $middleware->handle($r, $workload));
}
$provider?->forceFlush();

$queries = 0;
$times = [];
$flushes = [];
for ($i = 0; $i < $iterations; $i++) {
    $r = $make();
    $start = hrtime(true);
    $response = $middleware->handle($r, $workload);
    $times[] = (hrtime(true) - $start) / 1000;
    $middleware->terminate($r, $response);

    if ($mode === 'sdk-flush') {
        $start = hrtime(true);
        $provider->forceFlush();
        $flushes[] = (hrtime(true) - $start) / 1000;
    }
}
$provider?->forceFlush();

sort($times);
sort($flushes);
echo json_encode([
    'mode' => $mode, 'iterations' => $iterations, 'queries' => intdiv($queries, $iterations),
    'p50' => $times[intdiv(count($times), 2)], 'p95' => $times[(int) (count($times) * 0.95)],
    'mean' => array_sum($times) / count($times), 'flush' => $flushes ? $flushes[intdiv(count($flushes), 2)] : null,
])."\n";

$provider?->shutdown();
@unlink($path);
