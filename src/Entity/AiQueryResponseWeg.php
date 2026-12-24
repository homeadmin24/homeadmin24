<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ai_query_response_weg')]
#[ORM\Index(name: 'IDX_AI_QUERY_RESPONSE_WEG_WEG', columns: ['weg_id'])]
final class AiQueryResponseWeg
{
    #[ORM\Id]
    #[ORM\OneToOne(inversedBy: 'tenantAssignment', targetEntity: AiQueryResponse::class)]
    #[ORM\JoinColumn(name: 'ai_query_response_id', onDelete: 'CASCADE')]
    private AiQueryResponse $response;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'CASCADE')]
    private Weg $weg;

    public function __construct(AiQueryResponse $response, Weg $weg)
    {
        $this->response = $response;
        $this->weg = $weg;
    }

    public function getResponse(): AiQueryResponse
    {
        return $this->response;
    }

    public function getWeg(): Weg
    {
        return $this->weg;
    }
}
