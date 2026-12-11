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
        'failureReasons' => [],
        'regenerationWithInvoiceNumber' => ['invoiceNumber', 'orderNumber'],
        'regenerationWithoutInvoiceNumber' => ['orderNumber'],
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

    #[DataProvider('languageProvider')]
    public function testVisibleCommentInvalidHasADescriptionWithFileAndFailureType(string $language): void
    {
        $description = $this->loadDescriptionsByCode($language)[EInvoicingErrorCode::VISIBLE_COMMENT_INVALID->value];

        self::assertFalse(EInvoicingErrorCode::VISIBLE_COMMENT_INVALID->hasOptionalParameters());
        self::assertSame(['failureType', 'file'], EInvoicingErrorCode::VISIBLE_COMMENT_INVALID->parameterNames());
        self::assertIsString($description);
        self::assertSame(['failureType', 'file'], $this->extractPlaceholders($description));

        foreach (['load_failed', 'not_callable', 'call_failed', 'result_not_string'] as $failureType) {
            self::assertStringContainsString('(' . $failureType . ')', $description, $language);
        }
    }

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
     * Steuerkategorie je Position (BT-151) und Zuschlag (BT-102) und AE ohne
     * USt-IdNr. des Käufers (Impl 0041).
     */
    #[DataProvider('languageProvider')]
    public function testTaxCategoryCodesHaveDescriptionsWithTheirParametersAndRemedy(string $language): void
    {
        $descriptionsByCode = $this->loadDescriptionsByCode($language);
        $expectedPlaceholdersByCode = [
            'EINVOICING_UNSUPPORTED_BT_151' => ['articleNumber', 'taxCategory'],
            'EINVOICING_INVALID_BT_151' => ['articleNumber', 'taxCategory'],
            'EINVOICING_UNSUPPORTED_BT_102' => ['chargeReason', 'taxCategory'],
            'EINVOICING_INVALID_BT_102' => ['chargeReason', 'taxCategory'],
            'EINVOICING_TAX_CATEGORY_RATE_MISMATCH' => ['position', 'taxCategory', 'taxRate'],
            'EINVOICING_MISSING_BT_48' => [],
        ];

        foreach ($expectedPlaceholdersByCode as $code => $expectedPlaceholders) {
            $actualPlaceholders = EInvoicingErrorCode::from($code)->parameterNames();
            sort($actualPlaceholders);

            self::assertSame($expectedPlaceholders, $actualPlaceholders, $code);
            self::assertSame($expectedPlaceholders, $this->extractPlaceholders($descriptionsByCode[$code]), $language . ': ' . $code);
        }

        foreach (['EINVOICING_UNSUPPORTED_BT_151', 'EINVOICING_UNSUPPORTED_BT_102'] as $code) {
            self::assertStringContainsString('"auto", Z', $descriptionsByCode[$code], $language . ': ' . $code);
            self::assertStringContainsString('AE', $descriptionsByCode[$code], $language . ': ' . $code);
            self::assertStringContainsString('dynamicAttachment_invoice_01.php', $descriptionsByCode[$code], $language . ': ' . $code);
        }

        self::assertStringContainsString('AE', $descriptionsByCode['EINVOICING_MISSING_BT_48']);
        self::assertStringContainsString('BT-48', $descriptionsByCode['EINVOICING_MISSING_BT_48']);
    }

    /**
     * Mengeneinheitencode je Position (Spec 27, Abschnitt 6.6): Ursache und
     * Position, Abhilfe an Produkt oder Variante, Reichweite der Abhilfe.
     */
    #[DataProvider('languageProvider')]
    public function testUnitCodeCodesHaveDescriptionsWithPositionRemedyAndReach(string $language): void
    {
        $descriptionsByCode = $this->loadDescriptionsByCode($language);
        $expectedPlaceholdersByCode = [
            'EINVOICING_MISSING_BT_130' => ['artNr', 'itemPosition'],
            'EINVOICING_INVALID_BT_130' => ['artNr', 'itemPosition', 'unitCode'],
        ];
        $expectedFragments = $language === 'de'
            ? ['BT-130', 'am Produkt oder an der Variante', 'nur für neue Bestellungen', 'außerhalb der E-Rechnung']
            : ['BT-130', 'at the product or the variant', 'only applies to new orders', 'outside the e-invoice'];

        foreach ($expectedPlaceholdersByCode as $code => $expectedPlaceholders) {
            $actualPlaceholders = EInvoicingErrorCode::from($code)->parameterNames();
            sort($actualPlaceholders);

            self::assertSame($expectedPlaceholders, $actualPlaceholders, $code);
            self::assertIsString($descriptionsByCode[$code], $language . ': ' . $code);
            self::assertSame($expectedPlaceholders, $this->extractPlaceholders($descriptionsByCode[$code]), $language . ': ' . $code);

            foreach ($expectedFragments as $expectedFragment) {
                self::assertStringContainsString($expectedFragment, $descriptionsByCode[$code], $language . ': ' . $code);
            }
        }
    }

    /**
     * Die USt-IdNr. des Verkäufers ist Voraussetzung (Spec 27, Abschnitte 3.3
     * und 6.1; Impl 0041): Die Beschreibung nennt das Feld der
     * Grundeinstellungen mit seiner Backend-Bezeichnung.
     */
    #[DataProvider('languageProvider')]
    public function testSellerVatIdentifierCodeNamesTheFieldOfTheBasicSettings(string $language): void
    {
        $description = $this->loadDescriptionsByCode($language)[EInvoicingErrorCode::MISSING_BT_31->value];
        [$fieldLabel, $settingsName] = $language === 'de'
            ? ['Eigene USt-IdNr.', 'Grundeinstellungen']
            : ['Own VAT ident number', 'basic settings'];

        self::assertSame([], EInvoicingErrorCode::MISSING_BT_31->parameterNames());
        self::assertIsString($description);
        self::assertStringContainsString('BT-31', $description);
        self::assertStringContainsString('"' . $fieldLabel . '"', $description);
        self::assertStringContainsString($settingsName, $description);
        self::assertStringContainsString(
            "['ls_shop_ownVATID']\t\t\t\t= array('" . $fieldLabel . "'",
            (string) file_get_contents(__DIR__ . '/../../src/Resources/contao/languages/' . $language . '/tl_lsShopSettings.php')
        );
    }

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
            self::assertIsString($notificationTexts[$textKey], $language . ': ' . $textKey);
            self::assertNotSame('', trim($notificationTexts[$textKey]), $language . ': ' . $textKey);
            self::assertSame($expectedPlaceholders, $this->extractPlaceholders($notificationTexts[$textKey]), $language . ': ' . $textKey);
        }
    }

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
        $languageStringsExisted = array_key_exists('TL_LANG', $GLOBALS);
        $previousLanguageStrings = $GLOBALS['TL_LANG'] ?? null;

        try {
            require __DIR__ . '/../../src/Resources/contao/languages/' . $language . '/einvoicing.php';

            return $GLOBALS['TL_LANG']['lsShopEinvoicing']['MSC']['ls_contao-merconis'];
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
