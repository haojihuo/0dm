<?php

namespace App\Domain\Expert;

use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Stage;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Newcube\Nacos\Api\ApiError;

/**
 * 把专家绑到会话上。
 *
 * 绑定要连版本一起记（expert_pack_version）：知识包会被人改、会出新版本，
 * 而一次生成从澄清到产物横跨十几分钟。中途换了版本，前半程按 v3 问的问题、
 * 后半程按 v4 铺的模块，出来的东西自己跟自己对不上。
 *
 * 只对 studio 会话生效。老向导的契约是「一句话 → 通用生成」，不路由也不注入，
 * 明天开会演示的就是它，一个字都不能变。
 */
class SessionExpert
{
    public function __construct(
        private readonly ExpertRouter $router,
        private readonly ExpertService $experts,
    ) {}

    /**
     * 会话建好之后自动判一次该交给谁。
     *
     * 路由失败不影响会话可用：ExpertRouter 内部已经把所有失败降级成「没匹配到」，
     * 这里拿到的最差情况就是一个 expert_id 为 null 的结果，照常走通用生成。
     */
    public function autoRoute(AiGenSession $session): AiGenSession
    {
        if (! $session->isStudio()) {
            return $session;
        }

        $result = $this->router->route($session->company_id, (string) $session->intent_text);

        return $this->bind($session, $result['expert_id'], $result);
    }

    /**
     * 手动指定专家（新建时手选，或事后换人）。
     *
     * @param  int|null  $expertId  null 表示明确不用专家，走通用生成
     */
    public function choose(AiGenSession $session, ?int $expertId): AiGenSession
    {
        $this->assertStudio($session);
        $this->assertNotTooLate($session);

        if ($expertId === null) {
            return $this->bind($session, null, [
                'expert_code' => null,
                'expert_id' => null,
                'expert_name' => null,
                'confidence' => 1.0,
                'reason' => '由用户指定为通用生成。',
                'system_type' => $session->routing_json['system_type'] ?? null,
                'source' => 'manual',
            ]);
        }

        $expert = $this->experts->find($session->company_id, $expertId);

        if (! $expert->isActive()) {
            throw new HttpResponseException(
                ApiError::json('EXPERT_NOT_FOUND', 'ai.expert_not_found', 404)
            );
        }

        return $this->bind($session, $expert->id, [
            'expert_code' => $expert->code,
            'expert_id' => $expert->id,
            'expert_name' => $expert->name,
            // 人选的就是对的，没有置信度可言
            'confidence' => 1.0,
            'reason' => '由用户手动指定。',
            'system_type' => $session->routing_json['system_type'] ?? null,
            'source' => 'manual',
        ]);
    }

    /** 换专家的截止线：目录一旦确认，后面的一切都长在这套模块上了 */
    private function assertNotTooLate(AiGenSession $session): void
    {
        if ($session->stage->index() > Stage::Outline->index()) {
            throw StageConflictException::expertLocked();
        }
    }

    private function assertStudio(AiGenSession $session): void
    {
        if (! $session->isStudio()) {
            throw StageConflictException::studioOnly();
        }
    }

    /**
     * @param  array<string, mixed>  $routing
     */
    private function bind(AiGenSession $session, ?int $expertId, array $routing): AiGenSession
    {
        $version = null;

        if ($expertId !== null) {
            $version = AiExpert::query()->find($expertId)?->currentPack()?->version;
        }

        $session->update([
            'expert_id' => $expertId,
            'expert_pack_version' => $version,
            'routing_json' => $routing + ['pack_version' => $version, 'routed_at' => now()->toIso8601String()],
        ]);

        return $session->refresh();
    }
}
