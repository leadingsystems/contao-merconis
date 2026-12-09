<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Script;

/**
 * Prüft die Erklärung als Rechnungsanhang anhand des Klassennamens, ohne das
 * Script zu instanziieren (ADR 0008, Entscheidung 3). Die Script-Klasse muss
 * bereits geladen sein; der Merconis-Core bindet die Script-Datei per
 * `require_once` ein, bevor er die Klasse instanziiert.
 *
 * Zugesagte Script-Schnittstelle der E-Rechnungs-Schicht (ADR 0008,
 * Entscheidung 1).
 *
 * @api
 */
final class InvoiceAttachmentDeclaration
{
    /**
     * Unbekannte Klassen gelten als nicht erklärt; der Autoloader wird nicht
     * angestoßen.
     */
    public static function isDeclaredBy(string $className): bool
    {
        if (!class_exists($className, false)) {
            return false;
        }

        return is_subclass_of($className, InvoiceAttachmentInterface::class);
    }
}
