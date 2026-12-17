<?php

use App\Domain\Payroll\PayrollRuns;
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
    || $argc !== 4) {
    fwrite(STDERR, "An isolated MySQL test database is required.\n");
    exit(1);
}

CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-04-30T08:00:00Z'));
$actor = User::query()->findOrFail((int) $argv[1]);
DB::connection()->getPdo();
echo "ready\n";
if (trim((string) fgets(STDIN)) !== 'go') {
    exit(1);
}
echo "starting\n";
try {
    $run = $app->make(PayrollRuns::class)->transition($actor, (int) $argv[2], 'finalize', ['expected_version' => (int) $argv[3]]);
    echo "200:{$run['id']}:{$run['version']}\n";
} catch (HttpExceptionInterface $e) {
    echo $e->getStatusCode().":conflict\n";
}
