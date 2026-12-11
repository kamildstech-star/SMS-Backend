<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.$connection");
        $sqlite = $connection === 'sqlite'
            && ($database['database'] ?? null) === ':memory:'
            && empty($database['url']);
        $mysql = $connection === 'mysql'
            && filter_var(env('SMS_ALLOW_MYSQL_TESTS', false), FILTER_VALIDATE_BOOLEAN)
            && in_array($database['host'] ?? null, ['127.0.0.1', 'localhost', '::1'], true)
            && preg_match('/\Asms_test(?:_[a-z0-9_]+)?\z/', (string) ($database['database'] ?? ''))
            && empty($database['url'])
            && empty($database['unix_socket']);

        if (! $app->environment('testing') || (! $sqlite && ! $mysql)) {
            throw new LogicException('Tests require isolated SQLite memory or an explicitly enabled loopback sms_test MySQL database.');
        }

        return $app;
    }
}
