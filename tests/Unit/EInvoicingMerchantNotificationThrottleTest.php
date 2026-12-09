<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use DateTimeImmutable;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingFailureReason;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMerchantNotificationThrottle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * Schlüssel und Frist der Drosselung (Impl 0036, "Drosselung der
 * Händlerbenachrichtigung").
 */
final class EInvoicingMerchantNotificationThrottleTest extends TestCase
{
    private MockClock $clock;

    private EInvoicingMerchantNotificationThrottle $throttle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new MockClock(new DateTimeImmutable('2026-12-03 10:00:00'));
        $this->throttle = new EInvoicingMerchantNotificationThrottle(new ArrayAdapter(), $this->clock);
    }

    public function testNothingIsThrottledBeforeTheFirstNotification(): void
    {
        self::assertFalse($this->throttle->isThrottled('84', 4, [new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27)]));
    }

    public function testOrderOfTheFailureCodesAndTheirParametersDoNotChangeTheKey(): void
    {
        $this->throttle->rememberNotification('84', 4, [
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_84, ['paymentMeansCode' => '58']),
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27),
        ]);

        self::assertTrue($this->throttle->isThrottled('84', 4, [
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27),
            new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_84, ['paymentMeansCode' => '30']),
        ]));
    }

    public function testOrderMessageTypeAndCodesAreDistinguished(): void
    {
        $failureReasons = [new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27)];
        $this->throttle->rememberNotification('84', 4, $failureReasons);

        self::assertFalse($this->throttle->isThrottled('85', 4, $failureReasons));
        self::assertFalse($this->throttle->isThrottled('84', 2, $failureReasons));
        self::assertFalse($this->throttle->isThrottled('84', null, $failureReasons));
        self::assertFalse($this->throttle->isThrottled('84', 4, [new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_35)]));
    }

    public function testThrottlingEndsAfter24HoursOfTheInjectedClock(): void
    {
        $failureReasons = [new EInvoicingFailureReason(EInvoicingErrorCode::MISSING_BT_27)];
        $this->throttle->rememberNotification('84', 4, $failureReasons);

        $this->clock->modify('+86399 seconds');
        self::assertTrue($this->throttle->isThrottled('84', 4, $failureReasons));

        $this->clock->modify('+1 second');
        self::assertFalse($this->throttle->isThrottled('84', 4, $failureReasons));
    }
}
