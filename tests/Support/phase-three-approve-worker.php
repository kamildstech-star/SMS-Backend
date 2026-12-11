<?php

// Invoked only by the disposable MySQL concurrency test, with no server endpoint.
use App\Domain\Students\Admissions;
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
    || $argc !== 4) {
    fwrite(STDERR, "A disposable MySQL test database is required.\n");
    exit(1);
}

[, $actorId, $applicationId, $expectedVersion] = array_map(intval(...), $argv);
DB::connection()->getPdo();
$actor = User::query()->findOrFail($actorId);
echo "ready\n";
if (trim((string) fgets(STDIN)) !== 'go') {
    exit(1);
}
echo "starting\n";
try {
    $decision = $app->make(Admissions::class)->transition($actor, $applicationId, 'approve', ['expected_version' => $expectedVersion]);
    echo '200:'.$decision['student_id'].PHP_EOL;
} catch (HttpExceptionInterface $error) {
    echo $error->getStatusCode().':'.$applicationId.PHP_EOL;
}
