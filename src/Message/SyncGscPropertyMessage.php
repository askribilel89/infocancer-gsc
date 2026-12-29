<?php

namespace App\Message;

final class SyncGscPropertyMessage
{
    public function __construct(
        public readonly int $propertyId,
        public readonly ?string $startDate = null,
        public readonly ?string $endDate = null,
        public readonly ?int $syncRunId = null,
    ) {
    }
}
