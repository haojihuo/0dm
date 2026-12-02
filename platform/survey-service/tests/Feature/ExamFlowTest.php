<?php

namespace Tests\Feature;

use App\Models\Survey;
use App\Models\SurveyResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExamFlowTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = ['X-Company-Id' => '2', 'X-User-Id' => '10', 'X-User-Name' => 'admin'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::fake(fn ($request) => str_contains($request->url(), '/internal/admin-perm/effective')
            ? Http::response(['permission_level' => 'admin'])
            : Http::response([], 404));
    }

    /** @return array<string, mixed> */
    private function examSchema(string $reveal = 'answers', int $timeLimit = 10): array
    {
        return [
            'title' => '考试',
            'exam' => ['enabled' => true, 'timeLimit' => $timeLimit, 'passScore' => 60, 'reveal' => $reveal],
            'questions' => [
                ['id' => 'q1', 'type' => 'radio', 'title' => '单选', 'required' => true,
                    'options' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']],
                    'exam' => ['score' => 20, 'answer' => 'b', 'explanation' => '选 B']],
                ['id' => 'q2', 'type' => 'checkbox', 'title' => '多选', 'required' => true,
                    'options' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B'], ['id' => 'c', 'label' => 'C']],
                    'exam' => ['score' => 20, 'answer' => ['a', 'b', 'zz'], 'partial' => true]],
                ['id' => 'q3', 'type' => 'judge', 'title' => '判断', 'required' => true, 'options' => [],
                    'exam' => ['score' => 20]],   // 无标准答案 → 不计分
                ['id' => 'q4', 'type' => 'text', 'title' => '填空', 'required' => true, 'exam' => ['score' => 20, 'answer' => 'Beijing|北京']],
                ['id' => 'q5', 'type' => 'blank', 'title' => '多项填空', 'required' => true,
                    'rows' => [['id' => 'r1', 'label' => '火警'], ['id' => 'r2', 'label' => '急救']],
                    'exam' => ['score' => 20, 'answer' => ['r1' => '119', 'r2' => ['120'], 'bad' => 'x'], 'partial' => true]],
                ['id' => 'q6', 'type' => 'number', 'title' => '数字', 'required' => true, 'props' => ['min' => 0, 'max' => 100, 'decimals' => 1],
                    'exam' => ['score' => 20, 'answer' => 42]],
                ['id' => 'q7', 'type' => 'scale', 'title' => '量表', 'required' => false, 'options' => []],
                ['id' => 'q8', 'type' => 'signature', 'title' => '签名', 'required' => false],
            ],
        ];
    }

    private function publish(array $schema, array $settings = []): Survey
    {
        $res = $this->withHeaders(self::ADMIN)->postJson('/api/v1/survey/surveys', ['schema' => $schema, 'settings' => $settings])->assertCreated();
        $id = $res->json('data.id');
        $this->withHeaders(self::ADMIN)->postJson("/api/v1/survey/surveys/{$id}/publish")->assertOk();

        return Survey::query()->findOrFail($id);
    }

    public function test_normalizes_new_types_and_exam_answers(): void
    {
        $s = $this->publish($this->examSchema());
        $qs = collect($s->schema['questions'])->keyBy('id');

        $this->assertSame(['正确', '错误'], array_column($qs['q3']['options'], 'label'));
        $this->assertCount(5, $qs['q7']['options']);
        $this->assertSame(['a', 'b'], $qs['q2']['exam']['answer']);            // 不存在的选项被丢弃
        $this->assertNull($qs['q3']['exam']['answer']);
        $this->assertSame(['Beijing', '北京'], $qs['q4']['exam']['answer']);
        $this->assertSame(['r1' => ['119'], 'r2' => ['120']], $qs['q5']['exam']['answer']);
        $this->assertSame(1, $qs['q6']['props']['decimals']);
        $this->assertArrayNotHasKey('exam', $qs['q7']);
        $this->assertTrue($s->schema['exam']['enabled']);
    }

    public function test_fill_payload_hides_answers(): void
    {
        $s = $this->publish($this->examSchema());
        $res = $this->getJson("/api/v1/survey-public/{$s->code}")->assertOk();

        $res->assertJsonPath('data.survey.exam.totalScore', 100)      // q3 无答案不计入：5 × 20
            ->assertJsonPath('data.survey.exam.timeLimit', 10);
        $q1 = collect($res->json('data.survey.questions'))->firstWhere('id', 'q1');
        $this->assertSame(['score' => 20], $q1['exam']);
        $q3 = collect($res->json('data.survey.questions'))->firstWhere('id', 'q3');
        $this->assertArrayNotHasKey('exam', $q3);
        $this->assertStringNotContainsString('选 B', $res->getContent());
        $this->assertStringNotContainsString('Beijing', $res->getContent());
    }

    public function test_scores_submission_and_reveals_answers(): void
    {
        $s = $this->publish($this->examSchema());
        $res = $this->postJson("/api/v1/survey-public/{$s->code}/responses", [
            'answers' => [
                'q1' => 'b',                              // 20
                'q2' => ['a'],                            // 少选 → 10
                'q3' => $s->schema['questions'][2]['options'][0]['id'],
                'q4' => '  beijing ',                     // 忽略大小写空白 → 20
                'q5' => ['r1' => '119', 'r2' => '110'],   // 一空对 → 10
                'q6' => '41.96',                          // 保留 1 位 → 42 → 20
            ],
        ])->assertCreated();

        $res->assertJsonPath('data.exam.score', 80)
            ->assertJsonPath('data.exam.total', 100)
            ->assertJsonPath('data.exam.passed', true)
            ->assertJsonPath('data.exam.counts.right', 3)
            ->assertJsonPath('data.exam.counts.partial', 2);
        $items = collect($res->json('data.exam.items'))->keyBy('id');
        $this->assertSame('partial', $items['q2']['status']);
        $this->assertSame('B', $items['q1']['correct']);
        $this->assertSame('选 B', $items['q1']['explanation']);
        $this->assertSame('火警：119；急救：120', $items['q5']['correct']);

        $r = SurveyResponse::query()->firstOrFail();
        $this->assertEquals(80, $r->score);
        $this->assertSame('right', $r->exam_result['q1']['status']);

        // 统计：成绩概览 + 正确率
        $stats = $this->withHeaders(self::ADMIN)->getJson("/api/v1/survey/surveys/{$s->id}/stats?fresh=1")->assertOk();
        $stats->assertJsonPath('data.exam.avg', 80)->assertJsonPath('data.exam.pass_rate', 100);
        $q1 = collect($stats->json('data.questions'))->firstWhere('id', 'q1');
        $this->assertEquals(100, $q1['exam']['correct_rate']);
        $q6 = collect($stats->json('data.questions'))->firstWhere('id', 'q6');
        $this->assertEquals(42, $q6['avg']);
    }

    public function test_reveal_modes(): void
    {
        $s = $this->publish($this->examSchema('score'));
        $answers = ['q1' => 'a', 'q2' => ['c'], 'q3' => $s->schema['questions'][2]['options'][1]['id'], 'q4' => 'x', 'q5' => ['r1' => '1', 'r2' => '2'], 'q6' => 1];
        $res = $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => $answers])->assertCreated();
        $res->assertJsonPath('data.exam.score', 0)->assertJsonPath('data.exam.passed', false);
        $this->assertArrayNotHasKey('items', $res->json('data.exam'));

        $s2 = $this->publish($this->examSchema('none'));
        $answers['q3'] = $s2->schema['questions'][2]['options'][1]['id'];
        $this->postJson("/api/v1/survey-public/{$s2->code}/responses", ['answers' => $answers])->assertCreated()->assertJsonPath('data.exam', null);
        $this->assertEquals(0, SurveyResponse::query()->where('survey_id', $s2->id)->value('score'));
    }

    public function test_timeout_submission_is_lenient_only_for_timed_exams(): void
    {
        $s = $this->publish($this->examSchema());
        // 没超时：缺必答 → 422
        $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => ['q1' => 'b']])->assertStatus(422);
        // 超时交卷：缺题不报错，非法答案丢弃
        $res = $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => ['q1' => 'b', 'q6' => 'abc'], 'timeout' => true])->assertCreated();
        $res->assertJsonPath('data.exam.score', 20)->assertJsonPath('data.timed_out', true);
        $r = SurveyResponse::query()->firstOrFail();
        $this->assertTrue($r->timed_out);
        $this->assertArrayNotHasKey('q6', $r->answers);

        // 不限时的考试不接受 timeout
        $s2 = $this->publish($this->examSchema('answers', 0));
        $this->postJson("/api/v1/survey-public/{$s2->code}/responses", ['answers' => ['q1' => 'b'], 'timeout' => true])->assertStatus(422);
    }

    public function test_new_type_validation_and_signature_upload(): void
    {
        $s = $this->publish(['title' => '登记', 'questions' => [
            ['id' => 'n', 'type' => 'number', 'title' => '年龄', 'required' => true, 'props' => ['min' => 18, 'max' => 60]],
            ['id' => 'b', 'type' => 'blank', 'title' => '联系人', 'required' => true, 'rows' => [['id' => 'r1', 'label' => '姓名'], ['id' => 'r2', 'label' => '电话']]],
            ['id' => 'j', 'type' => 'judge', 'title' => '同意吗', 'required' => true, 'options' => [['id' => 'y', 'label' => '是'], ['id' => 'n2', 'label' => '否'], ['id' => 'x', 'label' => '多余']]],
            ['id' => 'sig', 'type' => 'signature', 'title' => '签名', 'required' => true],
        ]]);
        $this->assertCount(2, $s->schema['questions'][2]['options']);

        $bad = $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => ['n' => 70, 'b' => ['r1' => '张三'], 'j' => 'x']])->assertStatus(422);
        $this->assertSame('不能大于 60', $bad->json('errors.n.0'));
        $this->assertSame('请填写全部空格', $bad->json('errors.b.0'));
        $this->assertSame('选项无效', $bad->json('errors.j.0'));
        $this->assertSame('此题为必答题', $bad->json('errors.sig.0'));

        // 签名只能是图片
        $this->post("/api/v1/survey-public/{$s->code}/files", ['question_id' => 'sig', 'file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])->assertStatus(422);
        $up = $this->post("/api/v1/survey-public/{$s->code}/files", ['question_id' => 'sig', 'file' => UploadedFile::fake()->image('sig.png', 300, 120)])->assertCreated();

        $ok = $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => [
            'n' => '30', 'b' => ['r1' => '张三', 'r2' => '13800000000'], 'j' => 'y', 'sig' => [$up->json('data')],
        ]])->assertCreated();
        $this->assertNull($ok->json('data.exam'));

        $list = $this->withHeaders(self::ADMIN)->getJson("/api/v1/survey/surveys/{$s->id}/responses")->assertOk();
        $this->assertSame('姓名：张三；电话：13800000000', $list->json('data.0.texts.b'));
        $this->assertSame('已签名', $list->json('data.0.texts.sig'));
        $this->assertSame(30, $list->json('data.0.answers.n'));
    }
}
