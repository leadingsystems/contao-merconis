<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Dispatch;

/**
 * Geteilter Container-Service mit dem Versandkontext des laufenden
 * Versandvorgangs (ADR 0008, Entscheidung 4). Versandschleife,
 * Bereitstellung an Scripts, Platzhalter-Hook und Fehler-Reporter verwenden
 * dieselbe Instanz. Der Kontext besteht nur im laufenden Request.
 */
final class InvoiceMessageDispatchContext
{
    private ?InvoiceMessageDispatch $activeDispatch = null;

    public function activate(InvoiceMessageDispatch $dispatch): void
    {
        $this->activeDispatch = $dispatch;
    }

    /**
     * Beendet den Versandkontext, sofern er noch der aktive ist.
     */
    public function deactivate(InvoiceMessageDispatch $dispatch): void
    {
        if ($this->activeDispatch === $dispatch) {
            $this->activeDispatch = null;
        }
    }

    /**
     * Liefert den aktiven Versandkontext nur für genau diese Bestellung.
     */
    public function getActiveDispatchForOrder(int $orderId): ?InvoiceMessageDispatch
    {
        if ($orderId <= 0 || $this->activeDispatch === null || $this->activeDispatch->orderId !== $orderId) {
            return null;
        }

        return $this->activeDispatch;
    }

    /**
     * Liefert den aktiven Versandkontext, wenn gerade ein Script dieses
     * Versandvorgangs läuft.
     */
    public function getDispatchOfRunningAttachment(): ?InvoiceMessageDispatch
    {
        if ($this->activeDispatch === null || !$this->activeDispatch->isAttachmentRunning()) {
            return null;
        }

        return $this->activeDispatch;
    }
}
