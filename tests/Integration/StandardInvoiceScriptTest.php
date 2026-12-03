<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Integration;

require_once __DIR__ . '/../Support/StandardInvoiceScriptTestSupport.php';

use LeadingSystems\MerconisBundle\EInvoicing\Contao\EInvoicingShopSettingsCallbacks;
use LeadingSystems\MerconisBundle\EInvoicing\Script\InvoiceAttachmentDeclaration;
use LeadingSystems\MerconisBundle\EInvoicing\Support\EInvoicingSnapshotFields;
use LeadingSystems\MerconisBundle\Tests\Support\EInvoicingConfigStub;
use LeadingSystems\MerconisBundle\Tests\Support\PdfTextRecorder;
use LeadingSystems\MerconisBundle\Tests\Support\RecordingStandardInvoiceScript;
use LeadingSystems\MerconisBundle\Tests\Support\StandardInvoiceScriptTestEnvironment;
use Merconis\Core\dynamicAttachment_invoice_01;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Inhalt der mitgelieferten Standard-PDF-Rechnung nach
 * `spec/product/11-messaging-system.md`, Abschnitt 6.5: Kontenblock je
 * Payment Means Code, Kundennummer "-" ohne Wert, Lieferantennummer nur mit
 * Wert, Beschriftungen in der Kundensprache und das Verhalten ohne
 * Rechnungsdatensatz.
 */
final class StandardInvoiceScriptTest extends TestCase
{
    use StandardInvoiceScriptTestEnvironment;

    private const INVOICE_NUMBER = 'RE-2026-0902';

    private const INFO_BLOCK_VALUE_X = 181.0;

