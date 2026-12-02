<?php

namespace Tests\Unit;

use App\Services\Dashboard\DashboardOutputFilterCompiler;
use App\Services\Flow\FieldTypeToMysql;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use PHPUnit\Framework\TestCase;

class DashboardDateEmptyFilterTest extends TestCase
{
    public function test_mysql_date_filters_exclude_null_and_keep_end_of_cutoff_day(): void
    {
        $connection = $this->connection();
        if ($connection === null) {
            $this->markTestSkipped('本地 MySQL 不可用');
        }

        $connection->statement('CREATE TEMPORARY TABLE dashboard_date_filter_sample (
            id varchar(8) primary key,
            d datetime null
        )');
        $rows = [
            ['01', '2026-01-01 00:00:00'],
            ['02', '2026-01-15 08:00:00'],
            ['03', '2026-02-01 12:00:00'],
            ['04', '2026-02-10 00:00:00'],
            ['05', '2026-02-20 18:30:00'],
            ['06', '2026-02-27 00:00:00'],
            ['07', '2026-02-28 23:59:59'],
            ['08', '2026-03-01 00:00:00'],
            ['09', '2026-03-15 10:00:00'],
        ];
        foreach ($rows as [$id, $value]) {
            $connection->insert('INSERT INTO dashboard_date_filter_sample (id, d) VALUES (?, ?)', [$id, $value]);
        }
        $connection->insert('INSERT INTO dashboard_date_filter_sample (id, d) VALUES (?, ?)', ['10', null]);

        $compiler = new DashboardOutputFilterCompiler;
        $types = ['d' => FieldTypeToMysql::TYPE_DATETIME];
        $onOrBefore = ['01', '02', '03', '04', '05', '06', '07'];

        $lte = $this->filtered($connection, $compiler, $types, 'lte', ['2026-02-28']);
        $endOnly = $this->filtered($connection, $compiler, $types, 'between', ['', '2026-02-28']);
        $startOnly = $this->filtered($connection, $compiler, $types, 'between', ['2026-03-01', '']);
        $both = $this->filtered($connection, $compiler, $types, 'between', ['2026-02-01', '2026-02-28']);
        $gt = $this->filtered($connection, $compiler, $types, 'gt', ['2026-02-28']);
        $gte = $this->filtered($connection, $compiler, $types, 'gte', ['2026-02-28']);
        $lt = $this->filtered($connection, $compiler, $types, 'lt', ['2026-02-28']);
        $empty = $this->filtered($connection, $compiler, $types, 'is_empty', []);
        $notEmpty = $this->filtered($connection, $compiler, $types, 'is_not_empty', []);
        $clearedLte = $this->filtered($connection, $compiler, $types, 'lte', ['']);
        $clearedBetween = $this->filtered($connection, $compiler, $types, 'between', ['', '']);

        $this->assertSame($onOrBefore, $lte->orderBy('id')->pluck('id')->all());
        $this->assertSame($onOrBefore, $endOnly->orderBy('id')->pluck('id')->all());
        $this->assertSame(['08', '09'], $startOnly->orderBy('id')->pluck('id')->all());
        $this->assertSame(['03', '04', '05', '06', '07'], $both->orderBy('id')->pluck('id')->all());
        $this->assertSame(['08', '09'], $gt->orderBy('id')->pluck('id')->all());
        $this->assertSame(['07', '08', '09'], $gte->orderBy('id')->pluck('id')->all());
        $this->assertSame(['01', '02', '03', '04', '05', '06'], $lt->orderBy('id')->pluck('id')->all());
        $this->assertSame(['10'], $empty->orderBy('id')->pluck('id')->all());
        $this->assertSame(['01', '02', '03', '04', '05', '06', '07', '08', '09'], $notEmpty->orderBy('id')->pluck('id')->all());
        $this->assertCount(10, $clearedLte->pluck('id')->all());
        $this->assertCount(10, $clearedBetween->pluck('id')->all());

        $sql = strtolower($lte->toSql());
        $this->assertStringContainsString('is not null', $sql);
        $this->assertStringContainsString('<', $sql);
        $this->assertStringNotContainsString('<>', $sql);
        $this->assertNotContains('', $lte->getBindings());
        $this->assertContains('2026-03-01 00:00:00', $lte->getBindings());
        $this->assertContains('2026-03-01 00:00:00', $endOnly->getBindings());
    }

    /**
     * @param  array<string, string>  $types
     * @param  list<string>|array<int, string>  $value
     */
    private function filtered(
        Connection $connection,
        DashboardOutputFilterCompiler $compiler,
        array $types,
        string $operator,
        array $value
    ): Builder {
        $query = $connection->table('dashboard_date_filter_sample');
        $compiler->apply($query, [[
            'field_code' => 'd',
            'operator' => $operator,
            'value' => $value,
        ]], $types);

        return $query;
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
