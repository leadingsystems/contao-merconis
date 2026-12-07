<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Unit;

use LeadingSystems\MerconisBundle\EInvoicing\Failure\EInvoicingErrorCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EInvoicingErrorCodeCatalogTest extends TestCase
{
    private const LANGUAGES = ['de', 'en'];

    /**
     * Texte der Händlerbenachrichtigung und die erwarteten Platzhalter
     * (alphabetisch sortiert).
     */
    private const MERCHANT_NOTIFICATION_PLACEHOLDERS = [
        'subject' => ['orderNumber'],
        'introduction' => [],
        'orderNumber' => ['orderNumber'],
        'messageType' => ['messageTypeId', 'messageTypeTitle'],
        'messageTypeUnknown' => [],
        'invoiceNumber' => ['invoiceNumber'],
        'invoiceNumberUnused' => ['invoiceNumber'],
        'outcome' => ['outcome'],
        'outcomes' => [],
        'failureReasons' => [],
        'retryWithRetainableTrigger' => [],
        'regenerationWithInvoiceNumber' => ['invoiceNumber', 'orderNumber'],
        'regenerationWithoutInvoiceNumber' => ['orderNumber'],
        'deliveryDateHint' => [],
    ];

    /**
     * Bezeichnungen des Ausgangs (`spec/product/27-e-invoicing.md`,
     * Abschnitt 3.6, Regel 3) je Fall von `MessageDispatchOutcome`.
     */
    private const OUTCOME_TEXT_KEYS = ['sent', 'heldBack', 'sentWithoutInvoiceAttachments', 'notDelivered'];

    /**
     * Texte der Rückmeldung im Backend und die erwarteten Platzhalter
     * (alphabetisch sortiert).
     */
    private const BACKEND_FEEDBACK_PLACEHOLDERS = [
        'headlineHeldBack' => ['messageType', 'orderNumber'],
        'headlineNotDelivered' => ['messageType', 'orderNumber'],
        'headlinePartlyDelivered' => ['messageType', 'orderNumber'],
        'deliveryFailure' => ['message'],
    ];

    public function testEveryCodeFollowsTheCodeSchema(): void
    {
        foreach (EInvoicingErrorCode::cases() as $errorCode) {
            self::assertMatchesRegularExpression('/^EINVOICING_[A-Z0-9_]+$/', $errorCode->value);
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function languageProvider(): iterable
    {
        foreach (self::LANGUAGES as $language) {
            yield $language => [$language];
        }
    }

    /**
     * @dataProvider languageProvider
     */
    #[DataProvider('languageProvider')]
    public function testEveryCodeHasADescriptionWithMatchingPlaceholders(string $language): void
    {
        $descriptionsByCode = $this->loadDescriptionsByCode($language);

        foreach (EInvoicingErrorCode::cases() as $errorCode) {
            self::assertArrayHasKey($errorCode->value, $descriptionsByCode, $language . ': ' . $errorCode->value);

            $expectedPlaceholders = $errorCode->parameterNames();
            sort($expectedPlaceholders);
            $descriptionEntry = $descriptionsByCode[$errorCode->value];

            if ($errorCode->hasOptionalParameters()) {
                self::assertIsArray($descriptionEntry, $language . ': ' . $errorCode->value);
                self::assertSame([], $this->extractPlaceholders($descriptionEntry['withoutParameters']));
                self::assertSame($expectedPlaceholders, $this->extractPlaceholders($descriptionEntry['withParameters']));
                self::assertNotSame('', trim($descriptionEntry['withoutParameters']));

                continue;
            }

            self::assertIsString($descriptionEntry, $language . ': ' . $errorCode->value);
            self::assertNotSame('', trim($descriptionEntry), $language . ': ' . $errorCode->value);
            self::assertSame(
                $expectedPlaceholders,
                $this->extractPlaceholders($descriptionEntry),
                $language . ': ' . $errorCode->value
            );
        }
    }

    /**
     * @dataProvider languageProvider
     */
    #[DataProvider('languageProvider')]
    public function testFieldMappingInvalidHasDescriptionsWithAndWithoutKey(string $language): void
    {
        $descriptionEntry = $this->loadDescriptionsByCode($language)[EInvoicingErrorCode::FIELD_MAPPING_INVALID->value];

        self::assertTrue(EInvoicingErrorCode::FIELD_MAPPING_INVALID->hasOptionalParameters());
        self::assertSame(['key'], EInvoicingErrorCode::FIELD_MAPPING_INVALID->parameterNames());
        self::assertSame([], $this->extractPlaceholders($descriptionEntry['withoutParameters']));
        self::assertSame(['key'], $this->extractPlaceholders($descriptionEntry['withParameters']));

        foreach ($descriptionEntry as $description) {
            self::assertStringContainsString(
                'files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php',
                $description,
                $language
            );
        }
    }

    /**
     * @dataProvider languageProvider
     */
    #[DataProvider('languageProvider')]
    public function testOrderReconciliationCodesHaveDescriptionsWithTheirParameters(string $language): void
    {
        $descriptionsByCode = $this->loadDescriptionsByCode($language);
        $expectedPlaceholdersByCode = [
            'EINVOICING_ORDER_TAX_MISSING' => ['taxClassId'],
            'EINVOICING_ORDER_TAX_AMBIGUOUS' => ['taxClassId'],
            'EINVOICING_UNSUPPORTED_COUPON' => [],
            'EINVOICING_TOTALS_MISMATCH' => ['invoicedAmount', 'roundingAmount'],
        ];

        foreach ($expectedPlaceholdersByCode as $code => $expectedPlaceholders) {
            self::assertSame($expectedPlaceholders, EInvoicingErrorCode::from($code)->parameterNames(), $code);
            self::assertIsString($descriptionsByCode[$code], $language . ': ' . $code);
            self::assertSame($expectedPlaceholders, $this->extractPlaceholders($descriptionsByCode[$code]), $language . ': ' . $code);
        }

        self::assertStringContainsString(
            $language === 'de' ? 'außerhalb der E-Rechnung' : 'outside the e-invoice',
            $descriptionsByCode['EINVOICING_UNSUPPORTED_COUPON']
        );
    }

    /**
     * @dataProvider languageProvider
     */
    #[DataProvider('languageProvider')]
    public function testInvalidOutputFormatHasADescriptionWithThePassedValue(string $language): void
    {
        $description = $this->loadDescriptionsByCode($language)['EINVOICING_INVALID_OUTPUT_FORMAT'];

        self::assertSame('EINVOICING_INVALID_OUTPUT_FORMAT', EInvoicingErrorCode::INVALID_OUTPUT_FORMAT->value);
        self::assertSame(['outputFormat'], EInvoicingErrorCode::INVALID_OUTPUT_FORMAT->parameterNames());
        self::assertIsString($description, $language);
        self::assertSame(['outputFormat'], $this->extractPlaceholders($description), $language);

        foreach (['"hybrid"', '"xml"', '"both"', 'einvoicingOutputFormat', '--format'] as $allowedValueHint) {
            self::assertStringContainsString($allowedValueHint, $description, $language);
        }
    }

    /**
     * Duplikatschutz der Console (Impl 0036, Tabelle; Impl 0035).
     *
     * @dataProvider languageProvider
     */
    #[DataProvider('languageProvider')]
    public function testAlreadyIssuedHasADescriptionWithThePaths(string $language): void
    {
        $description = $this->loadDescriptionsByCode($language)['EINVOICING_ALREADY_ISSUED'];

        self::assertSame('EINVOICING_ALREADY_ISSUED', EInvoicingErrorCode::ALREADY_ISSUED->value);
        self::assertSame(['paths'], EInvoicingErrorCode::ALREADY_ISSUED->parameterNames());
        self::assertFalse(EInvoicingErrorCode::ALREADY_ISSUED->hasOptionalParameters());
        self::assertIsString($description, $language);
        self::assertSame(['paths'], $this->extractPlaceholders($description), $language);
        self::assertStringContainsString($language === 'de' ? 'Duplikat' : 'duplicate', $description, $language);
    }

    /**
     * Hinweis zum Lieferdatum (`spec/product/27-e-invoicing.md`, Abschnitt
     * 3.6, Regel 3; Abschnitt 6.8).
     *
     * @dataProvider languageProvider
     */
    #[DataProvider('languageProvider')]
    public function testDeliveryDateHintNamesTheCalendarMonthAndTheFieldOfTheOrder(string $language): void
    {
        $deliveryDateHint = $this->loadLanguageStrings($language)['einvoicingMerchantNotification']['deliveryDateHint'];
        $deliveryDateFieldLabel = $this->loadLanguageFile($language)['tl_ls_shop_orders']['ls_contao-merconis']['einvoicingDeliveryDate'][0];

        self::assertStringContainsString($language === 'de' ? 'Kalendermonat der Leistung' : 'calendar month of the supply', $deliveryDateHint);
        self::assertStringContainsString('"' . $deliveryDateFieldLabel . '"', $deliveryDateHint);
    }

    /**
     * Fehlersituationen der Rechnungsnachricht (Impl 0036, Tabelle).
     *
     * @dataProvider languageProvider
     */
    #[DataProvider('languageProvider')]
    public function testInvoiceMessageCodesHaveDescriptionsWithTheirParameters(string $language): void
    {
        $descriptionsByCode = $this->loadDescriptionsByCode($language);
        $expectedParametersByCode = [
            'EINVOICING_ATTACHMENT_NO_FILE' => ['scriptFile'],
            'EINVOICING_ATTACHMENT_RECORD_NOT_USED' => ['scriptFile'],
            'EINVOICING_ATTACHMENT_RECORD_MISMATCH' => [],
            'EINVOICING_MESSAGE_DELIVERY_FAILED' => ['message'],
        ];

        foreach ($expectedParametersByCode as $code => $expectedParameters) {
            self::assertSame($expectedParameters, EInvoicingErrorCode::from($code)->parameterNames(), $code);
            self::assertIsString($descriptionsByCode[$code], $language . ': ' . $code);
            self::assertSame($expectedParameters, $this->extractPlaceholders($descriptionsByCode[$code]), $language . ': ' . $code);
        }
    }

    /**
     * @dataProvider languageProvider
     */
    #[DataProvider('languageProvider')]
    public function testMerchantNotificationTextsExistWithTheExpectedPlaceholders(string $language): void
    {
        $notificationTexts = $this->loadLanguageStrings($language)['einvoicingMerchantNotification'];

        self::assertSame(
            array_keys(self::MERCHANT_NOTIFICATION_PLACEHOLDERS),
            array_keys($notificationTexts),
            $language
        );

        foreach (self::MERCHANT_NOTIFICATION_PLACEHOLDERS as $textKey => $expectedPlaceholders) {
            if ($textKey === 'outcomes') {
                continue;
            }

            self::assertIsString($notificationTexts[$textKey], $language . ': ' . $textKey);
            self::assertNotSame('', trim($notificationTexts[$textKey]), $language . ': ' . $textKey);
            self::assertSame($expectedPlaceholders, $this->extractPlaceholders($notificationTexts[$textKey]), $language . ': ' . $textKey);
        }

        self::assertSame(self::OUTCOME_TEXT_KEYS, array_keys($notificationTexts['outcomes']), $language);

        foreach ($notificationTexts['outcomes'] as $outcomeKey => $outcomeText) {
            self::assertIsString($outcomeText, $language . ': ' . $outcomeKey);
            self::assertNotSame('', trim($outcomeText), $language . ': ' . $outcomeKey);
        }
    }

    public function testOutcomeTextsAreTheTermsOfTheSpecification(): void
    {
        self::assertSame(
            ['sent' => 'versendet', 'heldBack' => 'zurückgehalten', 'sentWithoutInvoiceAttachments' => 'ohne Rechnungsanhänge versendet', 'notDelivered' => 'nicht zugestellt'],
            $this->loadLanguageStrings('de')['einvoicingMerchantNotification']['outcomes']
        );
    }

    /**
     * @dataProvider languageProvider
     */
    #[DataProvider('languageProvider')]
    public function testBackendFeedbackTextsExistWithTheExpectedPlaceholders(string $language): void
    {
        $feedbackTexts = $this->loadLanguageStrings($language)['einvoicingBackendFeedback'];

        self::assertSame(array_keys(self::BACKEND_FEEDBACK_PLACEHOLDERS), array_keys($feedbackTexts), $language);

        foreach (self::BACKEND_FEEDBACK_PLACEHOLDERS as $textKey => $expectedPlaceholders) {
            self::assertIsString($feedbackTexts[$textKey], $language . ': ' . $textKey);
            self::assertNotSame('', trim($feedbackTexts[$textKey]), $language . ': ' . $textKey);
            self::assertSame($expectedPlaceholders, $this->extractPlaceholders($feedbackTexts[$textKey]), $language . ': ' . $textKey);
        }
    }

    /**
     * @dataProvider languageProvider
     */
    #[DataProvider('languageProvider')]
    public function testLanguageFileContainsNoCodesOutsideTheCatalog(string $language): void
    {
        $catalogCodes = array_map(
            static fn (EInvoicingErrorCode $errorCode): string => $errorCode->value,
            EInvoicingErrorCode::cases()
        );
        $languageCodes = array_keys($this->loadDescriptionsByCode($language));

        sort($catalogCodes);
        sort($languageCodes);

        self::assertSame($catalogCodes, $languageCodes);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadDescriptionsByCode(string $language): array
    {
        return $this->loadLanguageStrings($language)['einvoicingFailureReasons'];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadLanguageStrings(string $language): array
    {
        return $this->loadLanguageFile($language)['MSC']['ls_contao-merconis'];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadLanguageFile(string $language): array
    {
        $languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $previousLanguageStrings = $GLOBALS['TL_LANG'] ?? null;

        try {
            require __DIR__ . '/../../src/Resources/contao/languages/' . $language . '/einvoicing.php';

            return $GLOBALS['TL_LANG']['lsShopEinvoicing'];
        } finally {
            if ($languageStringsExisted) {
                $GLOBALS['TL_LANG'] = $previousLanguageStrings;
            } else {
                unset($GLOBALS['TL_LANG']);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function extractPlaceholders(string $description): array
    {
        preg_match_all('/\{([A-Za-z]+)\}/', $description, $matches);
        $placeholders = array_values(array_unique($matches[1]));
        sort($placeholders);

        return $placeholders;
    }
}
