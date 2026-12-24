<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\AiQueryResponseRepository;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Service for interacting with local Ollama LLM.
 *
 * Ollama is an open-source tool to run large language models locally.
 * This service is only enabled in development environment.
 *
 * @see docs/core-system/ai_environment_configuration.md
 * @see docs/technical/ollama_learning_and_finetuning.md
 */
class OllamaService
{
    private const DEFAULT_TIMEOUT = 300; // 5 minutes for complex queries and model loading
    private const DEFAULT_TEMPERATURE = 0.1; // Low for factual extraction

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly AiQueryResponseRepository $responseRepository,
        private readonly string $ollamaUrl = 'http://ollama:11434',
        private readonly string $model = 'llama3.1:8b',
        private readonly bool $enabled = false,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Suggest Kostenkonto for payment categorization.
     *
     * @param string                        $bezeichnung         Payment description
     * @param string                        $partner             Partner/service provider name
     * @param float                         $betrag              Amount
     * @param list<array<array-key, mixed>> $historicalData      Historical payments for context
     * @param list<array<array-key, mixed>> $learningExamples    User corrections to learn from
     * @param list<array<array-key, mixed>> $availableKategorien Available cost accounts
     *
     * @return array<array-key, mixed> unvalidated decoded provider payload; consumers must validate fields
     */
    public function suggestKostenkonto(
        string $bezeichnung,
        string $partner,
        float $betrag,
        array $historicalData = [],
        array $learningExamples = [],
        array $availableKategorien = [],
    ): array {
        if (!$this->enabled) {
            throw new \RuntimeException('OllamaService is disabled in this environment');
        }

        if (!$this->isOllamaAvailable()) {
            throw new \RuntimeException('Ollama service is not available at ' . $this->ollamaUrl);
        }

        $prompt = $this->buildCategorizationPrompt(
            $bezeichnung,
            $partner,
            $betrag,
            $historicalData,
            $learningExamples,
            $availableKategorien
        );

        $response = $this->generate($prompt);

        return $this->extractJson($response);
    }

    /**
     * Check if Ollama service is reachable.
     */
    public function isOllamaAvailable(): bool
    {
        if (!$this->enabled) {
            return false;
        }

        try {
            $response = $this->httpClient->request('GET', $this->ollamaUrl . '/api/tags', [
                'timeout' => 2,
            ]);

            return 200 === $response->getStatusCode();
        } catch (\Exception $e) {
            $this->logger->warning('Ollama not available', [
                'exception_class' => $e::class,
            ]);

            return false;
        }
    }

    /**
     * Answer natural language query with context.
     *
     * @param array<array-key, mixed> $context
     */
    public function answerQuery(string $query, array $context): string
    {
        if (!$this->enabled) {
            throw new \RuntimeException('OllamaService is disabled in this environment');
        }

        if (!$this->isOllamaAvailable()) {
            throw new \RuntimeException('Ollama service is not available at ' . $this->ollamaUrl);
        }

        $prompt = $this->buildQueryPrompt($query, $context);

        return $this->generate($prompt);
    }

    /**
     * Extract invoice data from PDF text using AI.
     *
     * @param string $pdfText The extracted text from the PDF
     *
     * @return array{
     *   rechnungsnummer: ?string,
     *   betrag_mit_steuern: ?string,
     *   gesamt_mwst: ?string,
     *   datum_leistung: ?string,
     *   faelligkeitsdatum: ?string,
     *   arbeits_fahrtkosten: ?string,
     *   confidence: float,
     *   reasoning: string
     * }
     */
    public function extractInvoiceData(string $pdfText): array
    {
        if (!$this->enabled) {
            throw new \RuntimeException('OllamaService is disabled in this environment');
        }

        if (!$this->isOllamaAvailable()) {
            throw new \RuntimeException('Ollama service is not available at ' . $this->ollamaUrl);
        }

        // Increase PHP execution timeout for AI analysis
        set_time_limit(120);

        $prompt = $this->buildInvoiceExtractionPrompt($pdfText);

        // Use lower temperature for consistent extraction
        $response = $this->generate($prompt, ['temperature' => 0.1], timeout: 120);

        return $this->extractJson($response);
    }

