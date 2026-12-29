<?php

namespace App\Service\Ai;

final class AiAdviceResult
{
    /**
     * @param array<string, mixed> $structured
     */
    public function __construct(
        public readonly string $model,
        public readonly string $text,
        public readonly array $structured,
        public readonly string $rawResponse,
    ) {
    }
}
