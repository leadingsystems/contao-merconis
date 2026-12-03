<?php

namespace Merconis\Core;
use Contao\Controller;
use Contao\CoreBundle\Monolog\ContaoContext;
use Contao\Database;
use Contao\Email;
use Contao\FrontendTemplate;
use Contao\Idna;
use Contao\PageModel;
use Contao\StringUtil;
use Contao\System;
use Contao\Validator;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\InvoiceMessageDispatcher;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchOutcome;
use LeadingSystems\MerconisBundle\EInvoicing\Dispatch\MessageDispatchResult;
use function LeadingSystems\Helpers\createMultidimensionalArray;
use function LeadingSystems\Helpers\ls_getFilePathFromVariableSources;

class ls_shop_orderMessages
{
	/*
	 * Auslöser einer Rechnungsnachricht (spec/product/27-e-invoicing.md, Abschnitt 3.9):
	 * Bei pflichtigen Auslösern geht die Nachricht bei einem Fehler ohne alle
	 * Rechnungsanhänge hinaus, bei zurückhaltbaren Auslösern wird sie zurückgehalten.
	 */
	const INVOICE_MESSAGE_MANDATORY_TRIGGERS = ['asOrderConfirmation', 'asOrderNotice'];
	const INVOICE_MESSAGE_RETAINABLE_TRIGGERS = ['manual', 'onStatusChangeImmediately', 'onStatusChangeCronHourly', 'onStatusChangeCronDaily'];

	protected $orderID = null;
	protected $identificationToken = null;
	protected $findBy = 'alias';
	protected $ls_language = 'en';
	
	protected $arrOrder = null;
	protected $arrWithdrawal = null;
	protected $arrMessageModels = null;
	protected $arrMessageTypes = null;

	protected $arr_memberData = null;
	protected $obj_product = null;
	
	protected $counterNr = null;

	/** @var list<MessageDispatchResult> */
	protected $arrDispatchResults = [];
	
