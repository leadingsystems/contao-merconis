<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use Contao\Date;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingOrderMessageHook;
use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatch;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatchContext;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMessageTypeContext;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingFixtureLoader;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingTestServices;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class EInvoicingOrderMessageHookTest extends TestCase
{
    use EInvoicingTestServices;

    private const DISPATCH_DATE = '2026-12-03 10:00:00';

    /**
     * @var list<string>
     */
    private array $fetchAssociativeQueries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['TL_CONFIG']['dateFormat'] = 'Y-m-d';
        EInvoicingConfigStub::$values = [];
    }

    protected function tearDown(): void
    {
        EInvoicingConfigStub::$values = [];

        parent::tearDown();
    }

    public function testHookReplacesPaymentTermsPlaceholdersFromPaymentMethod(): void
    {
        $hook = $this->createHook([
            'einvoicingPaymentTermsDays' => '14',
            'einvoicingPaymentTermsNote_de' => 'Zahlbar innerhalb von 14 Tagen netto.',
        ]);
        $messageModel = [
            'messageLanguage' => 'de',
            'multilanguage' => [
                'subject' => 'Fällig am ##einvoicingPaymentDueDate##',
                'content_html' => '<p>##einvoicingPaymentTermsNote##</p>',
                'content_rawtext' => '##einvoicingPaymentTermsDays##',
            ],
        ];

        $result = $hook->beforeSendingOrderMessage($messageModel, $this->createOrderWithPaymentMethod());

        self::assertSame('14', $result['multilanguage']['content_rawtext']);
        self::assertSame('<p>Zahlbar innerhalb von 14 Tagen netto.</p>', $result['multilanguage']['content_html']);
        self::assertSame('Fällig am 2026-12-17', $result['multilanguage']['subject']);
    }

    public function testHookIgnoresPaymentTermsValuesOfTheMemberGroup(): void
    {
        $hook = $this->createHook([
            'einvoicingPaymentTermsDays' => '14',
            'einvoicingPaymentTermsNote_de' => 'Später fällig.',
        ]);
        $order = $this->createOrderWithPaymentMethod();
        $order['memberGroupInfo_id'] = '2';

        $result = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel('de'), $order);

        self::assertSame('14', $result['multilanguage']['content_rawtext']);
        self::assertSame('[Später fällig.]', $result['multilanguage']['content_html']);
        self::assertSame('2026-12-17', $result['multilanguage']['subject']);

        foreach ($this->fetchAssociativeQueries as $query) {
            self::assertStringNotContainsString('tl_member_group', $query);
        }
    }

    public function testHookFillsPaymentTermsPlaceholdersForPaymentTermsDaysZero(): void
    {
        $hook = $this->createHook([
            'einvoicingPaymentTermsDays' => '0',
            'einvoicingPaymentTermsNote_de' => '',
        ]);

        $result = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel('de'), $this->createOrderWithPaymentMethod());

        self::assertSame('0', $result['multilanguage']['content_rawtext']);
        self::assertSame('[]', $result['multilanguage']['content_html']);
        self::assertSame('2026-12-03', $result['multilanguage']['subject']);
    }

    public function testHookFillsPaymentTermsPlaceholdersForEmptyPaymentTermsDays(): void
    {
        $hook = $this->createHook([
            'einvoicingPaymentTermsDays' => '',
            'einvoicingPaymentTermsNote_de' => '',
        ]);

        $result = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel('de'), $this->createOrderWithPaymentMethod());

        self::assertSame('0', $result['multilanguage']['content_rawtext']);
        self::assertSame('[]', $result['multilanguage']['content_html']);
        self::assertSame('2026-12-03', $result['multilanguage']['subject']);
    }

    public function testHookUsesTheLanguageOfTheMessageForTheNote(): void
    {
        $hook = $this->createHook([
            'einvoicingPaymentTermsDays' => '14',
            'einvoicingPaymentTermsNote_de' => 'Zahlbar in 14 Tagen.',
            'einvoicingPaymentTermsNote_en' => 'Payable within 14 days.',
        ]);

        $result = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel('en'), $this->createOrderWithPaymentMethod());

        self::assertSame('[Payable within 14 days.]', $result['multilanguage']['content_html']);
    }

    public function testHookCountsTheDueDateFromTheDispatchDayOfTheClock(): void
    {
        $hook = $this->createHook(['einvoicingPaymentTermsDays' => '1'], '2026-12-31 23:59:59');

        $result = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel('de'), $this->createOrderWithPaymentMethod());

        self::assertSame('2027-01-01', $result['multilanguage']['subject']);
    }

    public function testHookLeavesDaysAndDueDateEmptyAndUsesTheFixedTextForAPaidOrder(): void
    {
        EInvoicingConfigStub::$values = [
            EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD => 2,
            EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD => serialize(['payed']),
        ];
        $hook = $this->createHook([
            'einvoicingPaymentTermsDays' => '14',
            'einvoicingPaymentTermsNote_de' => 'Zahlbar in 14 Tagen.',
            'einvoicingPaymentTermsNote_en' => 'Payable within 14 days.',
        ]);
        $paidOrder = $this->createOrderWithPaymentMethod();
        $paidOrder['status02'] = 'payed';
        $openOrder = $this->createOrderWithPaymentMethod();
        $openOrder['status02'] = 'notPayed';

        $germanResult = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel('de'), $paidOrder);
        $englishResult = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel('en'), $paidOrder);
        $openResult = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel('de'), $openOrder);

        self::assertSame('', $germanResult['multilanguage']['content_rawtext']);
        self::assertSame('', $germanResult['multilanguage']['subject']);
        self::assertSame('[Der Rechnungsbetrag ist bereits beglichen.]', $germanResult['multilanguage']['content_html']);
        self::assertSame('[The invoice amount has already been paid.]', $englishResult['multilanguage']['content_html']);
        self::assertSame('14', $openResult['multilanguage']['content_rawtext']);
        self::assertSame('2026-12-17', $openResult['multilanguage']['subject']);
        self::assertSame('[Zahlbar in 14 Tagen.]', $openResult['multilanguage']['content_html']);
    }

    public function testPlaceholdersMatchTheInvoiceModelForTheSameLanguageAndReferenceDate(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010');
        $paymentMethod['einvoicingPaymentTermsNote_de'] = 'Zahlbar in 12 Tagen ohne Abzug.';
        $hook = $this->createHook($paymentMethod);

        $invoice = $this->createSemanticInvoiceBuilder()->build(
            $orderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-1203',
            new DateTimeImmutable(self::DISPATCH_DATE),
            $fieldMapping
        );
        $result = $hook->beforeSendingOrderMessage(
            $this->createPaymentTermsMessageModel((string) $orderData['customerLanguage']),
            $orderData
        );

        self::assertSame((string) $invoice->payment['termsDays'], $result['multilanguage']['content_rawtext']);
        self::assertSame('[' . $invoice->payment['termsNote'] . ']', $result['multilanguage']['content_html']);
        self::assertSame(
            Date::parse('Y-m-d', $invoice->payment['dueDate']->getTimestamp()),
            $result['multilanguage']['subject']
        );
        self::assertSame('12', $result['multilanguage']['content_rawtext']);
        self::assertSame('[Zahlbar in 12 Tagen ohne Abzug.]', $result['multilanguage']['content_html']);
    }

    public function testInAnInvoiceMessageTheDueDateCountsFromTheInvoiceDateOfTheDispatchOverMidnight(): void
    {
        $dispatchContext = new InvoiceMessageDispatchContext();
        $this->activateDispatch($dispatchContext, '2026-12-31 23:59:59');
        $hook = $this->createHook(['einvoicingPaymentTermsDays' => '1'], '2027-01-01 00:00:30', null, $dispatchContext);
        $messageModel = $this->createPaymentTermsMessageModel('de') + ['pid' => '4'];

        $result = $hook->beforeSendingOrderMessage($messageModel, $this->createOrderWithPaymentMethod());

        self::assertSame('2027-01-01', $result['multilanguage']['subject']);
    }

    public function testWithoutDispatchOfTheMessageTypeTheDueDateCountsFromTheDispatchDay(): void
    {
        $dispatchContext = new InvoiceMessageDispatchContext();
        $this->activateDispatch($dispatchContext, '2026-12-31 23:59:59');
        $hook = $this->createHook(['einvoicingPaymentTermsDays' => '1'], '2027-01-01 00:00:30', null, $dispatchContext);

        $otherMessageType = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel('de') + ['pid' => '5'], $this->createOrderWithPaymentMethod());
        $otherOrder = $hook->beforeSendingOrderMessage(
            $this->createPaymentTermsMessageModel('de') + ['pid' => '4'],
            ['id' => '85'] + $this->createOrderWithPaymentMethod()
        );

        self::assertSame('2027-01-02', $otherMessageType['multilanguage']['subject']);
        self::assertSame('2027-01-02', $otherOrder['multilanguage']['subject']);
    }

    /**
     * Das an den Hook übergebene Bestell-Array kann aus dem Cache des Requests
     * stammen (`ls_shop_generalHelper::getOrder()`); maßgeblich ist der Status
     * des Rechnungsdatensatzes.
     */
    public function testInAnInvoiceMessageThePaidStatusOfTheInvoiceRecordApplies(): void
    {
        [$orderData, $shopSettings, $paymentMethod, $shippingMethod, $taxRates, $fieldMapping] = EInvoicingFixtureLoader::loadFixtureInput('S2-EINV-010');
        $shopSettings[EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD] = '2';
        $shopSettings[EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD] = serialize(['payed']);
        EInvoicingConfigStub::$values = $shopSettings;
        $paidOrderData = ['status02' => 'payed'] + $orderData;
        $paidInvoiceRecord = $this->createSemanticInvoiceBuilder()->build(
            $paidOrderData,
            $shopSettings,
            $paymentMethod,
            $shippingMethod,
            $taxRates,
            'RE-2026-1203',
            new DateTimeImmutable(self::DISPATCH_DATE),
            $fieldMapping
        );
        $dispatchContext = new InvoiceMessageDispatchContext();
        $dispatch = new InvoiceMessageDispatch((int) $orderData['id'], 4, false, new DateTimeImmutable(self::DISPATCH_DATE));
        $dispatch->setInvoiceRecord($paidInvoiceRecord);
        $dispatchContext->activate($dispatch);
        $hook = $this->createHook($paymentMethod, self::DISPATCH_DATE, null, $dispatchContext);

        $result = $hook->beforeSendingOrderMessage(
            $this->createPaymentTermsMessageModel('de') + ['pid' => '4'],
            ['status02' => 'notPayed'] + $orderData
        );

        self::assertTrue($paidInvoiceRecord->payment['paid']);
        self::assertSame('', $result['multilanguage']['content_rawtext']);
        self::assertSame('', $result['multilanguage']['subject']);
        self::assertSame('[Der Rechnungsbetrag ist bereits beglichen.]', $result['multilanguage']['content_html']);
    }

    public function testHookStoresTheMessageTypeOfTheMessageModelForTheOrder(): void
    {
        $messageTypeContext = new EInvoicingMessageTypeContext();
        $hook = $this->createHook([], self::DISPATCH_DATE, $messageTypeContext);

        $hook->beforeSendingOrderMessage($this->createMessageModel('4'), $this->createOrder('84'));

        self::assertSame(4, $messageTypeContext->getMessageTypeIdForOrder(84));
    }

    public function testHookStoresTheContextEvenWithoutMultilanguageContent(): void
    {
        $messageTypeContext = new EInvoicingMessageTypeContext();
        $hook = $this->createHook([], self::DISPATCH_DATE, $messageTypeContext);
        $messageModel = ['pid' => '4'];

        $result = $hook->beforeSendingOrderMessage($messageModel, $this->createOrder('84'));

        self::assertSame($messageModel, $result);
        self::assertSame(4, $messageTypeContext->getMessageTypeIdForOrder(84));
    }

    public function testLaterHookCallReplacesTheContextOfAnEarlierOrderAndMessageModel(): void
    {
        $messageTypeContext = new EInvoicingMessageTypeContext();
        $hook = $this->createHook([], self::DISPATCH_DATE, $messageTypeContext);

        $hook->beforeSendingOrderMessage($this->createMessageModel('1'), $this->createOrder('83'));
        $hook->beforeSendingOrderMessage($this->createMessageModel('4'), $this->createOrder('84'));

        self::assertSame(4, $messageTypeContext->getMessageTypeIdForOrder(84));
        self::assertNull($messageTypeContext->getMessageTypeIdForOrder(83));
    }

    public function testMessageModelWithoutValidMessageTypeClearsAnEarlierContext(): void
    {
        $messageTypeContext = new EInvoicingMessageTypeContext();
        $hook = $this->createHook([], self::DISPATCH_DATE, $messageTypeContext);

        $hook->beforeSendingOrderMessage($this->createMessageModel('4'), $this->createOrder('84'));
        $hook->beforeSendingOrderMessage($this->createMessageModel(''), $this->createOrder('84'));

        self::assertNull($messageTypeContext->getMessageTypeIdForOrder(84));
    }

    public function testOrderWithoutValidIdLeavesNoUsableContext(): void
    {
        $messageTypeContext = new EInvoicingMessageTypeContext();
        $hook = $this->createHook([], self::DISPATCH_DATE, $messageTypeContext);

        $hook->beforeSendingOrderMessage($this->createMessageModel('4'), $this->createOrder('84'));
        $hook->beforeSendingOrderMessage($this->createMessageModel('4'), $this->createOrder('abc'));

        self::assertNull($messageTypeContext->getMessageTypeIdForOrder(84));
        self::assertNull($messageTypeContext->getMessageTypeIdForOrder(0));
    }

    /**
     * Die Mitgliedergruppe trägt eigene Werte, damit ein Lesen auffiele.
     *
     * @param array<string, mixed> $paymentMethod
     */
    private function createHook(
        array $paymentMethod,
        string $dispatchDate = self::DISPATCH_DATE,
        ?EInvoicingMessageTypeContext $messageTypeContext = null,
        ?InvoiceMessageDispatchContext $dispatchContext = null,
    ): EInvoicingOrderMessageHook {
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAssociative')
            ->willReturnCallback(function (string $query) use ($paymentMethod): array|false {
                $this->fetchAssociativeQueries[] = $query;

                return match (true) {
                    str_contains($query, 'tl_ls_shop_payment_methods') => $paymentMethod,
                    str_contains($query, 'tl_member_group') => [
                        'lsShopEinvoicingPaymentTermsDays' => '0',
                        'lsShopEinvoicingPaymentTermsNote' => 'Sofort fällig.',
                        'lsShopEinvoicingPaymentTermsNote_de' => 'Sofort fällig.',
                        'lsShopEinvoicingPaymentTermsNote_en' => 'Due immediately.',
                    ],
                    default => false,
                };
            });

        return new EInvoicingOrderMessageHook(
            $messageTypeContext ?? new EInvoicingMessageTypeContext(),
            $this->createPaymentAndHeaderDataResolver($connection),
            new MockClock(new DateTimeImmutable($dispatchDate)),
            $dispatchContext ?? new InvoiceMessageDispatchContext()
        );
    }

    /**
     * Versandkontext einer Rechnungsnachricht für die Bestellung 84 und den
     * Nachrichtentyp 4.
     */
    private function activateDispatch(InvoiceMessageDispatchContext $dispatchContext, string $invoiceDate): InvoiceMessageDispatch
    {
        $dispatch = new InvoiceMessageDispatch(84, 4, false, new DateTimeImmutable($invoiceDate));
        $dispatchContext->activate($dispatch);

        return $dispatch;
    }

    /**
     * @return array<string, mixed>
     */
    private function createOrderWithPaymentMethod(): array
    {
        return [
            'id' => '84',
            'customerLanguage' => 'de',
            'paymentMethod_id' => '11',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createMessageModel(string $messageTypeId): array
    {
        return [
            'pid' => $messageTypeId,
            'messageLanguage' => 'de',
            'multilanguage' => [
                'subject' => 'Rechnung',
                'content_html' => '',
                'content_rawtext' => '',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createPaymentTermsMessageModel(string $messageLanguage): array
    {
        return [
            'messageLanguage' => $messageLanguage,
            'multilanguage' => [
                'subject' => '##einvoicingPaymentDueDate##',
                'content_html' => '[##einvoicingPaymentTermsNote##]',
                'content_rawtext' => '##einvoicingPaymentTermsDays##',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createOrder(string $orderId): array
    {
        return [
            'id' => $orderId,
            'customerLanguage' => 'de',
        ];
    }
}
