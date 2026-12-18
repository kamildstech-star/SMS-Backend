<?php

use App\Domain\Inventory\InventoryLedger;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$connection = config('database.connections.mysql');
if (! $app->environment('testing')
    || config('database.default') !== 'mysql'
    || ! filter_var(env('SMS_ALLOW_MYSQL_TESTS', false), FILTER_VALIDATE_BOOLEAN)
    || ! in_array($connection['host'] ?? null, ['127.0.0.1', 'localhost', '::1'], true)
    || ! preg_match('/\Asms_test(?:_[a-z0-9_]+)?\z/', (string) ($connection['database'] ?? ''))
    || ! empty($connection['url'])
    || ! empty($connection['unix_socket'])
    || $argc !== 5) {
    fwrite(STDERR, "An isolated MySQL test database is required.\n");
    exit(1);
}
$actor = User::query()->findOrFail((int) $argv[1]);
DB::connection()->getPdo();
echo "ready\n";
if (trim((string) fgets(STDIN)) !== 'go') {
    exit(1);
}
echo "starting\n";
try {
    $result = $app->make(InventoryLedger::class)->move($actor, (int) $argv[2], ['kind' => 'issue', 'quantity' => 6,
        'reason' => $argv[3], 'request_key' => $argv[4]]);
    echo ($result['created'] ? '201' : '200').':'.$result['data']['id']."\n";
} catch (HttpExceptionInterface $e) {
    echo $e->getStatusCode().":conflict\n";
}
