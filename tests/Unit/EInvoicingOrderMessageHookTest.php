<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingOrderMessageHook;
use LeadingSystems\MerconisBundle\EInvoicing\Service\EInvoicingMessageTypeContext;
use PHPUnit\Framework\TestCase;

final class EInvoicingOrderMessageHookTest extends TestCase
{
    public function testHookReplacesPaymentTermsPlaceholdersFromPaymentMethod(): void
    {
        $GLOBALS['TL_CONFIG']['dateFormat'] = 'Y-m-d';

        $hook = new EInvoicingOrderMessageHook(new EInvoicingMessageTypeContext());
        $messageModel = [
            'messageLanguage' => 'de',
            'multilanguage' => [
                'subject' => 'Fällig am ##einvoicingPaymentDueDate##',
                'content_html' => '<p>##einvoicingPaymentTermsNote##</p>',
                'content_rawtext' => '##einvoicingPaymentTermsDays##',
            ],
        ];
        $order = [
            'customerLanguage' => 'de',
            'paymentMethod' => [
                'einvoicingPaymentTermsDays' => '14',
                'einvoicingPaymentTermsNote_de' => 'Zahlbar innerhalb von 14 Tagen netto.',
            ],
        ];

        $result = $hook->beforeSendingOrderMessage($messageModel, $order);

        self::assertSame('14', $result['multilanguage']['content_rawtext']);
        self::assertSame('<p>Zahlbar innerhalb von 14 Tagen netto.</p>', $result['multilanguage']['content_html']);
        self::assertSame(
            'Fällig am ' . (new \DateTimeImmutable('now'))->modify('+14 days')->format('Y-m-d'),
            $result['multilanguage']['subject']
        );
    }

