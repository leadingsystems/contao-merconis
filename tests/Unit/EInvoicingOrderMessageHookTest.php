<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

require_once __DIR__ . '/../Support/EInvoicingFixtureLoader.php';
require_once __DIR__ . '/../Support/EInvoicingTestServices.php';

use Contao\Date;
use Contao\Email;
use Contao\System;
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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Mailer\MailerInterface;

final class EInvoicingOrderMessageHookTest extends TestCase
{
    use EInvoicingTestServices;

    private const DISPATCH_DATE = '2026-12-03 10:00:00';

    /**
     * @var list<string>
     */
    private array $fetchAssociativeQueries = [];

    private ?ContainerInterface $previousContainer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['TL_CONFIG']['dateFormat'] = 'Y-m-d';
        EInvoicingConfigStub::$values = [];
    }

    protected function tearDown(): void
    {
        EInvoicingConfigStub::$values = [];

        if ($this->previousContainer !== null) {
            System::setContainer($this->previousContainer);
        }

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

    /**
     * Speicherform von Contao 5.3 (`Input::encodeInput()`, Modus `encodeAll`)
     * und `&amp;` aus Altdaten; `\1` und `$1` sind Text, kein Rückverweis.
     */
    public function testHookFillsTheDecodedPaymentTermsNoteAndMasksItForTheMessageBodies(): void
    {
        $hook = $this->createHook([
            'einvoicingPaymentTermsDays' => '14',
            'einvoicingPaymentTermsNote_de' => 'Zahlbar &#40;netto&#41; &amp; ohne Abzug &#60;b&#62; O&#39;Brien &#92;1 $1',
        ]);
        $messageModel = [
            'messageLanguage' => 'de',
            'multilanguage' => [
                'subject' => '##einvoicingPaymentTermsNote##',
                'content_html' => '<p>&#35;&#35;einvoicingPaymentTermsNote&#35;&#35;</p>',
                'content_rawtext' => '##einvoicingPaymentTermsNote##',
            ],
        ];

        $result = $hook->beforeSendingOrderMessage($messageModel, $this->createOrderWithPaymentMethod());

        self::assertSame("Zahlbar (netto) & ohne Abzug <b> O'Brien \\1 \$1", $result['multilanguage']['subject']);
        self::assertSame("Zahlbar (netto) & ohne Abzug &#60;b> O'Brien \\1 \$1", $result['multilanguage']['content_rawtext']);
        self::assertSame(
            '<p>Zahlbar (netto) &amp; ohne Abzug &lt;b&gt; O&#039;Brien \\1 $1</p>',
            $result['multilanguage']['content_html']
        );
    }

    /**
     * Versandweg von `ls_shop_orderMessages`: Der Plaintext-Body läuft durch das
     * Rawtext-Template (`strip_tags()`) und wird von `Contao\Email` dekodiert, der
     * Betreff wird in `renderMessage()` dekodiert. Ein rohes `<` vor einer Ziffer
     * würde `strip_tags()` als Tag-Beginn werten und den Rest des Plaintext-Bodys
     * entfernen.
     */
    public function testLessThanSignOfThePaymentTermsNoteArrivesInTheSentMail(): void
    {
        $hook = $this->createHook([
            'einvoicingPaymentTermsDays' => '14',
            'einvoicingPaymentTermsNote_de' => 'Skonto 2 % bei Zahlung &#60;10 Tage &amp; O&#39;Brien',
        ]);
        $messageModel = [
            'messageLanguage' => 'de',
            'multilanguage' => [
                'subject' => 'Rechnung: ##einvoicingPaymentTermsNote##',
                'content_html' => '<p>##einvoicingPaymentTermsNote##</p><p>Danke! Ihr Team</p>',
                'content_rawtext' => 'Bedingungen: ##einvoicingPaymentTermsNote##<br>Danke! Ihr Team',
            ],
        ];

        $result = $hook->beforeSendingOrderMessage($messageModel, $this->createOrderWithPaymentMethod());
        $email = $this->createEmail();
        $email->subject = html_entity_decode($result['multilanguage']['subject']);
        $email->html = $result['multilanguage']['content_html'];
        $email->text = $this->renderRawtextTemplate($result['multilanguage']['content_rawtext']);

        self::assertSame("Bedingungen: Skonto 2 % bei Zahlung <10 Tage & O'Brien\r\nDanke! Ihr Team", $email->text);
        self::assertSame("Rechnung: Skonto 2 % bei Zahlung <10 Tage & O'Brien", $email->subject);
        self::assertSame(
            '<p>Skonto 2 % bei Zahlung &lt;10 Tage &amp; O&#039;Brien</p><p>Danke! Ihr Team</p>',
            $email->html
        );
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

    private function createEmail(): Email
    {
        $this->previousContainer ??= System::getContainer();
        $container = new ContainerBuilder();
        $container->setParameter('kernel.charset', 'UTF-8');
        System::setContainer($container);

        return new Email($this->createMock(MailerInterface::class));
    }

    /**
     * Rendert das mitgelieferte Rawtext-Template mit `$this->content` wie
     * `FrontendTemplate`.
     */
    private function renderRawtextTemplate(string $content): string
    {
        $templateData = new class ($content) {
            public function __construct(public readonly string $content)
            {
            }
        };
        $renderTemplate = function (string $templatePath): string {
            ob_start();
            include $templatePath;

            return (string) ob_get_clean();
        };

        return $renderTemplate->call(
            $templateData,
            dirname(__DIR__, 2) . '/src/Resources/contao/templates/template_merconisMessageRawtext_default.html5'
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
