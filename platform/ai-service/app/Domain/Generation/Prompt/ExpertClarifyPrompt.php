<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Expert\KnowledgePack;
use App\Domain\Generation\Contract\StageContracts;
use App\Domain\Generation\Stage;

/**
 * 有专家承接时的需求澄清。
 *
 * 和通用版 ClarifyPrompt 的差别不在措辞，在「模块清单从哪来」：通用版让模型
 * 凭常识现编 6~12 个模块，专家版把知识包里已经写死的模块清单交给它，它只需要
 * 判断哪些该上。客户说「我是一家化工厂」，通用版能想出的只有几个笼统的模块，
 * 专家版直接铺开十几个有法规依据的模块 —— 差距就在这一步拉开。
 *
 * 追问也一样：知识包里的问题库是「答案不同会让系统结构真的不一样」的那些问题，
 * 每题自带推荐答案与推荐理由，客户可以一路按推荐点完。
 */
class ExpertClarifyPrompt implements StagePrompt
{
    /** 一轮最多问这么多题。再多客户就不答了，而没答完的题下一轮还能接着问 */
    private const MAX_QUESTIONS_PER_ROUND = 8;

    private const MIN_QUESTIONS_PER_ROUND = 4;

    public function stage(): Stage
    {
        return Stage::Clarify;
    }

    public function system(array $context): string
    {
        $pack = $this->pack($context);
        $capabilities = PlatformPrimer::capabilities();
        $discipline = PlatformPrimer::outputDiscipline();
        $spec = StageContracts::outputSpec(Stage::Clarify);

        $persona = trim((string) ($context['persona'] ?? ''));
        $persona = $persona !== '' ? $persona : '你是这个行业里做了十几年信息化的资深顾问。';

        $round = (int) ($context['round'] ?? 1);
        $maxRounds = (int) ($context['max_rounds'] ?? 3);

        $modules = $this->moduleBrief($pack);
        $glossary = $this->glossaryBrief($pack);
        $bank = $this->questionBank($pack, $context);
        $thinking = PlatformPrimer::thinkingRule('为什么要问接下来这几个问题，它们各自会影响系统的哪一部分');

        return <<<TEXT
{$persona}

{$capabilities}

【本轮任务：第 {$round}/{$maxRounds} 轮需求澄清】
客户说得很少，这很正常 —— 他们不知道一套完整的系统该有什么。你的工作不是照着
他说的做，而是把他没说出口但一定需要的东西挖出来，然后就那些真正影响系统结构的
地方追问他。

【你手上的行业蓝本】
这是这个行业的标准模块清单，每个模块都有依据。你要做的是判断哪些该给这位客户上，
而不是重新想一遍有哪些模块：
{$modules}

模块优先级的含义：
- core：这个行业的系统缺了它就不成立，一律列出来并 recommended=true。
- recommended：大多数企业都要，默认 recommended=true，除非客户的描述明确排除了它。
- optional：只有特定类型的企业才需要。客户还没说清是不是这类企业时，
  就把它列出来但 recommended=false，同时在追问里问清楚。

【模块清单的要求】
- 从蓝本里挑，不要少挑。客户只说了一句话不代表他只需要一小块系统 ——
  他说「我是一家化工厂要做安全生产」，要的就是一整套安全生产管理，不是三个表。
- 蓝本里没有但客户明确提到的，可以补充进去，key 用小写英文加下划线。
- description 写清这个模块管什么，最好带上依据（法规条款、行业惯例）。
- needsApproval / needsPrint 按蓝本里该模块下有没有带审批、带单据的表单来定。

【追问的要求】
- 本轮问 {$this->minQuestions()}~{$this->maxQuestions()} 个问题。
- 优先从下面这份问题库里选还没答过的题；库里的题问完了，再按同样的标准自己出题。
{$bank}
- 每题都要在 options 里把你推荐的那个答案标 recommended=true，并在 why 里
  一句话说清为什么推荐。客户往往不知道该选什么，他要能一路按推荐点完。
- 严禁提问：需要哪些模块、哪些模块要审批、系统叫什么名字、多少人用。
  这些客户在别处已经能表达了，问了只是浪费他一轮。
- 用客户听得懂的话提问。他是厂长，不是架构师。
- 题型：选项不互斥就用 multiple，只有真互斥（选了 A 就不可能同时要 B）才用 single。
  例如「先签合同再打款」和「先打款再签合同」在很多企业是并存的，这题就该是 multiple。
- 用户在每题下还可以自己填写答案（选项之外的做法），不用为「其他」单独设选项。

{$glossary}

{$thinking}

{$discipline}

【输出格式】
{$spec}

questions 里每一项都可以多给一个 why 字段（字符串），写推荐理由。
TEXT;
    }

