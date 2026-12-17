<?php
declare(strict_types=1);

/*
 * Beispiel für die Mapping-Datei der Käuferdaten in der E-Rechnung
 *
 * Zweck: Die E-Rechnung übernimmt Käuferdaten und Lieferadresse aus dem
 * Checkout-Formular. Ohne Mapping-Datei erwartet sie die Feldnamen des
 * Merconis-Standardformulars. Weicht das eigene Formular davon ab, ordnet die
 * Mapping-Datei den Feldern der E-Rechnung die Formularfelder des Shops zu.
 * Weitere Formularfelder, die die E-Rechnung nicht verwendet (z. B. eine
 * Nachricht des Käufers an den Shop), brauchen keinen Eintrag und verhindern
 * die E-Rechnung nicht; die E-Rechnung liest nur die Felder ihrer Schlüssel.
 *
 * Zielpfad der Mapping-Datei (relativ zum Contao-Projektverzeichnis):
 *
 *   files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-field-mapping.php
 *
 * Diese Beispieldatei wirkt an ihrem Ablageort nicht. Sie vor dem Kopieren an
 * die Feldnamen des eigenen Checkout-Formulars anpassen und erst dann unter
 * dem Zielpfad ablegen. Die Kopie gehört dem Shopbetreiber; Merconis ändert sie
 * nicht.
 *
 * Regeln:
 *
 * - Ein Eintrag ordnet einem Schlüssel den Namen eines Formularfelds oder eine
 *   Liste von Formularfeldern zu. Die Werte einer Liste werden in der
 *   angegebenen Reihenfolge mit Leerzeichen verbunden, leere Werte
 *   übersprungen.
 * - Schlüssel ohne Eintrag behalten den Standardfeldnamen.
 * - `null` ist nur bei den optionalen Schlüsseln erlaubt und bedeutet: nicht
 *   übertragen, das Feld fehlt in der E-Rechnung.
 * - Land, USt-IdNr. und die Auswahl der abweichenden Lieferadresse lassen sich
 *   nicht über das Mapping ändern.
 * - Eine fehlerhafte Mapping-Datei (z. B. unbekannter Schlüssel, ungültiger
 *   Wert) verhindert die E-Rechnung mit dem Fehlercode
 *   EINVOICING_FIELD_MAPPING_INVALID. Es gibt keinen Rückfall auf den Standard.
 *
 * Schlüssel des Standardmappings mit Bedeutung (BT) und Standardfeldname:
 *
 * Käufer (BG-7) und Ansprechpartner des Käufers (BG-9):
 *
 *   'company'         BT-44: Käufername, wenn gefüllt.
 *                     Standardfeld: company
 *   'firstname'       BT-44 bzw. BT-56: Vorname. Ohne Firma Teil des
 *                     Käufernamens, mit Firma Teil des Ansprechpartners.
 *                     Standardfeld: firstname
 *   'lastname'        BT-44 bzw. BT-56: Nachname, wie 'firstname'.
 *                     Standardfeld: lastname
 *   'street'          BT-50: Straße und Hausnummer, Pflicht.
 *                     Standardfeld: street
 *   'addressLine2'    BT-51: Adresszusatz, optional.
 *                     Standardfeld: keines
 *   'postal'          BT-53: Postleitzahl, Pflicht.
 *                     Standardfeld: postal
 *   'city'            BT-52: Ort, Pflicht.
 *                     Standardfeld: city
 *   'email'           BT-49: Elektronische Adresse des Käufers (Schema EM),
 *                     optional.
 *                     Standardfeld: email
 *   'phone'           BT-57: Telefon des Ansprechpartners, optional.
 *                     Standardfeld: phone
 *   'buyerReference'  BT-10: Käuferreferenz (z. B. Kommission), optional.
 *                     Standardfeld: keines
 *   'customerNumber'  BT-46: Käuferkennung, optional.
 *                     Standard: die Kundennummer der Bestellung, bei
 *                     Gastbestellungen leer
 *
 * Lieferadresse (BG-13), wirksam bei abweichender Lieferadresse. Ein leeres
 * Feld der Lieferadresse übernimmt den Wert der Rechnungsadresse, außer beim
 * Adresszusatz:
 *
 *   'company_alternative'       BT-70: Name der Lieferadresse, wenn gefüllt.
 *                               Standardfeld: company_alternative
 *   'firstname_alternative'     BT-70: Vorname, ohne Firma Teil des Namens.
 *                               Standardfeld: firstname_alternative
 *   'lastname_alternative'      BT-70: Nachname, wie 'firstname_alternative'.
 *                               Standardfeld: lastname_alternative
 *   'street_alternative'        BT-75: Straße und Hausnummer.
 *                               Standardfeld: street_alternative
 *   'addressLine2_alternative'  BT-76: Adresszusatz, optional.
 *                               Standardfeld: keines
 *   'postal_alternative'        BT-78: Postleitzahl.
 *                               Standardfeld: postal_alternative
 *   'city_alternative'          BT-77: Ort.
 *                               Standardfeld: city_alternative
 *
 * Optionale Schlüssel (`null` erlaubt): 'addressLine2', 'email', 'phone',
 * 'buyerReference', 'customerNumber', 'addressLine2_alternative'.
 *
 * Das folgende Mapping gehört zu einem Formular mit getrennten Feldern für
 * Straße und Hausnummer und einem Feld für die Kommission. Alle übrigen
 * Schlüssel behalten den Standard.
 */

return [
    // BT-50: Straße und Hausnummer aus zwei Formularfeldern, z. B. "Musterweg 12".
    'street' => ['strasse', 'hausnummer'],

    // BT-10: Die Kommission wird als Käuferreferenz übertragen.
    'buyerReference' => 'kommission',
];
