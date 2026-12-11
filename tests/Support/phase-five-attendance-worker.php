<?php

// Disposable MySQL feature-test worker, not exposed through HTTP.
use App\Domain\Attendance\AttendanceRegisters;
use App\Domain\Students\StudentRecords;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
    || $argc !== 5 || ! in_array($argv[1], ['create', 'submit', 'transfer'], true)) {
    fwrite(STDERR, "An isolated MySQL test database is required.\n");
    exit(1);
}
$action = $argv[1];
$actor = User::query()->findOrFail((int) $argv[2]);
$target = (int) $argv[3];
$payload = json_decode(base64_decode($argv[4], true), true, flags: JSON_THROW_ON_ERROR);
DB::connection()->getPdo();
echo "ready\n";
if (trim((string) fgets(STDIN)) !== 'go') {
    exit(1);
}
echo "starting\n";
try {
    $attendance = $app->make(AttendanceRegisters::class);
    if ($action === 'create') {
        [$register, $created] = $attendance->create($actor, $payload);
        echo '200:'.$register['session']['id'].':'.($created ? 'new' : 'replay').PHP_EOL;
    } elseif ($action === 'submit') {
        $register = $attendance->submit($actor, $target, $payload);
        echo '200:'.$register['session']['id'].':'.$register['session']['status'].PHP_EOL;
    } else {
        $app->make(StudentRecords::class)->transfer($actor, $target, $payload);
        echo "200:transferred\n";
    }
} catch (ValidationException) {
    echo "422:validation\n";
} catch (HttpExceptionInterface $e) {
    echo $e->getStatusCode().':operation'.PHP_EOL;
}