    /**
     * Analyze HGA quality with AI.
     *
     * @param string $prompt The analysis prompt with complete HGA context
     *
     * @return array{
     *   overall_assessment: string,
     *   confidence: float,
     *   issues_found: array<array-key, mixed>,
     *   summary: string
     * }
     */
    public function analyzeHgaQuality(string $prompt): array
    {
        if (!$this->enabled) {
            throw new \RuntimeException('OllamaService is disabled in this environment');
        }

        if (!$this->isOllamaAvailable()) {
            throw new \RuntimeException('Ollama service is not available at ' . $this->ollamaUrl);
        }

        // Increase PHP execution timeout for AI analysis (can take 30-60 seconds)
        set_time_limit(120);

        // Use lower temperature for more consistent analysis
        $response = $this->generate($prompt, ['temperature' => 0.3], timeout: 120);

        return $this->extractJson($response);
    }

    /**
     * Core generation method.
     *
     * @param array<string, mixed> $options legacy provider options, not a validated canonical schema
     */
    private function generate(
        string $prompt,
        array $options = [],
        int $timeout = self::DEFAULT_TIMEOUT,
    ): string {
        $startTime = microtime(true);

        try {
            $response = $this->httpClient->request('POST', $this->ollamaUrl . '/api/generate', [
                'json' => [
                    'model' => $this->model,
                    'prompt' => $prompt,
                    'stream' => false,
                    'options' => array_merge([
                        'temperature' => self::DEFAULT_TEMPERATURE,
                        'top_p' => 0.9,
                    ], $options),
                ],
                'timeout' => $timeout,
            ]);

            $data = $response->toArray();
            $result = $data['response'] ?? '';

            $duration = microtime(true) - $startTime;

            // Log slow requests
            if ($duration > 10) {
                $this->logger->warning('Slow Ollama request', [
                    'duration' => $duration,
                    'prompt_length' => mb_strlen($prompt),
                    'model' => $this->model,
                ]);
            }

            $this->logger->info('Ollama request completed', [
                'duration' => $duration,
                'model' => $this->model,
            ]);

            return $result;
        } catch (\Exception $e) {
            $this->logger->error('Ollama request failed', [
                'exception_class' => $e::class,
                'model' => $this->model,
            ]);

            throw new \RuntimeException('Ollama request failed');
        }
    }