	public function __construct($orderID = null, $identificationToken = null, $findBy = null, $language = null, $blnForceOrderRefresh = false, $int_memberId = null, $str_productVariantId = null, $arrWithdrawal = null) {
		/** @var PageModel $objPage */
		global $objPage;
		
		$this->orderID = $orderID;
		$this->identificationToken = $identificationToken;
		$this->findBy = $findBy ? $findBy : $this->findBy;
		
		$this->arrOrder = $this->orderID ? ls_shop_generalHelper::getOrder($this->orderID, 'id', $blnForceOrderRefresh) : null;
		$this->arrWithdrawal = is_array($arrWithdrawal) ? $arrWithdrawal : null;

		if ($int_memberId) {
		    $obj_dbres_memberData = Database::getInstance()
                ->prepare("
                    SELECT      *
                    FROM        tl_member
                    WHERE       id = ?
                ")
                ->limit(1)
                ->execute(
                    $int_memberId
                );

		    if ($obj_dbres_memberData->numRows) {
		        $this->arr_memberData = $obj_dbres_memberData->row();
            }
        }

		if ($str_productVariantId) {
		    $this->obj_product = ls_shop_generalHelper::getObjProduct($str_productVariantId);
        }
		
		/*
		 * If no language is given as an attribute on instantiation, $objPage->language will be used. If $objPage->language
		 * is not available (backend call), the customerLanguage saved in the order will be used. If this language information
		 * also doesn't exist (which should never be the case) english (defined as default in this class) is used.
		 * 
		 * This way a frontend call without an explicitly given language should automatically send messages in the current frontend language,
		 * and a backend call without an explicitly given language should automatically send messages in the order's customerLanguage
		 * and therefore it's probably not very often required to give a language as an attribute on instantiation. An example when
		 * it's required to give a language would be the order notice because in this case a message to the shop admin in the shop language
		 * should be sent from a frontend call regardless of what the current frontend language is.
		 */
		$this->ls_language = $language ? $language : (isset($objPage) && is_object($objPage) && $objPage->language ? $objPage->language : (isset($this->arrOrder['customerLanguage']) && $this->arrOrder['customerLanguage'] ? $this->arrOrder['customerLanguage'] : $this->ls_language));

		$this->getMessageModels();
		
		$this->getReceiverAddresses();
	}
	
	public function __set($key, $value) {
		switch ($key) {
			default:
				break;
		}
	}

	public function getMessageTypes() {
		$this->arrMessageTypes = array();
		
		/*
		 * Get the message type(s) that corresponds with the given identification token. Although it's not very likely
		 * to be used it's still possible to have multiple message types with the same "sendWhen" value so it's important
		 * that this function or even the whole class can deal with multiple message types and messages for one 
		 * sending process.
		 */
		$objMessageTypes = Database::getInstance()->prepare("
			SELECT		*
			FROM		`tl_ls_shop_message_type`
			WHERE		`".$this->findBy."` = ?
		")
		->execute($this->identificationToken);
		
		if (!$objMessageTypes->numRows) {
			return false;
		}
		
		while ($objMessageTypes->next()) {
			$arrMessageType = $objMessageTypes->row();
			
			/*
			 * If the messageType has already be sent for the current order,
			 * it has to be skipped
			 */
			if ($this->shouldSkipMessageTypeForCurrentContext($arrMessageType)) {
				continue;
			}
			
			/*
			 * If the message types to use are the ones which have to be sent on status change
			 * (onStatusChangeImmediately or onStatusChangeCronDaily/onStatusChangeCronHourly), then their status correlation
			 * has to be considered
			 */
			if ($this->findBy == 'sendWhen' && ($this->identificationToken == 'onStatusChangeImmediately' || $this->identificationToken == 'onStatusChangeCronDaily' || $this->identificationToken == 'onStatusChangeCronHourly')) {
				if (!$this->checkIfMessageTypeStatusCorrelationFitsTheOrder($arrMessageType)) {
					continue;
				}
			}

			$this->arrMessageTypes[$objMessageTypes->id] = $arrMessageType;
		}
	}

	/*
	 * Check whether the different status types' values of the order fit the status correlation values
	 * of the message type. All status types for which a correlation is defined in the message type
	 * need to fit. If one of them doesn't, this function returns false.
	 */
	protected function checkIfMessageTypeStatusCorrelationFitsTheOrder($arrMessageType = null) {
		if (!$arrMessageType) {
			return false;
		}

		$blnAtLeastOneStatusCorrelationUsed = false;
		for ($i = 1; $i <= 5; $i++) {
			$statusNr = strlen($i) < 2 ? '0'.$i : $i;
			if ($arrMessageType['useStatusCorrelation'.$statusNr]) {
				$blnAtLeastOneStatusCorrelationUsed = true;
				if ($this->arrOrder['status'.$statusNr] != $arrMessageType['statusCorrelation'.$statusNr]) {
					return false;
				}
			}
		}

		if ($arrMessageType['usePaymentStatusCorrelation']) {
			$blnAtLeastOneStatusCorrelationUsed = true;
			if ($this->arrOrder[$arrMessageType['paymentStatusCorrelation_paymentProvider'].'_currentStatus'] != $arrMessageType['paymentStatusCorrelation_statusValue']) {
				return false;
			}
		}
		
		if (!$blnAtLeastOneStatusCorrelationUsed) {
			return false;
		}

		return true;
	}

	protected function shouldSkipMessageTypeForCurrentContext($arrMessageType = null) {
		if (!is_array($arrMessageType) || !isset($arrMessageType['id'])) {
			return false;
		}

		if (!isset($this->arrOrder['messageTypesSent']) || !in_array($arrMessageType['id'], $this->arrOrder['messageTypesSent'])) {
			return false;
		}

		/*
		 * Widerrufs-E-Mails duerfen auch bei wiederholten Widerrufen derselben
		 * Bestellung erneut versendet werden. Die Duplikatpruefung greift daher
		 * nur im Nicht-Widerrufs-Kontext.
		 */
		return $this->arrWithdrawal === null;
	}

	public function getMessageModels() {
		$arrMessageModels = array();
		
		if (
			(
				!$this->orderID
				&& $this->arr_memberData === null
				&& $this->arrWithdrawal === null
			)
			|| !$this->identificationToken
			|| (
				$this->findBy != 'id'
				&& $this->findBy != 'alias'
				&& $this->findBy != 'sendWhen'
			)
		) {
			return null;
		}
		
		$this->getMessageTypes();
		
		foreach ($this->arrMessageTypes as $messageTypeID => $arrMessageType) {
		    if ($this->orderID) {
                $objMessageModels = Database::getInstance()->prepare("
                        SELECT		*
                        FROM		`tl_ls_shop_message_model`
                        WHERE		`pid` = ?
                            AND		`member_group` LIKE ?
                            AND		`published` = 1
                    ")
                    ->execute($messageTypeID, '%%"' . $this->arrOrder['memberGroupInfo_id'] . '"%');

                if (!$objMessageModels->numRows) {
                    continue;
                }
            } else {
                $objMessageModels = Database::getInstance()->prepare("
                        SELECT		*
                        FROM		`tl_ls_shop_message_model`
                        WHERE		`pid` = ?
                            AND		`published` = 1
                    ")
                    ->execute($messageTypeID);

                if (!$objMessageModels->numRows) {
                    continue;
                }

                if ($this->arr_memberData !== null) {
					$arr_messageModelMemberGroups = StringUtil::deserialize($objMessageModels->member_group, true);
					$arr_memberGroups = StringUtil::deserialize($this->arr_memberData['groups'], true);
					$arr_memberGroupIntersection = array_intersect($arr_messageModelMemberGroups, $arr_memberGroups);

					if (!count($arr_memberGroupIntersection)) {
						continue;
					}
				}
            }
			
			$arrMessageModels[$objMessageModels->id] = $objMessageModels->row();
			$arrMessageModels[$objMessageModels->id]['multilanguage'] = ls_shop_languageHelper::getMultiLanguage($objMessageModels->id, "tl_ls_shop_message_model_languages", array('subject', 'senderName', 'content_html', 'content_rawtext', 'attachments', 'dynamicAttachments'), array($this->ls_language));
			$arrMessageModels[$objMessageModels->id]['messageLanguage'] = $this->ls_language;
		}
		
		$this->arrMessageModels = $arrMessageModels;
	}
	
	public function sendMessages()
	{
		if (!is_array($this->arrMessageModels)) {
			return false;
		}

		$this->arrDispatchResults = [];
		$this->loadMessageLanguageFile($this->getMessageLanguageToLoad());

		foreach ($this->getMessageModelsGroupedByMessageType() as $messageTypeID => $arrMessageModelsOfType) {
			if ($this->isInvoiceMessage($messageTypeID, $arrMessageModelsOfType)) {
				$this->sendInvoiceMessage($messageTypeID, $arrMessageModelsOfType);
				continue;
			}

			$this->sendMessagesOfMessageType($messageTypeID, $arrMessageModelsOfType);
		}

		$this->loadMessageLanguageFile($GLOBALS['TL_LANGUAGE']);
	}

	/**
	 * Ergebnis je Nachrichtentyp des letzten Aufrufs von sendMessages() für die
	 * Rückmeldung an den Aufrufer (ADR 0008, Entscheidung 6). Nachrichtentypen, von
	 * denen kein Nachrichtenmodell zu versenden war, haben kein Ergebnis.
	 *
	 * @return list<MessageDispatchResult>
	 */
	public function getDispatchResults()
	{
		return $this->arrDispatchResults;
	}

	protected function loadMessageLanguageFile($strLanguage)
	{
		System::loadLanguageFile('default', $strLanguage, true);
	}

	/**
	 * @return array<int|string, list<array<string, mixed>>> Nachrichtenmodelle je Nachrichtentyp in der bisherigen Reihenfolge
	 */
	protected function getMessageModelsGroupedByMessageType()
	{
		$arrMessageModelsByMessageType = [];

		foreach ($this->arrMessageModels as $arrMessageModel) {
			$arrMessageModelsByMessageType[$arrMessageModel['pid']][] = $arrMessageModel;
		}

		return $arrMessageModelsByMessageType;
	}

	/**
	 * Eine Rechnungsnachricht ist der Versand eines Nachrichtentyps für eine Bestellung,
	 * bei dem mindestens ein zu versendendes Nachrichtenmodell einen dynamischen Anhang hat,
	 * der sich als Rechnungsanhang erklärt (spec/product/27-e-invoicing.md, Abschnitt 3.9).
	 * Geprüft wird vor dem Hook und vor der Nummernvergabe über die geladene Script-Klasse.
	 * Wiederauffüllungs- und Widerrufsnachrichten sind keine Rechnungsnachrichten.
	 */
	protected function isInvoiceMessage($messageTypeID, array $arrMessageModelsOfType)
	{
		$strTrigger = $this->arrMessageTypes[$messageTypeID]['sendWhen'] ?? '';

		if (
			$this->arrOrder === null
			|| !in_array($strTrigger, array_merge(self::INVOICE_MESSAGE_MANDATORY_TRIGGERS, self::INVOICE_MESSAGE_RETAINABLE_TRIGGERS), true)
		) {
			return false;
		}

		foreach ($arrMessageModelsOfType as $arrMessageModel) {
			foreach ($this->getDynamicAttachmentScripts($arrMessageModel) as $arrDynamicAttachmentScript) {
				if ($arrDynamicAttachmentScript['className'] !== null && $this->getInvoiceMessageDispatcher()->isInvoiceAttachment($arrDynamicAttachmentScript['className'])) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Einzige Stelle, an der die Versandschleife die E-Rechnungs-Schicht verwendet
	 * (ADR 0008, Entscheidung 6).
	 */
	protected function getInvoiceMessageDispatcher()
	{
		return System::getContainer()->get(InvoiceMessageDispatcher::class);
	}

	/**
	 * Versand eines Nachrichtentyps ohne Rechnungsanhang: Jedes Nachrichtenmodell wird
	 * erzeugt und versendet; ein Zustellfehler betrifft nur dieses Modell
	 * (spec/product/11-messaging-system.md, Abschnitt 5.3).
	 */
	protected function sendMessagesOfMessageType($messageTypeID, array $arrMessageModelsOfType)
	{
		$blnCounterNrGenerated = false;
		$intNumDeliveredMessages = 0;
		$arrDeliveryFailures = [];

		foreach ($arrMessageModelsOfType as $arrMessageModel) {
			$arrMessageToSend = $this->prepareMessageModelForSending($arrMessageModel);

			if ($arrMessageToSend === null) {
				continue;
			}

			/*
			 * Die Zählernummer wird für das erste zu versendende Nachrichtenmodell des Typs
			 * erzeugt; alle Modelle des Typs erhalten dieselbe Nummer.
			 */
			if (!$blnCounterNrGenerated) {
				$this->generateNewCounterNr($messageTypeID);
				$blnCounterNrGenerated = true;
			}

			$arrMessageToSendAndSave = $this->renderMessage($arrMessageToSend['messageModel'], $arrMessageToSend['receiverAddresses']);
			$objEmail = $this->createEmail($arrMessageToSend['messageModel'], $arrMessageToSendAndSave);

			$arrDynamicAttachmentFiles = [];
			foreach ($this->getDynamicAttachmentScripts($arrMessageToSend['messageModel']) as $arrDynamicAttachmentScript) {
				if ($arrDynamicAttachmentScript['className'] === null) {
					continue;
				}

				$strDynamicAttachmentFile = $this->generateDynamicAttachment($arrDynamicAttachmentScript, $arrMessageToSend['messageModel']);

				if ($strDynamicAttachmentFile !== null) {
					$arrDynamicAttachmentFiles[] = $strDynamicAttachmentFile;
				}
			}

			$strDeliveryFailure = $this->deliverAndSaveMessage($messageTypeID, $arrMessageToSend['messageModel'], $objEmail, $arrMessageToSendAndSave, $arrDynamicAttachmentFiles);

			if ($strDeliveryFailure === null) {
				$intNumDeliveredMessages++;
			} else {
				$arrDeliveryFailures[] = $strDeliveryFailure;
			}
		}

		if (!$blnCounterNrGenerated) {
			return;
		}

		$this->arrDispatchResults[] = new MessageDispatchResult(
			(int) $messageTypeID,
			false,
			false,
			$intNumDeliveredMessages > 0 ? MessageDispatchOutcome::SENT : MessageDispatchOutcome::NOT_DELIVERED,
			$this->counterNr === null ? null : (string) $this->counterNr,
			[],
			$arrDeliveryFailures
		);
	}

	/**
	 * Versand einer Rechnungsnachricht (spec/product/27-e-invoicing.md, Abschnitt 3.9):
	 * Rechnungsdatensatz ermitteln und prüfen (Schritt 1), Nummer vergeben (Schritt 2),
	 * alle Anhänge aller Modelle erzeugen (Schritt 3), prüfen (Schritt 4) und alle Modelle
	 * versenden oder keines (Schritt 5). Erzeugte Dateien eines nicht versendeten oder
	 * nicht zugestellten Typs löscht die Versandschleife (ADR 0008, Entscheidung 7).
	 */
	protected function sendInvoiceMessage($messageTypeID, array $arrMessageModelsOfType)
	{
		$objDispatcher = $this->getInvoiceMessageDispatcher();
		$blnMandatoryTrigger = in_array($this->arrMessageTypes[$messageTypeID]['sendWhen'], self::INVOICE_MESSAGE_MANDATORY_TRIGGERS, true);

		/*
		 * Schritt 1; der Versandkontext besteht bereits für den Hook, damit die
		 * Platzhalter ab dem Rechnungsdatum des Datensatzes rechnen.
		 */
		$objInvoiceDispatch = $objDispatcher->begin($this->arrOrder, (int) $messageTypeID, $blnMandatoryTrigger, $this->arrMessageTypes[$messageTypeID]['sendWhen'] === 'manual');

		try {
			$arrMessagesToSend = [];
			foreach ($arrMessageModelsOfType as $arrMessageModel) {
				$arrMessageToSend = $this->prepareMessageModelForSending($arrMessageModel);

				if ($arrMessageToSend !== null) {
					$arrMessagesToSend[] = $arrMessageToSend;
				}
			}

			if (!count($arrMessagesToSend)) {
				$objDispatcher->reportFailures($objInvoiceDispatch, $this->arrOrder, null);
				return;
			}

			/*
			 * Scheitert Schritt 1 bei einem zurückhaltbaren Auslöser, wird keine Nummer vergeben.
			 */
			if ($objInvoiceDispatch->hasFailures() && !$blnMandatoryTrigger) {
				$this->completeInvoiceMessage($objInvoiceDispatch, MessageDispatchOutcome::HELD_BACK, []);
				return;
			}

			// Schritt 2
			$this->generateNewCounterNr($messageTypeID);
			$objDispatcher->assignInvoiceNumber($objInvoiceDispatch, $this->counterNr);

			// Schritt 3
			$arrPreparedMessages = [];
			$arrGeneratedFiles = [];
			foreach ($arrMessagesToSend as $arrMessageToSend) {
				$arrMessageToSendAndSave = $this->renderMessage($arrMessageToSend['messageModel'], $arrMessageToSend['receiverAddresses']);
				$arrDynamicAttachmentFiles = [];

				if ($objInvoiceDispatch->canGenerateAttachments()) {
					foreach ($this->getDynamicAttachmentScripts($arrMessageToSend['messageModel']) as $arrDynamicAttachmentScript) {
						$strDynamicAttachmentFile = $objDispatcher->runAttachment(
							$objInvoiceDispatch,
							$arrDynamicAttachmentScript['file'],
							function () use ($arrDynamicAttachmentScript, $arrMessageToSend) {
								if ($arrDynamicAttachmentScript['className'] === null) {
									return null;
								}

								return $this->generateDynamicAttachment($arrDynamicAttachmentScript, $arrMessageToSend['messageModel']);
							}
						);

						if ($strDynamicAttachmentFile !== null) {
							$arrDynamicAttachmentFiles[] = $strDynamicAttachmentFile;
							$arrGeneratedFiles[] = $strDynamicAttachmentFile;
						}
					}
				}

				$arrPreparedMessages[] = [
					'messageModel' => $arrMessageToSend['messageModel'],
					'messageToSendAndSave' => $arrMessageToSendAndSave,
					'dynamicAttachmentFiles' => $arrDynamicAttachmentFiles,
				];
			}

			// Schritt 4
			$objDispatcher->verifyAttachments($objInvoiceDispatch);

			if ($objInvoiceDispatch->hasFailures()) {
				$this->deleteGeneratedFiles($arrGeneratedFiles);
				$arrGeneratedFiles = [];

				if (!$blnMandatoryTrigger) {
					$this->completeInvoiceMessage($objInvoiceDispatch, MessageDispatchOutcome::HELD_BACK, []);
					return;
				}

				/*
				 * Pflichtiger Auslöser: Die Nachricht geht ohne alle Rechnungsanhänge hinaus.
				 */
				foreach (array_keys($arrPreparedMessages) as $intPreparedMessageIndex) {
					$arrPreparedMessages[$intPreparedMessageIndex]['dynamicAttachmentFiles'] = [];
				}
			}

			// Schritt 5
			$intNumDeliveredMessages = 0;
			$arrDeliveryFailures = [];
			foreach ($arrPreparedMessages as $arrPreparedMessage) {
				$strDeliveryFailure = $this->deliverAndSaveMessage(
					$messageTypeID,
					$arrPreparedMessage['messageModel'],
					$this->createEmail($arrPreparedMessage['messageModel'], $arrPreparedMessage['messageToSendAndSave']),
					$arrPreparedMessage['messageToSendAndSave'],
					$arrPreparedMessage['dynamicAttachmentFiles']
				);

				if ($strDeliveryFailure === null) {
					$intNumDeliveredMessages++;
				} else {
					$arrDeliveryFailures[] = $strDeliveryFailure;
				}
			}

			/*
			 * Ohne zugestelltes Modell gilt dasselbe wie beim Zurückhalten, auch bei pflichtigen
			 * Auslösern; ist mindestens ein Modell zugestellt, bleiben Dateien und Nummer.
			 */
			if (!$intNumDeliveredMessages) {
				$this->deleteGeneratedFiles($arrGeneratedFiles);
				$objOutcome = MessageDispatchOutcome::NOT_DELIVERED;
			} else {
				$objOutcome = $objInvoiceDispatch->hasFailures() ? MessageDispatchOutcome::SENT_WITHOUT_INVOICE_ATTACHMENTS : MessageDispatchOutcome::SENT;
			}

			$this->completeInvoiceMessage($objInvoiceDispatch, $objOutcome, $arrDeliveryFailures);
		} finally {
			$objDispatcher->end($objInvoiceDispatch);
		}
	}

	/**
	 * Ergebnis einer Rechnungsnachricht festhalten und ihre Fehler einmal je Versandvorgang mit
	 * dem Ausgang melden (spec/product/27-e-invoicing.md, Abschnitte 3.6 und 3.9).
	 *
	 * @param list<string> $arrDeliveryFailures Meldungen der gescheiterten Versandaufrufe
	 */
	protected function completeInvoiceMessage($objInvoiceDispatch, MessageDispatchOutcome $objOutcome, array $arrDeliveryFailures)
	{
		$objDispatcher = $this->getInvoiceMessageDispatcher();
		$objDispatchResult = $objDispatcher->complete($objInvoiceDispatch, $objOutcome, $arrDeliveryFailures);
		$objDispatcher->reportFailures($objInvoiceDispatch, $this->arrOrder, $objDispatchResult);
		$this->arrDispatchResults[] = $objDispatchResult;
	}

	/**
	 * Rückmeldung im Backend je Nachrichtentyp des letzten Aufrufs von sendMessages() in der
	 * Sprache des Backend-Benutzers (spec/product/27-e-invoicing.md, Abschnitt 3.9;
	 * spec/product/11-messaging-system.md, Abschnitt 5.3). Enthalten sind nur Nachrichtentypen,
	 * deren Versand einen Fehler hatte.
	 *
	 * @return array<int, array{outcome: string, headline: string, descriptions: list<string>}> je ID des Nachrichtentyps
	 */
	public function getBackendFeedback()
	{
		$arrBackendFeedback = [];

		foreach ($this->arrDispatchResults as $objDispatchResult) {
			$arrFeedback = $this->getInvoiceMessageDispatcher()->describeForBackend($objDispatchResult, (string) $this->getOrderNumberForLogging());

			if ($arrFeedback !== null) {
				$arrBackendFeedback[$objDispatchResult->messageTypeId] = $arrFeedback;
			}
		}

		return $arrBackendFeedback;
	}

	/**
	 * Hook "beforeSendingOrderMessage" und Prüfung von Empfänger, Absender und Inhalt.
	 *
	 * @return array{messageModel: array<string, mixed>, receiverAddresses: array{main: string, bcc: ?string}}|null null, wenn das Modell übersprungen wird
	 */
	protected function prepareMessageModelForSending($arrMessageModel)
	{
		if (isset($GLOBALS['MERCONIS_HOOKS']['beforeSendingOrderMessage']) && is_array($GLOBALS['MERCONIS_HOOKS']['beforeSendingOrderMessage'])) {
			foreach ($GLOBALS['MERCONIS_HOOKS']['beforeSendingOrderMessage'] as $mccb) {
				$objMccb = System::importStatic($mccb[0]);
				$arrMessageModel = $objMccb->{$mccb[1]}($arrMessageModel, $this->arrOrder);

				if (!is_array($arrMessageModel)) {
					return null;
				}
			}
		}

		$arrReceiverAddresses = $this->getReceiverAddresses($arrMessageModel);

		if ($arrReceiverAddresses === null)	{
			// no receiver address could be determined therefore this message model is being skipped
			return null;
		}

		if (!Validator::isEmail(Idna::encodeEmail($arrMessageModel['senderAddress']))) {
			// log an error if the sender address is invalid and then skip this message model
			System::getContainer()->get('monolog.logger.contao')->info('MERCONIS: message using message model with id '.$arrMessageModel['id'].' and order with order nr '.$this->getOrderNumberForLogging().' could not be sent because sender address "'.$arrMessageModel['senderAddress'].'" is invalid', ['contao' => new ContaoContext('MERCONIS MESSAGES', TL_MERCONIS_ERROR)]);
			return null;
		}

		if (!$arrMessageModel['useHTML'] && !$arrMessageModel['useRawtext']) {
			// log an error if neither useHTML nor useRawtext is checked and then skip this message model
			System::getContainer()->get('monolog.logger.contao')->info('MERCONIS: message using message model with id '.$arrMessageModel['id'].' and order with order nr '.$this->getOrderNumberForLogging().' could not be sent because neither the usage of HTML nor the usage of rawtext is selected', ['contao' => new ContaoContext('MERCONIS MESSAGES', TL_MERCONIS_ERROR)]);
			return null;
		}

		return [
			'messageModel' => $arrMessageModel,
			'receiverAddresses' => $arrReceiverAddresses,
		];
	}

	/**
	 * Betreff und Inhalte mit der aktuellen Zählernummer; die Pfade der dynamischen
	 * Anhänge setzt deliverAndSaveMessage().
	 *
	 * @return array<string, mixed> Daten der gesendeten Nachricht in der Spaltenreihenfolge von saveSentMessage()
	 */
	protected function renderMessage($arrMessageModel, $arrReceiverAddresses)
	{
		$arrPreparedWithdrawal = $this->getPreparedWithdrawalDataForRendering();

		if ($arrMessageModel['useHTML']) {
			$objTemplate_emailHTML = new FrontendTemplate($arrMessageModel['template_html']);
			$objTemplate_emailHTML->content = System::getContainer()->get('contao.insert_tag.parser')->replace($this->ls_replaceWildcards(StringUtil::insertTagToSrc(System::getContainer()->get('contao.insert_tag.parser')->replace($arrMessageModel['multilanguage']['content_html']))));
			$objTemplate_emailHTML->arrOrder = $this->arrOrder;
			$objTemplate_emailHTML->arrWithdrawal = $arrPreparedWithdrawal;
			$objTemplate_emailHTML->arrMessageModel = $arrMessageModel;
			$objTemplate_emailHTML->counterNr = $this->counterNr;
		}

		if ($arrMessageModel['useRawtext']) {
			$objTemplate_rawtext = new FrontendTemplate($arrMessageModel['template_rawtext']);
			$objTemplate_rawtext->content = System::getContainer()->get('contao.insert_tag.parser')->replace($this->ls_replaceWildcards(System::getContainer()->get('contao.insert_tag.parser')->replace($arrMessageModel['multilanguage']['content_rawtext'])));
			$objTemplate_rawtext->arrOrder = $this->arrOrder;
			$objTemplate_rawtext->arrWithdrawal = $arrPreparedWithdrawal;
			$objTemplate_rawtext->arrMessageModel = $arrMessageModel;
			$objTemplate_rawtext->counterNr = $this->counterNr;
		}

		return [
			'tstamp' => time(),
			'orderID' => $this->orderID ?: 0,
			'orderNr' => $this->getOrderNumberForLogging(),
			'messageTypeAlias' => $this->arrMessageTypes[$arrMessageModel['pid']]['alias'],
			'messageTypeID' => $arrMessageModel['pid'],
			'messageModelID' => $arrMessageModel['id'],
			'counterNr' => $this->counterNr,
			'senderName' => html_entity_decode($arrMessageModel['multilanguage']['senderName']),
			'senderAddress' => $arrMessageModel['senderAddress'],
			'receiverMainAddress' => $arrReceiverAddresses['main'],
			'receiverBccAddress' => $arrReceiverAddresses['bcc'],
			'subject' => html_entity_decode($this->ls_replaceWildcards(System::getContainer()->get('contao.insert_tag.parser')->replace($arrMessageModel['multilanguage']['subject']))),
			'bodyHTML' => $arrMessageModel['useHTML'] ? $objTemplate_emailHTML->parse() : '',
			'bodyRawtext' => $arrMessageModel['useRawtext'] ? $objTemplate_rawtext->parse() : '',
			'dynamicAttachmentPaths' => [],
			'attachmentPaths' => StringUtil::deserialize($arrMessageModel['multilanguage']['attachments'])
		];
	}

	/**
	 * E-Mail eines Nachrichtenmodells ohne Anhänge.
	 */
	protected function createEmail($arrMessageModel, $arrMessageToSendAndSave)
	{
		$objEmail = new Email();
		$objEmail->embedImages = !$arrMessageModel['externalImages'];
		$objEmail->from = $arrMessageToSendAndSave['senderAddress'];
		$objEmail->fromName = $arrMessageToSendAndSave['senderName'];
		$objEmail->subject = $arrMessageToSendAndSave['subject'];

		if ($arrMessageModel['useHTML']) {
			$objEmail->html = Controller::convertRelativeUrls($arrMessageToSendAndSave['bodyHTML']);
		}

		if ($arrMessageModel['useRawtext']) {
			$objEmail->text = $arrMessageToSendAndSave['bodyRawtext'];
		}

		if ($arrMessageToSendAndSave['receiverBccAddress']) {
			$objEmail->sendBcc($arrMessageToSendAndSave['receiverBccAddress']);
		}

		if (!empty($arrMessageModel['mailerTransport'])) {
			// Set the transport
			$objEmail->addHeader('X-Transport', $arrMessageModel['mailerTransport']);
		}

		// Get the "reply to" address
		if (!empty($arrMessageModel['replyTo'])) {
			$replyTo = $arrMessageModel['replyTo'];

			// Add the name
			if (!empty($arrMessageModel['replyToName'])) {
				$replyTo = '"' . $arrMessageModel['replyToName'] . '" <' . $replyTo . '>';
			}

			$objEmail->replyTo($replyTo);
		}

		return $objEmail;
	}

	/**
	 * Dynamische Anhänge des Nachrichtenmodells. Vorhandene Script-Dateien werden geladen,
	 * damit ihre Klasse vor der Instanziierung prüfbar ist; für eine fehlende Datei ist
	 * die Klasse null.
	 *
	 * @return list<array{file: string, className: ?string}>
	 */
	protected function getDynamicAttachmentScripts($arrMessageModel)
	{
		$str_projectDir = System::getContainer()->getParameter('kernel.project_dir');
		$arrDynamicAttachmentScripts = [];
		$arrDynamicAttachmentFiles = StringUtil::deserialize($arrMessageModel['multilanguage']['dynamicAttachments'] ?? null);

		if (!is_array($arrDynamicAttachmentFiles)) {
			return $arrDynamicAttachmentScripts;
		}

		foreach ($arrDynamicAttachmentFiles as $strDynamicAttachmentFile) {
			$strDynamicAttachmentFile = (string) ls_getFilePathFromVariableSources($strDynamicAttachmentFile);

			if (!is_file($str_projectDir.'/'.$strDynamicAttachmentFile)) {
				$arrDynamicAttachmentScripts[] = ['file' => $strDynamicAttachmentFile, 'className' => null];
				continue;
			}

			require_once($str_projectDir.'/'.$strDynamicAttachmentFile);

			// The class name of the dynamicAttachmentFile must match it's filename without the suffix
			$arrDynamicAttachmentScripts[] = [
				'file' => $strDynamicAttachmentFile,
				'className' => 'Merconis\Core\\'.preg_replace('/(^.*\/)([^\/\.]*)(\.php$)/', '\\2', $strDynamicAttachmentFile),
			];
		}

		return $arrDynamicAttachmentScripts;
	}

	/**
	 * The __constructor function of the dynamicAttachmentClass has to take the order array as an argument
	 * and it has to return the file path of the saved file so that it can be attached to the email object
	 * directly.
	 *
	 * @param array{file: string, className: string} $arrDynamicAttachmentScript
	 *
	 * @return string|null Pfad der erzeugten Datei relativ zum Projektverzeichnis
	 */
	protected function generateDynamicAttachment($arrDynamicAttachmentScript, $arrMessageModel)
	{
		$str_projectDir = System::getContainer()->getParameter('kernel.project_dir');
		$dynamicAttachmentClassName = $arrDynamicAttachmentScript['className'];

		$objDynamicAttachment = new $dynamicAttachmentClassName($this->arrOrder, $this->counterNr, createMultidimensionalArray(\LeadingSystems\Helpers\createOneDimensionalArrayFromTwoDimensionalArray(json_decode($arrMessageModel['flex_parameters'])), 2, 1));
		$dynamicAttachmentSavedFilename = $objDynamicAttachment->parse();

		if ($dynamicAttachmentSavedFilename && file_exists($str_projectDir.'/'.$dynamicAttachmentSavedFilename)) {
			return $dynamicAttachmentSavedFilename;
		}

		return null;
	}

	/**
	 * Hängt die Dateien an, versendet das Nachrichtenmodell und speichert es als gesendete
	 * Nachricht. Meldet der Versandaufruf einen Fehler, wird er auf Stufe error protokolliert;
	 * für dieses Modell werden weder Versandzeitpunkt noch gesendete Nachricht gespeichert
	 * (spec/product/11-messaging-system.md, Abschnitt 5.3).
	 *
	 * @param list<string> $arrDynamicAttachmentFiles
	 *
	 * @return string|null Meldung des gescheiterten Versandaufrufs; null bei Zustellung
	 */
	protected function deliverAndSaveMessage($messageTypeID, $arrMessageModel, Email $objEmail, $arrMessageToSendAndSave, $arrDynamicAttachmentFiles)
	{
		$str_projectDir = System::getContainer()->getParameter('kernel.project_dir');

		foreach ($arrDynamicAttachmentFiles as $strDynamicAttachmentFile) {
			$objEmail->attachFile($str_projectDir.'/'.$strDynamicAttachmentFile);
		}

		$arrMessageToSendAndSave['dynamicAttachmentPaths'] = $arrDynamicAttachmentFiles;

		// Attachments
		if (is_array($arrMessageToSendAndSave['attachmentPaths']) && count($arrMessageToSendAndSave['attachmentPaths']) > 0) {
			foreach ($arrMessageToSendAndSave['attachmentPaths'] as $strAttachment) {
				$strAttachment = ls_getFilePathFromVariableSources($strAttachment);
				if ($strAttachment && file_exists($str_projectDir.'/'.$strAttachment)) {
					$objEmail->attachFile($str_projectDir . '/' . $strAttachment);
				}
			}
		}

		try {
			$this->deliverMessage($objEmail, $arrMessageToSendAndSave['receiverMainAddress']);
		} catch (\Exception $e) {
			System::getContainer()->get('monolog.logger.contao')->error('MERCONIS: message "'.$this->arrMessageTypes[$messageTypeID]['alias'].'" for order with order nr '.$this->getOrderNumberForLogging().' using message model with id '.$arrMessageModel['id'].' could not be delivered ('.$e->getMessage().')', ['contao' => new ContaoContext('MERCONIS MESSAGES', TL_MERCONIS_ERROR)]);

			return $e->getMessage();
		}

		System::getContainer()->get('monolog.logger.contao')->info('MERCONIS: message sent for order with order nr '.$this->getOrderNumberForLogging().' using message model with id '.$arrMessageModel['id'], ['contao' => new ContaoContext('MERCONIS MESSAGES', TL_MERCONIS_MESSAGES)]);

		$this->writeDispatchDate($messageTypeID);

		$this->saveSentMessage($arrMessageToSendAndSave);

		return null;
	}

	/**
	 * Austauschbare Zustellstelle (Impl 0036): Ein Fehler des Versandaufrufs wird als
	 * Exception gemeldet.
	 *
	 * @throws \Exception Der Versandaufruf meldet einen Fehler
	 */
	protected function deliverMessage(Email $objEmail, $strReceiverAddress)
	{
		if (!$objEmail->sendTo($strReceiverAddress)) {
			throw new \RuntimeException('The e-mail has no valid recipient.');
		}
	}

	/**
	 * Löscht erzeugte dynamische Anhänge eines nicht versendeten oder nicht zugestellten
	 * Nachrichtentyps (ADR 0008, Entscheidung 7).
	 *
	 * @param list<string> $arrGeneratedFiles Pfade relativ zum Projektverzeichnis
	 */
	protected function deleteGeneratedFiles($arrGeneratedFiles)
	{
		$str_projectDir = System::getContainer()->getParameter('kernel.project_dir');

		foreach ($arrGeneratedFiles as $strGeneratedFile) {
			if (is_file($str_projectDir.'/'.$strGeneratedFile) && !unlink($str_projectDir.'/'.$strGeneratedFile)) {
				System::getContainer()->get('monolog.logger.contao')->error('MERCONIS: generated file "'.$strGeneratedFile.'" of an unsent message for order with order nr '.$this->getOrderNumberForLogging().' could not be deleted', ['contao' => new ContaoContext('MERCONIS MESSAGES', TL_MERCONIS_ERROR)]);
			}
		}
	}

	protected function saveSentMessage($arrMessageToSave) {
		$arrMessageToSave['dynamicAttachmentPaths'] = serialize($arrMessageToSave['dynamicAttachmentPaths']);
		$arrMessageToSave['attachmentPaths'] = serialize($arrMessageToSave['attachmentPaths']);
		
		Database::getInstance()->prepare("
			INSERT INTO	`tl_ls_shop_messages_sent`
			SET			`tstamp` = ?,
						`orderID` = ?,
						`orderNr` = ?,
						`messageTypeAlias` = ?,
						`messageTypeID` = ?,
						`messageModelID` = ?,
						`counterNr` = ?,
						`senderName` = ?,
						`senderAddress` = ?,
						`receiverMainAddress` = ?,
						`receiverBccAddress` = ?,
						`subject` = ?,
						`bodyHTML` = ?,
						`bodyRawtext` = ?,
						`dynamicAttachmentPaths` = ?,
						`attachmentPaths` = ?
		")
		->execute(...array_values($arrMessageToSave));
	}

	/*
	 * This function generates the new counter number for a given messageType.
	 * 
	 * Important: 
	 * If the message type doesn't use a counter, the new counter number needs to be
	 * set to null 
	 */
	protected function generateNewCounterNr($messageTypeID = null) {
		if (!$messageTypeID || !$this->arrMessageTypes[$messageTypeID]['useCounter']) {
			$this->counterNr = null;
			return;
		}
		
		$counterNr = $this->arrMessageTypes[$messageTypeID]['counterString'];
		
		/*
		 * Zurücksetzen des Zählers, sofern durch den angegebenen Rücksetz-Zyklus nötig
		 */
		$resetCounter = false;
		if (isset($this->arrMessageTypes[$messageTypeID]['counterRestartCycle'])) {
			if (!$this->arrMessageTypes[$messageTypeID]['lastDispatchDateUnixTimestamp']) {
				/*
				 * Ist ein Rücksetzzyklus angegeben und existiert keine letzte Nachricht (lastDispatchDateUnixTimestamp also false/leer),
				 * so wird auf jeden Fall zurückgesetzt, da also auf jeden Fall ein neues Jahr, ein neuer Monat oder was
				 * auch immer beginnt.
				 */
				$resetCounter = true;
			} else {
				/*
				 * Existiert eine letzte Bestellung und damit ein Timestamp der letzten Bestellung,
				 * so wird geprüft, ob abhängig vom eingestellten Rücksetzzyklus ein neuer Zeitraum
				 * beginnt und der Zähler also zurückgesetzt werden muss.
				 */
				switch($this->arrMessageTypes[$messageTypeID]['counterRestartCycle']) {
					case 'day':
						// Prüfen, ob sich das Jahr seit der letzten Bestellung geändert hat
						if (date('d') != date('d', $this->arrMessageTypes[$messageTypeID]['lastDispatchDateUnixTimestamp'])) {
							$resetCounter = true;
						}
						// kein break, da die darunterfolgenden Prüfungen auch noch stattfinden sollen

					case 'week':
						// Prüfen, ob sich das Jahr seit der letzten Bestellung geändert hat
						if (date('W') != date('W', $this->arrMessageTypes[$messageTypeID]['lastDispatchDateUnixTimestamp'])) {
							$resetCounter = true;
						}
						// kein break, da die darunterfolgenden Prüfungen auch noch stattfinden sollen
						
					case 'month':
						// Prüfen, ob sich das Jahr seit der letzten Bestellung geändert hat
						if (date('m') != date('m', $this->arrMessageTypes[$messageTypeID]['lastDispatchDateUnixTimestamp'])) {
							$resetCounter = true;
						}
						// kein break, da die darunterfolgenden Prüfungen auch noch stattfinden sollen
						
					case 'year':
						// Prüfen, ob sich das Jahr seit der letzten Bestellung geändert hat
						if (date('Y') != date('Y', $this->arrMessageTypes[$messageTypeID]['lastDispatchDateUnixTimestamp'])) {
							$resetCounter = true;
						}
						break;
				}				
			}
		}

		/*
		 * Ermitteln des nächsten Zählers, beim Startwert anfangen, wenn entweder eine der Rücksetzbedingungen
		 * true ergab oder wenn noch kein Counter eingetragen oder dieser 0 bzw. false ist
		 */
		if ($resetCounter || !isset($this->arrMessageTypes[$messageTypeID]['counter']) || !$this->arrMessageTypes[$messageTypeID]['counter']) {
			$this->arrMessageTypes[$messageTypeID]['counter'] = $this->arrMessageTypes[$messageTypeID]['counterStart'] ? $this->arrMessageTypes[$messageTypeID]['counterStart'] : 1;
		} else {
			$this->arrMessageTypes[$messageTypeID]['counter'] = $this->arrMessageTypes[$messageTypeID]['counter'] + 1;
		}
		
		/*
		 * Eintragen des ermittelten Zählers in Datensatz
		 */
		Database::getInstance()->prepare("
			UPDATE		`tl_ls_shop_message_type`
			SET			`counter` = ?
			WHERE		`id` = ?
		")
		->limit(1)
		->execute($this->arrMessageTypes[$messageTypeID]['counter'], $messageTypeID);

		
		/*
		 * Ermitteln der Datumsplatzhalter und ersetzen
		 * derselben
		 */
		preg_match_all('/\{\{date:(.*)\}\}/siU', $counterNr, $matches);
		foreach ($matches[0] as $key => $match) {
			$counterNr = preg_replace('/'.preg_quote($match).'/siU', date($matches[1][$key]), $counterNr);
		}
		
		/*
		 * Ersetzen des Zähler-Platzhalters
		 */

        //mit parameter
        preg_match_all('/\{\{counter:(.*)\}\}/siU', $counterNr, $matches);
        foreach ($matches[0] as $key => $match) {
            $counterNr = preg_replace('/'.preg_quote($match).'/siU', str_pad($this->arrMessageTypes[$messageTypeID]['counter'], $matches[1][$key], "0", STR_PAD_LEFT), $counterNr);
        }


        //ohne parameter
        $counterNr = preg_replace('/\{\{counter\}\}/siU', $this->arrMessageTypes[$messageTypeID]['counter'], $counterNr);
		
		$this->counterNr = $counterNr;
	}

	protected function writeDispatchDate($messageTypeID = null) {
		if (!$messageTypeID) {
			return false;
		}
		
		Database::getInstance()->prepare("
			UPDATE		`tl_ls_shop_message_type`
			SET			`lastDispatchDateUnixTimestamp` = ?
			WHERE		`id` = ?
		")
		->limit(1)
		->execute(time(), $messageTypeID);
	}
	
	protected function getReceiverAddresses($arrMessageModel = null) {
		if (!$arrMessageModel) {
			return null;
		}
		
		$arrReceiverAddresses = array(
			'main' => null,
			'bcc' => null
		);

		if (
			$this->arrWithdrawal !== null
			&& $arrMessageModel['sendToCustomerAddress1']
			&& $arrMessageModel['customerDataType1'] === 'withdrawalData'
			&& isset($this->arrWithdrawal[$arrMessageModel['customerDataField1']])
			&& $this->arrWithdrawal[$arrMessageModel['customerDataField1']]
		) {
			$arrReceiverAddresses['main'] = $this->arrWithdrawal[$arrMessageModel['customerDataField1']];
		}

		if (
			$this->arrWithdrawal !== null
			&& $arrMessageModel['sendToCustomerAddress2']
			&& $arrMessageModel['customerDataType2'] === 'withdrawalData'
			&& isset($this->arrWithdrawal[$arrMessageModel['customerDataField2']])
			&& $this->arrWithdrawal[$arrMessageModel['customerDataField2']]
		) {
			$arrReceiverAddresses['main'] = $this->arrWithdrawal[$arrMessageModel['customerDataField2']];
		}

		if ($this->arrOrder !== null) {
            // use customer address no. 1 if it can be determined
            if ($arrMessageModel['sendToCustomerAddress1'] && isset($this->arrOrder['customerData'][$arrMessageModel['customerDataType1']][$arrMessageModel['customerDataField1']]) && $this->arrOrder['customerData'][$arrMessageModel['customerDataType1']][$arrMessageModel['customerDataField1']]) {
                $arrReceiverAddresses['main'] = $this->arrOrder['customerData'][$arrMessageModel['customerDataType1']][$arrMessageModel['customerDataField1']];
            }

            // overwrite the current main address with customer address no. 2 if it can be determined
            if ($arrMessageModel['sendToCustomerAddress2'] && isset($this->arrOrder['customerData'][$arrMessageModel['customerDataType2']][$arrMessageModel['customerDataField2']]) && $this->arrOrder['customerData'][$arrMessageModel['customerDataType2']][$arrMessageModel['customerDataField2']]) {
                $arrReceiverAddresses['main'] = $this->arrOrder['customerData'][$arrMessageModel['customerDataType1']][$arrMessageModel['customerDataField2']];
            }
        } else {
		    if ($arrMessageModel['sendToMemberAddress'] && $this->arr_memberData !== null && $this->arr_memberData['email']) {
                $arrReceiverAddresses['main'] = $this->arr_memberData['email'];
            }
        }

		if ($arrMessageModel['sendToSpecificAddress'] && $arrMessageModel['specificAddress']) {
			if (!$arrReceiverAddresses['main']) {
				// set the main address to the specific address if this one is given and the main address is not yet set
				$arrReceiverAddresses['main'] = $arrMessageModel['specificAddress'];
			} else {
				// set the bcc address to the specific address if it is given and the main address is already set
				$arrReceiverAddresses['bcc'] = $arrMessageModel['specificAddress'];
			}
		}
		
		$blnAddressInvalid = false;
		
		if ($arrReceiverAddresses['main'] && !Validator::isEmail(Idna::encodeEmail($arrReceiverAddresses['main']))) {
			// log an error if the address is invalid
            System::getContainer()->get('monolog.logger.contao')->info('MERCONIS: message using message model with id '.$arrMessageModel['id'].' and order with order nr '.$this->getOrderNumberForLogging().' could not be sent because main receiver address "'.$arrReceiverAddresses['main'].'" is invalid', ['contao' => new ContaoContext('MERCONIS MESSAGES', TL_MERCONIS_ERROR)]);
			$blnAddressInvalid = true;
		}
		
		if ($arrReceiverAddresses['bcc'] && !Validator::isEmail(Idna::encodeEmail($arrReceiverAddresses['bcc']))) {
			// log an error if the address is invalid
            System::getContainer()->get('monolog.logger.contao')->info('MERCONIS: message using message model with id '.$arrMessageModel['id'].' and order with order nr '.$this->getOrderNumberForLogging().' could not be sent because BCC receiver address "'.$arrReceiverAddresses['bcc'].'" is invalid', ['contao' => new ContaoContext('MERCONIS MESSAGES', TL_MERCONIS_ERROR)]);
			$blnAddressInvalid = true;
		}
		
		// return null if the main address is not set, otherwise return the address array
		return $arrReceiverAddresses['main'] && !$blnAddressInvalid ? $arrReceiverAddresses : null;
	}

	protected function ls_replaceWildcards($text, ?callable $templateRenderer = null) {
		$arrPreparedWithdrawal = $this->getPreparedWithdrawalDataForRendering();
		/*
		 * Replace the counterNr wildcard
		 */
		if ($this->counterNr) {
			$text = preg_replace('/(&#35;&#35;counterNr&#35;&#35;)|(##counterNr##)/siU', $this->counterNr, $text);
		}

		if ($this->arrOrder === null) {
            $text = ls_shop_generalHelper::ls_replaceTemplateWildcards($text, null, $arrPreparedWithdrawal, $templateRenderer);
        }

		if ($this->arrOrder !== null) {
            $text = ls_shop_generalHelper::ls_replaceOrderWildcards($text, $this->arrOrder, $arrPreparedWithdrawal, $templateRenderer);
        }
		if ($this->obj_product !== null) {
            $text = ls_shop_generalHelper::ls_replaceProductWildcards($text, $this->obj_product, $this->ls_language);
        }
		if ($this->arr_memberData !== null) {
            $text = ls_shop_generalHelper::ls_replaceMemberWildcards($text, $this->arr_memberData);
        }
		if ($arrPreparedWithdrawal !== null) {
			$text = ls_shop_generalHelper::ls_replaceWithdrawalWildcards($text, $arrPreparedWithdrawal);
		}

		return $text;
	}

	protected function getMessageLanguageToLoad() {
		if ($this->arrWithdrawal !== null && $this->ls_language) {
			return $this->ls_language;
		}

		if (isset($this->arrOrder['customerLanguage']) && $this->arrOrder['customerLanguage']) {
			return $this->arrOrder['customerLanguage'];
		}

		return $this->ls_language;
	}

	protected function getPreparedWithdrawalDataForRendering() {
		if (!is_array($this->arrWithdrawal)) {
			return null;
		}

		$arrPreparedWithdrawal = $this->arrWithdrawal;
		$blnUseCustomerLanguageVariant = $this->usesCustomerLanguageWithdrawalVariant();

		$arrPreparedWithdrawal['snapshotPaymentMethod'] = $this->getPreparedWithdrawalFieldValue(
			$arrPreparedWithdrawal,
			'snapshotPaymentMethod',
			'snapshotPaymentMethod_customerLanguage',
			$blnUseCustomerLanguageVariant
		);
		$arrPreparedWithdrawal['snapshotShippingMethod'] = $this->getPreparedWithdrawalFieldValue(
			$arrPreparedWithdrawal,
			'snapshotShippingMethod',
			'snapshotShippingMethod_customerLanguage',
			$blnUseCustomerLanguageVariant
		);

		$arrPreparedWithdrawalItems = array();
		foreach ($arrPreparedWithdrawal['items'] ?? array() as $arrWithdrawalItem) {
			if (!is_array($arrWithdrawalItem)) {
				$arrPreparedWithdrawalItems[] = $arrWithdrawalItem;
				continue;
			}

			$arrWithdrawalItem['snapshotProductName'] = $this->getPreparedWithdrawalFieldValue(
				$arrWithdrawalItem,
				'snapshotProductName',
				'snapshotProductName_customerLanguage',
				$blnUseCustomerLanguageVariant
			);
			$arrWithdrawalItem['snapshotVariantTitle'] = $this->getPreparedWithdrawalFieldValue(
				$arrWithdrawalItem,
				'snapshotVariantTitle',
				'snapshotVariantTitle_customerLanguage',
				$blnUseCustomerLanguageVariant
			);
			$arrWithdrawalItem['snapshotUnitPrice'] = $this->getPreparedWithdrawalFieldValue(
				$arrWithdrawalItem,
				'snapshotUnitPrice',
				'snapshotUnitPrice_customerLanguage',
				$blnUseCustomerLanguageVariant
			);
			$arrWithdrawalItem['snapshotQuantityUnit'] = $this->getPreparedWithdrawalFieldValue(
				$arrWithdrawalItem,
				'snapshotQuantityUnit',
				'snapshotQuantityUnit_customerLanguage',
				$blnUseCustomerLanguageVariant
			);

			$strConfiguratorRef = trim((string) ($arrWithdrawalItem['snapshotConfiguratorReferenceNumber'] ?? ''));
			$strCustomizerRef = trim((string) ($arrWithdrawalItem['snapshotCustomizerReferenceNumber'] ?? ''));
			$arrWithdrawalItem['configReferenceNumber'] = $strConfiguratorRef !== '' ? $strConfiguratorRef : $strCustomizerRef;

			$arrPreparedWithdrawalItems[] = $arrWithdrawalItem;
		}

		$arrPreparedWithdrawal['items'] = $arrPreparedWithdrawalItems;

		return $arrPreparedWithdrawal;
	}

	protected function usesCustomerLanguageWithdrawalVariant() {
		if ($this->arrWithdrawal === null) {
			return false;
		}

		if (!isset($this->arrOrder['customerLanguage']) || !$this->arrOrder['customerLanguage']) {
			return false;
		}

		return $this->ls_language === $this->arrOrder['customerLanguage'];
	}

	protected function getPreparedWithdrawalFieldValue($arrValues, $strFallbackKey, $strCustomerLanguageKey, $blnUseCustomerLanguageVariant) {
		if (!is_array($arrValues)) {
			return '';
		}

		if (
			$blnUseCustomerLanguageVariant
			&& array_key_exists($strCustomerLanguageKey, $arrValues)
			&& $arrValues[$strCustomerLanguageKey] !== null
			&& $arrValues[$strCustomerLanguageKey] !== ''
		) {
			return (string) $arrValues[$strCustomerLanguageKey];
		}

		if (array_key_exists($strFallbackKey, $arrValues) && $arrValues[$strFallbackKey] !== null) {
			return (string) $arrValues[$strFallbackKey];
		}

		return '';
	}

	protected function getOrderNumberForLogging() {
		if (isset($this->arrOrder['orderNr']) && $this->arrOrder['orderNr']) {
			return $this->arrOrder['orderNr'];
		}

		if (isset($this->arrWithdrawal['snapshotOrderNr']) && $this->arrWithdrawal['snapshotOrderNr']) {
			return $this->arrWithdrawal['snapshotOrderNr'];
		}

		return 'n/a';
	}
}

?>