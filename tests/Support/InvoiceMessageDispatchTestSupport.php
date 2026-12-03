<?php
declare(strict_types=1);

namespace LeadingSystems\MerconisBundle\Tests\Support;

require_once __DIR__ . '/StandardInvoiceScriptTestSupport.php';

use Contao\Email;
use Contao\System;
use Merconis\Core\ls_shop_orderMessages;

/**
 * E-Mail, die nur die angehängten Dateien aufzeichnet; versendet wird über
 * `RecordingOrderMessages::deliverMessage()`.
 */
final class RecordingEmail extends Email
{
    /**
     * @var list<string>
     */
    public array $attachedFiles = [];

    public function __construct()
    {
    }

    public function attachFile($strFile, $strMime = 'application/octet-stream')
    {
        $this->attachedFiles[] = $strFile;
    }
}

/**
 * Versandschleife des Merconis-Core mit ersetzter Zustellstelle und ohne
 * Datenbank, Templates und Contao-Mailer: Zählernummer, Versandzeitpunkt und
 * gesendete Nachrichten werden aufgezeichnet. Betreff und Text sind die
 * Inhalte des Nachrichtenmodells nach dem Hook mit eingesetzter
 * Zählernummer.
 */
final class RecordingOrderMessages extends ls_shop_orderMessages
{
    /**
     * Die Merconis-Konfiguration definiert die Protokollkonstanten der
     * Versandschleife ohne Prüfung; Tests mit dieser Klasse laufen deshalb in
     * eigenen Prozessen und definieren sie erst dort.
     */
    public static function defineLogConstants(): void
    {
        if (!defined('TL_MERCONIS_ERROR')) {
            define('TL_MERCONIS_ERROR', 'MERCONIS ERROR');
        }

        if (!defined('TL_MERCONIS_MESSAGES')) {
            define('TL_MERCONIS_MESSAGES', 'MERCONIS MESSAGES');
        }
    }

    /**
     * Nummer, die `generateNewCounterNr()` vergibt; `null` wie bei
     * deaktiviertem Zähler.
     */
    public ?string $counterNrToAssign = 'RE-2026-0815';

    /**
     * @var list<int|string>
     */
    public array $counterNrGeneratedForMessageTypes = [];

    /**
     * @var list<int|string>
     */
    public array $dispatchDatesWrittenForMessageTypes = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $savedMessages = [];

    /**
     * Empfänger, deren Versandaufruf mit einer Exception scheitert.
     *
     * @var list<string>
     */
    public array $failingReceivers = [];

    /**
     * @var list<array{receiver: string, attachedFiles: list<string>}>
     */
    public array $deliveredMessages = [];

    /**
     * Dateien der Anhänge zum Zeitpunkt des Versandaufrufs: Pfad relativ zum
     * Projektverzeichnis und Inhalt.
     *
     * @var list<array<string, string>>
     */
    public array $attachmentContentsAtDelivery = [];

    /**
     * @param array<string, mixed>                    $order
     * @param array<int, array<string, mixed>>        $messageTypes
     * @param array<int, array<string, mixed>>        $messageModels
     */
    public static function create(array $order, array $messageTypes, array $messageModels): self
    {
        $orderMessages = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();

        foreach ([
            'orderID' => $order['id'],
            'arrOrder' => $order,
            'arrWithdrawal' => null,
            'arr_memberData' => null,
            'obj_product' => null,
            'counterNr' => null,
            'ls_language' => 'de',
            'arrMessageTypes' => $messageTypes,
            'arrMessageModels' => $messageModels,
            'arrDispatchResults' => [],
        ] as $propertyName => $value) {
            (new \ReflectionProperty(ls_shop_orderMessages::class, $propertyName))->setValue($orderMessages, $value);
        }

        return $orderMessages;
    }

    protected function loadMessageLanguageFile($strLanguage)
    {
    }

    protected function generateNewCounterNr($messageTypeID = null)
    {
        $this->counterNrGeneratedForMessageTypes[] = $messageTypeID;
        $this->counterNr = $this->counterNrToAssign;
    }

    protected function writeDispatchDate($messageTypeID = null)
    {
        $this->dispatchDatesWrittenForMessageTypes[] = $messageTypeID;
    }

    protected function saveSentMessage($arrMessageToSave)
    {
        $this->savedMessages[] = $arrMessageToSave;
    }

    protected function renderMessage($arrMessageModel, $arrReceiverAddresses)
    {
        $replaceCounterNr = fn (string $text): string => str_replace('##counterNr##', (string) $this->counterNr, $text);

        return [
            'tstamp' => 0,
            'orderID' => $this->orderID,
            'orderNr' => $this->arrOrder['orderNr'] ?? '',
            'messageTypeAlias' => $this->arrMessageTypes[$arrMessageModel['pid']]['alias'],
            'messageTypeID' => $arrMessageModel['pid'],
            'messageModelID' => $arrMessageModel['id'],
            'counterNr' => $this->counterNr,
            'senderName' => 'Shop',
            'senderAddress' => $arrMessageModel['senderAddress'],
            'receiverMainAddress' => $arrReceiverAddresses['main'],
            'receiverBccAddress' => $arrReceiverAddresses['bcc'],
            'subject' => $replaceCounterNr((string) $arrMessageModel['multilanguage']['subject']),
            'bodyHTML' => '',
            'bodyRawtext' => $replaceCounterNr((string) $arrMessageModel['multilanguage']['content_rawtext']),
            'dynamicAttachmentPaths' => [],
            'attachmentPaths' => \Contao\StringUtil::deserialize($arrMessageModel['multilanguage']['attachments']),
        ];
    }

    protected function createEmail($arrMessageModel, $arrMessageToSendAndSave)
    {
        return new RecordingEmail();
    }

    protected function deliverMessage(Email $objEmail, $strReceiverAddress)
    {
        if (in_array($strReceiverAddress, $this->failingReceivers, true)) {
            throw new \RuntimeException('Expected response code 250 but got code "554", with message "554 5.7.1 Relay access denied".');
        }

        $projectDir = System::getContainer()->getParameter('kernel.project_dir');
        $attachedFiles = $objEmail instanceof RecordingEmail ? $objEmail->attachedFiles : [];
        $attachmentContents = [];

        foreach ($attachedFiles as $attachedFile) {
            $attachmentContents[substr($attachedFile, strlen($projectDir) + 1)] = (string) file_get_contents($attachedFile);
        }

        $this->deliveredMessages[] = ['receiver' => $strReceiverAddress, 'attachedFiles' => $attachedFiles];
        $this->attachmentContentsAtDelivery[] = $attachmentContents;
    }
}

/**
 * Gemeinsame Dateiablage der Testscripts unter `tests/Support/InvoiceMessageScripts/`.
 */
final class InvoiceMessageTestScriptOutput
{
    public const OUTPUT_DIRECTORY = 'files/generated-test';

    public static function write(string $prefix, mixed $counterNr, string $content): string
    {
        $projectDir = System::getContainer()->getParameter('kernel.project_dir');
        $relativePath = self::OUTPUT_DIRECTORY . '/' . $prefix . '-' . $counterNr . '-' . bin2hex(random_bytes(4)) . '.txt';

        if (!is_dir($projectDir . '/' . self::OUTPUT_DIRECTORY)) {
            mkdir($projectDir . '/' . self::OUTPUT_DIRECTORY, 0775, true);
        }

        file_put_contents($projectDir . '/' . $relativePath, $content);

        return $relativePath;
    }
}
