<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Support;

use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;

/**
 * Ausgabeformen der E-Rechnung (`spec/product/27-e-invoicing.md`,
 * Abschnitt 2). Der Wert ist der Eintrag im flexiblen Parameter
 * `einvoicingOutputFormat` des Nachrichtenmodells (Abschnitt 3.1) bzw. in
 * der Option `--format` des Console-Befehls (Abschnitt 3.6).
 */
enum EInvoicingOutputFormat: string
{
    case HYBRID = 'hybrid';
    case XML = 'xml';

    public const MESSAGE_MODEL_PARAMETER = 'einvoicingOutputFormat';

    /**
     * Ausgabeform nach dem flexiblen Parameter des Nachrichtenmodells:
     * ohne Eintrag die Hybrid-Datei, sonst genau `hybrid` oder `xml`. Jeder
     * andere Wert ist ungültig (`null`); es gibt keinen Rückfall auf die
     * Hybrid-Datei.
     *
     * @param array<int|string, mixed> $flexParameters Flexible Parameter, wie sie das Script im Konstruktor erhält
     */
    public static function tryFromMessageModelParameters(array $flexParameters): ?self
    {
        if (!array_key_exists(self::MESSAGE_MODEL_PARAMETER, $flexParameters)) {
            return self::HYBRID;
        }

        $parameterValue = $flexParameters[self::MESSAGE_MODEL_PARAMETER];

        return is_string($parameterValue) ? self::tryFrom($parameterValue) : null;
    }

    /**
     * Fehlergrund für einen ungültigen Eintrag im flexiblen Parameter; der
     * Parameter des Fehlergrunds nennt den übergebenen Wert. Ist das
     * Schlüsselwort mehrfach mit verschiedenen Werten eingetragen, nennt er
     * alle Werte.
     *
     * @param array<int|string, mixed> $flexParameters
     */
    public static function invalidMessageModelParameterReason(array $flexParameters): EInvoicingFailureReason
    {
        $parameterValue = $flexParameters[self::MESSAGE_MODEL_PARAMETER] ?? '';
        $parameterValues = is_array($parameterValue) ? $parameterValue : [$parameterValue];

        return self::invalidValueReason(implode(', ', array_map(
            static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
            $parameterValues
        )));
    }

    public static function invalidValueReason(string $outputFormat): EInvoicingFailureReason
    {
        return new EInvoicingFailureReason(
            EInvoicingErrorCode::INVALID_OUTPUT_FORMAT,
            ['outputFormat' => $outputFormat]
        );
    }
}