    /**
     * Extract JSON from LLM response.
     *
     * @return array<array-key, mixed> legacy payload, not field-schema validation
     */
    private function extractJson(string $response): array
    {
        // LLMs sometimes wrap JSON in markdown code blocks
        $response = preg_replace('/```json\s*|\s*```/', '', $response);
        $response = mb_trim($response);

        try {
            return json_decode($response, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // Fallback: try to find JSON in text
            if (preg_match('/\{.*\}/s', $response, $matches)) {
                try {
                    return json_decode($matches[0], true, 512, \JSON_THROW_ON_ERROR);
                } catch (\JsonException $e2) {
                    // Give up
                }
            }

            $this->logger->error('Could not extract JSON from Ollama response', [
                'response_length' => mb_strlen($response),
                'exception_class' => $e::class,
            ]);

            throw new \RuntimeException('Could not extract JSON from LLM response.');
        }
    }

    /**
     * Build AI prompt for payment categorization.
     *
     * @param list<array<array-key, mixed>> $historicalData
     * @param list<array<array-key, mixed>> $learningExamples
     * @param list<array<array-key, mixed>> $kategorien
     */
    private function buildCategorizationPrompt(
        string $bezeichnung,
        string $partner,
        float $betrag,
        array $historicalData,
        array $learningExamples,
        array $kategorien,
    ): string {
        $historicalStr = $this->formatHistoricalData($historicalData);
        $learningStr = $this->formatLearningExamples($learningExamples);
        $kategorienStr = $this->formatKategorien($kategorien);

        return <<<PROMPT
Du bist ein Experte für deutsche WEG-Buchhaltung und Zahlungskategorisierung.

Analysiere diese Bankbuchung und ordne sie der passendsten Kostenkonto-Kategorie zu:

BUCHUNGSDETAILS:
- Bezeichnung/Verwendungszweck: "{$bezeichnung}"
- Buchungspartner: "{$partner}"
- Betrag: {$betrag} EUR

{$learningStr}

{$historicalStr}

VERFÜGBARE KOSTENKONTEN:
{$kategorienStr}

KONTEXT & REGELN:
1. **LERNMUSTER HABEN PRIORITÄT**: Korrigierte Muster sind wichtiger als generische Regeln
2. "Abschlag" oder "Vorauszahlung" deutet auf wiederkehrende Betriebskosten hin
3. Ähnliche Buchungspartner + ähnlicher Betrag + ähnlicher Rhythmus → gleiche Kategorie wie historisch
4. Stadtwerke können Gas, Strom oder Wasser sein → Prüfe Historik und Lernmuster
5. Versicherungen haben meist jährliche Zahlungen
6. Hausmeister-Leistungen sind meist monatlich oder pro Einsatz

AUFGABE:
Analysiere alle Faktoren (Text, Betrag, Historik, Lernmuster) und empfehle das beste Kostenkonto.
Bevorzuge Lernmuster über generische Regeln.

Antworte NUR mit gültigem JSON in diesem Format:
{
    "kostenkonto": "043100",
    "confidence": 0.95,
    "reasoning": "Detaillierte Begründung warum dieses Kostenkonto gewählt wurde"
}
PROMPT;
    }

    /** @param list<array<array-key, mixed>> $historicalData */
    private function formatHistoricalData(array $historicalData): string
    {
        if (empty($historicalData)) {
            return '';
        }

        $str = "HISTORISCHE ZAHLUNGEN (ähnliche vergangene Buchungen):\n";
        foreach ($historicalData as $item) {
            $str .= \sprintf(
                "- %s: \"%s\" bei \"%s\" (%.2f EUR) → %s\n",
                $item['date'] ?? '',
                $item['purpose'] ?? '',
                $item['partner'] ?? '',
                $item['amount'] ?? 0.0,
                $item['kategorie'] ?? ''
            );
        }

        return $str . "\n";
    }

    /** @param list<array<array-key, mixed>> $learningExamples */
    private function formatLearningExamples(array $learningExamples): string
    {
        if (empty($learningExamples)) {
            return '';
        }

        $str = "⭐ GELERNTE MUSTER (aus Benutzerkorrekturen):\n";
        foreach ($learningExamples as $example) {
            $correctionNote = isset($example['was_corrected_from'])
                ? " (korrigiert von {$example['was_corrected_from']})"
                : '';

            $str .= \sprintf(
                "- \"%s\" bei \"%s\" (%.2f EUR) → %s%s\n",
                $example['bezeichnung'] ?? '',
                $example['partner'] ?? '',
                $example['betrag'] ?? 0.0,
                $example['kostenkonto'] . ' - ' . $example['bezeichnung_konto'],
                $correctionNote
            );
        }

        $str .= "\n⚠️ WICHTIG: Diese Muster wurden von Benutzern korrigiert und haben höchste Priorität!\n\n";

        return $str;
    }

    /** @param list<array<array-key, mixed>> $kategorien */
    private function formatKategorien(array $kategorien): string
    {
        if (empty($kategorien)) {
            // Fallback: common cost accounts
            return <<<KATEGORIEN
040100 - Hausmeisterkosten
041100 - Schornsteinfeger
041300 - Wartung Heizung
042000 - Wasser
042200 - Abwasser
043000 - Allgemeinstrom
043100 - Gas
043200 - Müllentsorgung
044000 - Brandschutz
045100 - Instandhaltung
046000 - Gebäudeversicherung
049000 - Nebenkosten Geldverkehr
050000 - Verwaltervergütung
099900 - Hausgeld-Einnahmen
KATEGORIEN;
        }

        $str = '';
        foreach ($kategorien as $kategorie) {
            $str .= \sprintf(
                "%s - %s\n",
                $kategorie['nummer'] ?? '',
                $kategorie['bezeichnung'] ?? ''
            );
        }

        return mb_trim($str);
    }

    /**
     * Build prompt for invoice data extraction.
     */
    private function buildInvoiceExtractionPrompt(string $pdfText): string
    {
        return <<<PROMPT
Du bist ein Experte für die Extraktion von Rechnungsdaten aus deutschen Geschäftsrechnungen.

Analysiere den folgenden PDF-Text und extrahiere die Rechnungsinformationen:

PDF-TEXT:
{$pdfText}

AUFGABE:
Extrahiere folgende Felder aus dem Rechnungstext:

1. **rechnungsnummer**: Die eindeutige Rechnungs- oder Belegnummer
2. **betrag_mit_steuern**: Gesamtbetrag inkl. MwSt. (Brutto) im deutschen Format (z.B. "1.234,56")
3. **gesamt_mwst**: MwSt.-Betrag im deutschen Format (z.B. "234,56")
4. **datum_leistung**: Leistungsdatum oder Rechnungsdatum im Format DD.MM.YYYY
5. **faelligkeitsdatum**: Fälligkeitsdatum/Zahlungsziel im Format DD.MM.YYYY (falls vorhanden)
6. **arbeits_fahrtkosten**: Arbeitskosten/Lohnanteil für §35a EStG im deutschen Format (falls ausgewiesen)

REGELN:
- Zahlen im deutschen Format belassen (Punkt als Tausendertrennzeichen, Komma als Dezimaltrennzeichen)
- Bei mehreren möglichen Beträgen: Den Gesamtbetrag (Brutto/inkl. MwSt.) wählen
- Bei "Abschlag" oder "Vorauszahlung": Dies ist der betrag_mit_steuern
- §35a-Angaben suchen: "Arbeitskosten", "Lohnanteil", "haushaltsnahe Dienstleistungen"
- Wenn ein Feld nicht gefunden wird: null zurückgeben
- confidence: 0.0-1.0 basierend auf Klarheit der extrahierten Daten

Antworte NUR mit gültigem JSON:
{
    "rechnungsnummer": "RE-2024-001" oder null,
    "betrag_mit_steuern": "1.234,56" oder null,
    "gesamt_mwst": "234,56" oder null,
    "datum_leistung": "15.03.2024" oder null,
    "faelligkeitsdatum": "30.03.2024" oder null,
    "arbeits_fahrtkosten": "500,00" oder null,
    "confidence": 0.85,
    "reasoning": "Kurze Begründung der Extraktion"
}
PROMPT;
    }

    /**
     * Build prompt for natural language query with few-shot learning.
     */
    /** @param array<array-key, mixed> $context */
    private function buildQueryPrompt(string $query, array $context): string
    {
        $wegId = $context['_weg_id'] ?? null;
        unset($context['_weg_id']);
        $contextStr = json_encode($context, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE);

        // Few-shot material must come from the same WEG as the current query.
        $fewShotExamples = \is_int($wegId) && $wegId > 0 ? $this->getFewShotExamples($wegId, 5) : '';

        return <<<PROMPT
Du bist ein Finanzassistent für WEG-Verwaltung (Wohnungseigentümergemeinschaft).

WICHTIG: Du MUSST die bereitgestellten Daten verwenden. Wenn Daten vorhanden sind, analysiere sie gründlich und gib konkrete Zahlen an.

{$fewShotExamples}

AKTUELLE FRAGE DES BENUTZERS:
{$query}

VERFÜGBARE DATEN:
{$contextStr}

ANWEISUNGEN:
1. **LERNE VON DEN BEISPIELEN OBEN**: Nutze ähnlichen Stil und Struktur
2. **NUTZE DIE DATEN VOLLSTÄNDIG**: Wenn "payments" oder "by_category" vorhanden sind, MUSST du diese Zahlen verwenden
3. **SEI KONKRET**: Gib die Gesamtsumme an (z.B. "5.234,50 €"), nicht nur "es gibt Daten"
4. **STRUKTURIERE KLAR**:
   - Beginne mit der Hauptantwort (Gesamtsumme)
   - Liste dann Details auf (nach Kategorie, Monat, etc.)
   - Gib Kontext wenn relevant (Vergleich zu Vorjahr)
5. **FORMAT**:
   - Geldbeträge: "1.234,50 €" (deutsches Format mit Punkt als Tausendertrennzeichen)
   - Bullet Points: • für Aufzählungen
   - Absätze für bessere Lesbarkeit
6. **KEIN GESCHWAFEL**: Wenn keine Daten vorhanden sind, sage das klar. Wenn Daten da sind, nutze sie!

Antworte jetzt auf die Frage mit ähnlicher Qualität wie in den Beispielen.
PROMPT;
    }

    /**
     * Get good Claude examples for few-shot learning.
     */
    private function getFewShotExamples(int $wegId, int $limit = 5): string
    {
        try {
            $examples = $this->responseRepository->getGoodClaudeExamplesForWeg($wegId, $limit);

            if (empty($examples)) {
                return ''; // No examples yet
            }

            $examplesStr = "LERNE VON DIESEN HOCHWERTIGEN BEISPIEL-ANTWORTEN:\n\n";

            foreach ($examples as $i => $example) {
                $examplesStr .= \sprintf(
                    "BEISPIEL %d:\nFrage: %s\n\nGute Antwort:\n%s\n\n---\n\n",
                    $i + 1,
                    $example->getQuery(),
                    $example->getResponse()
                );
            }

            $this->logger->info('Injected few-shot examples into Ollama prompt', [
                'example_count' => \count($examples),
            ]);

            return $examplesStr;
        } catch (\Exception $e) {
            $this->logger->warning('Failed to load few-shot examples', [
                'exception_class' => $e::class,
            ]);

            return '';
        }
    }
}
