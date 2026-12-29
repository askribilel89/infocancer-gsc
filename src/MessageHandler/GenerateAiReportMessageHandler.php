<?php

namespace App\MessageHandler;

use App\Message\GenerateAiReportMessage;
use App\Service\Ai\AiReportGenerator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class GenerateAiReportMessageHandler
{
    public function __construct(
        private readonly AiReportGenerator $aiReportGenerator,
    ) {
    }

    public function __invoke(GenerateAiReportMessage $message): void
    {
        $this->aiReportGenerator->processQueued(
            $message->aiReportId,
            $message->siteSection,
            $message->pageTemplate,
            $message->pageSetName,
            $message->steps ?? false,
        );
    }
}
