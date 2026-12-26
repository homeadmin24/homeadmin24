<?php

declare(strict_types=1);

namespace App\Service\Hga;

use App\Entity\Dokument;
use App\Entity\HgaQualityFeedback;
use App\Repository\HgaQualityFeedbackRepository;
use App\Service\AI\ClaudeProvider;
use App\Service\OllamaService;
use Psr\Log\LoggerInterface;

/**
 * Rule-based quality checks for HGA documents with an optional AI explanation.
 *
 * The rules alone decide status and severity. The AI text is informational.
 *
 * @phpstan-type LegacyCheck array{category: string, severity: 'critical'|'high'|'medium'|'low', status: 'pass'|'fail'|'warning', message: string, details: array<array-key, mixed>}
 * @phpstan-type AiExplanation array{summary: string, confidence: float|null, issues_found: list<array<string, string>>}
 */
class HgaQualityCheckService
{
    public function __construct(
        private HgaQualityFeedbackRepository $feedbackRepository,
        private OllamaService $ollamaService,
        private ClaudeProvider $claudeProvider,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Run comprehensive quality checks on HGA document.
     *
     * @param Dokument $dokument            The HGA document to check
     * @param string   $provider            'ollama' or 'claude'
     * @param bool     $includeUserFeedback Whether to include recent user-reported issues in AI context
     *
     * @return array{
     *   status: 'pass'|'warning'|'critical',
     *   provider: string,
     *   processing_time: float,
     *   checks: list<LegacyCheck>,
     *   ai_analysis: AiExplanation|null,
     *   user_feedback_injected: int
     * }
     */
    public function runQualityChecks(
        Dokument $dokument,
        string $provider = 'ollama',
        bool $includeUserFeedback = true,
    ): array {
        $startTime = microtime(true);

        // Get structured HGA data
        $hgaData = $dokument->getHgaData();
        if (!$hgaData) {
            throw new \InvalidArgumentException('Document has no HGA data');
        }

        // Run rule-based checks
        $checks = [];
        $checks = array_merge($checks, $this->checkDataCompleteness($hgaData));
        $checks = array_merge($checks, $this->checkCalculationPlausibility($hgaData));
        $checks = array_merge($checks, $this->checkCompliance($hgaData));

        // The rule-based checks alone determine the status.
        $status = $this->determineOverallStatus($checks);

        // Get recent user feedback for AI context
        $userFeedback = $includeUserFeedback && null !== $dokument->getWeg()
            ? $this->feedbackRepository->getRecentIssuesForWeg($dokument->getWeg(), 10)
            : [];

        // The AI only explains the result, it cannot change it.
        $aiAnalysis = $this->runAIAnalysis(
            $hgaData,
            $checks,
            $provider,
            $userFeedback
        );

        $processingTime = microtime(true) - $startTime;

        return [
            'status' => $status,
            'provider' => $provider,
            'processing_time' => $processingTime,
            'checks' => $checks,
            'ai_analysis' => $aiAnalysis,
            'user_feedback_injected' => \count($userFeedback),
        ];
    }

    /**
     * Get debug prompt for a document (without running AI analysis).
     * Useful for debugging and prompt engineering.
     */
    public function getDebugPrompt(Dokument $dokument): string
    {
        // Get structured HGA data
        $hgaData = $dokument->getHgaData();
        if (!$hgaData) {
            throw new \InvalidArgumentException('Document has no HGA data');
        }

        // Run rule-based checks
        $checks = [];
        $checks = array_merge($checks, $this->checkDataCompleteness($hgaData));
        $checks = array_merge($checks, $this->checkCalculationPlausibility($hgaData));
        $checks = array_merge($checks, $this->checkCompliance($hgaData));

        // Get recent user feedback
        $userFeedback = null !== $dokument->getWeg()
            ? $this->feedbackRepository->getRecentIssuesForWeg($dokument->getWeg(), 10)
            : [];

        // Build and return prompt
        return $this->buildAIPrompt($hgaData, $checks, $userFeedback);
    }

    /**
     * Check data completeness (critical issues).
     *
     * @param array<array-key, mixed> $hgaData
     *
     * @return list<LegacyCheck>
     */
    private function checkDataCompleteness(array $hgaData): array
    {
        $checks = [];

        // Check 1: External costs data
        $heatingShare = $hgaData['external_costs']['heating']['unit_share'] ?? 0.0;
        $waterShare = $hgaData['external_costs']['water']['unit_share'] ?? 0.0;

        if (0.0 === $heatingShare && 0.0 === $waterShare) {
            $checks[] = [
                'category' => 'data_completeness',
                'severity' => 'high',
                'status' => 'fail',
                'message' => 'Keine externen Kosten (Heizung/Wasser) vorhanden',
                'details' => [
                    'recommendation' => 'Bitte Heiz- und Wasserkostendaten nachtragen',
                ],
            ];
        }

        // Check 2: Payment data completeness
        $payments = $hgaData['payments'] ?? [];
        $paymentsIst = $payments['ist'] ?? 0.0;

        if (0.0 === $paymentsIst) {
            $checks[] = [
                'category' => 'data_completeness',
                'severity' => 'critical',
                'status' => 'fail',
                'message' => 'Keine Zahlungsdaten vorhanden (Ist = 0 EUR)',
                'details' => [
                    'recommendation' => 'Bitte Zahlungen erfassen',
                ],
            ];
        }

        // Check 3: Payment count plausibility for this single unit
        // (12 monthly payments + optional: 1 prior year settlement + up to 2 special assessments)
        $paymentsCount = $payments['count'] ?? 0;
        $year = $hgaData['year'] ?? null;

        if ($paymentsCount > 0 && $year) {
            // Expected for ONE unit: 12 monthly payments + optional settlements/special assessments
            $expectedMinPayments = 10; // At least 10 monthly payments (allow some missing)
            $expectedMaxPayments = 16; // 12 monthly + 1 settlement + up to 2 special assessments + buffer

            if ($paymentsCount < $expectedMinPayments) {
                $checks[] = [
                    'category' => 'data_completeness',
                    'severity' => 'medium',
                    'status' => 'warning',
                    'message' => \sprintf(
                        'Zu wenige Zahlungen für diese Einheit: %d vorhanden, mindestens %d erwartet',
                        $paymentsCount,
                        $expectedMinPayments
                    ),
                    'details' => [
                        'actual_count' => $paymentsCount,
                        'expected_min' => $expectedMinPayments,
                        'expected_typical' => 12,
                        'year' => $year,
                        'recommendation' => \sprintf(
                            'Erwartete Zahlungen für diese Einheit: 12 Monatszahlungen, plus eventuell Nachzahlungen/Sonderumlagen. Tatsächlich: %d Zahlungen gefunden.',
                            $paymentsCount
                        ),
                    ],
                ];
            } elseif ($paymentsCount > $expectedMaxPayments) {
                $checks[] = [
                    'category' => 'data_completeness',
                    'severity' => 'low',
                    'status' => 'warning',
                    'message' => \sprintf(
                        'Ungewöhnlich viele Zahlungen für diese Einheit: %d vorhanden, normalerweise 12-16',
                        $paymentsCount
                    ),
                    'details' => [
                        'actual_count' => $paymentsCount,
                        'expected_max' => $expectedMaxPayments,
                        'expected_typical' => 12,
                        'year' => $year,
                        'recommendation' => 'Prüfen Sie ob Doppelbuchungen vorliegen oder Zahlungen aus anderen Jahren versehentlich zugeordnet wurden',
                    ],
                ];
            }
        }

        // Check 4: All checks passed
        if (empty($checks)) {
            $checks[] = [
                'category' => 'data_completeness',
                'severity' => 'low',
                'status' => 'pass',
                'message' => 'Datenqualität: Vollständig',
                'details' => [],
            ];
        }

        return $checks;
    }

    /**
     * Check calculation plausibility.
     *
     * @param array<array-key, mixed> $hgaData
     *
     * @return list<LegacyCheck>
     */
    private function checkCalculationPlausibility(array $hgaData): array
    {
        $checks = [];

        // Check 1: Individual costs should be reasonable percentage of WEG total
        $einheitCosts = $hgaData['costs']['total'] ?? 0.0;
        $wegCosts = $hgaData['weg_totals']['gesamtkosten'] ?? 0.0;
        $meaPercentage = $hgaData['einheit']['mea'] ?? 0.0;

        if ($wegCosts > 0 && $meaPercentage > 0) {
            $actualPercentage = ($einheitCosts / $wegCosts) * 100;
            $deviation = abs($actualPercentage - $meaPercentage);

            // Allow 10% deviation for rounding and special distributions
            if ($deviation > 10) {
                $checks[] = [
                    'category' => 'calculation_plausibility',
                    'severity' => 'high',
                    'status' => 'fail',
                    'message' => \sprintf(
                        'Kostenanteil unplausibel: %.1f%% statt erwartete %.1f%% (MEA-Anteil)',
                        $actualPercentage,
                        $meaPercentage
                    ),
                    'details' => [
                        'actual_percentage' => $actualPercentage,
                        'expected_percentage' => $meaPercentage,
                        'deviation' => $deviation,
                        'recommendation' => 'Prüfen Sie die Kostenverteilungsschlüssel und MEA-Anteile',
                    ],
                ];
            }
        }

        // Check 2: Tax deduction limits (§35a EStG: max €1,200/year)
        $taxDeduction = $hgaData['tax_deductible']['tax_reduction'] ?? 0.0;
        if ($taxDeduction > 1200) {
            $checks[] = [
                'category' => 'calculation_plausibility',
                'severity' => 'critical',
                'status' => 'fail',
                'message' => \sprintf(
                    'Steuerermäßigung überschreitet gesetzliches Limit: %.2f EUR > 1.200 EUR',
                    $taxDeduction
                ),
                'details' => [
                    'amount' => $taxDeduction,
                    'legal_maximum' => 1200,
                    'recommendation' => 'Prüfen Sie die steuerlich absetzbaren Beträge',
                ],
            ];
        }

        // Check 3: Heating costs plausibility (suspiciously high)
        $heatingCosts = $hgaData['external_costs']['heating']['unit_share'] ?? 0.0;
        if ($heatingCosts > 5000) {
            $checks[] = [
                'category' => 'calculation_plausibility',
                'severity' => 'medium',
                'status' => 'warning',
                'message' => \sprintf(
                    'Heizkosten ungewöhnlich hoch: %.2f EUR',
                    $heatingCosts
                ),
                'details' => [
                    'amount' => $heatingCosts,
                    'recommendation' => 'Bitte prüfen Sie die Heizkostenabrechnungsdaten',
                ],
            ];
        }

        if (empty($checks)) {
            $checks[] = [
                'category' => 'calculation_plausibility',
                'severity' => 'low',
                'status' => 'pass',
                'message' => 'Berechnungen: Plausibel',
                'details' => [],
            ];
        }

        return $checks;
    }

    /**
     * Check compliance (§35a, distribution keys, etc.).
     *
     * @param array<array-key, mixed> $hgaData
     *
     * @return list<LegacyCheck>
     */
    private function checkCompliance(array $hgaData): array
    {
        $checks = [];

        // Check 1: Tax deductible amount should be ≤ 20% of eligible costs
        $taxDeductibleTotal = $hgaData['tax_deductible']['total'] ?? 0.0;
        $taxReduction = $hgaData['tax_deductible']['tax_reduction'] ?? 0.0;

        if ($taxDeductibleTotal > 0 && $taxReduction > 0) {
            $actualPercentage = ($taxReduction / $taxDeductibleTotal) * 100;

            // §35a: 20% of labor costs, so tax reduction should be ~20% of eligible costs
            if ($actualPercentage > 25) { // Allow small buffer
                $checks[] = [
                    'category' => 'compliance',
                    'severity' => 'medium',
                    'status' => 'warning',
                    'message' => \sprintf(
                        'Steuerermäßigung scheint zu hoch: %.1f%% von absetzbaren Kosten',
                        $actualPercentage
                    ),
                    'details' => [
                        'percentage' => $actualPercentage,
                        'expected_max' => 20,
                        'recommendation' => 'Prüfen Sie die Berechnung der steuerlich absetzbaren Arbeitskosten',
                    ],
                ];
            }
        }

        if (empty($checks)) {
            $checks[] = [
                'category' => 'compliance',
                'severity' => 'low',
                'status' => 'pass',
                'message' => 'Compliance: OK',
                'details' => [],
            ];
        }

        return $checks;
    }

    /**
     * Run AI analysis using selected provider.
     *
     * @param array<array-key, mixed>  $hgaData      Structured legacy HGA data
     * @param list<LegacyCheck>        $checks       Results from rule-based checks
     * @param string                   $provider     'ollama' or 'claude'
     * @param list<HgaQualityFeedback> $userFeedback Recent user-reported issues
     *
     * @return AiExplanation|null
     */
    private function runAIAnalysis(
        array $hgaData,
        array $checks,
        string $provider,
        array $userFeedback,
    ): ?array {
        try {
            // Build AI prompt
            $prompt = $this->buildAIPrompt($hgaData, $checks, $userFeedback);

            // Log operational metadata only, never document content or owner data.
            $this->logger->info('HGA Quality Check - AI Prompt', [
                'provider' => $provider,
                'prompt_length' => mb_strlen($prompt),
            ]);

            // Ollama (local LLM)
            if ('ollama' === $provider) {
                $response = $this->ollamaService->analyzeHgaQuality($prompt);

                // Log the response
                $this->logger->info('HGA Quality Check - AI Response', [
                    'provider' => $provider,
                    'response_received' => true,
                ]);

                return $this->explanationOnly($response);
            }

            // Claude (Anthropic API)
            if ('claude' === $provider) {
                if (!$this->claudeProvider->isAvailable()) {
                    $this->logger->warning('Claude provider is not available (check AI_CLAUDE_ENABLED and ANTHROPIC_API_KEY)');
                    throw new \RuntimeException('Claude provider is not available. Please check your configuration.');
                }

                $response = $this->claudeProvider->analyzeHgaQuality($prompt);

                // Log the response
                $this->logger->info('HGA Quality Check - AI Response', [
                    'provider' => $provider,
                    'response_received' => true,
                ]);

                return $this->explanationOnly($response);
            }

            // Helpful error for typos
            if ('olama' === $provider) {
                $this->logger->warning('Provider name typo detected: "olama" should be "ollama"');
                throw new \InvalidArgumentException('Invalid provider "olama". Did you mean "ollama"?');
            }

            // Unknown provider
            throw new \InvalidArgumentException(\sprintf('Unknown AI provider "%s". Supported: ollama, claude', $provider));
        } catch (\Exception $e) {
            $this->logger->error('AI analysis failed', [
                'provider' => $provider,
                'exception_class' => $e::class,
            ]);

            // Re-throw in debug mode to see what's happening
            if ($_ENV['APP_DEBUG'] ?? false) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * Keep only explanatory text. Any status, assessment or severity in the
     * provider answer is dropped, so it can neither be shown nor stored as a result.
     *
     * @param array<array-key, mixed> $response
     *
     * @return AiExplanation
     */
    private function explanationOnly(array $response): array
    {
        $confidence = $response['confidence'] ?? null;
        $issues = [];
        foreach (\is_array($response['issues_found'] ?? null) ? $response['issues_found'] : [] as $issue) {
            if (!\is_array($issue)) {
                continue;
            }
            $texts = [];
            foreach (['category', 'issue', 'details', 'recommendation'] as $field) {
                if (\is_string($issue[$field] ?? null)) {
                    $texts[$field] = $issue[$field];
                }
            }
            if ([] !== $texts) {
                $issues[] = $texts;
            }
        }

        return [
            'summary' => \is_string($response['summary'] ?? null) ? $response['summary'] : '',
            'confidence' => (\is_float($confidence) || \is_int($confidence)) && $confidence >= 0 && $confidence <= 1 ? (float) $confidence : null,
            'issues_found' => $issues,
        ];
    }

    /**
     * Build comprehensive AI prompt with context.
     *
     * @param array<array-key, mixed>  $hgaData
     * @param list<LegacyCheck>        $checks
     * @param list<HgaQualityFeedback> $userFeedback
     */
    private function buildAIPrompt(array $hgaData, array $checks, array $userFeedback): string
    {
        // Extract key data with fallbacks for different HGA data structures
        $einheit = $hgaData['einheit'] ?? [];
        $costs = $hgaData['costs'] ?? [];
        $payments = $hgaData['payments'] ?? [];
        $externalCosts = $hgaData['external_costs'] ?? [];
        $taxDeductible = $hgaData['tax_deductible'] ?? [];
        $wegTotals = $hgaData['weg_totals'] ?? [];

        // Handle nested cost structure
        $gesamtkosten = $costs['gesamtkosten'] ?? $costs['total'] ?? 0.0;
        $umlagefaehig = $costs['umlagefaehig']['total'] ?? $costs['umlagefaehig'] ?? 0.0;
        $nichtUmlagefaehig = $costs['nicht_umlagefaehig']['total'] ?? $costs['nicht_umlagefaehig'] ?? 0.0;
        $ruecklagen = $costs['ruecklagen']['total'] ?? $costs['ruecklagenzufuehrung'] ?? 0.0;
        $year = $hgaData['year'] ?? date('Y');

        // Handle external costs (may not exist)
        $heatingTotal = $externalCosts['heating']['total'] ?? 0.0;
        $heatingUnitShare = $externalCosts['heating']['unit_share'] ?? 0.0;
        $waterTotal = $externalCosts['water']['total'] ?? 0.0;
        $waterUnitShare = $externalCosts['water']['unit_share'] ?? 0.0;

        // Handle tax deductible (may not exist)
        $taxDeductibleTotal = $taxDeductible['total'] ?? 0.0;
        $taxReduction = $taxDeductible['tax_reduction'] ?? 0.0;

        // Handle payments
        $paymentsSoll = $payments['soll'] ?? 0.0;
        $paymentsIst = $payments['ist'] ?? 0.0;
        $paymentsDifferenz = $payments['differenz'] ?? 0.0;
        $paymentsStatus = $payments['status'] ?? 'Unbekannt';

        // Handle einheit fields
        $einheitNummer = $einheit['nummer'] ?? 'N/A';
        $einheitBeschreibung = $einheit['beschreibung'] ?? 'N/A';
        $einheitEigentuemer = $einheit['eigentuemer'] ?? 'N/A';
        $einheitMea = $einheit['mea'] ?? 'N/A';

        // Build failed checks list
        $failedChecks = array_filter($checks, static fn ($c) => 'pass' !== $c['status']);
        $failedChecksList = '';
        foreach ($failedChecks as $check) {
            $failedChecksList .= \sprintf(
                "- [%s] %s: %s\n",
                mb_strtoupper($check['severity']),
                $check['category'],
                $check['message']
            );
        }
        if (empty($failedChecksList)) {
            $failedChecksList = '(Keine automatisch erkannten Probleme)';
        }

        // Build user feedback context
        $userFeedbackContext = '';
        if (!empty($userFeedback)) {
            $userFeedbackContext = "\n\nWICHTIG - NUTZER HABEN DIESE FEHLER GEMELDET, DIE DU ERKENNEN SOLLST:\n\n";
            foreach ($userFeedback as $i => $feedback) {
                $userFeedbackContext .= \sprintf(
                    "Beispiel %d: %s\n  → %s\n\n",
                    $i + 1,
                    $feedback->getUserDescription(),
                    'false_negative' === $feedback->getUserFeedbackType()
                        ? 'Wurde nicht erkannt - bitte immer prüfen!'
                        : 'Neuer Check - bitte implementieren'
                );
            }
        }

        return <<<PROMPT
Erkläre das Ergebnis der regelbasierten Prüfung dieser Hausgeldabrechnung:{$userFeedbackContext}

EINHEIT:
- Nummer: {$einheitNummer}
- Beschreibung: {$einheitBeschreibung}
- Eigentümer: {$einheitEigentuemer}
- MEA-Anteil: {$einheitMea}

ABRECHNUNGSJAHR: {$year}

KOSTEN-ÜBERSICHT:
- Gesamtkosten Einheit: {$gesamtkosten} EUR
- Umlagefähig: {$umlagefaehig} EUR
- Nicht umlagefähig: {$nichtUmlagefaehig} EUR
- Rücklagenzuführung: {$ruecklagen} EUR

EXTERNE KOSTEN:
- Heizkosten gesamt: {$heatingTotal} EUR
- Heizkosten Einheit: {$heatingUnitShare} EUR
- Wasserkosten gesamt: {$waterTotal} EUR
- Wasserkosten Einheit: {$waterUnitShare} EUR

ZAHLUNGEN:
- Soll (Vorauszahlungen): {$paymentsSoll} EUR
- Ist (tatsächlich gezahlt): {$paymentsIst} EUR
- Differenz: {$paymentsDifferenz} EUR
- Status: {$paymentsStatus}

STEUERLICH ABSETZBAR (§35a EStG):
- Gesamt absetzbar: {$taxDeductibleTotal} EUR
- Steuerermäßigung: {$taxReduction} EUR

ERGEBNIS DER REGELBASIERTEN PRÜFUNG:
{$failedChecksList}

AUFGABE:
1. Erkläre die gemeldeten Probleme verständlich
2. Nenne weitere Auffälligkeiten nur als Hinweis, den ein Mensch prüfen muss
3. Gib konkrete Handlungsempfehlungen
4. Vergib keinen Prüfstatus, keine Gesamtbewertung und keinen Schweregrad. Darüber entscheiden allein die Regeln.

WICHTIG:
- Heizkosten sollten typisch zwischen €800-€2000 pro Einheit/Jahr liegen
- Wasserkosten typisch €200-€600 pro Person/Jahr
- Steuerermäßigung maximal 20% der Arbeitskosten, max €1200/Jahr
- MEA-Kostenanteil sollte ungefähr dem MEA-Prozentsatz entsprechen

Antworte NUR mit gültigem JSON:
{
    "confidence": 0.0-1.0,
    "issues_found": [
        {
            "category": "data_completeness" | "calculation" | "pattern" | "compliance",
            "issue": "Kurzbeschreibung",
            "details": "Ausführliche Erklärung",
            "recommendation": "Was sollte korrigiert werden"
        }
    ],
    "summary": "Erklärung des Prüfergebnisses in 2-3 Sätzen"
}
PROMPT;
    }

    /**
     * Determine overall status from check results.
     *
     * @param list<LegacyCheck> $checks
     *
     * @return 'pass'|'warning'|'critical'
     */
    private function determineOverallStatus(array $checks): string
    {
        $hasCritical = false;
        $hasHigh = false;
        $hasWarning = false;

        foreach ($checks as $check) {
            if ('fail' === $check['status']) {
                if ('critical' === $check['severity']) {
                    $hasCritical = true;
                } elseif ('high' === $check['severity']) {
                    $hasHigh = true;
                }
            } elseif ('warning' === $check['status']) {
                $hasWarning = true;
            }
        }

        if ($hasCritical) {
            return 'critical';
        }
        if ($hasHigh || $hasWarning) {
            return 'warning';
        }

        return 'pass';
    }
}
