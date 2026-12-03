<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Dispatch;

use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;

/**
 * Versandkontext einer Rechnungsnachricht: ein Versandvorgang eines
 * Nachrichtentyps für eine Bestellung (`spec/product/27-e-invoicing.md`,
 * Abschnitt 3.9; ADR 0008, Entscheidung 4). Hält den Rechnungsdatensatz,
 * die Abrufe der Scripts mit ihren Fingerabdrücken und die Fehlergründe.
 *
 * Besteht nur während des Versandvorgangs im laufenden Request und wird
 * nicht gespeichert (Abschnitt 11.1). Den Zustand ändert ausschließlich
 * `InvoiceMessageDispatcher`.
 */
final class InvoiceMessageDispatch
{
    /**
     * Kennung des Versandvorgangs; Teil des Fingerabdrucks.
     */
    public readonly string $dispatchId;

    private ?SemanticInvoice $invoiceRecord = null;

    private ?string $invoiceNumber = null;

    private bool $invoiceNumberAssigned = false;

    /**
     * @var list<EInvoicingFailureReason>
     */
    private array $failureReasons = [];

    /**
     * Je ausgeführtem Script (in der Reihenfolge der Ausführung): ob es eine
     * Datei geliefert hat und die Fingerabdrücke seiner Abrufe.
     *
     * @var list<array{scriptFile: string, fileDelivered: bool, fingerprints: list<string>}>
     */
    private array $attachments = [];

    /**
     * Index des laufenden Scripts in `$attachments`.
     */
    private ?int $runningAttachmentIndex = null;

    /**
     * @param bool $mandatoryTrigger Pflichtiger Auslöser (Bestellbestätigung, Bestellbenachrichtigung)
     * @param bool $manualTrigger    Manueller Auslöser (Schaltfläche oder URL-Parameter der Bestellübersicht)
     */
    public function __construct(
        public readonly int $orderId,
        public readonly int $messageTypeId,
        public readonly bool $mandatoryTrigger,
        public readonly DateTimeImmutable $invoiceDate,
        public readonly bool $manualTrigger = false,
    ) {
        $this->dispatchId = bin2hex(random_bytes(16));
    }

    /**
     * Rechnungsdatensatz; `null`, solange Schritt 1 nicht gelungen ist.
     */
    public function getInvoiceRecord(): ?SemanticInvoice
    {
        return $this->invoiceRecord;
    }

    public function getInvoiceNumber(): ?string
    {
        return $this->invoiceNumber;
    }

    public function isInvoiceNumberAssigned(): bool
    {
        return $this->invoiceNumberAssigned;
    }

    public function hasFailures(): bool
    {
        return $this->failureReasons !== [];
    }

    /**
     * @return list<EInvoicingFailureReason>
     */
    public function getFailureReasons(): array
    {
        return $this->failureReasons;
    }

    /**
     * Die Anhänge dürfen erzeugt werden: Datensatz mit Rechnungsnummer
     * vorhanden, noch kein Fehler.
     */
    public function canGenerateAttachments(): bool
    {
        return $this->invoiceRecord !== null && $this->invoiceNumberAssigned && !$this->hasFailures();
    }

    /**
     * Fingerabdruck eines Rechnungsdatensatzes: das ganze Modell
     * einschließlich Rechnungsnummer und die Kennung des Versandvorgangs.
     * Nur der Datensatz dieses Versandvorgangs trägt die Kennung; ein
     * anderswo ermittelter Datensatz weicht auch bei gleichem Inhalt ab.
     */
    public function fingerprintOf(SemanticInvoice $invoiceRecord): string
    {
        return hash('sha256', serialize($invoiceRecord))
            . ':'
            . ($invoiceRecord === $this->invoiceRecord ? $this->dispatchId : '');
    }

    /**
     * Fingerabdruck des Datensatzes dieses Versandvorgangs; `null` ohne
     * Datensatz.
     */
    public function getFingerprint(): ?string
    {
        return $this->invoiceRecord === null ? null : $this->fingerprintOf($this->invoiceRecord);
    }

    public function isAttachmentRunning(): bool
    {
        return $this->runningAttachmentIndex !== null;
    }

    /**
     * @return list<array{scriptFile: string, fileDelivered: bool, fingerprints: list<string>}>
     */
    public function getAttachments(): array
    {
        return $this->attachments;
    }

    /**
     * @internal Nur für `InvoiceMessageDispatcher`
     */
    public function setInvoiceRecord(?SemanticInvoice $invoiceRecord): void
    {
        $this->invoiceRecord = $invoiceRecord;
    }

    /**
     * @internal Nur für `InvoiceMessageDispatcher`
     */
    public function setInvoiceNumber(?string $invoiceNumber): void
    {
        $this->invoiceNumber = $invoiceNumber;
        $this->invoiceNumberAssigned = true;
    }

    /**
     * @internal Nur für `InvoiceMessageDispatcher` und den Fehler-Reporter
     *
     * @param list<EInvoicingFailureReason> $failureReasons
     */
    public function addFailureReasons(array $failureReasons): void
    {
        foreach ($failureReasons as $failureReason) {
            if (!in_array($failureReason, $this->failureReasons)) {
                $this->failureReasons[] = $failureReason;
            }
        }
    }

    /**
     * @internal Nur für `InvoiceMessageDispatcher`
     */
    public function startAttachment(string $scriptFile): void
    {
        $this->attachments[] = ['scriptFile' => $scriptFile, 'fileDelivered' => false, 'fingerprints' => []];
        $this->runningAttachmentIndex = array_key_last($this->attachments);
    }

    /**
     * @internal Nur für `InvoiceMessageDispatcher`
     */
    public function finishAttachment(bool $fileDelivered): void
    {
        if ($this->runningAttachmentIndex === null) {
            return;
        }

        $this->attachments[$this->runningAttachmentIndex]['fileDelivered'] = $fileDelivered;
        $this->runningAttachmentIndex = null;
    }

    /**
     * Registriert einen Abruf des laufenden Scripts mit dem Fingerabdruck
     * des verwendeten Datensatzes. Außerhalb eines laufenden Scripts wird
     * nichts registriert.
     *
     * @internal Nur für die Bereitstellung an Scripts (`InvoiceRecordService`)
     */
    public function registerAccess(SemanticInvoice $invoiceRecord): void
    {
        if ($this->runningAttachmentIndex === null) {
            return;
        }

        $this->attachments[$this->runningAttachmentIndex]['fingerprints'][] = $this->fingerprintOf($invoiceRecord);
    }
}
