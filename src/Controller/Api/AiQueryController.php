<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Weg;
use App\Repository\WegRepository;
use App\Security\WegMembershipAccess;
use App\Service\AiQueryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/ai', name: 'api_ai_')]
#[IsGranted('ROLE_USER')]
class AiQueryController extends AbstractController
{
    public function __construct(
        private readonly AiQueryService $aiQueryService,
        private readonly WegRepository $wegRepository,
        private readonly WegMembershipAccess $wegAccess,
    ) {
    }

    /**
     * Answer with Ollama (local, DSGVO-compliant).
     *
     * POST /api/ai/query/ollama
     * Body: {"query": "Wie viel haben wir 2024 für Heizung ausgegeben?", "weg_id": 1}
     */
    #[Route('/query/ollama', name: 'query_ollama', methods: ['POST'])]
    public function queryOllama(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('ai_query', $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['success' => false, 'error' => 'Invalid CSRF token'], 403);
        }

        $data = json_decode($request->getContent(), true);

        if (!\is_array($data) || !\is_string($data['query'] ?? null) || '' === mb_trim($data['query'])) {
            return $this->json([
                'success' => false,
                'error' => 'Query parameter is required',
            ], 400);
        }

        $query = mb_trim($data['query']);
        $weg = $this->requestedWeg($request);
        if ($weg instanceof JsonResponse) {
            return $weg;
        }

        try {
            $result = $this->aiQueryService->answerWithOllama($query, $weg);

            return $this->json($result, $result['success'] ? 200 : 500);
        } catch (\Exception) {
            return $this->json([
                'success' => false,
                'error' => 'AI query failed',
            ], 500);
        }
    }

    /**
     * Answer with Claude (cloud API, dev-only).
     *
     * POST /api/ai/query/claude
     * Body: {"query": "Wie viel haben wir 2024 für Heizung ausgegeben?", "weg_id": 1}
     */
    #[Route('/query/claude', name: 'query_claude', methods: ['POST'])]
    public function queryClaude(Request $request): JsonResponse
    {
        // Only allow in development
        if ('dev' !== $_ENV['APP_ENV']) {
            return $this->json([
                'success' => false,
                'error' => 'Claude queries are only available in development environment',
            ], 403);
        }

        if (!$this->isCsrfTokenValid('ai_query', $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['success' => false, 'error' => 'Invalid CSRF token'], 403);
        }

        $data = json_decode($request->getContent(), true);

        if (!\is_array($data) || !\is_string($data['query'] ?? null) || '' === mb_trim($data['query'])) {
            return $this->json([
                'success' => false,
                'error' => 'Query parameter is required',
            ], 400);
        }

        $query = mb_trim($data['query']);
        $weg = $this->requestedWeg($request);
        if ($weg instanceof JsonResponse) {
            return $weg;
        }

        try {
            $result = $this->aiQueryService->answerWithClaude($query, $weg);

            return $this->json($result, $result['success'] ? 200 : 500);
        } catch (\Exception) {
            return $this->json([
                'success' => false,
                'error' => 'AI query failed',
            ], 500);
        }
    }

    /**
     * Compare answers from Ollama and Claude side-by-side.
     *
     * POST /api/ai/query/compare
     * Body: {"query": "Wie viel haben wir 2024 für Heizung ausgegeben?", "weg_id": 1}
     */
    #[Route('/query/compare', name: 'query_compare', methods: ['POST'])]
    public function queryCompare(Request $request): JsonResponse
    {
        // Only allow in development
        if ('dev' !== $_ENV['APP_ENV']) {
            return $this->json([
                'success' => false,
                'error' => 'Comparison queries are only available in development environment',
            ], 403);
        }

        if (!$this->isCsrfTokenValid('ai_query', $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['success' => false, 'error' => 'Invalid CSRF token'], 403);
        }

        $data = json_decode($request->getContent(), true);

        if (!\is_array($data) || !\is_string($data['query'] ?? null) || '' === mb_trim($data['query'])) {
            return $this->json([
                'success' => false,
                'error' => 'Query parameter is required',
            ], 400);
        }

        $query = mb_trim($data['query']);
        $weg = $this->requestedWeg($request);
        if ($weg instanceof JsonResponse) {
            return $weg;
        }

        try {
            $result = $this->aiQueryService->compareProviders($query, $weg);

            return $this->json($result);
        } catch (\Exception) {
            return $this->json([
                'success' => false,
                'error' => 'AI query failed',
            ], 500);
        }
    }

    /**
     * Rate an AI response (for learning).
     *
     * POST /api/ai/response/{id}/rate
     * Body: {"rating": "good", "weg_id": 1} or {"rating": "bad", "weg_id": 1}
     */
    #[Route('/response/{id}/rate', name: 'rate_response', methods: ['POST'])]
    public function rateResponse(int $id, Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('ai_rate', $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['success' => false, 'error' => 'Invalid CSRF token'], 403);
        }

        $weg = $this->requestedWeg($request);
        if ($weg instanceof JsonResponse) {
            return $weg;
        }

        $data = json_decode($request->getContent(), true);

        if (!\is_array($data) || !\in_array($data['rating'] ?? null, ['good', 'bad'], true)) {
            return $this->json([
                'success' => false,
                'error' => 'Rating must be "good" or "bad"',
            ], 400);
        }

        $success = $this->aiQueryService->rateResponse($id, $data['rating'], $weg);

        return $this->json([
            'success' => $success,
            'message' => $success ? 'Rating saved' : 'Response not found',
        ]);
    }

    /**
     * Legacy endpoint - defaults to Ollama.
     *
     * POST /api/ai/query with query and weg_id
     *
     * @deprecated Use /api/ai/query/ollama or /api/ai/query/claude
     */
    #[Route('/query', name: 'query', methods: ['POST'])]
    public function query(Request $request): JsonResponse
    {
        return $this->queryOllama($request);
    }

    /**
     * Get example queries for the UI.
     */
    #[Route('/query/examples', name: 'query_examples', methods: ['GET'])]
    public function getExamples(): JsonResponse
    {
        $examples = [
            [
                'category' => 'Kosten & Ausgaben',
                'queries' => [
                    'Wie viel haben wir 2024 für Heizung ausgegeben?',
                    'Was haben wir insgesamt 2024 ausgegeben?',
                    'Wie hoch waren die Hausmeisterkosten in 2024?',
                ],
            ],
            [
                'category' => 'Eigentümer',
                'queries' => [
                    'Hat Herr Müller alle Vorauszahlungen für 2024 bezahlt?',
                    'Welche Zahlungen gab es von Einheit 0003?',
                ],
            ],
            [
                'category' => 'Vergleich & Trends',
                'queries' => [
                    'Welche Kostenpositionen sind 2024 am stärksten gestiegen?',
                    'Wie haben sich die Heizkosten im Vergleich zum Vorjahr entwickelt?',
                    'Was kostet uns 2024 mehr als 2023?',
                ],
            ],
        ];

        return $this->json([
            'success' => true,
            'examples' => $examples,
        ]);
    }

    private function requestedWeg(Request $request): Weg|JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $wegId = \is_array($data) ? filter_var($data['weg_id'] ?? null, \FILTER_VALIDATE_INT) : false;
        if (false === $wegId || $wegId <= 0) {
            return $this->json(['success' => false, 'error' => 'A WEG selection is required'], 400);
        }

        $weg = $this->wegRepository->find($wegId);
        if (null === $weg || !\in_array($wegId, $this->wegAccess->readableWegIds(), true)) {
            return $this->json(['success' => false, 'error' => 'WEG not found'], 404);
        }

        return $weg;
    }
}
