<?php

	/*
	 * Fields
	 */
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['orderNr']											= array('Bestellnummer');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['orderDate']										= array('Datum der Bestellung');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['customerName']									= array('Name des Kunden');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['invoicedAmount']									= array('Rechnungsbetrag');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['orderRepresentation']								= array('Detailansicht der Bestellung');
	
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['firstname']										= array('Vorname');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['lastname']										= array('Nachname');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['customerLanguage']								= array('Kundensprache');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status01']										= array('Status 1');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status02']										= array('Status 2');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status03']										= array('Status 3');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status04']										= array('Status 4');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status05']										= array('Status 5');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['VATIDValidationResult']							= array('Ergebnis der USt-IdNr-Abfrage');
	
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['shippingTrackingNr']								= array('Tracking-Nummer');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['shippingTrackingUrl']								= array('Tracking-URL');
	
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['notesShort']										= array('Kurznotiz');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['notesLong']										= array('Notiz');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['freetext']										= array('Freitext');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['paymentMethod_moduleReturnData']					= array('Informationen des Zahlungsmoduls');
	// [E-Invoicing] BEGIN
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['paymentMethod_einvoicingPaymentMeansCode']	= array('Zahlungsart-Code (EN 16931)');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingTaxCountry']					= array('Steuerland');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingVatExemptionStatus']			= array('USt-Befreiungsstatus');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['shippingMethod_einvoicingTaxCategory']	= array('Steuerkategorie Versand');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['paymentMethod_einvoicingTaxCategory']	= array('Steuerkategorie Zahlungsgebühr');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingMandateReference']			= array('Mandatsreferenz (BT-89)');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingCreditorId']				= array('Gläubiger-ID (BT-90)');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingDebtorIban']				= array('Käufer-IBAN (BT-91)');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingSnapshotBackfilledAt']		= array('E-Rechnungs-Snapshot nachgetragen am', 'Zeitpunkt, zu dem fehlende Snapshot-Werte über den Konsolenbefehl merconis:einvoice:backfill-snapshot nachgetragen wurden. Leer: Für diese Bestellung wurde kein Nachtrag ausgeführt.');
	// [E-Invoicing] END
	
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['payPalPlus_saleId']								= array('PayPal Plus Transaktionscode');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['payPalPlus_currentStatus']						= array('PayPal Plus Status');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['payone_currentStatus']							= array('PAYONE Status');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['saferpay_currentStatus']							= array('SAFERPAY Status');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['vrpay_currentStatus']								= array('VR Pay Status');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['sofortbanking_currentStatus']						= array('"Sofort." Status');

	/*
	 * Legends
	 */
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['top_legend']			= 'Allgemeines';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['orderRepresentation_legend']	= 'Bestellung im Detail';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['notes_legend']		= 'Notizen zur Bestellung';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['misc_legend']		= 'Sonstiges';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status_legend']		= 'Status';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['paymentInfo_legend'] = 'Zahlungsdetails (sofern verfügbar)';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['shippingTracking_legend']		= 'Versand-Tracking';

	/*
	 * Buttons
	 */
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['edit']        = array('Bestellung bearbeiten', 'Bestellung ID %s bearbeiten');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['delete']        = array('Bestellung löschen', 'Bestellung ID %s löschen');
