<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Dispatch;

use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReasonMapper;
use LeadingSystems\MerconisBundle\EInvoicing\Model\SemanticInvoice;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentDeclaration;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingBackendFeedback;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingFailureReporter;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMessageTypeContext;
use LeadingSystems\MerconisBundle\EInvoicing\Service\OrderEInvoicingDocumentGenerator;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Einziger Service der E-Rechnungs-Schicht, den die Versandschleife in
 * `ls_shop_orderMessages` verwendet (ADR 0008, Entscheidung 6): Erkennung
 * der Erklärung als Rechnungsanhang, Ermittlung und Prüfung des
 * Rechnungsdatensatzes, Versandkontext, Prüfung der Fingerabdrücke und
 * Fehler-Reporter. Ablauf, Zurückhalten, Löschen erzeugter Dateien und
 * Zustellung bleiben in der Versandschleife.
 *
 * Ablauf je Nachrichtentyp und Versandvorgang
 * (`spec/product/27-e-invoicing.md`, Abschnitt 3.9): `begin()` (Schritt 1),
 * `assignInvoiceNumber()` (Schritt 2), `runAttachment()` je dynamischem
 * Anhang (Schritt 3), `verifyAttachments()` (Schritt 4), `complete()` und
 * `end()`. Fehler der Schritte 1 bis 4 sammelt der Versandkontext; keine
 * Methode wirft.
 */
final class InvoiceMessageDispatcher
{
    /**
     * Rechnungsnummer des Datensatzes in Schritt 1, bevor die Nummer
     * vergeben ist. Der Datensatz mit dieser Nummer wird keinem Script
     * bereitgestellt.
     */
    private const PROVISIONAL_INVOICE_NUMBER = 'PROVISIONAL';

    public function __construct(
        private readonly OrderEInvoicingDocumentGenerator $orderDocumentGenerator,
        private readonly InvoiceMessageDispatchContext $dispatchContext,
        private readonly EInvoicingFailureReporter $failureReporter,
        private readonly EInvoicingMessageTypeContext $messageTypeContext,
        private readonly ClockInterface $clock,
        private readonly EInvoicingBackendFeedback $backendFeedback,
    ) {
    }

    /**
     * Erklärung als Rechnungsanhang; die Script-Klasse muss geladen sein
     * (ADR 0008, Entscheidung 3).
     */
    public function isInvoiceAttachment(string $className): bool
    {
        return InvoiceAttachmentDeclaration::isDeclaredBy($className);
    }

    /**
     * Schritt 1: Legt den Versandkontext an, setzt das Rechnungsdatum und
     * ermittelt und prüft den Rechnungsdatensatz ohne Rechnungsnummer. Ein
     * Fehler wird als Fehlergrund im Versandkontext festgehalten.
     *
     * @param array<string, mixed> $order         Bestellung des Nachrichtenversands (mindestens `id`)
     * @param bool                 $manualTrigger Manueller Auslöser; bei Zustellfehlern gilt dann die Rückmeldung im Backend statt der Händlerbenachrichtigung
     */
    public function begin(array $order, int $messageTypeId, bool $mandatoryTrigger, bool $manualTrigger = false): InvoiceMessageDispatch
    {
        $orderId = is_numeric($order['id'] ?? null) ? (int) $order['id'] : 0;
        $dispatch = new InvoiceMessageDispatch($orderId, $messageTypeId, $mandatoryTrigger, $this->clock->now(), $manualTrigger);

        $this->messageTypeContext->remember($orderId > 0 ? $orderId : null, $messageTypeId);
        $this->dispatchContext->activate($dispatch);
        $dispatch->setInvoiceRecord($this->buildInvoiceRecord($dispatch, self::PROVISIONAL_INVOICE_NUMBER));

        return $dispatch;
    }

    /**
     * Schritt 2: Übernimmt die vergebene Rechnungsnummer in den
     * Rechnungsdatensatz. Ohne Nummer (deaktivierter Zähler) gilt
     * `EINVOICING_INVOICE_NUMBER_MISSING`. Ist Schritt 1 gescheitert, wird nur
     * die Nummer festgehalten.
     */
    public function assignInvoiceNumber(InvoiceMessageDispatch $dispatch, mixed $invoiceNumber): void
    {
        $normalizedInvoiceNumber = is_scalar($invoiceNumber) ? trim((string) $invoiceNumber) : '';
        $assignedInvoiceNumber = $normalizedInvoiceNumber !== '' ? $normalizedInvoiceNumber : null;
        $dispatch->setInvoiceNumber($assignedInvoiceNumber);

        if ($dispatch->getInvoiceRecord() === null) {
            return;
        }

        if ($assignedInvoiceNumber === null) {
            $dispatch->addFailureReasons([new EInvoicingFailureReason(EInvoicingErrorCode::INVOICE_NUMBER_MISSING)]);

            return;
        }

        $dispatch->setInvoiceRecord($this->buildInvoiceRecord($dispatch, $assignedInvoiceNumber));
    }

    /**
     * Schritt 3 für einen dynamischen Anhang: Führt das Script als laufendes
     * Script des Versandvorgangs aus, damit seine Abrufe ihm zugeordnet
     * werden. Ein Fehler des Scripts wird als Fehlergrund festgehalten.
     *
     * @param string                $scriptFile         Script-Datei, wie sie das Nachrichtenmodell nennt
     * @param callable(): ?string   $generateAttachment Instanziiert das Script und liefert den Pfad der erzeugten Datei oder `null`
     *
     * @return string|null Pfad der erzeugten Datei
     */
    public function runAttachment(InvoiceMessageDispatch $dispatch, string $scriptFile, callable $generateAttachment): ?string
    {
        $savedFilePath = null;
        $dispatch->startAttachment($scriptFile);

        try {
            $generatedFilePath = $generateAttachment();
            $savedFilePath = is_string($generatedFilePath) && $generatedFilePath !== '' ? $generatedFilePath : null;
        } catch (Throwable $throwable) {
            $dispatch->addFailureReasons(EInvoicingFailureReasonMapper::fromThrowable($throwable));
        } finally {
            $dispatch->finishAttachment($savedFilePath !== null);
        }

        return $savedFilePath;
    }

