<?php

namespace App\Repository;

use App\Entity\AiSystemPrompt;
use App\Service\Ai\DefaultAiSystemPrompt;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AiSystemPrompt>
 */
class AiSystemPromptRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AiSystemPrompt::class);
    }

    /**
     * Retourne le prompt unique (créé avec le défaut s’il n’existe pas encore).
     */
    public function getSingleton(): AiSystemPrompt
    {
        $existing = $this->findOneBy([], ['id' => 'ASC']);
        if ($existing instanceof AiSystemPrompt) {
            return $existing;
        }

        $prompt = new AiSystemPrompt();
        $prompt->setContent(DefaultAiSystemPrompt::text());
        $this->getEntityManager()->persist($prompt);
        $this->getEntityManager()->flush();

        return $prompt;
    }
}
