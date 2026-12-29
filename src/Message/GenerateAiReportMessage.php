<?php

namespace App\Message;

final class GenerateAiReportMessage
{
    public function __construct(
        public readonly int $aiReportId,
        public readonly ?string $siteSection = null,
        public readonly ?string $pageTemplate = null,
        public readonly ?string $pageSetName = null,
        public readonly bool $steps = false,
    ) {
    }
}
