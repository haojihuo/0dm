<?php

namespace Tests\Unit;

use App\Domain\Forms\FormDashboardQueryService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class DashboardDateEmptyFilterTest extends TestCase
{
    public function test_mongo_date_filters_exclude_null_and_keep_end_of_cutoff_day(): void
    {
        try {
            $manager = new \MongoDB\Driver\Manager('mongodb://127.0.0.1:27017', [], ['serverSelectionTimeoutMS' => 500]);
            $manager->executeCommand('admin', new \MongoDB\Driver\Command(['ping' => 1]));
        } catch (\Throwable) {
            $this->markTestSkipped('本地 MongoDB 不可用');
        }

        $tz = new \DateTimeZone('Asia/Shanghai');
        $at = static function (string $value) use ($tz): \MongoDB\BSON\UTCDateTime {
            return new \MongoDB\BSON\UTCDateTime(
                (new \DateTimeImmutable($value, $tz))->getTimestamp() * 1000
            );
        };
        $documents = [
            ['id' => '01', 'root_values' => ['day' => $at('2026-01-01 00:00:00')]],
            ['id' => '02', 'root_values' => ['day' => $at('2026-01-15 08:00:00')]],
            ['id' => '03', 'root_values' => ['day' => $at('2026-02-01 12:00:00')]],
            ['id' => '04', 'root_values' => ['day' => $at('2026-02-10 00:00:00')]],
            ['id' => '05', 'root_values' => ['day' => $at('2026-02-20 18:30:00')]],
            ['id' => '06', 'root_values' => ['day' => $at('2026-02-27 00:00:00')]],
            ['id' => '07', 'root_values' => ['day' => $at('2026-02-28 23:59:59')]],
            ['id' => '08', 'root_values' => ['day' => $at('2026-03-01 00:00:00')]],
            ['id' => '09', 'root_values' => ['day' => $at('2026-03-15 10:00:00')]],
            ['id' => '10', 'root_values' => ['day' => null]],
        ];
        $onOrBefore = ['01', '02', '03', '04', '05', '06', '07'];

        $this->assertSame($onOrBefore, $this->matched($manager, $documents, 'lte', ['2026-02-28']));
        $this->assertSame($onOrBefore, $this->matched($manager, $documents, 'between', ['', '2026-02-28']));
        $this->assertSame(['08', '09'], $this->matched($manager, $documents, 'between', ['2026-03-01', '']));
        $this->assertSame(['03', '04', '05', '06', '07'], $this->matched($manager, $documents, 'between', ['2026-02-01', '2026-02-28']));
        $this->assertSame(['08', '09'], $this->matched($manager, $documents, 'gt', ['2026-02-28']));
        $this->assertSame(['07', '08', '09'], $this->matched($manager, $documents, 'gte', ['2026-02-28']));
        $this->assertSame(['01', '02', '03', '04', '05', '06'], $this->matched($manager, $documents, 'lt', ['2026-02-28']));
        $this->assertSame(['10'], $this->matched($manager, $documents, 'is_empty', null));
        $this->assertSame(['01', '02', '03', '04', '05', '06', '07', '08', '09'], $this->matched($manager, $documents, 'is_not_empty', null));
        $this->assertSame(
            ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10'],
            $this->matched($manager, $documents, 'lte', [''])
        );
        $this->assertSame(
            ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10'],
            $this->matched($manager, $documents, 'between', ['', ''])
        );
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @return list<string>
     */
    private function matched(\MongoDB\Driver\Manager $manager, array $documents, string $operator, mixed $value): array
    {
        $ref = new ReflectionMethod(FormDashboardQueryService::class, 'buildSingleFilterCondition');
        $ref->setAccessible(true);
        $service = (new \ReflectionClass(FormDashboardQueryService::class))->newInstanceWithoutConstructor();
        $condition = $ref->invoke($service, 'day', $operator, $value, 'datetime');
        $pipeline = [
            ['$documents' => $documents],
        ];
        if ($condition !== []) {
            $pipeline[] = ['$match' => $condition];
        }
        $pipeline[] = ['$sort' => ['id' => 1]];
        $cursor = $manager->executeCommand('admin', new \MongoDB\Driver\Command([
            'aggregate' => 1,
            'pipeline' => $pipeline,
            'cursor' => new \stdClass(),
        ]));
        $ids = [];
        foreach ($cursor as $document) {
            $ids[] = $document->id;
        }

        return $ids;
    }
}
