<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\EInvoicing\Contao;

use Contao\Config;
use Contao\Input;
use LeadingSystems\MerconisBundle\EInvoicing\Support\BankAccountIdentifier;
use LeadingSystems\MerconisBundle\EInvoicing\Support\RemittanceTemplate;
use Merconis\Core\ls_shop_generalHelper;

/**
 * DCA-Callbacks der E-Rechnungs-Palette in `tl_lsShopSettings`
 * (Impl 0034; `spec/product/27-e-invoicing.md`, Abschnitte 6.1, 6.11, 6.12).
 *
 * Die Meldungen stehen in `languages/<de|en>/einvoicing.php` und werden von
 * `EInvoicingDcaHook` beim Laden des DCA nach `$GLOBALS['TL_LANG']['tl_lsShopSettings']`
 * übernommen.
 */
final class EInvoicingShopSettingsCallbacks
{
    public const SELLER_ACCOUNTS_FIELD = 'ls_shop_einvoicingSellerAccounts';
    public const SELLER_IDENTIFIER_FIELD = 'ls_shop_einvoicingSellerIdentifier';
    public const REMITTANCE_TEMPLATE_FIELD = 'ls_shop_einvoicingRemittanceTemplate';
    public const PAID_STATUS_DIMENSION_FIELD = 'ls_shop_einvoicingPaidStatusDimension';
    public const PAID_STATUS_VALUES_FIELD = 'ls_shop_einvoicingPaidStatusValues';

    /** @var list<string> */
    public const PAID_STATUS_DIMENSIONS = ['1', '2', '3', '4', '5'];

    private const SHOP_SETTINGS_TABLE = 'tl_lsShopSettings';
    private const TRANSLATION_SCOPE = 'ls_contao-merconis';
    private const ERROR_MESSAGES_KEY = 'einvoicingSettingsErrors';

    private const ACCOUNT_COLUMN_IBAN = 0;
    private const ACCOUNT_COLUMN_BIC = 1;
    private const ACCOUNT_COLUMN_ACCOUNT_NAME = 2;
    private const ACCOUNT_COLUMN_BANK_NAME = 3;

