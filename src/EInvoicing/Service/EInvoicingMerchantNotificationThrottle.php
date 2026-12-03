<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Service;

use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;

/**
 * Drosselung der Händlerbenachrichtigung (`spec/product/27-e-invoicing.md`,
 * Abschnitt 3.6, Regel 3, "Drosselung"; Impl 0036): Dieselbe
 * Benachrichtigung (gleiche Bestellung, gleicher Nachrichtentyp, gleiche
 * Fehlercodes) geht höchstens einmal innerhalb von 24 Stunden hinaus.
 *
 * Der Cache-Eintrag hält den Zeitpunkt der letzten Benachrichtigung. Die
 * Frist wird gegen die injizierte Uhr geprüft, damit Tests sie steuern
 * können; der Ablauf des Eintrags im Cache räumt nur auf.
 */
final class EInvoicingMerchantNotificationThrottle
{
    private const THROTTLE_PERIOD_IN_SECONDS = 86400;

    private const CACHE_KEY_PREFIX = 'merconis_einvoicing_merchant_notification_';

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Innerhalb der letzten 24 Stunden wurde dieselbe Benachrichtigung
     * bereits versendet.
     *
     * @param list<EInvoicingFailureReason> $failureReasons
     */
    public function isThrottled(string $orderKey, ?int $messageTypeId, array $failureReasons): bool
    {
        $cacheItem = $this->cache->getItem($this->createCacheKey($orderKey, $messageTypeId, $failureReasons));

        if (!$cacheItem->isHit()) {
            return false;
        }

        $lastNotificationTimestamp = $cacheItem->get();

        return is_int($lastNotificationTimestamp)
            && $this->clock->now()->getTimestamp() - $lastNotificationTimestamp < self::THROTTLE_PERIOD_IN_SECONDS;
    }

    /**
     * Hält den Versand der Benachrichtigung fest.
     *
     * @param list<EInvoicingFailureReason> $failureReasons
     */
    public function rememberNotification(string $orderKey, ?int $messageTypeId, array $failureReasons): void
    {
        $cacheItem = $this->cache->getItem($this->createCacheKey($orderKey, $messageTypeId, $failureReasons));
        $cacheItem->set($this->clock->now()->getTimestamp());
        $cacheItem->expiresAfter(self::THROTTLE_PERIOD_IN_SECONDS);
        $this->cache->save($cacheItem);
    }

    /**
     * Schlüssel aus Bestellung, Nachrichtentyp und der sortierten Liste der
     * Fehlercodes; die Parameter der Fehlergründe gehören nicht dazu.
     *
     * @param list<EInvoicingFailureReason> $failureReasons
     */
    private function createCacheKey(string $orderKey, ?int $messageTypeId, array $failureReasons): string
    {
        $failureCodes = array_values(array_unique(array_map(
            static fn (EInvoicingFailureReason $failureReason): string => $failureReason->code->value,
            $failureReasons
        )));
        sort($failureCodes);

        return self::CACHE_KEY_PREFIX . hash('sha256', json_encode(
            [$orderKey, $messageTypeId, $failureCodes],
            JSON_THROW_ON_ERROR
        ));
    }
}
