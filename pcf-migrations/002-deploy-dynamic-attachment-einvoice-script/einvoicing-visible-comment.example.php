<?php
declare(strict_types=1);

/*
 * Beispiel für die Kommentar-Datei des sichtbaren Teils der E-Rechnung
 *
 * Zweck: Der sichtbare Teil der E-Rechnung (die PDF-Seiten) folgt dem Layout
 * der Standard-Rechnung. Angaben, die er sonst nicht enthält, kann der Shop
 * über diese Datei am Ende der Rechnung ergänzen, z. B. Lieferanschrift,
 * Lieferdatum, Bankverbindung, Käuferreferenz, Telefon des Käufers, einen
 * Hinweis zur Zahlungsart oder einen Gruß.
 *
 * Zielpfad der Kommentar-Datei (relativ zum Contao-Projektverzeichnis):
 *
 *   files/merconisfiles/theme/dynamicAttachmentFiles/einvoicing-visible-comment.php
 *
 * Diese Beispieldatei wirkt an ihrem Ablageort nicht. Sie vor dem Kopieren an
 * die eigenen Texte anpassen und erst dann unter dem Zielpfad ablegen. Die
 * Kopie gehört dem Shopbetreiber; Merconis legt sie nicht an und ändert sie
 * nicht.
 *
 * Schnittstelle:
 *
 * - Die Datei gibt eine Funktion zurück (anonyme Funktion mit `return`).
 * - Die Funktion erhält zwei Parameter:
 *   - `$orderData` (array): die Bestelldaten, wie sie auch das bisherige
 *     Rechnungsscript `dynamicAttachment_invoice_01.php` als `$arrOrder`
 *     erhält, z. B. `$orderData['orderNr']` oder
 *     `$orderData['customerData']['personalData']`.
 *   - `$language` (string): die Sprache der Bestellung, z. B. 'de' oder 'en'.
 * - Die Funktion gibt HTML als Text (string) zurück. Ein leerer Text oder ein
 *   Text nur aus Leerraum (Leerzeichen, Zeilenumbrüche) bedeutet: kein
 *   Kommentarblock.
 * - Das HTML erscheint unverändert. Werte aus den Bestelldaten vor der Ausgabe
 *   selbst maskieren, z. B. mit `htmlspecialchars()`.
 * - Die Datei wird bei jeder Erzeugung einer E-Rechnung neu eingebunden. Darin
 *   keine benannten Funktionen oder Klassen deklarieren; bei der zweiten
 *   E-Rechnung im selben Ablauf bricht PHP sonst mit einem Fehler ab.
 * - Den Text zurückgeben, nicht mit `echo` ausgeben.
 *
 * Position: Das HTML erscheint ganz am Ende der Rechnung, nach der Zusatzinfo
 * der Zahlungsart, über die volle Breite und ohne eigene Überschrift. Reicht
 * der Platz nicht, läuft es auf eine Folgeseite.
 *
 * Fehlerverhalten: Fehlt die Datei, entsteht die E-Rechnung ohne
 * Kommentarblock. Ist die Datei vorhanden, aber nicht auswertbar
 * (Syntaxfehler oder Fehler beim Einbinden, keine Funktion als Rückgabe,
 * Ausnahme oder Fehler in der Funktion, Rückgabe kein Text), wird keine
 * E-Rechnung erzeugt. Der Fehlercode lautet EINVOICING_VISIBLE_COMMENT_INVALID.
 * Beim Nachrichtenversand geht die Nachricht dann ohne Rechnungsanhang hinaus,
 * und die Shop-E-Mail-Adresse erhält eine Benachrichtigung.
 *
 * Bilder: Nur lokale Dateien mit absolutem Dateipfad auf dem Server
 * einbinden, z. B.
 *
 *   '<img src="' . __DIR__ . '/images/signature.png" alt="" style="height:15mm">'
 *
 * Bilder von anderen Servern (URLs) nicht verwenden.
 *
 * Verantwortung: Für den Inhalt des Kommentars ist der Shopbetreiber
 * verantwortlich. Der Kommentar gehört nur zum sichtbaren Teil und wird nicht
 * in die strukturierten Rechnungsdaten (XML) übernommen. Weichen sichtbarer
 * Teil und XML voneinander ab, ist das XML maßgeblich. Der Kommentar darf den
 * übrigen Angaben der Rechnung daher nicht widersprechen (z. B. keine
 * abweichenden Beträge, Zahlungsziele oder Steuerangaben).
 *
 * Das folgende Beispiel gibt einen festen Text je Sprache zurück: Deutsch für
 * Bestellungen in deutscher Sprache, sonst Englisch.
 */

return static function (array $orderData, string $language): string {
    if ($language === 'de') {
        return '<p>Vielen Dank für Ihre Bestellung.</p>'
            . '<p>Bitte geben Sie bei Rückfragen die Rechnungsnummer an.</p>';
    }

    return '<p>Thank you for your order.</p>'
        . '<p>Please quote the invoice number with any enquiry.</p>';
};