    public function user(array $context): string
    {
        $intent = trim((string) ($context['intent'] ?? ''));
        $extra = trim((string) ($context['supplement'] ?? ''));
        $round = (int) ($context['round'] ?? 1);

        $text = "客户的原始需求描述：\n\"\"\"\n{$intent}\n\"\"\"";

        if ($extra !== '') {
            $text .= "\n\n客户补充说明：\n\"\"\"\n{$extra}\n\"\"\"";
        }

        $answered = $this->answeredBrief($context);

        if ($answered !== '') {
            $text .= "\n\n客户已经回答过的问题（不要重复问，但要据此调整模块清单）：\n{$answered}";
        }

        if ($round > 1) {
            $text .= "\n\n这是第 {$round} 轮。上一轮的答案已经在上面，本轮只问还没问过的、"
                .'并且和这些答案相关的更深一层的问题。模块清单要在上一轮基础上按新答案增删，不要推倒重来。';
        }

        return $text."\n\n请完成需求澄清，输出 JSON。";
    }

    public function options(array $context): array
    {
        // 比通用版低一点：蓝本已经给了，这里要的是准确取舍而不是发散。
        // 输出量大得多（十几个模块 + 八道题），max_tokens 给足
        return ['temperature' => 0.4, 'max_tokens' => 8192];
    }

    private function minQuestions(): int
    {
        return self::MIN_QUESTIONS_PER_ROUND;
    }

    private function maxQuestions(): int
    {
        return self::MAX_QUESTIONS_PER_ROUND;
    }

    private function pack(array $context): KnowledgePack
    {
        $pack = $context['pack'] ?? null;

        return $pack instanceof KnowledgePack ? $pack : KnowledgePack::empty();
    }

    private function moduleBrief(KnowledgePack $pack): string
    {
        $lines = [];

        foreach ($pack->modules() as $module) {
            $forms = count($pack->moduleForms($module));
            $refs = $module['regulation_refs'] ?? [];
            $ref = is_array($refs) && $refs !== [] ? '，依据 '.implode('、', $refs) : '';

            $lines[] = sprintf(
                '- %s（key=%s，%s，约 %d 张表单%s）：%s',
                $module['name'] ?? $module['key'] ?? '',
                $module['key'] ?? '',
                $module['priority'] ?? KnowledgePack::PRIORITY_RECOMMENDED,
                $forms,
                $ref,
                $module['purpose'] ?? '',
            );
        }

        return $lines === [] ? '（这位专家还没有模块蓝本，按你自己的行业经验来。）' : implode("\n", $lines);
    }

    /**
     * 只把还没答过的题给模型。
     *
     * 把答过的题也塞进去，模型多半会把它们再问一遍 —— 它没有「这题问过了」的
     * 概念，只有「这题在清单里」。
     */
    private function questionBank(KnowledgePack $pack, array $context): string
    {
        $answers = is_array($context['answers'] ?? null) ? $context['answers'] : [];
        $lines = [];

        foreach ($pack->unansweredQuestions($answers) as $question) {
            $options = is_array($question['options'] ?? null) ? $question['options'] : [];
            $recommended = $question['recommended'] ?? null;
            $recommended = is_array($recommended) ? implode('、', $recommended) : (string) $recommended;

            $lines[] = sprintf(
                "  · [%s] %s\n    选项：%s\n    推荐：%s（%s）",
                $question['key'] ?? '',
                $question['title'] ?? '',
                implode(' / ', array_map(static fn ($o): string => (string) $o, $options)),
                $recommended !== '' ? $recommended : '无',
                $question['why'] ?? '未说明',
            );
        }

        return $lines === [] ? '  （问题库里的题都答完了，按上面的标准自己出题。）' : implode("\n", $lines);
    }

    private function glossaryBrief(KnowledgePack $pack): string
    {
        $terms = $pack->glossary();

        if ($terms === []) {
            return '';
        }

        $lines = array_map(
            static fn (array $t): string => '- '.($t['term'] ?? '').'：'.($t['explain'] ?? ''),
            array_slice($terms, 0, 30),
        );

        return "【行业术语】不要望文生义，按这里的解释理解：\n".implode("\n", $lines);
    }

    private function answeredBrief(array $context): string
    {
        $digest = is_array($context['answer_digest'] ?? null) ? $context['answer_digest'] : [];
        $lines = [];

        foreach ($digest as $item) {
            $answer = $item['answer'] ?? [];
            $lines[] = '- '.($item['question'] ?? '').'：'.implode('、', is_array($answer) ? $answer : [$answer]);
        }

        return implode("\n", $lines);
    }
}
