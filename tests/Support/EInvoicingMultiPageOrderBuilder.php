<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Support;

/**
 * Konstruierte Bestelldaten für eine mehrseitige Rechnung (Impl 0039,
 * Entscheidung "Tests"; im Testsystem gibt es nicht genug Produkte). Genutzt
 * vom Unit-Test des sichtbaren Teils und vom Einmalscript des Prüffalls Q1.
 */
final class EInvoicingMultiPageOrderBuilder
{
    private const PRICES_IN_CENTS = [100, 990, 2450, 375, 12900, 85];
    private const VARIANT_COLORS = ['Rot', 'Blau', 'Grün'];

    /**
     * Vervielfacht die Positionen der Basisbestellung und rechnet Warenwert,
     * Gesamtbetrag und Steuer neu. Setzt eine Bestellung im Nettomodus mit
     * einer einzigen Steuerklasse voraus (S1-EINV-002); Versand und Zahlung
     * bleiben unverändert.
     *
     * @param array<string, mixed> $baseOrder
     *
     * @return array<string, mixed>
     */
    public static function build(array $baseOrder, int $itemCount): array
    {
        $baseItems = array_values($baseOrder['items']);
        $items = [];
        $goodsTotalInCents = 0;

        for ($position = 1; $position <= $itemCount; $position++) {
            $item = $baseItems[($position - 1) % count($baseItems)];
            $priceInCents = self::PRICES_IN_CENTS[($position - 1) % count(self::PRICES_IN_CENTS)];
            $quantity = (($position - 1) % 4) + 1;
            $lineTotalInCents = $priceInCents * $quantity;
            $isVariant = $position % 5 === 0;
            $productTitle = sprintf('Mehrseitig: Testartikel %02d', $position);
            $articleNumber = sprintf('VGL-MS-%02d', $position);
            $variantTitle = $isVariant ? 'Farbe: ' . self::VARIANT_COLORS[$position % 3] : '';

            $item['id'] = 900000 + $position;
            $item['itemPosition'] = $position;
            $item['price'] = self::formatCents($priceInCents);
            $item['quantity'] = sprintf('%d.0000', $quantity);
            $item['priceCumulative'] = self::formatCents($lineTotalInCents);
            $item['artNr'] = $articleNumber;
            $item['productTitle'] = $productTitle;
            $item['isVariant'] = $isVariant ? '1' : '';
            $item['variantTitle'] = $variantTitle;
            $item['extendedInfo']['_productTitle'] = $productTitle;
            $item['extendedInfo']['_productTitle_customerLanguage'] = $productTitle;
            $item['extendedInfo']['_title'] = $isVariant ? $variantTitle : $productTitle;
            $item['extendedInfo']['_title_customerLanguage'] = $isVariant ? $variantTitle : $productTitle;
            $item['extendedInfo']['_code'] = $articleNumber;
            $item['extendedInfo']['_hasCode'] = true;

            $items[$position] = $item;
            $goodsTotalInCents += $lineTotalInCents;
        }

        $taxClassId = array_key_first($baseOrder['totalValueOfGoodsTaxedWith']);
        $taxRate = (int) $baseOrder['totalValueOfGoodsTaxedWith'][$taxClassId]['taxRate'];
        $totalInCents = $goodsTotalInCents
            + self::toCents((string) $baseOrder['paymentMethod_amount'])
            + self::toCents((string) $baseOrder['shippingMethod_amount']);
        $taxAmountInCents = intdiv($totalInCents * $taxRate + 50, 100);

        $order = $baseOrder;
        $order['items'] = $items;
        $order['totalValueOfGoods'] = self::formatCents($goodsTotalInCents);
        $order['totalValueOfGoodsTaxedWith'][$taxClassId]['amountTaxedHerewith'] = $goodsTotalInCents / 100;
        $order['total'] = self::formatCents($totalInCents);
        $order['totalTaxedWith'][$taxClassId]['amountTaxedHerewith'] = $totalInCents / 100;
        $order['tax'][$taxClassId]['taxAmount'] = $taxAmountInCents / 100;
        $order['taxTotal'] = self::formatCents($taxAmountInCents);
        $order['invoicedAmount'] = self::formatCents($totalInCents + $taxAmountInCents);
        $order['invoicedAmountNet'] = self::formatCents($totalInCents);

        return $order;
    }

    private static function toCents(string $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private static function formatCents(int $amountInCents): string
    {
        return sprintf('%d.%02d00', intdiv($amountInCents, 100), $amountInCents % 100);
    }
}
