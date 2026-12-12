<?php

	/*
	 * Fields
	 */
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['orderNr']											= array('Order number');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['orderDate']										= array('Date of order');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['customerName']									= array('Name of customer');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['invoicedAmount']									= array('Invoiced value');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['orderRepresentation']								= array('Detailed view of the order');

	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['firstname']										= array('First name');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['lastname']										= array('Family name');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['customerLanguage']								= array('Customer language');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status01']										= array('Status 1');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status02']										= array('Status 2');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status03']										= array('Status 3');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status04']										= array('Status 4');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status05']										= array('Status 5');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['VATIDValidationResult']							= array('Result of the VAT ident no. check');
	
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['shippingTrackingNr']								= array('Tracking number');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['shippingTrackingUrl']								= array('Tracking URL');
	
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['notesShort']										= array('Brief note');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['notesLong']										= array('Note');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['freetext']										= array('Free text');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['paymentMethod_moduleReturnData']					= array('Information from the payment module');
	// [E-Invoicing] BEGIN
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['paymentMethod_einvoicingPaymentMeansCode']	= array('Payment means code (EN 16931)');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingTaxCountry']					= array('Tax country');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingVatExemptionStatus']			= array('VAT exemption status');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['shippingMethod_einvoicingTaxCategory']	= array('Shipping tax category');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['paymentMethod_einvoicingTaxCategory']	= array('Payment fee tax category');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingMandateReference']			= array('Mandate reference (BT-89)');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingCreditorId']				= array('Creditor identifier (BT-90)');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingDebtorIban']				= array('Buyer IBAN (BT-91)');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['einvoicingSnapshotBackfilledAt']		= array('E-invoicing snapshot backfilled on', 'Time at which missing snapshot values were backfilled with the console command merconis:einvoice:backfill-snapshot. Empty: no backfill was run for this order.');
	// [E-Invoicing] END
	
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['payPalPlus_saleId']								= array('PayPal Plus transaction code');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['payPalPlus_currentStatus']						= array('PayPal Plus status');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['payone_currentStatus']							= array('PAYONE status');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['saferpay_currentStatus']							= array('SAFERPAY Status');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['vrpay_currentStatus']								= array('VR Pay Status');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['sofortbanking_currentStatus']						= array('"Online Bank Transfer." Status');

	/*
	 * Legends
	 */
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['top_legend']			= 'General';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['orderRepresentation_legend']	= 'Order details';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['notes_legend']		= 'Notes on the order';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['misc_legend']		= 'Miscellaneous';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['status_legend']		= 'Status';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['paymentInfo_legend'] = 'Payment details (if available)';
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['shippingTracking_legend']		= 'Dispatch tracking';

	/*
	 * Buttons
	 */
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['edit']        = array('Edit order', 'Edit order ID %s');
	$GLOBALS['TL_LANG']['tl_ls_shop_orders']['delete']        = array('Delete order', 'Delete order ID %s');