    /**
     * `save_callback` der Kontenliste: prüft und normalisiert den ganzen
     * JSON-Wert des Widgets `merconisWidgetMultiText` (Zeilen IBAN, BIC,
     * Kontoinhaber, Bankname ohne Schlüssel). Ganz leere Zeilen werden
     * verworfen. Zeilen aus der Zeit vor der Spalte Bankname haben drei
     * Zellen; die fehlende Zelle gilt als leer.
     *
     * @throws \RuntimeException Mit der Meldung für das Backend, wenn eine Zeile
     *                           nicht gespeichert werden darf
     */
    public static function validateSellerAccounts(mixed $value): string
    {
        $accountsJson = trim((string) $value);

        if ($accountsJson === '') {
            return '';
        }

        $postedAccountRows = json_decode($accountsJson, true);

        if (!is_array($postedAccountRows) || !array_is_list($postedAccountRows)) {
            throw new \RuntimeException(self::errorMessage('sellerAccountsUnreadable'));
        }

        $sellerAccounts = [];
        $rowErrorMessages = [];

        foreach ($postedAccountRows as $rowIndex => $postedAccountRow) {
            if (!is_array($postedAccountRow)) {
                throw new \RuntimeException(self::errorMessage('sellerAccountsUnreadable'));
            }

            $rowNumber = (string) ($rowIndex + 1);
            $iban = BankAccountIdentifier::normalize(self::accountCell($postedAccountRow, self::ACCOUNT_COLUMN_IBAN));
            $bic = BankAccountIdentifier::normalize(self::accountCell($postedAccountRow, self::ACCOUNT_COLUMN_BIC));
            $accountName = trim(self::accountCell($postedAccountRow, self::ACCOUNT_COLUMN_ACCOUNT_NAME));
            $bankName = trim(self::accountCell($postedAccountRow, self::ACCOUNT_COLUMN_BANK_NAME));

            if ($iban === '' && $bic === '' && $accountName === '' && $bankName === '') {
                continue;
            }

            if ($iban === '') {
                $rowErrorMessages[] = self::errorMessage('sellerAccountWithoutIban', ['{row}' => $rowNumber]);
                continue;
            }

            if (!BankAccountIdentifier::isValidIban($iban)) {
                $rowErrorMessages[] = self::errorMessage('sellerAccountInvalidIban', ['{row}' => $rowNumber, '{iban}' => $iban]);
            }

            if ($bic !== '' && !BankAccountIdentifier::isValidBic($bic)) {
                $rowErrorMessages[] = self::errorMessage('sellerAccountInvalidBic', ['{row}' => $rowNumber, '{bic}' => $bic]);
            }

            $sellerAccounts[] = [$iban, $bic, $accountName, $bankName];
        }

        if ($rowErrorMessages !== []) {
            throw new \RuntimeException(implode(' ', $rowErrorMessages));
        }

        return json_encode($sellerAccounts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * `save_callback` der Vorlage für den Verwendungszweck: lehnt Platzhalter
     * außer `{invoiceNumber}` und `{customerNumber}` ab. Länge und Zeichen
     * werden nicht geprüft.
     *
     * @throws \RuntimeException Mit der Meldung für das Backend bei unbekannten Platzhaltern
     */
    public static function validateRemittanceTemplate(mixed $value): string
    {
        $template = (string) $value;
        $unknownPlaceholders = RemittanceTemplate::findUnknownPlaceholders($template);

        if ($unknownPlaceholders !== []) {
            throw new \RuntimeException(
                self::errorMessage('remittanceTemplateUnknownPlaceholder', ['{placeholders}' => implode(', ', $unknownPlaceholders)])
            );
        }

        return $template;
    }

    /**
     * `load_callback` der Vorlage: Ohne Eintrag in `localconfig.php` zeigt das
     * Feld den Vorgabewert `{invoiceNumber}`. Eine bewusst leer gespeicherte
     * Vorlage bleibt leer.
     */
    public static function loadRemittanceTemplate(mixed $value): string
    {
        if ($value === null) {
            return RemittanceTemplate::DEFAULT_TEMPLATE;
        }

        return (string) $value;
    }

    /**
     * `save_callback` der Statusdimension "bezahlt": Wechselt die Dimension,
     * gehören die bisher gewählten Statuswerte nicht mehr zu ihr. Die Auswahl
     * wird dann in derselben Anfrage geleert, damit die Werteauswahl der neuen
     * Dimension ohne Fehlermeldung lädt.
     */
    public static function resetPaidStatusValuesOnDimensionChange(mixed $value): string
    {
        $paidStatusDimension = (string) $value;
        $storedPaidStatusDimension = (string) Config::get(self::PAID_STATUS_DIMENSION_FIELD);

        if ($paidStatusDimension !== $storedPaidStatusDimension) {
            Input::setPost(self::PAID_STATUS_VALUES_FIELD, '');
        }

        return $paidStatusDimension;
    }

    /**
     * `options_callback` der Statuswerte "bezahlt": die Werte der gewählten
     * Statusdimension aus `ls_shop_orderStatusValues01` bis `05`, ohne
     * gewählte Dimension keine.
     *
     * @return array<string, string>
     */
    public static function getPaidStatusValueOptions(): array
    {
        $paidStatusDimension = (string) Config::get(self::PAID_STATUS_DIMENSION_FIELD);

        if (!in_array($paidStatusDimension, self::PAID_STATUS_DIMENSIONS, true)) {
            return [];
        }

        $statusValuesByDimension = ls_shop_generalHelper::getStatusValues();
        $paidStatusValueOptions = [];

        foreach ($statusValuesByDimension['status0' . $paidStatusDimension] as $statusValue) {
            $paidStatusValueOptions[(string) $statusValue] = (string) $statusValue;
        }

        return $paidStatusValueOptions;
    }

    /**
     * @param array<mixed> $postedAccountRow
     *
     * @throws \RuntimeException Wenn die Zelle kein Text ist
     */
    private static function accountCell(array $postedAccountRow, int $column): string
    {
        $cellValue = $postedAccountRow[$column] ?? '';

        if (!is_string($cellValue)) {
            throw new \RuntimeException(self::errorMessage('sellerAccountsUnreadable'));
        }

        return $cellValue;
    }

    /**
     * @param array<string, string> $replacements
     */
    private static function errorMessage(string $messageKey, array $replacements = []): string
    {
        $message = $GLOBALS['TL_LANG'][self::SHOP_SETTINGS_TABLE][self::TRANSLATION_SCOPE][self::ERROR_MESSAGES_KEY][$messageKey];

        return strtr($message, $replacements);
    }
}
