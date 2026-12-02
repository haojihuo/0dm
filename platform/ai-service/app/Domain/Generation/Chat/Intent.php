<?php

namespace App\Domain\Generation\Chat;

final class Intent
{
    public const QUICK_EDIT = 'quick_edit';

    public const PROPOSAL = 'proposal_needed';

    public const QUESTION = 'question';

    public const CLARIFY = 'clarify_needed';

    public const ALL = [self::QUICK_EDIT, self::PROPOSAL, self::QUESTION, self::CLARIFY];

    public function __construct(
        public readonly string $kind,
        public readonly float $confidence,
        public readonly string $reason,
        public readonly string $reply = '',
        public readonly string $source = 'model',
    ) {}

    public function is(string $kind): bool
    {
        return $this->kind === $kind;
    }

    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'confidence' => $this->confidence,
            'reason' => $this->reason,
            'source' => $this->source,
        ];
    }
}