    /**
     * Schritt 4: Jeder dynamische Anhang hat eine Datei geliefert; jeder, der
     * eine Datei geliefert hat, hat den Rechnungsdatensatz abgerufen; alle
     * Fingerabdrücke stimmen mit dem des Versandkontexts überein.
     */
    public function verifyAttachments(InvoiceMessageDispatch $dispatch): void
    {
        $expectedFingerprint = $dispatch->getFingerprint();
        $recordMismatch = false;

        foreach ($dispatch->getAttachments() as $attachment) {
            if (!$attachment['fileDelivered']) {
                $dispatch->addFailureReasons([
                    new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_NO_FILE, ['scriptFile' => $attachment['scriptFile']]),
                ]);
            } elseif ($attachment['fingerprints'] === []) {
                $dispatch->addFailureReasons([
                    new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_RECORD_NOT_USED, ['scriptFile' => $attachment['scriptFile']]),
                ]);
            }

            foreach ($attachment['fingerprints'] as $fingerprint) {
                if ($fingerprint !== $expectedFingerprint) {
                    $recordMismatch = true;
                }
            }
        }

        if ($recordMismatch) {
            $dispatch->addFailureReasons([new EInvoicingFailureReason(EInvoicingErrorCode::ATTACHMENT_RECORD_MISMATCH)]);
        }
    }

    /**
     * Händlerbenachrichtigung und `tl_log` für die Fehler der Schritte 1
     * bis 4 und für eine nicht zugestellte Rechnungsnachricht
     * (`spec/product/27-e-invoicing.md`, Abschnitte 3.6 und 3.9), einmal je
     * Versandvorgang nach dessen Abschluss.
     *
     * @param array<string, mixed>       $order
     * @param MessageDispatchResult|null $dispatchResult Ergebnis aus `complete()`; `null`, wenn kein Modell zu versenden war
     */
    public function reportFailures(InvoiceMessageDispatch $dispatch, array $order, ?MessageDispatchResult $dispatchResult): void
    {
        if (!$dispatch->hasFailures()) {
            return;
        }

        $this->failureReporter->reportInvoiceMessageFailure($order, $dispatch, $dispatchResult);
    }

    /**
     * Rückmeldung im Backend für das Ergebnis eines Versandvorgangs in der
     * Sprache des angemeldeten Backend-Benutzers
     * (`spec/product/27-e-invoicing.md`, Abschnitt 3.9;
     * `spec/product/11-messaging-system.md`, Abschnitt 5.3).
     *
     * @return array{outcome: string, headline: string, descriptions: list<string>}|null `null`, wenn der Versand keinen Fehler hatte
     */
    public function describeForBackend(MessageDispatchResult $dispatchResult, string $orderNumber): ?array
    {
        if (!$this->backendFeedback->hasFailure($dispatchResult)) {
            return null;
        }

        return [
            'outcome' => $dispatchResult->outcome->value,
            'headline' => $this->backendFeedback->describeHeadline($dispatchResult, $orderNumber),
            'descriptions' => $this->backendFeedback->describeFailures($dispatchResult),
        ];
    }

    /**
     * Ergebnis des Versandvorgangs. Ist kein Modell zugestellt, nennt es je
     * Meldung des Versandaufrufs `EINVOICING_MESSAGE_DELIVERY_FAILED`.
     *
     * @param list<string> $deliveryFailures Meldungen der gescheiterten Versandaufrufe
     */
    public function complete(
        InvoiceMessageDispatch $dispatch,
        MessageDispatchOutcome $outcome,
        array $deliveryFailures,
    ): MessageDispatchResult {
        if ($outcome === MessageDispatchOutcome::NOT_DELIVERED) {
            $dispatch->addFailureReasons(array_map(
                static fn (string $deliveryFailure): EInvoicingFailureReason => new EInvoicingFailureReason(
                    EInvoicingErrorCode::MESSAGE_DELIVERY_FAILED,
                    ['message' => $deliveryFailure]
                ),
                $deliveryFailures
            ));
        }

        return new MessageDispatchResult(
            $dispatch->messageTypeId,
            true,
            $dispatch->mandatoryTrigger,
            $outcome,
            $dispatch->getInvoiceNumber(),
            $dispatch->getFailureReasons(),
            $deliveryFailures
        );
    }

    /**
     * Beendet den Versandkontext. Danach gelten Abrufe und Fehlermeldungen
     * der Scripts wieder außerhalb des Nachrichtenversands.
     */
    public function end(InvoiceMessageDispatch $dispatch): void
    {
        $this->dispatchContext->deactivate($dispatch);
    }

    private function buildInvoiceRecord(InvoiceMessageDispatch $dispatch, string $invoiceNumber): ?SemanticInvoice
    {
        if ($dispatch->orderId <= 0) {
            $dispatch->addFailureReasons([new EInvoicingFailureReason(EInvoicingErrorCode::ORDER_ID_MISSING)]);

            return null;
        }

        try {
            return $this->orderDocumentGenerator->buildInvoiceRecordForOrderId(
                $dispatch->orderId,
                $invoiceNumber,
                $dispatch->invoiceDate
            );
        } catch (Throwable $throwable) {
            $dispatch->addFailureReasons(EInvoicingFailureReasonMapper::fromThrowable($throwable));

            return null;
        }
    }
}
