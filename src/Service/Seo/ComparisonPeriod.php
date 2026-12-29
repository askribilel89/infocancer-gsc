<?php

namespace App\Service\Seo;

/**
 * Période comparative déterministe : N jours récents vs N jours précédents.
 * Fin ancrée sur J-3 (retard GSC typique).
 */
final class ComparisonPeriod
{
    public function __construct(
        public readonly int $days,
        public readonly \DateTimeImmutable $currentStart,
        public readonly \DateTimeImmutable $currentEnd,
        public readonly \DateTimeImmutable $previousStart,
        public readonly \DateTimeImmutable $previousEnd,
    ) {
    }

    public static function fromDays(int $days, ?\DateTimeImmutable $anchorEnd = null): self
    {
        $days = max(1, min(90, $days));
        $currentEnd = $anchorEnd ?? new \DateTimeImmutable('-3 days');
        $currentStart = $currentEnd->modify(sprintf('-%d days', $days - 1));
        $previousEnd = $currentStart->modify('-1 day');
        $previousStart = $previousEnd->modify(sprintf('-%d days', $days - 1));

        return new self($days, $currentStart, $currentEnd, $previousStart, $previousEnd);
    }
}
