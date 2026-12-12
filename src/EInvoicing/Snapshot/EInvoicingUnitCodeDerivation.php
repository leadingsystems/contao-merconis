<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Snapshot;

/**
 * Abgeleiteter Mengeneinheitencode (BT-130) einer Bestellposition samt
 * Herkunft für den Snapshot-Nachtrag.
 */
final class EInvoicingUnitCodeDerivation
{
    /**
     * @param string $origin              Herkunft des Codes (Englisch, für Konsole und Systemprotokoll)
     * @param string $sourceUnit          Zugrunde liegende Einheitendaten (Englisch); leer, wenn es keine gibt
     * @param bool   $reflectsCurrentData `true`, wenn die Einheitendaten den heutigen und nicht den
     *                                    bestellzeitlichen Stand wiedergeben
     */
    public function __construct(
        public readonly string $unitCode,
        public readonly string $origin,
        public readonly string $sourceUnit = '',
        public readonly bool $reflectsCurrentData = false,
    ) {
    }
}