    /**
     * Zwei Verkäuferkonten, keine Lieferantennummer, Gastbestellung.
     */
    private const FIXTURE_ID = 'S7-EINV-003';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpStandardInvoiceScriptEnvironment();
        $this->loadFixture(self::FIXTURE_ID);
    }

    protected function tearDown(): void
    {
        $this->tearDownStandardInvoiceScriptEnvironment();

        parent::tearDown();
    }

    public function testTheStandardInvoiceDeclaresItselfAsInvoiceAttachment(): void
    {
        self::assertTrue(InvoiceAttachmentDeclaration::isDeclaredBy(dynamicAttachment_invoice_01::class));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function paymentMeansCodeProvider(): iterable
    {
        yield 'credit transfer (30)' => ['30', true];
        yield 'payment to bank account (42)' => ['42', true];
        yield 'SEPA credit transfer (58)' => ['58', true];
        yield 'SEPA direct debit (59)' => ['59', false];
        yield 'online payment service (68)' => ['68', false];
    }

    #[DataProvider('paymentMeansCodeProvider')]
    public function testAccountBlockAppearsOnlyForTheCodesWithSellerAccounts(string $paymentMeansCode, bool $accountBlockExpected): void
    {
        $this->orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = $paymentMeansCode;

        if ($paymentMeansCode === '59') {
            $this->orderData[EInvoicingSnapshotFields::ORDER_MANDATE_REFERENCE_ORDER_KEY] = 'MANDATE-2026-0902';
            $this->orderData[EInvoicingSnapshotFields::ORDER_DEBTOR_IBAN_ORDER_KEY] = 'DE89370400440532013000';
            EInvoicingConfigStub::$values[EInvoicingSnapshotFields::SHOP_SETTINGS_CREDITOR_ID_FIELD] = 'DE98ZZZ09999999999';
        }

        $this->bootScriptContainer();
        $pdf = $this->runAndGetTexts();

        $accountLines = $this->textsStartingWith($pdf, 'IBAN: ');
        $remittanceLines = $this->textsStartingWith($pdf, 'Verwendungszweck: ');

        if ($accountBlockExpected) {
            self::assertContains('Bankverbindung', $pdf->texts());
            self::assertCount(2, $accountLines);
            self::assertSame(['Verwendungszweck: ' . self::INVOICE_NUMBER], $remittanceLines);
        } else {
            self::assertNotContains('Bankverbindung', $pdf->texts());
            self::assertSame([], $accountLines);
            self::assertSame([], $remittanceLines);
        }
    }

    public function testAccountsAppearInTheOrderOfTheBasicSettingsWithOnlyTheMaintainedDetails(): void
    {
        EInvoicingConfigStub::$values[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] = json_encode([
            ['DE02 1203 0000 0000 2020 51', '', ''],
            ['de44500105175407324931', 'inGDdeffxxx', 'Merconis GmbH'],
        ]);

        $this->bootScriptContainer();
        $pdf = $this->runAndGetTexts();

        self::assertSame(
            [
                'IBAN: DE02120300000000202051',
                'IBAN: DE44500105175407324931, BIC: INGDDEFFXXX, Kontoinhaber: Merconis GmbH',
            ],
            $this->textsStartingWith($pdf, 'IBAN: ')
        );
    }

    public function testCodeFortyTwoWithoutAccountsShowsNoAccountBlock(): void
    {
        $this->orderData[EInvoicingSnapshotFields::ORDER_PAYMENT_MEANS_CODE_ORDER_KEY] = '42';
        EInvoicingConfigStub::$values[EInvoicingShopSettingsCallbacks::SELLER_ACCOUNTS_FIELD] = '';

        $this->bootScriptContainer();
        $pdf = $this->runAndGetTexts();

        self::assertNotContains('Bankverbindung', $pdf->texts());
        self::assertSame([], $this->textsStartingWith($pdf, 'Verwendungszweck: '));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyCustomerNumberProvider(): iterable
    {
        yield 'customer number 0' => ['0'];
        yield 'empty customer number' => [''];
    }

    #[DataProvider('emptyCustomerNumberProvider')]
    public function testCustomerNumberWithoutValueIsShownAsDash(string $customerNumber): void
    {
        $this->orderData['customerNr'] = $customerNumber;

        $this->bootScriptContainer();
        $pdf = $this->runAndGetTexts();

        self::assertSame('-', $pdf->valueInRowOf('Kunden-Nr.', self::INFO_BLOCK_VALUE_X));
    }

    public function testCustomerNumberWithValueIsShown(): void
    {
        $this->orderData['customerNr'] = '42';

        $this->bootScriptContainer();
        $pdf = $this->runAndGetTexts();

        self::assertSame('42', $pdf->valueInRowOf('Kunden-Nr.', self::INFO_BLOCK_VALUE_X));
    }

    public function testSupplierNumberRowAppearsOnlyWhenMaintained(): void
    {
        $this->bootScriptContainer();
        $pdfWithoutSupplierNumber = $this->runAndGetTexts();

        EInvoicingConfigStub::$values[EInvoicingShopSettingsCallbacks::SELLER_IDENTIFIER_FIELD] = 'LIEF-0815';
        $this->bootScriptContainer();
        $pdfWithSupplierNumber = $this->runAndGetTexts();

        self::assertNotContains('Lieferanten-Nr.', $pdfWithoutSupplierNumber->texts());
        self::assertSame('LIEF-0815', $pdfWithSupplierNumber->valueInRowOf('Lieferanten-Nr.', self::INFO_BLOCK_VALUE_X));
    }

    public function testLabelsOfTheInvoiceRecordValuesAreInTheCustomerLanguage(): void
    {
        $this->orderData['customerLanguage'] = 'en';
        $this->loadCoreLabels('en');
        $this->setPaid();

        $this->bootScriptContainer();
        $pdf = $this->runAndGetTexts();

        self::assertSame(['en'], array_values(array_unique($this->translator->requestedLocales)));
        self::assertSame('03.12.2026', $pdf->valueInRowOf('Delivery date', self::INFO_BLOCK_VALUE_X));
        self::assertNotNull($pdf->valueInRowOf('Already paid', 153.0));
        self::assertSame('0,00 €', $pdf->valueInRowOf('Amount due', 153.0));
        self::assertContains('The invoice amount has already been paid.', $pdf->texts());
        self::assertContains('Bank details', $pdf->texts());
        self::assertSame(['Payment reference: ' . self::INVOICE_NUMBER], $this->textsStartingWith($pdf, 'Payment reference: '));
    }

    public function testGermanCustomerGetsGermanLabels(): void
    {
        $this->bootScriptContainer();
        $pdf = $this->runAndGetTexts();

        self::assertSame(['de'], array_values(array_unique($this->translator->requestedLocales)));
        self::assertSame('03.12.2026', $pdf->valueInRowOf('Leistungsdatum', self::INFO_BLOCK_VALUE_X));
        self::assertSame(['Fällig am: 17.12.2026'], $this->textsStartingWith($pdf, 'Fällig am'));
    }

    public function testOpenInvoiceWithoutPaymentTermsTextShowsOnlyTheDueDate(): void
    {
        foreach (array_keys($this->paymentMethod) as $fieldName) {
            if (str_starts_with($fieldName, 'einvoicingPaymentTermsNote')) {
                $this->paymentMethod[$fieldName] = '';
            }
        }

        $this->bootScriptContainer();
        $pdf = $this->runAndGetTexts();

        self::assertSame([], array_values(array_filter(
            $pdf->recordedTexts,
            static fn (array $recordedText): bool => $recordedText['method'] === 'MultiCell'
        )));
        self::assertSame(['Fällig am: 17.12.2026'], $this->textsStartingWith($pdf, 'Fällig am'));
    }

    public function testOrderWithoutCustomerLanguageGetsEnglishLabels(): void
    {
        $this->orderData['customerLanguage'] = '';

        $this->bootScriptContainer();
        $pdf = $this->runAndGetTexts();

        self::assertSame(['en'], array_values(array_unique($this->translator->requestedLocales)));
        self::assertNotNull($pdf->valueInRowOf('Delivery date', self::INFO_BLOCK_VALUE_X));
    }

    public function testWithoutInvoiceRecordNoInvoiceIsCreatedAndTheReasonIsLogged(): void
    {
        EInvoicingConfigStub::$values['ls_shop_einvoicingSellerName'] = '';

        $this->bootScriptContainer();
        $script = new RecordingStandardInvoiceScript($this->orderData, self::INVOICE_NUMBER, []);

        self::assertNull($script->parse());
        self::assertNull($script->pdfTexts);
        self::assertCount(1, $this->errorLogger->records);
        self::assertStringContainsString('EINVOICING_MISSING_BT_27', $this->errorLogger->records[0]['message']);
        self::assertStringContainsString((string) $this->orderData['orderNr'], $this->errorLogger->records[0]['message']);
        self::assertFileDoesNotExist($this->projectDir . '/files/merconisfiles/dynamicAttachmentFiles/generatedFiles/invoice_' . self::INVOICE_NUMBER . '.pdf');
    }

    public function testWithoutInvoiceNumberNoInvoiceIsCreated(): void
    {
        $this->bootScriptContainer();
        $script = new RecordingStandardInvoiceScript($this->orderData, null, []);

        self::assertNull($script->parse());
        self::assertCount(1, $this->errorLogger->records);
        self::assertStringContainsString('EINVOICING_INVOICE_NUMBER_MISSING', $this->errorLogger->records[0]['message']);
    }

    private function setPaid(): void
    {
        EInvoicingConfigStub::$values[EInvoicingShopSettingsCallbacks::PAID_STATUS_DIMENSION_FIELD] = '2';
        EInvoicingConfigStub::$values[EInvoicingShopSettingsCallbacks::PAID_STATUS_VALUES_FIELD] = serialize(['payed']);
        $this->orderData['status02'] = 'payed';
    }

    private function runAndGetTexts(): PdfTextRecorder
    {
        $pdf = $this->runStandardInvoiceScript(self::INVOICE_NUMBER)->pdfTexts;
        self::assertInstanceOf(PdfTextRecorder::class, $pdf);

        return $pdf;
    }

    /**
     * @return list<string>
     */
    private function textsStartingWith(PdfTextRecorder $pdf, string $prefix): array
    {
        return array_values(array_filter($pdf->texts(), static fn (string $text): bool => str_starts_with($text, $prefix)));
    }
}
