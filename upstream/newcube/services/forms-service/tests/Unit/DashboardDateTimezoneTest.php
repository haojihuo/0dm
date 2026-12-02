<?php

namespace Tests\Unit;

use App\Domain\Forms\FormDashboardQueryService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class DashboardDateTimezoneTest extends TestCase
{
    public function test_memory_naive_datetime_stays_on_shanghai_day(): void
    {
        $this->assertTrue($this->scalar('2024-02-28 23:59:59', 'eq', ['2024-02-28']));
        $this->assertFalse($this->scalar('2024-02-28 23:59:59', 'eq', ['2024-02-29']));
        $this->assertTrue($this->scalar('2024-02-28T23:59:59+08:00', 'eq', ['2024-02-28']));
        $this->assertTrue($this->scalar('2024-02-28T15:59:59.000Z', 'eq', ['2024-02-28']));
        $this->assertFalse($this->scalar('2024-02-28T15:59:59.000Z', 'eq', ['2024-02-29']));
        $this->assertTrue($this->scalar('2024-02-29T00:00:00Z', 'eq', ['2024-02-29']));
        $this->assertFalse($this->scalar('2024-02-29T00:00:00Z', 'eq', ['2024-02-28']));
        $this->assertTrue($this->scalar('2024-02-28 23:59:59', 'neq', ['2024-02-29']));
        $this->assertFalse($this->scalar('2024-02-29T00:00:00Z', 'neq', ['2024-02-29']));
        $this->assertTrue($this->scalar('2024-02-28 23:59:59', 'lte', ['2024-02-28']));
        $this->assertFalse($this->scalar('2024-02-29T00:00:00Z', 'lte', ['2024-02-28']));
        $this->assertTrue($this->scalar('2024-02-28 23:59:59', 'between', ['', '2024-02-28']));
        $this->assertFalse($this->scalar('2024-02-28 23:59:59', 'between', ['2024-02-29', '']));
    }

    public function test_mongo_naive_datetime_uses_shanghai_day_without_shifting_zoned_values(): void
    {
        $manager = $this->manager();
        $tz = new \DateTimeZone('Asia/Shanghai');
        $bson = new \MongoDB\BSON\UTCDateTime(
            (new \DateTimeImmutable('2024-02-28 23:59:59', $tz))->getTimestamp() * 1000
        );
        $documents = [
            ['id' => 'bson', 'root_values' => ['day' => $bson]],
            ['id' => 'naive', 'root_values' => ['day' => '2024-02-28 23:59:59']],
            ['id' => 'naive-t', 'root_values' => ['day' => '2024-02-28T23:59:59']],
            ['id' => 'offset', 'root_values' => ['day' => '2024-02-28T23:59:59+08:00']],
            ['id' => 'z-same', 'root_values' => ['day' => '2024-02-28T15:59:59.000Z']],
            ['id' => 'z-next', 'root_values' => ['day' => '2024-02-29T00:00:00Z']],
        ];
        $feb28 = ['bson', 'naive', 'naive-t', 'offset', 'z-same'];

        $eqFeb28 = $this->condition('eq', ['2024-02-28']);
        $encoded = json_encode($eqFeb28);
        $this->assertIsString($encoded);
        $this->assertStringContainsString('2024-02-28T00:00:00+08:00', $encoded);
        $this->assertStringContainsString('2024-02-29T00:00:00+08:00', $encoded);
        $this->assertStringNotContainsString('"$add"', $encoded);

        $this->assertSame($feb28, $this->matched($manager, $documents, 'eq', ['2024-02-28']));
        $this->assertSame(['z-next'], $this->matched($manager, $documents, 'eq', ['2024-02-29']));
        $this->assertSame($feb28, $this->matched($manager, $documents, 'neq', ['2024-02-29']));
        $this->assertSame($feb28, $this->matched($manager, $documents, 'lte', ['2024-02-28']));
        $this->assertSame($feb28, $this->matched($manager, $documents, 'lt', ['2024-02-29']));
        $this->assertSame(['z-next'], $this->matched($manager, $documents, 'gt', ['2024-02-28']));
        $this->assertSame(['z-next'], $this->matched($manager, $documents, 'gte', ['2024-02-29']));
        $this->assertSame($feb28, $this->matched($manager, $documents, 'between', ['', '2024-02-28']));
        $this->assertSame($feb28, $this->matched($manager, $documents, 'between', ['2024-02-28', '2024-02-28']));
        $this->assertSame(['z-next'], $this->matched($manager, $documents, 'between', ['2024-02-29', '']));

        $labels = $this->buckets($manager, $documents);
        $this->assertSame('2024-02-28', $labels['naive']);
        $this->assertSame('2024-02-28', $labels['naive-t']);
        $this->assertSame('2024-02-28', $labels['offset']);
        $this->assertSame('2024-02-28', $labels['z-same']);
        $this->assertSame('2024-02-28', $labels['bson']);
        $this->assertSame('2024-02-29', $labels['z-next']);
    }

    public function test_relative_today_uses_shanghai_day_and_same_parser(): void
    {
        $manager = $this->manager();
        $tz = new \DateTimeZone('Asia/Shanghai');
        $start = (new \DateTimeImmutable('now', $tz))->setTime(0, 0, 0);
        $yesterday = $start->modify('-1 day');
        $documents = [
            ['id' => 'yesterday', 'root_values' => ['day' => $yesterday->format('Y-m-d').' 23:59:59']],
            ['id' => 'start', 'root_values' => ['day' => $start->format('Y-m-d').' 00:00:00']],
            ['id' => 'end', 'root_values' => ['day' => $start->format('Y-m-d').' 23:59:59']],
            ['id' => 'z-start', 'root_values' => ['day' => $start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')]],
        ];
        $condition = $this->invoke('buildDateWindowCondition', ['root_values.day', 'today', 'datetime']);
        $encoded = json_encode($condition);
        $this->assertIsString($encoded);
        $this->assertStringContainsString($start->format('c'), $encoded);
        $this->assertStringContainsString('Asia\\/Shanghai', $encoded);

        $this->assertSame(['end', 'start', 'z-start'], $this->aggregate($manager, $documents, $condition));
    }

    public function test_today_and_yesterday_stay_on_shanghai_day_when_utc_is_previous_day(): void
    {
        $manager = $this->manager();
        $dawn = new \DateTimeImmutable('2026-11-08 17:30:00', new \DateTimeZone('UTC'));
        $shanghai = new \DateTimeZone('Asia/Shanghai');
        $documents = [
            ['id' => 'y-end', 'root_values' => ['day' => '2026-11-08 23:59:59']],
            ['id' => 't-start', 'root_values' => ['day' => '2026-11-09 00:00:00']],
            ['id' => 't-end', 'root_values' => ['day' => '2026-11-09 23:59:59']],
            ['id' => 'n-start', 'root_values' => ['day' => '2026-11-10 00:00:00']],
            ['id' => 'z-today', 'root_values' => ['day' => '2026-11-08T16:00:00Z']],
            ['id' => 'z-yesterday', 'root_values' => ['day' => '2026-11-08T15:59:59Z']],
            ['id' => 'offset-today', 'root_values' => ['day' => '2026-11-09T00:00:00+08:00']],
            ['id' => 'bson', 'root_values' => ['day' => new \MongoDB\BSON\UTCDateTime(
                (new \DateTimeImmutable('2026-11-09 00:00:00', $shanghai))->getTimestamp() * 1000
            )]],
            ['id' => 'empty', 'root_values' => ['day' => null]],
        ];
        $previous = date_default_timezone_get();
        try {
            foreach (['UTC', 'Pacific/Auckland', 'America/Los_Angeles'] as $zone) {
                date_default_timezone_set($zone);
                $today = $this->invoke('buildDateWindowCondition', ['root_values.day', 'today', 'datetime', $dawn]);
                $yesterday = $this->invoke('buildDateWindowCondition', ['root_values.day', 'yesterday', 'datetime', $dawn]);
                $todayJson = json_encode($today);
                $yesterdayJson = json_encode($yesterday);
                $this->assertIsString($todayJson);
                $this->assertIsString($yesterdayJson);
                $this->assertStringContainsString('2026-11-09T00:00:00+08:00', $todayJson);
                $this->assertStringContainsString('2026-11-10T00:00:00+08:00', $todayJson);
                $this->assertStringContainsString('2026-11-08T00:00:00+08:00', $yesterdayJson);
                $this->assertStringContainsString('2026-11-09T00:00:00+08:00', $yesterdayJson);
                $this->assertSame(
                    ['bson', 'offset-today', 't-end', 't-start', 'z-today'],
                    $this->aggregate($manager, $documents, $today)
                );
                $this->assertSame(
                    ['y-end', 'z-yesterday'],
                    $this->aggregate($manager, $documents, $yesterday)
                );
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }

    private function scalar(string $raw, string $operator, array $values): bool
    {
        return $this->invoke('scalarMatchesDateFilter', [$raw, $operator, $values]);
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @return list<string>
     */
    private function matched(\MongoDB\Driver\Manager $manager, array $documents, string $operator, mixed $value): array
    {
        return $this->aggregate($manager, $documents, $this->condition($operator, $value));
    }

    /**
     * @return array<string, mixed>
     */
    private function condition(string $operator, mixed $value): array
    {
        return $this->invoke('buildSingleFilterCondition', ['day', $operator, $value, 'datetime']);
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @param  array<string, mixed>  $condition
     * @return list<string>
     */
    private function aggregate(\MongoDB\Driver\Manager $manager, array $documents, array $condition): array
    {
        $cursor = $manager->executeCommand('admin', new \MongoDB\Driver\Command([
            'aggregate' => 1,
            'pipeline' => [
                ['$documents' => $documents],
                ['$match' => $condition],
                ['$sort' => ['id' => 1]],
            ],
            'cursor' => new \stdClass(),
        ]));
        $ids = [];
        foreach ($cursor as $document) {
            $ids[] = $document->id;
        }

        return $ids;
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @return array<string, string>
     */
    private function buckets(\MongoDB\Driver\Manager $manager, array $documents): array
    {
        $label = $this->invoke('dimensionBucketExpr', ['root_values.day', 'datetime', 'year_month_day', 'YYYY-MM-DD']);
        $cursor = $manager->executeCommand('admin', new \MongoDB\Driver\Command([
            'aggregate' => 1,
            'pipeline' => [
                ['$documents' => $documents],
                ['$project' => ['id' => 1, 'label' => $label]],
            ],
            'cursor' => new \stdClass(),
        ]));
        $labels = [];
        foreach ($cursor as $document) {
            $labels[$document->id] = $document->label;
        }

        return $labels;
    }

    private function manager(): \MongoDB\Driver\Manager
    {
        try {
            $manager = new \MongoDB\Driver\Manager('mongodb://127.0.0.1:27017', [], ['serverSelectionTimeoutMS' => 500]);
            $manager->executeCommand('admin', new \MongoDB\Driver\Command(['ping' => 1]));
        } catch (\Throwable) {
            $this->markTestSkipped('本地 MongoDB 不可用');
        }

        return $manager;
    }

    private function invoke(string $method, array $args): mixed
    {
        $ref = new ReflectionMethod(FormDashboardQueryService::class, $method);
        $ref->setAccessible(true);
        $service = (new \ReflectionClass(FormDashboardQueryService::class))->newInstanceWithoutConstructor();

        return $ref->invokeArgs($service, $args);
    }
}
