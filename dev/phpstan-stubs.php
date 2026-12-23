<?php

/**
 * Analysis declarations for the aMember extension API used by this plugin.
 * These declarations are never loaded by the plugin or included in its ZIP.
 * The native aMember tests verify the framework behavior separately.
 */
class Am_Exception_Paysystem extends Exception {}
class Am_Exception_FatalError extends Exception {}

class Am_Paysystem_Abstract
{
    const STATUS_PRODUCTION = 1;
    const REPORTS_NOT_RECURRING = 0;

    public function getConfig($name) {}
    public function getDi() {}
    public function createHttpRequest() {}
    public function getReturnUrl() {}
    public function getCancelUrl() {}
    public function getPluginUrl($path) {}
    public function logError($message, $context = array()) {}
    public function logOther($message, $context = array()) {}
}

class Am_Paysystem_Transaction_Incoming
{
    public $invoice;
    protected $request;

    public function __construct($plugin, $request, $response = null, array $invokeArgs = array()) {}
    public function getPlugin() {}
}

class Am_Paysystem_Transaction_Incoming_Thanks extends Am_Paysystem_Transaction_Incoming {}
class Am_Paysystem_Action_Redirect
{
    public function __construct($url) {}
}

class Am_HttpRequest
{
    const METHOD_POST = 'POST';
}

class Am_Form_Setup
{
    public function addText($name, $attributes = array()) {}
    public function addAdvCheckbox($name) {}
}

class Am_DataFieldStorage
{
    const BLOB_VALUE = '__AMEMBER_BLOB_VALUE__';
}

class Invoice
{
    const PAID = 1;
    const CANCELLED = 2;
}

class InvoiceRefund
{
    const REFUND = 0;
    const CHARGEBACK = 1;
    const VOID = 2;
}

function ___($message, ...$arguments) {}