    public function testHookIgnoresPaymentTermsOfTheMemberGroup(): void
    {
        $GLOBALS['TL_CONFIG']['dateFormat'] = 'Y-m-d';

        $hook = new EInvoicingOrderMessageHook(new EInvoicingMessageTypeContext());
        $paymentMethod = [
            'einvoicingPaymentTermsDays' => '14',
            'einvoicingPaymentTermsNote_de' => 'Zahlbar innerhalb von 14 Tagen netto.',
        ];
        $orderWithMemberGroupTerms = [
            'customerLanguage' => 'de',
            'memberGroupInfo_id' => '2',
            'paymentMethod' => $paymentMethod,
            'memberGroup' => [
                'lsShopEinvoicingPaymentTermsDays' => '0',
                'lsShopEinvoicingPaymentTermsNote' => 'Sofort fällig.',
                'lsShopEinvoicingPaymentTermsNote_de' => 'Sofort fällig.',
            ],
        ];
        $orderWithoutMemberGroupTerms = [
            'customerLanguage' => 'de',
            'paymentMethod' => $paymentMethod,
        ];

        $resultWithMemberGroupTerms = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel(), $orderWithMemberGroupTerms);
        $resultWithoutMemberGroupTerms = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel(), $orderWithoutMemberGroupTerms);

        self::assertSame($resultWithoutMemberGroupTerms, $resultWithMemberGroupTerms);
        self::assertSame('14', $resultWithMemberGroupTerms['multilanguage']['content_rawtext']);
        self::assertSame('[Zahlbar innerhalb von 14 Tagen netto.]', $resultWithMemberGroupTerms['multilanguage']['content_html']);
    }

    /**
     * @dataProvider messageLanguageTermsNoteProvider
     */
    public function testHookResolvesTermsNoteOfThePaymentMethodInTheMessageLanguage(
        string $messageLanguage,
        string $expectedTermsNote,
    ): void {
        $GLOBALS['TL_CONFIG']['dateFormat'] = 'Y-m-d';

        $hook = new EInvoicingOrderMessageHook(new EInvoicingMessageTypeContext());
        $messageModel = $this->createPaymentTermsMessageModel();
        $messageModel['messageLanguage'] = $messageLanguage;
        $order = [
            'customerLanguage' => 'de',
            'paymentMethod' => [
                'einvoicingPaymentTermsDays' => '14',
                'einvoicingPaymentTermsNote_de' => 'Zahlbar innerhalb von 14 Tagen netto.',
                'einvoicingPaymentTermsNote_en' => 'Payable within 14 days net.',
            ],
        ];

        $result = $hook->beforeSendingOrderMessage($messageModel, $order);

        self::assertSame('[' . $expectedTermsNote . ']', $result['multilanguage']['content_html']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function messageLanguageTermsNoteProvider(): iterable
    {
        yield 'german' => ['de', 'Zahlbar innerhalb von 14 Tagen netto.'];
        yield 'english' => ['en', 'Payable within 14 days net.'];
    }

    public function testHookFillsPaymentTermsPlaceholdersForPaymentTermsDaysZero(): void
    {
        $GLOBALS['TL_CONFIG']['dateFormat'] = 'Y-m-d';

        $hook = new EInvoicingOrderMessageHook(new EInvoicingMessageTypeContext());
        $order = [
            'customerLanguage' => 'de',
            'paymentMethod' => [
                'einvoicingPaymentTermsDays' => '0',
                'einvoicingPaymentTermsNote_de' => '',
            ],
        ];

        $result = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel(), $order);

        self::assertSame('0', $result['multilanguage']['content_rawtext']);
        self::assertSame('[]', $result['multilanguage']['content_html']);
        self::assertSame(date('Y-m-d'), $result['multilanguage']['subject']);
    }

    public function testHookFillsPaymentTermsPlaceholdersForEmptyPaymentTermsDays(): void
    {
        $GLOBALS['TL_CONFIG']['dateFormat'] = 'Y-m-d';

        $hook = new EInvoicingOrderMessageHook(new EInvoicingMessageTypeContext());
        $order = [
            'customerLanguage' => 'de',
            'paymentMethod' => [
                'einvoicingPaymentTermsDays' => '',
                'einvoicingPaymentTermsNote_de' => '',
            ],
        ];

        $result = $hook->beforeSendingOrderMessage($this->createPaymentTermsMessageModel(), $order);

        self::assertSame('0', $result['multilanguage']['content_rawtext']);
        self::assertSame('[]', $result['multilanguage']['content_html']);
        self::assertSame(date('Y-m-d'), $result['multilanguage']['subject']);
    }

    public function testHookStoresTheMessageTypeOfTheMessageModelForTheOrder(): void
    {
        $messageTypeContext = new EInvoicingMessageTypeContext();
        $hook = new EInvoicingOrderMessageHook($messageTypeContext);

        $hook->beforeSendingOrderMessage($this->createMessageModel('4'), $this->createOrder('84'));

        self::assertSame(4, $messageTypeContext->getMessageTypeIdForOrder(84));
    }

    public function testHookStoresTheContextEvenWithoutMultilanguageContent(): void
    {
        $messageTypeContext = new EInvoicingMessageTypeContext();
        $hook = new EInvoicingOrderMessageHook($messageTypeContext);
        $messageModel = ['pid' => '4'];

        $result = $hook->beforeSendingOrderMessage($messageModel, $this->createOrder('84'));

        self::assertSame($messageModel, $result);
        self::assertSame(4, $messageTypeContext->getMessageTypeIdForOrder(84));
    }

    public function testLaterHookCallReplacesTheContextOfAnEarlierOrderAndMessageModel(): void
    {
        $messageTypeContext = new EInvoicingMessageTypeContext();
        $hook = new EInvoicingOrderMessageHook($messageTypeContext);

        $hook->beforeSendingOrderMessage($this->createMessageModel('1'), $this->createOrder('83'));
        $hook->beforeSendingOrderMessage($this->createMessageModel('4'), $this->createOrder('84'));

        self::assertSame(4, $messageTypeContext->getMessageTypeIdForOrder(84));
        self::assertNull($messageTypeContext->getMessageTypeIdForOrder(83));
    }

    public function testMessageModelWithoutValidMessageTypeClearsAnEarlierContext(): void
    {
        $messageTypeContext = new EInvoicingMessageTypeContext();
        $hook = new EInvoicingOrderMessageHook($messageTypeContext);

        $hook->beforeSendingOrderMessage($this->createMessageModel('4'), $this->createOrder('84'));
        $hook->beforeSendingOrderMessage($this->createMessageModel(''), $this->createOrder('84'));

        self::assertNull($messageTypeContext->getMessageTypeIdForOrder(84));
    }

    public function testOrderWithoutValidIdLeavesNoUsableContext(): void
    {
        $messageTypeContext = new EInvoicingMessageTypeContext();
        $hook = new EInvoicingOrderMessageHook($messageTypeContext);

        $hook->beforeSendingOrderMessage($this->createMessageModel('4'), $this->createOrder('84'));
        $hook->beforeSendingOrderMessage($this->createMessageModel('4'), $this->createOrder('abc'));

        self::assertNull($messageTypeContext->getMessageTypeIdForOrder(84));
        self::assertNull($messageTypeContext->getMessageTypeIdForOrder(0));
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
    private function createPaymentTermsMessageModel(): array
    {
        return [
            'messageLanguage' => 'de',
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
            'paymentMethod' => [],
        ];
    }
}
