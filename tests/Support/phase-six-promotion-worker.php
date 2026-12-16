<?php

// Disposable MySQL suite worker; not exposed through HTTP.
use App\Domain\Promotions\Promotions;
use App\Models\User;
use Carbon\CarbonImmutable;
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
    || $argc !== 3) {
    fwrite(STDERR, "An isolated MySQL test database is required.\n");
    exit(1);
}
config(['app.key' => 'base64:'.base64_encode(hash('sha256', 'Synthetic promotion process-test key only', true))]);
CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-04-01T09:00:00+05:00'));
$actor = User::query()->findOrFail((int) $argv[1]);
$payload = json_decode(base64_decode($argv[2], true), true, flags: JSON_THROW_ON_ERROR);
DB::connection()->getPdo();
echo "ready\n";
if (trim((string) fgets(STDIN)) !== 'go') {
    exit(1);
}
echo "starting\n";
try {
    [$batch, $created] = $app->make(Promotions::class)->execute($actor, $payload);
    echo ($created ? '201:' : '200:').$batch['id'].':'.$batch['rows'][0]['target_enrollment_id'].PHP_EOL;
} catch (HttpExceptionInterface $e) {
    echo $e->getStatusCode().':conflict'.PHP_EOL;
}
