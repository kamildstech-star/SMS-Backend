<?php

// Only called from isolated local/CI MySQL tests, not routed via HTTP.
use App\Domain\Fees\FeeCollections;
use App\Domain\Fees\MonthlyFees;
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
    || $argc !== 4 || ! in_array($argv[3], ['issue', 'payment'], true)) {
    fwrite(STDERR, "An isolated MySQL test database is required.\n");
    exit(1);
}

$actor = User::query()->findOrFail((int) $argv[1]);
$input = json_decode(base64_decode($argv[2], true), true, flags: JSON_THROW_ON_ERROR);
DB::connection()->getPdo();
echo "ready\n";
if (trim((string) fgets(STDIN)) !== 'go') {
    exit(1);
}
echo "starting\n";
try {
    $id = $argv[3] === 'issue'
        ? $app->make(MonthlyFees::class)->generate($actor, $input)['invoice_ids'][0]
        : $app->make(FeeCollections::class)->postPayment($actor, $input)['id'];
    echo '200:'.$id.PHP_EOL;
} catch (ValidationException) {
    echo "422:validation\n";
} catch (HttpExceptionInterface $error) {
    echo $error->getStatusCode().':operation'.PHP_EOL;
}
