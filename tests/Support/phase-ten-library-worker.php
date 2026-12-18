<?php

use App\Domain\Library\LibraryDesk;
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
    || $argc !== 5) {
    fwrite(STDERR, "An isolated MySQL test database is required.\n");
    exit(1);
}
CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-12-01T10:00:00Z'));
$actor = User::query()->findOrFail((int) $argv[1]);
DB::connection()->getPdo();
echo "ready\n";
if (trim((string) fgets(STDIN)) !== 'go') {
    exit(1);
}
echo "starting\n";
try {
    $result = $app->make(LibraryDesk::class)->issue($actor, ['copy_id' => (int) $argv[2],
        'borrower_kind' => 'staff', 'borrower_id' => (int) $argv[3], 'client_key' => $argv[4]]);
    echo ($result['created'] ? '201' : '200').':'.$result['data']['id']."\n";
} catch (HttpExceptionInterface $e) {
    echo $e->getStatusCode().":conflict\n";
}
