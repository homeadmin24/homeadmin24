# AI Payment Auto-Categorization

**Status**: Pattern matching is available by default; AI enrichment is optional.
**Last Updated**: 2026-02-16

---


## Feature Behavior
- Scope: Beschreibt die automatische Zuordnung von Zahlungen zu Kostenkonten inkl. AI-Fallback fuer unklare Faelle.
- Inputs/Outputs: Eingaben sind Zahlungsdaten + historische Muster; Ausgabe ist eine regelbasiert kategorisierte Zahlung oder ein KI-Vorschlag mit Confidence/Begruendung.
- Invarianten: Nur Regeln und Menschen schreiben ein Kostenkonto. Die KI legt ausschliesslich Vorschlaege an. Duplikaterkennung und bestehende deterministic Rules duerfen durch AI nicht unterlaufen werden.
- Akzeptanz: Auto-Kategorisierungsquote steigt, manuelle Korrekturen sinken, und Korrekturen fliessen in spaetere Vorschlaege ein.

## Operational Runbook
- Trigger: Bei Fehlklassifizierungen, schlechter Confidence, geaenderten Buchungsmustern oder Provider-Ausfall.
- Schritte: Beispiele reproduzieren, Pattern-Matches gegenpruefen, AI-Provider testen, Korrektur-Flow ausfuehren.
- Verifikation: Korrigierte Buchungen werden persistiert und bei aehnlichen neuen Zahlungen priorisiert vorgeschlagen.
- Recovery/Rollback: AI temporär deaktivieren und rein regelbasiert kategorisieren, bis Prompt/Config angepasst sind.

## Overview

AI-enhanced payment categorization assigns incoming bank transactions to the correct Kostenkonto automatically. The system uses a hybrid approach combining fast regex pattern matching with LLM-based analysis for ambiguous cases.

### Key Metrics

| Metric | Before AI | With AI |
|--------|-----------|---------|
| Auto-categorization rate | Depends on payment patterns | Depends on configured provider and data quality |
| Manual review rate | Depends on confidence thresholds | Depends on review policy |
| Time savings | — | Measure against real production data |

---

## Architecture

```
 1. Quick Pattern Match          <50ms
 (Existing regex logic)
           |
     Confidence?
           |
     +-----+-------+
     |             |
 HIGH (>95%)   LOW (<95%)
     |             |
     v             v
  Accept        2. AI Analysis     2-5s
  Pattern       (configured LLM provider)
```

### Core Service

`src/Service/ZahlungKategorisierungService.php`
- Pattern-based auto-categorization (regex matching)
- Optional AI-enhanced categorization through a configured provider
- Learning from user corrections
- 3-level duplicate detection (SEPA ID -> Amount+Date+Partner -> Fuzzy matching)

### AI Service

`src/Service/OllamaService.php` (optional external Ollama provider)

```php
public function suggestKostenkonto(
    string $bezeichnung,
    string $partner,
    float $betrag,
    array $historicalData = [],
    array $learningExamples = [],
    array $availableKategorien = [],
): array
```

### Review of AI Suggestions

The AI never writes a Kostenkonto into a payment. Its answer is stored as `KostenkontoVorschlag`
(table `kostenkonto_vorschlag`) and shown in the payment list.

- **Bestätigen** writes the account into the payment and records who decided and when.
- **Verwerfen** leaves the payment unchanged. The same account is not suggested again for it.
- Both need write access to the WEG of the payment.
- A payment that already has an account is never overwritten. Inactive accounts and accounts that the
  payment category does not allow are neither stored nor confirmed.

`Zahlung.aiConfidence` and `Zahlung.aiReasoning` are legacy fields. A payment that has them got its
account directly from the AI, before the review step existed.

---

## AI Context Enrichment

The AI sees context that pattern matching cannot use:

### 1. Historical Patterns

```json
{
  "previous_payments": [
    {
      "date": "2024-07-15",
      "partner": "Stadtwerke Muenchen",
      "purpose": "Abschlag 07/2024",
      "amount": -839.20,
      "assigned_to": "043100 - Gas"
    }
  ]
}
```

### 2. Semantic Understanding

- "Abschlag" = advance payment (suggests recurring utility)
- Amount similarity indicates same service type
- Payment frequency patterns

### 3. Fuzzy Matching

- "Stadtwerke Muenchen" = "SWM" = "Stadtwerke Muenchen GmbH"

---

## Example Prompt

```
Analysiere diese Bankbuchung und ordne sie der passendsten Kostenkonto-Kategorie zu:

BUCHUNGSDETAILS:
- Bezeichnung/Verwendungszweck: "Abschlag 10/2024 Vertragskonto 1234567"
- Buchungspartner: "Stadtwerke Muenchen"
- Betrag: -842.50 EUR
- Datum: 2024-10-15

HISTORISCHE ZAHLUNGEN (aehnliche vergangene Buchungen):
- 2024-07-15: Stadtwerke Muenchen, "Abschlag 07/2024" (-839.20 EUR) -> 043100 (Gas)
- 2024-04-15: Stadtwerke Muenchen, "Abschlag 04/2024" (-845.60 EUR) -> 043100 (Gas)

VERFUEGBARE KOSTENKONTEN:
043000 - Allgemeinstrom
043100 - Gas
042000 - Wasser
042200 - Abwasser

WICHTIG: Gelernte Muster haben Prioritaet ueber generische Regeln!

Antworte NUR mit gueltigem JSON:
{
    "kostenkonto": "043100",
    "confidence": 0.95,
    "reasoning": "Quartalsmaessiger Abschlag an Stadtwerke Muenchen. Historische Zuordnung zu Gas (043100)."
}
```

---

## Provider Comparison

| Feature | Ollama | Claude |
|---------|--------|--------|
| Speed | 2-5s | 1-2s |
| Cost | Free | ~0.001 EUR/categorization |
| Quality | Good (improves with learning) | Excellent |
| Privacy | 100% local | Sent to Anthropic |

---

## Related Documentation

- [AI Integration Overview](al-overview.md) - Configuration, privacy, learning
- [Core System](core-system.md) - CSV import, payment workflow
