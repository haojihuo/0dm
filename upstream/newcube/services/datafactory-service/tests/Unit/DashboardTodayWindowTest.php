<?php

namespace Tests\Unit;

use App\Services\Dashboard\DashboardOutputFilterCompiler;
use App\Services\Flow\FieldTypeToMysql;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;

class DashboardTodayWindowTest extends TestCase
{
    public function test_today_and_yesterday_ignore_php_timezone_at_shanghai_dawn(): void
    {
        $connection = $this->connection();
        if ($connection === null) {
            $this->markTestSkipped('本地 MySQL 不可用');
        }

        $connection->statement('CREATE TEMPORARY TABLE dashboard_today_window (
            id varchar(16) primary key,
            d datetime null
        )');
        foreach ([
            ['y-end', '2026-11-08 23:59:59'],
            ['t-start', '2026-11-09 00:00:00'],
            ['t-end', '2026-11-09 23:59:59'],
            ['n-start', '2026-11-10 00:00:00'],
        ] as [$id, $value]) {
            $connection->insert('INSERT INTO dashboard_today_window (id, d) VALUES (?, ?)', [$id, $value]);
        }
        $connection->insert('INSERT INTO dashboard_today_window (id, d) VALUES (?, ?)', ['empty', null]);

        $dawn = new \DateTimeImmutable('2026-11-08 17:30:00', new \DateTimeZone('UTC'));
        $compiler = new DashboardOutputFilterCompiler;
        $types = ['d' => FieldTypeToMysql::TYPE_DATETIME];
        $previous = date_default_timezone_get();
        try {
            foreach (['UTC', 'Pacific/Auckland', 'America/Los_Angeles'] as $zone) {
                date_default_timezone_set($zone);
                $today = $connection->table('dashboard_today_window');
                $compiler->apply($today, [[
                    'field_code' => 'd',
                    'operator' => 'today',
                ]], $types, $dawn);
                $yesterday = $connection->table('dashboard_today_window');
                $compiler->apply($yesterday, [[
                    'field_code' => 'd',
                    'operator' => 'yesterday',
                ]], $types, $dawn);

                $this->assertSame(['t-end', 't-start'], $today->orderBy('id')->pluck('id')->all());
                $this->assertSame(['y-end'], $yesterday->orderBy('id')->pluck('id')->all());
                $this->assertContains('2026-11-09 00:00:00', $today->getBindings());
                $this->assertContains('2026-11-10 00:00:00', $today->getBindings());
                $this->assertContains('2026-11-08 00:00:00', $yesterday->getBindings());
                $this->assertContains('2026-11-09 00:00:00', $yesterday->getBindings());
                $this->assertStringContainsString('is not null', strtolower($today->toSql()));
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }

    private function connection(): ?Connection
    {
        $envFile = dirname(__DIR__, 3).'/forms-service/.env';
        if (! is_file($envFile)) {
            return null;
        }
        $env = file_get_contents($envFile);
        preg_match('/^DB_PASSWORD=(.*)$/m', $env, $match);
        $password = trim($match[1] ?? '', " \t\"'");
        try {
            $capsule = new Capsule;
            $capsule->addConnection([
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'mysql',
                'username' => 'root',
                'password' => $password,
            ]);
            $connection = $capsule->getConnection();
            $connection->getPdo();

            return $connection;
        } catch (\Throwable) {
            return null;
        }
    }
}
