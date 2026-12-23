<?php
/**
 * @table paysystems
 * @id payment-gateway-app
 * @title Payment Gateway App
 * @visible_link https://payment-gateway.app
 * @recurring none
 * @am_payment_api 6.0
 */
/** Exact decimal arithmetic for the gateway's integer minor-unit wire contract. */
final class PaymentGatewayAppCheckoutAmounts
{
    // BEGIN SHARED CHECKOUT AMOUNTS
    public static function currency($currency)
    {
        $currency = strtoupper(trim((string)$currency));
        if (!preg_match('/\A[A-Z]{3}\z/', $currency)) {
            throw new InvalidArgumentException('Invalid checkout currency.');
        }
        return $currency;
    }

    private static function digits($currency)
    {
        // Match the gateway's packages/lib-common/money/amount.go and
        // its exported test vector in packages/lib-common/money/testdata/minor-units.json.
        $currency = self::currency($currency);
        if (in_array($currency, array('BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'), true)) { return 0; }
        if (in_array($currency, array('BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'), true)) { return 3; }
        return in_array($currency, array('CLF', 'UYW'), true) ? 4 : 2;
    }

    private static function decimal($value, $digits)
    {
        if (!is_float($value)) { return $value; }
        // Conservative bound keeps binary spacing below one minor unit even
        // when the decimal scale falls between powers of two. Canonical decimal
        // strings remain supported up to PHP_INT_MAX.
        if (!is_finite($value) || abs($value) >= 4503599627370496.0 / (10 ** $digits)) {
            throw new InvalidArgumentException('Ambiguous checkout float amount.');
        }
        // Find the shortest decimal that round-trips to the legacy float.
        // Explicit significant digits and locale-independent H avoid both PHP
        // precision settings and the binary tail of values such as 1.005.
        for ($precision = 1; $precision <= 17; $precision++) {
            $decimal = sprintf('%.' . $precision . 'H', $value);
            if ((float)$decimal === $value) { break; }
        }
        if (stripos($decimal, 'e') === false) { return $decimal; }
        // Only internally formatted floats may use exponent notation. Strings
        // supplied by callers still pass the strict plain-decimal parser.
        list($mantissa, $exponent) = preg_split('/e/i', $decimal);
        $negative = $mantissa[0] === '-';
        $mantissa = ltrim($mantissa, '-');
        $point = strpos($mantissa, '.');
        $point = ($point === false ? strlen($mantissa) : $point) + (int)$exponent;
        $integer = str_replace('.', '', $mantissa);
        if ($point <= 0) {
            $decimal = '0.' . str_repeat('0', -$point) . $integer;
        } elseif ($point >= strlen($integer)) {
            $decimal = $integer . str_repeat('0', $point - strlen($integer));
        } else {
            $decimal = substr($integer, 0, $point) . '.' . substr($integer, $point);
        }
        return ($negative ? '-' : '') . $decimal;
    }

    public static function minorUnits($value, $currency)
    {
        return self::sumMinorUnits(array($value), $currency);
    }

    public static function sumMinorUnits(array $values, $currency, $rounding = 'nearest')
    {
        $digits = self::digits($currency);
        $scale = $digits;
        $parts = array();
        foreach ($values as $value) {
            $value = self::decimal($value, $digits);
            if ((!is_string($value) && !is_int($value) && !is_float($value))
                || !preg_match('/\A(-?)([0-9]+)(?:\.([0-9]+))?\z/', (string)$value, $part)) {
                throw new InvalidArgumentException('Invalid checkout decimal amount.');
            }
            $part[3] = isset($part[3]) ? $part[3] : '';
            $scale = max($scale, strlen($part[3]));
            $parts[] = $part;
        }
        $sum = '0';
        foreach ($parts as $part) {
            $sum = self::add($sum, $part[1] . $part[2] . str_pad($part[3], $scale, '0'));
        }
        $negative = $sum[0] === '-';
        $absolute = str_pad(ltrim($sum, '-'), $scale + 1, '0', STR_PAD_LEFT);
        $cut = strlen($absolute) - $scale + $digits;
        $minor = substr($absolute, 0, $cut);
        // Round once after summing decimal components, half away from zero.
        $fraction = substr($absolute, $cut);
        $hasFraction = trim($fraction, '0') !== '';
        if (($rounding === 'nearest' && $fraction !== '' && $fraction[0] >= '5')
            || ($hasFraction && (($rounding === 'floor' && $negative) || ($rounding === 'ceil' && !$negative)))) {
            $minor = self::add($minor, '1');
        }
        $minor = ltrim($minor, '0');
        $minor = $minor === '' ? '0' : $minor;
        $limit = (string)PHP_INT_MAX;
        if (strlen($minor) > strlen($limit) || (strlen($minor) === strlen($limit) && strcmp($minor, $limit) > 0)) {
            throw new InvalidArgumentException('Checkout amount exceeds integer range.');
        }
        return $negative ? -(int)$minor : (int)$minor;
    }

    // Signed integer-string addition avoids binary floats, including for net + tax.
    private static function add($left, $right)
    {
        $leftNegative = $left[0] === '-'; $rightNegative = $right[0] === '-';
        $left = ltrim(ltrim($left, '-'), '0'); $right = ltrim(ltrim($right, '-'), '0');
        $left = $left === '' ? '0' : $left; $right = $right === '' ? '0' : $right;
        $subtract = $leftNegative !== $rightNegative;
        if ($subtract) {
            $compare = strlen($left) === strlen($right) ? strcmp($left, $right) : strlen($left) - strlen($right);
            if ($compare < 0) { $swap = $left; $left = $right; $right = $swap; $leftNegative = $rightNegative; }
        }
        $result = ''; $carry = 0;
        for ($i = strlen($left) - 1, $j = strlen($right) - 1; $i >= 0 || $j >= 0; $i--, $j--) {
            $a = $i >= 0 ? (int)$left[$i] : 0; $b = $j >= 0 ? (int)$right[$j] : 0;
            if (!$subtract) {
                $digit = $a + $b + $carry; $carry = intdiv($digit, 10); $digit %= 10;
            } else {
                $digit = $a - $b - $carry; $carry = $digit < 0 ? 1 : 0;
                if ($digit < 0) { $digit += 10; }
            }
            $result = $digit . $result;
        }
        if ($carry && !$subtract) { $result = $carry . $result; }
        $result = ltrim($result, '0');
        return $result === '' ? '0' : ($leftNegative ? '-' : '') . $result;
    }

    public static function appendLine(array &$items, $description, $quantity, $amount, $type, $freeProduct = false)
    {
        if (!preg_match('/\A[1-9][0-9]*\z/', (string)$quantity)
            || strlen((string)$quantity) > strlen((string)PHP_INT_MAX)
            || (strlen((string)$quantity) === strlen((string)PHP_INT_MAX) && strcmp((string)$quantity, (string)PHP_INT_MAX) > 0)) {
            throw new InvalidArgumentException('Invalid checkout item quantity.');
        }
        $quantity = (int)$quantity;
        $unit = intdiv($amount, $quantity);
        $remainder = abs($amount % $quantity);
        // Free products are explicit zero totals. A rounded fractional price
        // or a partly paid multi-unit line must retain the existing checks.
        $freeProduct = $freeProduct && $amount === 0 && in_array($type, array('goods', 'digital_service'), true);
        if (($type === 'discount' && $unit >= 0) || ($type !== 'discount' && ($unit < 0 || ($unit === 0 && !$freeProduct)))) {
            throw new InvalidArgumentException('Checkout item cannot be represented in minor units.');
        }
        $items[] = array('description' => $description, 'quantity' => $quantity - $remainder, 'unitPrice' => $unit, 'itemType' => $type);
        if ($remainder !== 0) {
            $items[] = array('description' => $description, 'quantity' => $remainder, 'unitPrice' => $unit + ($amount < 0 ? -1 : 1), 'itemType' => $type);
        }
    }

    private static function appendAllocatedLine(array &$items, array $line, $amount, $currency)
    {
        // Only explicitly optional, single-unit checkout components may vanish
        // at zero. Free products remain in the item list with their quantities.
        if ($amount === 0 && $line['quantity'] === 1 && isset($line['omitIfZero']) && $line['omitIfZero'] === true) {
            return;
        }
        $freeProduct = $amount === 0 && in_array($line['itemType'], array('goods', 'digital_service'), true)
            && self::sumMinorUnits($line['values'], $currency, 'floor') === 0
            && self::sumMinorUnits($line['values'], $currency, 'ceil') === 0;
        self::appendLine($items, $line['description'], $line['quantity'], $amount, $line['itemType'], $freeProduct);
    }

    public static function buildItems(array $lines, $amount, $currency)
    {
        $values = array(); $rounded = array();
        foreach ($lines as $line) {
            foreach ($line['values'] as $value) { $values[] = $value; }
            $rounded[] = self::sumMinorUnits($line['values'], $currency);
        }
        // Merchants may round each line independently. Preserve already-valid
        // rounded lines when their total matches, even if raw aggregation differs.
        $needsReconciliation = self::sumMinorUnits($rounded, 'JPY') !== $amount;
        foreach ($lines as $index => $line) {
            $candidate = array();
            try {
                self::appendAllocatedLine($candidate, $line, $rounded[$index], $currency);
                continue;
            } catch (InvalidArgumentException $error) {
                if ($error->getMessage() === 'Invalid checkout item quantity.') { throw $error; }
                $needsReconciliation = true;
            }
            // A fractional line may round to zero while its ceiling is valid.
            // Start from a valid bound, then balance other fractional lines.
            $valid = false;
            foreach (array('floor', 'ceil') as $direction) {
                $alternative = self::sumMinorUnits($line['values'], $currency, $direction);
                $candidate = array();
                try {
                    self::appendAllocatedLine($candidate, $line, $alternative, $currency);
                    $rounded[$index] = $alternative;
                    $valid = true;
                    break;
                } catch (InvalidArgumentException $error) {
                    // The other bound may be representable.
                }
            }
            if (!$valid) { throw new InvalidArgumentException('Unrepresentable checkout item.'); }
        }
        // Changing rounded lines requires evidence of aggregate rounding only;
        // never hide a genuine mismatch by reallocating a product or tax amount.
        if ($needsReconciliation && self::sumMinorUnits($values, $currency) !== $amount) {
            throw new InvalidArgumentException('Checkout items do not match the declared total.');
        }
        $difference = $amount - self::sumMinorUnits($rounded, 'JPY');
        foreach ($lines as $index => $line) {
            if ($difference === 0) { break; }
            $step = $difference > 0 ? 1 : -1;
            $alternative = self::sumMinorUnits($line['values'], $currency, $step > 0 ? 'ceil' : 'floor');
            if ($alternative !== $rounded[$index]) {
                $candidate = array();
                try {
                    self::appendAllocatedLine($candidate, $line, $alternative, $currency);
                } catch (InvalidArgumentException $error) {
                    continue; // Try another fractional line; never introduce a zero-priced unit.
                }
                // Stay within this line's floor/ceiling; exact product, fee and
                // tax amounts are never adjusted to absorb someone else's drift.
                $rounded[$index] = $alternative;
                $difference -= $step;
            }
        }
        if ($difference !== 0) { throw new InvalidArgumentException('Unrepresentable checkout rounding.'); }
        $items = array();
        foreach ($lines as $index => $line) {
            self::appendAllocatedLine($items, $line, $rounded[$index], $currency);
        }
        self::validateTotal($items, $amount);
        return $items;
    }

    // END SHARED CHECKOUT AMOUNTS

    public static function customerAmountError(InvalidArgumentException $error, $currency)
    {
        $reasons = array(
            'Invalid checkout item quantity.' => 'an item quantity is invalid',
            'Checkout items do not match the declared total.' => 'the item amounts do not match the order total',
            'Checkout amount is below the minimum.' => 'the order total is below the gateway minimum',
        );
        if ($error->getMessage() === 'Checkout amount is below the minimum.') {
            $reasons[$error->getMessage()] .= ' of ' . number_format(50 / (10 ** self::digits($currency)), self::digits($currency), '.', '') . ' ' . $currency;
        }
        $reason = isset($reasons[$error->getMessage()]) ? $reasons[$error->getMessage()] : 'the item prices cannot be represented exactly in the selected currency';
        return 'Payment cannot be started because ' . $reason . '. Please contact support.';
    }

    // BEGIN SHARED CHECKOUT TOTALS
    public static function hasFreeProducts(array $data)
    {
        foreach (isset($data['items']) ? $data['items'] : array() as $item) {
            if ($item['unitPrice'] === 0 && in_array($item['itemType'], array('goods', 'digital_service'), true)) { return true; }
        }
        return false;
    }

    public static function validateTotal(array $items, $amount)
    {
        $totals = array();
        foreach ($items as $item) { $totals[] = $item['quantity'] * $item['unitPrice']; }
        if (self::sumMinorUnits($totals, 'JPY') !== $amount) {
            throw new InvalidArgumentException('Checkout items do not match the declared total.');
        }
    }
    // END SHARED CHECKOUT TOTALS

}

final class PaymentGatewayAppApiErrorContext
{
    const MAX_JSON_LENGTH = 65536;
    const MAX_IDENTIFIER_LENGTH = 128;
    const MAX_PROVIDER_LENGTH = 64;
    const MAX_PROVIDER_COUNT = 20;

    public static function parse($responseBody, $httpStatus = null)
    {
        return self::parseFields(self::decodeBody($responseBody), $httpStatus, self::commonFields(), array('lost_dispute', 'accepted_dispute'));
    }

    public static function customerMessage(array $context, $fallback)
    {
        $messages = array(
            'CHECKOUT_BLOCKED_BY_DISPUTE' => 'Payment cannot be started because an unresolved dispute is being reviewed. Please contact support.',
            'CHECKOUT_BLOCKED_BY_CUSTOMER_HOLD' => 'Payment cannot be started because this customer account is under merchant review. Please contact support.',
            'CHECKOUT_RESTRICTED_BY_CUSTOMER_HOLD' => 'Only bank transfer payment methods are available for this account. Please choose an available bank transfer option or contact support.',
        );
        $code = isset($context['code']) ? (string)$context['code'] : '';
        $message = isset($messages[$code]) ? $messages[$code] : trim((string)$fallback);
        if ($message === '') {
            $message = 'Payment session creation failed due to an unexpected gateway response.';
        }
        if (!empty($context['requestId'])) {
            $message .= ' Request ID: ' . $context['requestId'];
        }
        return $message;
    }

    public static function logContext(array $context, array $extra = array())
    {
        $allowed = array('httpStatus', 'code', 'requestId', 'transactionId', 'externalReference', 'amount', 'currency', 'disputeDate', 'gatewayStatus', 'disputeId', 'disputeStatus', 'chargebackStatus', 'creditNoteId', 'creditNoteNumber', 'customerRiskHoldId', 'customerRiskAction', 'customerRiskReason', 'allowedProviderTypes', 'allowedProviderIds');
        $result = array();
        foreach ($allowed as $key) {
            $value = array_key_exists($key, $context) ? $context[$key] : (array_key_exists($key, $extra) ? $extra[$key] : null);
            if ($value === '' || $value === null || $value === array()) {
                continue;
            }
            $result[$key] = $value;
        }
        return $result;
    }

    private static function decodeBody($responseBody)
    {
        if (is_array($responseBody)) {
            return $responseBody;
        }
        if (!is_string($responseBody) || $responseBody === '' || strlen($responseBody) > self::MAX_JSON_LENGTH) {
            return array();
        }
        $decoded = json_decode($responseBody, true);
        return is_array($decoded) ? $decoded : array();
    }

    // BEGIN SHARED API ERROR HELPERS
    private static function commonFields()
    {
        return array(
            'httpStatus' => array(array(), 'httpStatus'),
            'code' => array(array('code', 'error.code'), 'identifier'),
            'requestId' => array(array('requestId', 'requestID', 'error.requestId', 'error.requestID', 'chargeback.requestId', 'chargeback.requestID', 'error.chargeback.requestId', 'error.chargeback.requestID'), 'identifier'),
            'transactionId' => array(array('transactionId', 'error.transactionId', 'chargeback.transactionId', 'error.chargeback.transactionId'), 'identifier'),
            'externalReference' => array(array('externalReference', 'error.externalReference', 'chargeback.externalReference', 'error.chargeback.externalReference'), 'identifier'),
            'amount' => array(array('amount', 'error.amount'), 'number'),
            'currency' => array(array('currency', 'error.currency'), 'identifier'),
            'disputeDate' => array(array('disputeDate', 'transactionDate', 'error.disputeDate', 'error.transactionDate'), 'identifier'),
            'gatewayStatus' => array(array('status', 'error.status'), 'identifier'),
            'disputeId' => array(array('disputeId', 'chargebackId', 'error.disputeId', 'error.chargebackId', 'chargeback.disputeId', 'chargeback.id', 'error.chargeback.disputeId', 'error.chargeback.id'), 'identifier'),
            'disputeStatus' => array(array('disputeStatus', 'error.disputeStatus', 'chargeback.disputeStatus', 'chargeback.status', 'error.chargeback.disputeStatus', 'error.chargeback.status'), 'identifier'),
            'chargebackStatus' => array(array('chargebackStatus', 'error.chargebackStatus', 'chargeback.chargebackStatus', 'error.chargeback.chargebackStatus'), 'identifier'),
            'creditNoteId' => array(array('creditNoteId', 'error.creditNoteId', 'chargeback.creditNoteId', 'creditNote.id', 'error.chargeback.creditNoteId', 'error.creditNote.id'), 'identifier'),
            'creditNoteNumber' => array(array('creditNoteNumber', 'error.creditNoteNumber', 'chargeback.creditNoteNumber', 'creditNote.number', 'error.chargeback.creditNoteNumber', 'error.creditNote.number'), 'identifier'),
            'customerRiskHoldId' => array(array('customerRiskHoldId', 'customerRiskHold.id', 'error.customerRiskHoldId', 'error.customerRiskHold.id'), 'identifier'),
            'customerRiskAction' => array(array('customerRiskAction', 'customerRiskHold.action', 'error.customerRiskAction', 'error.customerRiskHold.action'), 'action'),
            'customerRiskReason' => array(array('customerRiskReason', 'customerRiskHold.reason', 'error.customerRiskReason', 'error.customerRiskHold.reason'), 'reason'),
            'allowedProviderTypes' => array(array('allowedProviderTypes', 'customerRiskHold.allowedProviderTypes', 'error.allowedProviderTypes', 'error.customerRiskHold.allowedProviderTypes'), 'list'),
            'allowedProviderIds' => array(array('allowedProviderIds', 'customerRiskHold.allowedProviderIds', 'error.allowedProviderIds', 'error.customerRiskHold.allowedProviderIds'), 'list'),
        );
    }

    private static function parseFields(array $data, $httpStatus, array $fields, $allowedReasons = null)
    {
        $context = array();
        foreach ($fields as $key => $field) {
            list($paths, $kind) = $field;
            if ($kind === 'httpStatus') {
                $value = is_numeric($httpStatus) ? (int)$httpStatus : null;
            } elseif ($kind === 'number') {
                $value = self::numericValue(self::value($data, $paths));
            } elseif ($kind === 'list') {
                $value = self::identifierList(self::arrayValue($data, $paths));
            } elseif ($kind === 'action') {
                $value = self::action(self::scalar($data, $paths));
            } else {
                $value = self::identifier(self::scalar($data, $paths));
                if ($kind === 'reason' && $allowedReasons !== null && !in_array($value, $allowedReasons, true)) {
                    $value = '';
                }
            }
            $context[$key] = $value;
        }
        return $context;
    }

    private static function value(array $data, array $paths)
    {
        foreach ($paths as $path) {
            $value = $data;
            foreach (explode('.', $path) as $part) {
                if (!is_array($value) || !array_key_exists($part, $value)) {
                    continue 2;
                }
                $value = $value[$part];
            }
            return $value;
        }
        return null;
    }

    private static function scalar(array $data, array $paths)
    {
        $value = self::value($data, $paths);
        return is_scalar($value) ? trim((string)$value) : '';
    }

    private static function arrayValue(array $data, array $paths)
    {
        $value = self::value($data, $paths);
        return is_array($value) ? $value : array();
    }

    private static function identifier($value, $max_length = self::MAX_IDENTIFIER_LENGTH)
    {
        $value = trim((string)$value);
        if ($value === '' || strlen($value) > $max_length || !preg_match('/\A[A-Za-z0-9._:-]+\z/', $value)) {
            return '';
        }
        return $value;
    }

    private static function action($value)
    {
        $value = self::identifier($value);
        return in_array($value, array('block_all', 'manual_review', 'allow_provider_types'), true) ? $value : '';
    }

    private static function identifierList(array $values)
    {
        $result = array();
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $identifier = self::identifier($value, self::MAX_PROVIDER_LENGTH);
            if ($identifier === '' || in_array($identifier, $result, true)) {
                continue;
            }
            $result[] = $identifier;
            if (count($result) >= self::MAX_PROVIDER_COUNT) {
                break;
            }
        }
        return $result;
    }

    private static function numericValue($value)
    {
        return is_numeric($value) ? $value + 0 : null;
    }
    // END SHARED API ERROR HELPERS

}

final class PaymentGatewayAppInvoiceSynchronization
{
    const LOCK_WAIT_SECONDS = 5;

    public static function acquire($invoice, $db)
    {
        $lockName = 'pgw-ipn-v2:' . substr(hash('sha256', (string)$invoice->pk()), 0, 48);
        $lockAcquired = $db->selectCell('SELECT GET_LOCK(?, ?d)', $lockName, self::LOCK_WAIT_SECONDS);
        if ((int)$lockAcquired !== 1) {
            throw new Am_Exception_Paysystem('Unable to lock invoice payment state');
        }
        return $lockName;
    }

    public static function release($db, $lockName)
    {
        $db->selectCell('SELECT RELEASE_LOCK(?)', $lockName);
    }
}

final class PaymentGatewayAppCheckoutAttempt
{
    const STATE_DATA_KEY = 'payment_gateway_app_session_public_id';
    const MAX_IDENTIFIER_LENGTH = 128;

    public static function validIdentifier($value)
    {
        return is_string($value)
            && $value !== ''
            && strlen($value) <= self::MAX_IDENTIFIER_LENGTH
            && preg_match('/\A[A-Za-z0-9._:-]+\z/', $value) === 1;
    }

    public static function persistFromCheckoutResponse($invoice, array $responseBody, $db)
    {
        if (!array_key_exists('sessionPublicId', $responseBody)) {
            return 'omitted';
        }
        if (!self::validIdentifier($responseBody['sessionPublicId'])) {
            return 'invalid';
        }
        $lockName = PaymentGatewayAppInvoiceSynchronization::acquire($invoice, $db);
        try {
            $invoice->refresh();
            $invoice->data()->set(self::STATE_DATA_KEY, $responseBody['sessionPublicId']);
            $invoice->data()->update();
            return 'persisted';
        } finally {
            PaymentGatewayAppInvoiceSynchronization::release($db, $lockName);
        }
    }

    public static function matchesSignedEvent($invoice, array $payload)
    {
        if (!array_key_exists('sessionPublicId', $payload)) {
            return true;
        }
        $eventAttempt = $payload['sessionPublicId'];
        if (!self::validIdentifier($eventAttempt)) {
            return false;
        }
        $currentAttempt = $invoice->data()->get(self::STATE_DATA_KEY);
        if (!self::validIdentifier($currentAttempt)) {
            return true;
        }
        return hash_equals((string)$currentAttempt, (string)$eventAttempt);
    }
}

class Am_Paysystem_PaymentGatewayApp extends Am_Paysystem_Abstract
{
    const PLUGIN_STATUS = self::STATUS_PRODUCTION;
    const PLUGIN_REVISION = 'dev';

    protected $defaultTitle = 'Secure Checkout via payment-gateway.app';
    protected $defaultDescription = 'Pay securely with credit/debit cards, crypto, wire transfer, or local options.';

    public function _initSetupForm(Am_Form_Setup $form)
    {
        $form->addText('api_domain')
            ->setLabel(___("API Domain\n" .
                'API Domain of your Payment Gateway App without protocol. Example: api.payment-gateway.app (instead of "https://api.payment-gateway.app").'))
            ->addRule('required');
        $form->addText('api_key', array('size' => 100))
            ->setLabel(___("API Key\n" .
                'Create an API Key with checkout:create scope from Payment Gateway App Dashboard > API Keys. Format: sk_...'))
            ->addRule('required');
        $form->addText('site_id')
            ->setLabel(___("Site ID\n" .
                'Copy the Site ID from Payment Gateway App Dashboard > Sites.'))
            ->addRule('required');
        $form->addText('webhook_secret', array('size' => 100))
            ->setLabel(___("Webhook Signing Secret\n" .
                'Copy the Webhook Signing Secret from Payment Gateway App Dashboard > Sites > Edit Site. ' .
                'This secret verifies IPN/webhook notifications (HMAC-SHA256). Starts with whsec_.'))
            ->addRule('required');
        $form->addAdvCheckbox('pass_billing_address')
            ->setLabel(___("Enable passing billing address\n" .
                'Send the customer’s billing address to the payment gateway app.'));
        $form->addAdvCheckbox('pass_items')
            ->setLabel(___("Pass Items\n" .
                'Send invoice line-items to the payment gateway app.'));
        $form->addAdvCheckbox('debug_logging')
            ->setLabel(___("Enable Debug Logging\n" .
                'Log bounded gateway metadata for troubleshooting. Keep disabled during normal operation.'));
    }

    /**
     * Parse structured API errors from Payment Gateway App responses.
     *
     * @param array<string, mixed>|string|null $responseBody
     * @return array<string, mixed>
     */
    private function getApiErrorDetails($responseBody, $httpStatus = null)
    {
        return PaymentGatewayAppApiErrorContext::parse($responseBody, $httpStatus);
    }

    /**
     * @param array<string, mixed> $details
     */
    private function formatCustomerApiError($details, $fallback)
    {
        return PaymentGatewayAppApiErrorContext::customerMessage($details, $fallback);
    }

    /**
     * @param array<string, mixed> $details
     */
    private function logGatewayApiError($details)
    {
        if (!$this->isDebugLoggingEnabled()) {
            return;
        }
        $context = PaymentGatewayAppApiErrorContext::logContext($details);
        if ($context) {
            $this->logError('Payment Gateway App API error', $context);
        }
    }


    private function logCheckoutApiExchange($stage, array $context)
    {
        if (!$this->isDebugLoggingEnabled()) {
            return;
        }
        $allowed = array('invoice', 'endpoint', 'httpStatus', 'amount', 'currency', 'itemCount', 'hasBillingAddress', 'requestId', 'code');
        $safeContext = array();
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $context) || $context[$key] === '' || $context[$key] === null) {
                continue;
            }
            $value = $context[$key];
            if (is_string($value) && (strlen($value) > 256 || preg_match('/[\x00-\x1F\x7F]/', $value))) {
                continue;
            }
            if (is_scalar($value)) {
                $safeContext[$key] = $value;
            }
        }
        $this->logOther('Payment Gateway App checkout ' . $stage, $safeContext);
    }

    private function isDebugLoggingEnabled()
    {
        return in_array($this->getConfig('debug_logging'), array(true, 1, '1', 'yes', 'on'), true);
    }

    public function _process($invoice, $request, $result)
    {
        $paymentSessionUrl = 'https://' . rtrim($this->getConfig('api_domain'), '/') . '/v1/checkouts/' . $this->getConfig('site_id') . '/create';
        $httpRequest = $this->createHttpRequest();
        $httpRequest->setUrl($paymentSessionUrl);
        $httpRequest->setMethod(Am_HttpRequest::METHOD_POST);
        try {
            $currency = PaymentGatewayAppCheckoutAmounts::currency($invoice->currency);
            $amount = PaymentGatewayAppCheckoutAmounts::minorUnits($invoice->first_total, $currency);
            if ($amount < 50) { throw new InvalidArgumentException('Checkout amount is below the minimum.'); }
            $hashData = array(
                'amount' => $amount,
                'currency' => $currency,
                'email' => $invoice->getEmail(),
                'externalReference' => $invoice->public_id,
                'returnUrl' => $this->getReturnUrl(),
                'cancelUrl' => $this->getCancelUrl(),
                'ipnUrl' => $this->getPluginUrl('ipn'),
            );

            // Conditionally add billing and shipping fields
            if ($this->getConfig('pass_billing_address')) {
                $hashData['billingAddress'] = array(
                    'firstName' => html_entity_decode($invoice->getFirstName(), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'lastName' => html_entity_decode($invoice->getLastName(), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'address1' => html_entity_decode($invoice->getStreet(), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'city' => html_entity_decode($invoice->getCity(), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'postcode' => $invoice->getZip(),
                    'country' => $invoice->getCountry(),
                );
            }

            // Conditionally pass items
            if ($this->getConfig('pass_items')) {
                $lines = array();
                foreach ($invoice->getItems() as $item) {
                    $lines[] = array(
                        'description' => html_entity_decode($item->item_title, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        'quantity' => $item->qty,
                        'values' => array($item->first_total),
                        'itemType' => 'digital_service'
                    );
                }
                $hashData['items'] = PaymentGatewayAppCheckoutAmounts::buildItems($lines, $amount, $currency);
            }

        } catch (InvalidArgumentException $error) {
            $result->setFailed(PaymentGatewayAppCheckoutAmounts::customerAmountError($error, isset($currency) ? $currency : ''));
            return;
        }

        // Set the request headers (API Key authentication)
        $httpRequest->setHeader('Content-Type', 'application/json');
        $httpRequest->setHeader('Authorization', 'Bearer ' . $this->getConfig('api_key'));

        // Set the request body as JSON
        $httpRequest->setBody(json_encode($hashData));

        $this->logCheckoutApiExchange('request', array(
            'invoice' => $invoice->public_id,
            'endpoint' => $paymentSessionUrl,
            'amount' => $amount,
            'currency' => $currency,
            'itemCount' => isset($hashData['items']) ? count($hashData['items']) : 0,
            'hasBillingAddress' => isset($hashData['billingAddress']),
        ));
        $response = $httpRequest->send();

        $responseCode = $response->getStatus();
        $responseRawBody = $response->getBody();
        $responseErrorDetails = $this->getApiErrorDetails($responseRawBody, $responseCode);
        $this->logCheckoutApiExchange('response', array(
            'invoice' => $invoice->public_id,
            'httpStatus' => $responseCode,
            'requestId' => $responseErrorDetails['requestId'],
            'code' => $responseErrorDetails['code'],
        ));

        if ($responseCode !== 200) {
            $errorDetails = $responseErrorDetails;
            $this->logGatewayApiError($errorDetails);
            $errorMessage = $this->formatCustomerApiError($errorDetails, 'Payment session creation failed due to an unexpected gateway response.');
            if ($responseCode === 400 && $errorDetails['code'] === 'VALIDATION_ERROR'
                && PaymentGatewayAppCheckoutAmounts::hasFreeProducts($hashData)) {
                $errorMessage .= ' This order includes free products. Please ask the merchant to check the order data and update the Payment Gateway server if it does not support free products.';
            }
            if ($responseCode === 401) {
                throw new Am_Exception_FatalError("Authentication failed. Please check your API Key configuration.");
            }
            throw new Am_Exception_FatalError("Payment session creation failed: " . $errorMessage);
        }

        $responseBody = json_decode($responseRawBody, true);
        if (!isset($responseBody['paymentUrl'])) {
            $errorDetails = $responseErrorDetails;
            $this->logGatewayApiError($errorDetails);
            $result->setFailed('Payment session creation failed. Reason: ' . $this->formatCustomerApiError($errorDetails, 'missing paymentUrl in response'));
            return;
        }

        $attemptPersistence = PaymentGatewayAppCheckoutAttempt::persistFromCheckoutResponse(
            $invoice,
            $responseBody,
            $this->getDi()->db
        );
        if ($attemptPersistence === 'invalid') {
            $result->setFailed('Payment session creation failed due to an invalid gateway response.');
            return;
        }

        $a = new Am_Paysystem_Action_Redirect($responseBody['paymentUrl']);
        $result->setAction($a);
    }

    public function getRecurringType()
    {
        return self::REPORTS_NOT_RECURRING;
    }

    public function getReadme()
    {
        $url = $this->getDi()->surl('payment/payment-gateway-app/ipn');
        return <<<CUT
    <b>aMember Payment Gateway app plugin setup</b>

    1. Enter your backend domain in "API Domain" (e.g. api.payment-gateway.app).
    2. Create an API Key in Payment Gateway App Dashboard > API Keys and paste it in "API Key".
    3. Copy the Site ID from Payment Gateway App Dashboard > Sites and paste it in "Site ID".
CUT;
    }

    public function createThanksTransaction($request, $response, array $invokeArgs)
    {
        return new Am_Paysystem_Transaction_PaymentGatewayApp_Thanks($this, $request, $response, $invokeArgs);
    }

    public function createTransaction($request, $response, array $invokeArgs)
    {
        return new Am_Paysystem_Transaction_PaymentGatewayApp($this, $request, $response, $invokeArgs);
    }
}

class Am_Paysystem_Transaction_PaymentGatewayApp_Thanks extends Am_Paysystem_Transaction_Incoming_Thanks
{
    public function findInvoiceId()
    {
        return $this->request->getFiltered('externalReference');
    }

    public function getUniqId()
    {
        return true;
    }

    public function validateStatus()
    {
        return true;
    }

    public function validateTerms()
    {
        return true;
    }

    public function validateSource()
    {
        return true;
    }

    public function processValidated()
    {
        return true;
    }
}

final class PaymentGatewayAppIpnV2State
{
    const STATE_FORMAT_VERSION = 1;
    const STATE_DATA_KEY = 'payment_gateway_app_ipn_v2';
    const MAX_RETAINED_DELIVERIES = 100;
    const RETRY_WINDOW_SECONDS = 48 * 3600;
    const RETENTION_SAFETY_SECONDS = 3600;

    // Called only after signature validation, while holding the invoice lock.
    public static function hasAcceptedTransaction($invoice, $transactionId, array $payload)
    {
        $state = self::readState($invoice);
        $transactionKey = hash('sha256', (string)$transactionId);
        $sessionKey = isset($payload['sessionPublicId']) ? hash('sha256', $payload['sessionPublicId']) : '';
        return !empty($state['highestEventVersions'][$transactionKey])
            || ($sessionKey !== '' && !empty($state['acceptedSessions'][$sessionKey]));
    }

    public static function process(
        $invoice,
        $db,
        $transactionId,
        array $payload,
        $rawBody,
        callable $effectReady,
        callable $applyEffect,
        $receivedAt = null
    )
    {
        $lockName = PaymentGatewayAppInvoiceSynchronization::acquire($invoice, $db);

        try {
            $invoice->refresh();
            if (!PaymentGatewayAppCheckoutAttempt::matchesSignedEvent($invoice, $payload)) {
                return 'stale_attempt';
            }
            $state = self::readState($invoice);
            $receivedAt = $receivedAt === null ? time() : (int)$receivedAt;
            if ($receivedAt <= 0) {
                throw new Am_Exception_Paysystem('Invalid IPN v2 receiver time');
            }
            $maintainedState = self::maintainRetention($state, $receivedAt);
            if ($maintainedState !== $state) {
                $state = $maintainedState;
                self::saveState($invoice, $state);
            }
            $deliveryKey = hash('sha256', (string)$payload['deliveryId']);
            $transactionKey = hash('sha256', (string)$transactionId);
            $eventVersion = (int)$payload['eventVersion'];
            $bodyHash = hash('sha256', (string)$rawBody);
            $semanticHash = self::semanticEventHash($payload);
            $delivery = null;
            $phase = null;

            if (isset($state['deliveries'][$deliveryKey])) {
                $delivery = $state['deliveries'][$deliveryKey];
                if (
                    !isset($delivery['transactionKey'], $delivery['eventVersion'], $delivery['bodyHash'])
                    || !hash_equals((string)$delivery['transactionKey'], $transactionKey)
                    || (int)$delivery['eventVersion'] !== $eventVersion
                    || !hash_equals((string)$delivery['bodyHash'], $bodyHash)
                ) {
                    throw new Am_Exception_Paysystem('Conflicting IPN v2 delivery identity');
                }
                $phase = isset($delivery['phase']) ? (string)$delivery['phase'] : 'pending';
            }

            // The latest effect receipt survives delivery-history compaction.
            $receipt = isset($state['effectReceipts'][$transactionKey]) ? $state['effectReceipts'][$transactionKey] : null;
            if ($delivery === null && $receipt !== null && $receipt['deliveryKey'] === $deliveryKey) {
                if ((int)$receipt['eventVersion'] !== $eventVersion || !hash_equals($receipt['bodyHash'], $bodyHash)) {
                    throw new Am_Exception_Paysystem('Conflicting IPN v2 delivery identity');
                }
                $delivery = $receipt;
                $phase = $receipt['phase'];
            }

            $highestEventVersion = isset($state['highestEventVersions'][$transactionKey])
                ? (int)$state['highestEventVersions'][$transactionKey]
                : 0;
            if (
                isset($state['eventSemanticHashes'][$transactionKey])
                && !is_array($state['eventSemanticHashes'][$transactionKey])
            ) {
                throw new Am_Exception_Paysystem('Invalid persisted IPN v2 event semantics');
            }
            $eventVersionKey = (string)$eventVersion;
            $storedSemanticHash = isset($state['eventSemanticHashes'][$transactionKey][$eventVersionKey])
                ? $state['eventSemanticHashes'][$transactionKey][$eventVersionKey]
                : null;
            if ($storedSemanticHash !== null) {
                if (!is_string($storedSemanticHash) || strlen($storedSemanticHash) !== 64) {
                    throw new Am_Exception_Paysystem('Invalid persisted IPN v2 event semantics');
                }
                if (!hash_equals($storedSemanticHash, $semanticHash)) {
                    throw new Am_Exception_Paysystem('Conflicting IPN v2 event semantics');
                }
            } elseif ($delivery === null) {
                foreach ($state['deliveries'] as $knownDelivery) {
                    if (
                        isset($knownDelivery['transactionKey'], $knownDelivery['eventVersion'])
                        && hash_equals((string)$knownDelivery['transactionKey'], $transactionKey)
                        && (int)$knownDelivery['eventVersion'] === $eventVersion
                    ) {
                        throw new Am_Exception_Paysystem('Missing persisted IPN v2 event semantics');
                    }
                }
            }
            if ($delivery === null && $eventVersion < $highestEventVersion) {
                return 'outdated';
            }
            if ($delivery === null && $eventVersion === $highestEventVersion) {
                $recoverableEffect = $receipt !== null
                    && (int)$receipt['eventVersion'] === $eventVersion
                    && $receipt['phase'] === 'effecting';
                foreach ($state['deliveries'] as $knownDelivery) {
                    if (
                        isset($knownDelivery['transactionKey'], $knownDelivery['eventVersion'], $knownDelivery['phase'])
                        && hash_equals((string)$knownDelivery['transactionKey'], $transactionKey)
                        && (int)$knownDelivery['eventVersion'] === $eventVersion
                    ) {
                        if ($knownDelivery['phase'] === 'applied') {
                            return 'duplicate';
                        }
                        if ($knownDelivery['phase'] === 'effecting') {
                            $recoverableEffect = true;
                        }
                    }
                }
                if (!$recoverableEffect) {
                    return 'outdated';
                }
            }
            if (
                !isset($state['deliveries'][$deliveryKey])
                && ($delivery === null || $phase === 'effecting')
                && count($state['deliveries']) >= self::MAX_RETAINED_DELIVERIES
            ) {
                throw new Am_Exception_Paysystem('IPN v2 receiver state is at protected capacity');
            }
            if ($storedSemanticHash === null) {
                if (!isset($state['eventSemanticHashes'][$transactionKey])) {
                    $state['eventSemanticHashes'][$transactionKey] = array();
                }
                $state['eventSemanticHashes'][$transactionKey][$eventVersionKey] = $semanticHash;
            }

            if ($delivery !== null) {
                if ($phase === 'applied') {
                    if ($storedSemanticHash === null) {
                        self::saveState($invoice, $state);
                    }
                    return 'duplicate';
                }
                if ($phase === 'superseded') {
                    if ($storedSemanticHash === null) {
                        self::saveState($invoice, $state);
                    }
                    return 'outdated';
                }
                if (!in_array($phase, array('pending', 'effecting'), true)) {
                    throw new Am_Exception_Paysystem('Invalid IPN v2 delivery phase');
                }
            }

            if ($delivery !== null && $eventVersion < $highestEventVersion) {
                $state['deliveries'][$deliveryKey]['phase'] = 'superseded';
                self::saveState($invoice, $state);
                return 'outdated';
            }
            if (!isset($state['deliveries'][$deliveryKey])) {
                $state['deliveries'][$deliveryKey] = array(
                    'transactionKey' => $transactionKey,
                    'eventVersion' => $eventVersion,
                    'bodyHash' => $bodyHash,
                    'phase' => 'pending',
                    'firstSeenAt' => $receivedAt,
                );
                $state['transactionSeenAt'][$transactionKey] = $receivedAt;
                self::saveState($invoice, $state);
            } elseif ($storedSemanticHash === null) {
                self::saveState($invoice, $state);
            }

            if ($effectReady() !== true) {
                throw new Am_Exception_Paysystem('IPN v2 effect prerequisite is not yet available');
            }

            foreach ($state['deliveries'] as &$knownDelivery) {
                if (
                    isset($knownDelivery['transactionKey'], $knownDelivery['eventVersion'], $knownDelivery['phase'])
                    && hash_equals((string)$knownDelivery['transactionKey'], $transactionKey)
                    && (int)$knownDelivery['eventVersion'] < $eventVersion
                    && $knownDelivery['phase'] === 'pending'
                ) {
                    $knownDelivery['phase'] = 'superseded';
                }
            }
            unset($knownDelivery);
            $state['deliveries'][$deliveryKey]['phase'] = 'effecting';
            $state['highestEventVersions'][$transactionKey] = max(
                $highestEventVersion,
                $eventVersion
            );
            $state['effectReceipts'][$transactionKey] = $state['deliveries'][$deliveryKey] + array('deliveryKey' => $deliveryKey);
            if (isset($payload['sessionPublicId'])) {
                $state['acceptedSessions'][hash('sha256', $payload['sessionPublicId'])] = true;
            }
            self::saveState($invoice, $state);

            if ($applyEffect() !== true) {
                throw new Am_Exception_Paysystem('IPN v2 effect prerequisite is not yet available');
            }

            $invoice->refresh();
            $state = self::readState($invoice);
            if (!isset($state['deliveries'][$deliveryKey])) {
                throw new Am_Exception_Paysystem('IPN v2 delivery state disappeared');
            }
            $state['deliveries'][$deliveryKey]['phase'] = 'applied';
            $state['effectReceipts'][$transactionKey]['phase'] = 'applied';
            $state = self::maintainRetention($state, $receivedAt);
            self::saveState($invoice, $state);
            return 'applied';
        } finally {
            PaymentGatewayAppInvoiceSynchronization::release($db, $lockName);
        }
    }

    private static function readState($invoice)
    {
        $storage = $invoice->data();
        $storedState = $storage->get(self::STATE_DATA_KEY);
        if ($storedState === Am_DataFieldStorage::BLOB_VALUE) {
            $storedState = $storage->getBlob(self::STATE_DATA_KEY);
            if (!is_string($storedState) || $storedState === '') {
                throw new Am_Exception_Paysystem('Invalid persisted IPN v2 state');
            }
        }
        return self::loadState($storedState);
    }

    private static function loadState($storedState)
    {
        if ($storedState === null) {
            return array(
                'formatVersion' => self::STATE_FORMAT_VERSION,
                'highestEventVersions' => array(),
                'eventSemanticHashes' => array(),
                'transactionSeenAt' => array(),
                'effectReceipts' => array(),
                'acceptedSessions' => array(),
                'deliveries' => array(),
            );
        }

        $state = is_string($storedState) ? json_decode($storedState, true) : null;
        if (
            !is_array($state)
            || !isset($state['formatVersion'], $state['highestEventVersions'], $state['deliveries'])
            || (int)$state['formatVersion'] !== self::STATE_FORMAT_VERSION
            || !is_array($state['highestEventVersions'])
            || !is_array($state['deliveries'])
        ) {
            throw new Am_Exception_Paysystem('Invalid persisted IPN v2 state');
        }
        if (!isset($state['eventSemanticHashes'])) {
            $state['eventSemanticHashes'] = array();
        }
        if (!is_array($state['eventSemanticHashes'])) {
            throw new Am_Exception_Paysystem('Invalid persisted IPN v2 event semantics');
        }
        if (!isset($state['transactionSeenAt'])) {
            $state['transactionSeenAt'] = array();
        }
        if (!is_array($state['transactionSeenAt'])) {
            throw new Am_Exception_Paysystem('Invalid persisted IPN v2 transaction retention state');
        }
        foreach (array('effectReceipts', 'acceptedSessions') as $key) {
            if (!isset($state[$key])) {
                $state[$key] = array();
            }
            if (!is_array($state[$key])) {
                throw new Am_Exception_Paysystem('Invalid persisted IPN v2 receipt state');
            }
        }
        return $state;
    }

    private static function semanticEventHash(array $payload)
    {
        $sessionPublicId = isset($payload['sessionPublicId']) && is_string($payload['sessionPublicId'])
            ? $payload['sessionPublicId']
            : '';
        $material = "payment-gateway-app-ipn-v2-semantic-v1\0status\0" . (string)$payload['status'];
        if ($sessionPublicId !== '') {
            $material .= "\0sessionPublicId\0" . $sessionPublicId;
        }
        return hash('sha256', $material);
    }

    private static function saveState($invoice, array $state)
    {
        $encoded = json_encode($state);
        if (!is_string($encoded)) {
            throw new Am_Exception_Paysystem('Unable to encode IPN v2 state');
        }
        $invoice->data()->setBlob(self::STATE_DATA_KEY, $encoded);
        $invoice->data()->update();
    }

    private static function maintainRetention(array $state, $receivedAt)
    {
        $retentionSeconds = self::RETRY_WINDOW_SECONDS + self::RETENTION_SAFETY_SECONDS;
        $cutoff = (int)$receivedAt - $retentionSeconds;
        $knownTransactionKeys = array_unique(array_merge(
            array_keys($state['highestEventVersions']),
            array_keys($state['eventSemanticHashes'])
        ));
        foreach ($knownTransactionKeys as $transactionKey) {
            if (!isset($state['transactionSeenAt'][$transactionKey])) {
                $state['transactionSeenAt'][$transactionKey] = (int)$receivedAt;
            }
        }
        foreach ($state['transactionSeenAt'] as $transactionKey => $seenAt) {
            if (!is_int($seenAt) || $seenAt <= 0) {
                throw new Am_Exception_Paysystem('Invalid persisted IPN v2 transaction retention time');
            }
        }
        foreach ($state['deliveries'] as $deliveryKey => &$delivery) {
            if (!is_array($delivery)) {
                throw new Am_Exception_Paysystem('Invalid persisted IPN v2 delivery');
            }
            if (!isset($delivery['firstSeenAt'])) {
                // Legacy receiver claims receive a full safe horizon from their first post-upgrade observation.
                $delivery['firstSeenAt'] = (int)$receivedAt;
            }
            if (!is_int($delivery['firstSeenAt']) || $delivery['firstSeenAt'] <= 0) {
                throw new Am_Exception_Paysystem('Invalid persisted IPN v2 delivery retention time');
            }
            $transactionKey = isset($delivery['transactionKey']) ? (string)$delivery['transactionKey'] : '';
            if (
                isset($delivery['eventVersion'], $delivery['phase'], $state['highestEventVersions'][$transactionKey])
                && (int)$delivery['eventVersion'] === (int)$state['highestEventVersions'][$transactionKey]
                && in_array($delivery['phase'], array('effecting', 'applied'), true)
                && (!isset($state['effectReceipts'][$transactionKey]) || $state['effectReceipts'][$transactionKey]['phase'] !== 'applied')
            ) {
                $state['effectReceipts'][$transactionKey] = $delivery + array('deliveryKey' => $deliveryKey);
            }
            if ($delivery['firstSeenAt'] < $cutoff) {
                unset($state['deliveries'][$deliveryKey]);
            }
        }
        unset($delivery);

        $retainedVersions = array();
        foreach ($state['deliveries'] as $delivery) {
            if (!isset($delivery['transactionKey'], $delivery['eventVersion'])) {
                throw new Am_Exception_Paysystem('Invalid persisted IPN v2 delivery ordering identity');
            }
            $transactionKey = (string)$delivery['transactionKey'];
            $eventVersionKey = (string)(int)$delivery['eventVersion'];
            if (!isset($retainedVersions[$transactionKey])) {
                $retainedVersions[$transactionKey] = array();
            }
            $retainedVersions[$transactionKey][$eventVersionKey] = true;
        }

        // Transaction watermarks and latest effect semantics live as long as the invoice.
        foreach ($state['eventSemanticHashes'] as $transactionKey => &$semanticHashes) {
            if (!is_array($semanticHashes)) {
                throw new Am_Exception_Paysystem('Invalid persisted IPN v2 event semantics');
            }
            $transactionKey = (string)$transactionKey;
            $highestEventVersionKey = isset($state['highestEventVersions'][$transactionKey])
                ? (string)(int)$state['highestEventVersions'][$transactionKey]
                : null;
            foreach ($semanticHashes as $eventVersionKey => $unusedSemanticHash) {
                if (
                    !isset($retainedVersions[$transactionKey][(string)$eventVersionKey])
                    && (string)$eventVersionKey !== $highestEventVersionKey
                ) {
                    unset($semanticHashes[$eventVersionKey]);
                }
            }
            $seenAt = isset($state['transactionSeenAt'][$transactionKey])
                ? (int)$state['transactionSeenAt'][$transactionKey]
                : (int)$receivedAt;
            if (!$semanticHashes && !isset($retainedVersions[$transactionKey]) && $seenAt < $cutoff) {
                unset($state['eventSemanticHashes'][$transactionKey]);
            }
        }
        unset($semanticHashes);
        foreach ($state['transactionSeenAt'] as $transactionKey => $seenAt) {
            if (
                !isset($retainedVersions[(string)$transactionKey])
                && !isset($state['highestEventVersions'][$transactionKey])
                && !isset($state['eventSemanticHashes'][$transactionKey])
                && $seenAt < $cutoff
            ) {
                unset($state['transactionSeenAt'][$transactionKey]);
            }
        }
        return $state;
    }
}

class Am_Paysystem_Transaction_PaymentGatewayApp extends Am_Paysystem_Transaction_Incoming
{
    protected $parsedRequest;
    private $rawRequestBody = '';
    private $ipnVersion = 1;

    private function getParsedScalar(array $keys)
    {
        foreach ($keys as $key) {
            $value = $this->parsedRequest;
            foreach (explode('.', $key) as $part) {
                if (is_array($value) && isset($value[$part])) {
                    $value = $value[$part];
                } else {
                    continue 2;
                }
            }
            if (is_scalar($value)) {
                return trim((string)$value);
            }
        }
        return '';
    }

    private function getDisputeStatus()
    {
        foreach (array('disputeStatus', 'chargebackStatus', 'status', 'chargeback.status', 'chargeback.disputeStatus', 'chargeback.chargebackStatus') as $key) {
            $status = strtolower($this->getParsedScalar(array($key)));
            if ($this->isSupportedDisputeStatus($status)) {
                return $status;
            }
        }
        return '';
    }

    private function isSupportedDisputeStatus($status)
    {
        return in_array($status, array('open', 'under_review', 'won', 'lost', 'accepted'), true);
    }

    private function getRequestId()
    {
        return $this->getParsedScalar(array('requestId', 'requestID', 'chargeback.requestId', 'chargeback.requestID'));
    }

    private function getGatewayTransactionId()
    {
        if ($this->ipnVersion === 2) {
            return isset($this->parsedRequest['id']) && is_string($this->parsedRequest['id'])
                ? $this->parsedRequest['id']
                : '';
        }
        return $this->getParsedScalar(array('id', 'transactionId', 'chargeback.transactionId', 'chargeback.gatewayTransactionId'));
    }

    private function getV2ReceiptEffect()
    {
        $status = isset($this->parsedRequest['status']) && is_int($this->parsedRequest['status'])
            ? $this->parsedRequest['status']
            : null;
        $effects = array(
            -2 => 'cancel',
            -1 => 'initiated',
            0 => 'pending',
            1 => 'payment',
            2 => 'void',
            3 => 'refund',
            4 => 'chargeback',
        );
        return isset($effects[$status]) ? $effects[$status] : 'invalid';
    }

    private function getV2ReceiptTransactionId()
    {
        $transactionId = $this->getGatewayTransactionId();
        $eventVersion = isset($this->parsedRequest['eventVersion'])
            ? (int)$this->parsedRequest['eventVersion']
            : 0;
        return hash(
            'sha256',
            "payment-gateway-app-ipn-v2\0"
                . strlen($transactionId) . ':' . $transactionId . "\0"
                . $eventVersion . "\0"
                . $this->getV2ReceiptEffect()
        );
    }

    private function getExternalReference()
    {
        if ($this->ipnVersion === 2) {
            return isset($this->parsedRequest['externalReference'])
                && is_string($this->parsedRequest['externalReference'])
                ? $this->parsedRequest['externalReference']
                : '';
        }
        return $this->getParsedScalar(array('externalReference', 'chargeback.externalReference'));
    }

    private function getSafeWebhookLogContext(array $extra = array())
    {
        $context = $extra;
        $fields = array(
            'gatewayTransactionId' => $this->getGatewayTransactionId(),
            'externalReference' => $this->getExternalReference(),
            'disputeId' => $this->getParsedScalar(array('disputeId', 'chargebackId', 'chargeback.disputeId', 'chargeback.chargebackId', 'chargeback.id')),
            'disputeStatus' => $this->getDisputeStatus(),
            'requestId' => $this->getRequestId(),
            'creditNoteId' => $this->getParsedScalar(array('creditNoteId', 'chargeback.creditNoteId', 'creditNote.id')),
            'creditNoteNumber' => $this->getParsedScalar(array('creditNoteNumber', 'chargeback.creditNoteNumber', 'creditNote.number')),
        );
        if (isset($this->parsedRequest['status']) && is_scalar($this->parsedRequest['status'])) {
            $fields['status'] = (string)$this->parsedRequest['status'];
        }
        foreach ($fields as $key => $value) {
            if ($value !== '') {
                $context[$key] = $value;
            }
        }
        return $context;
    }

    private function logDisputeUpdate($disputeStatus)
    {
        $this->getPlugin()->logOther('Payment Gateway App dispute update', array_merge(array(
            'invoice' => isset($this->invoice) ? $this->invoice->public_id : $this->getExternalReference(),
        ), $this->getSafeWebhookLogContext(array(
            'disputeStatus' => $disputeStatus,
        ))));
    }

    private function hasExistingChargeback()
    {
        return $this->hasExistingRefundReceipt(InvoiceRefund::CHARGEBACK);
    }

    private function hasExistingPaymentReceipt()
    {
        $transactionId = (string)$this->getUniqId();
        foreach ($this->invoice->getPaymentRecords() as $payment) {
            if ((string)$payment->transaction_id === $transactionId) {
                return true;
            }
        }
        return false;
    }

    private function hasExistingRefundReceipt($refundType)
    {
        if (!isset($this->invoice)) {
            return false;
        }
        $transactionId = (string)$this->getUniqId();
        foreach ($this->invoice->getRefundRecords() as $refund) {
            if (
                (int)$refund->refund_type === (int)$refundType
                && (string)$refund->transaction_id === $transactionId
            ) {
                return true;
            }
        }
        return false;
    }

    private function addChargebackIdempotently()
    {
        if ($this->hasExistingChargeback()) {
            $this->getPlugin()->logOther('Payment Gateway App chargeback IPN already recorded', array(
                'invoice' => $this->invoice->public_id,
                'gatewayTransactionId' => $this->getGatewayTransactionId(),
                'requestId' => $this->getRequestId(),
            ));
            return;
        }

        try {
            $this->invoice->addChargeback($this, $this->getReceiptId());
        } catch (Exception $e) {
            if ($this->hasExistingChargeback()) {
                $this->getPlugin()->logOther('Payment Gateway App duplicate chargeback IPN accepted', array(
                    'invoice' => $this->invoice->public_id,
                    'gatewayTransactionId' => $this->getGatewayTransactionId(),
                    'requestId' => $this->getRequestId(),
                ));
                return;
            }
            throw $e;
        }
    }

    private function rejectV2Envelope($reason)
    {
        $this->getPlugin()->logError(
            'IPN: Invalid v2 envelope.',
            $this->getSafeWebhookLogContext(array('reason' => (string)$reason))
        );
        throw new Am_Exception_Paysystem('Invalid IPN v2 envelope');
    }

    private function isValidOpaqueDeliveryId($value)
    {
        return is_string($value)
            && $value !== ''
            && strlen($value) <= 128
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }

    private function isValidOccurredAt($value)
    {
        if (!is_string($value) || strlen($value) > 64) {
            return false;
        }
        if (!preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(?:Z|[+-](\d{2}):(\d{2}))\z/',
            $value,
            $parts
        )) {
            return false;
        }

        $year = (int)$parts[1];
        $month = (int)$parts[2];
        $day = (int)$parts[3];
        $hour = (int)$parts[4];
        $minute = (int)$parts[5];
        $second = (int)$parts[6];
        $offsetHour = isset($parts[7]) && $parts[7] !== '' ? (int)$parts[7] : 0;
        $offsetMinute = isset($parts[8]) && $parts[8] !== '' ? (int)$parts[8] : 0;

        return checkdate($month, $day, $year)
            && $hour <= 23
            && $minute <= 59
            && $second <= 59
            && $offsetHour <= 23
            && $offsetMinute <= 59;
    }

    private function validateIpnVersion()
    {
        if (
            array_key_exists('sessionPublicId', $this->parsedRequest)
            && !PaymentGatewayAppCheckoutAttempt::validIdentifier($this->parsedRequest['sessionPublicId'])
        ) {
            $this->getPlugin()->logError(
                'IPN: Invalid signed checkout attempt identity.',
                $this->getSafeWebhookLogContext(array('reason' => 'invalid_session_public_id'))
            );
            throw new Am_Exception_Paysystem('Invalid signed checkout attempt identity');
        }
        $versionHeader = $this->request->getHeader('X-IPN-Version');
        $versionHeader = is_scalar($versionHeader) ? trim((string)$versionHeader) : '';

        if ($versionHeader === '') {
            if (array_key_exists('schemaVersion', $this->parsedRequest)) {
                $this->rejectV2Envelope('version_mismatch');
            }
            $this->ipnVersion = 1;
            return;
        }

        if ($versionHeader === '1') {
            if (
                array_key_exists('schemaVersion', $this->parsedRequest)
                && (!is_int($this->parsedRequest['schemaVersion']) || $this->parsedRequest['schemaVersion'] !== 1)
            ) {
                $this->rejectV2Envelope('version_mismatch');
            }
            $this->ipnVersion = 1;
            return;
        }

        if ($versionHeader !== '2') {
            $this->rejectV2Envelope('unsupported_version');
        }
        $this->ipnVersion = 2;
        if (
            !isset($this->parsedRequest['schemaVersion'])
            || !is_int($this->parsedRequest['schemaVersion'])
            || $this->parsedRequest['schemaVersion'] !== 2
        ) {
            $this->rejectV2Envelope('schema_version');
        }
        foreach (array('transactionId', 'gatewayTransactionId', 'paymentStatus', 'disputeStatus', 'chargebackStatus', 'external_reference', 'chargeback') as $legacyAlias) {
            if (array_key_exists($legacyAlias, $this->parsedRequest)) {
                $this->rejectV2Envelope('legacy_alias_not_allowed');
            }
        }
        if (
            !isset($this->parsedRequest['id'])
            || !is_string($this->parsedRequest['id'])
            || trim($this->parsedRequest['id']) === ''
            || strlen($this->parsedRequest['id']) > 64
            || preg_match('/[\x00-\x1F\x7F]/', $this->parsedRequest['id']) === 1
        ) {
            $this->rejectV2Envelope('transaction_identity');
        }
        if (
            !isset($this->parsedRequest['externalReference'])
            || !is_string($this->parsedRequest['externalReference'])
            || trim($this->parsedRequest['externalReference']) === ''
            || strlen($this->parsedRequest['externalReference']) > 64
            || preg_match('/[\x00-\x1F\x7F]/', $this->parsedRequest['externalReference']) === 1
        ) {
            $this->rejectV2Envelope('external_reference');
        }

        $deliveryId = isset($this->parsedRequest['deliveryId']) ? $this->parsedRequest['deliveryId'] : null;
        $headerDeliveryId = $this->request->getHeader('X-IPN-Delivery-ID');
        if (
            !$this->isValidOpaqueDeliveryId($deliveryId)
            || !$this->isValidOpaqueDeliveryId($headerDeliveryId)
            || !hash_equals($deliveryId, $headerDeliveryId)
        ) {
            $this->rejectV2Envelope('delivery_identity');
        }
        if (
            !isset($this->parsedRequest['eventVersion'])
            || !is_int($this->parsedRequest['eventVersion'])
            || $this->parsedRequest['eventVersion'] <= 0
        ) {
            $this->rejectV2Envelope('event_version');
        }
        if (
            !isset($this->parsedRequest['occurredAt'])
            || !$this->isValidOccurredAt($this->parsedRequest['occurredAt'])
        ) {
            $this->rejectV2Envelope('occurred_at');
        }
    }

    public function validateSource()
    {
        $raw_body = $this->request->getRawBody();
        $this->rawRequestBody = $raw_body;
        $this->parsedRequest = json_decode($raw_body, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($this->parsedRequest)) {
            $this->getPlugin()->logError("IPN: Invalid JSON received.", array(
                'jsonError' => json_last_error_msg(),
                'rawBodyLength' => strlen($raw_body),
            ));
            throw new Am_Exception_Paysystem("Invalid JSON in request body");
        }

        // --- New Webhook Verification Logic ---
        $received_timestamp = $this->request->getHeader('X-Signature-Timestamp');
        $received_signature = $this->request->getHeader('X-Signature-HMAC-SHA256');

        if (!$received_timestamp || !$received_signature) {
            $this->getPlugin()->logError("IPN: Signature headers missing.");
            throw new Am_Exception_Paysystem("Signature headers missing");
        }

        if (!is_numeric($received_timestamp)) {
            $this->getPlugin()->logError("IPN: Invalid signature timestamp.", array('received_timestamp' => $received_timestamp));
            throw new Am_Exception_Paysystem("Invalid signature timestamp");
        }

        // Check if timestamp is recent (e.g., within 5 minutes) to prevent replay attacks.
        if (abs(time() - (int)$received_timestamp) > 300) {
            $this->getPlugin()->logError("IPN: Webhook timestamp is too old.", array('received_timestamp' => $received_timestamp));
            throw new Am_Exception_Paysystem("Webhook timestamp too old");
        }

        // Recreate the signature string and verify using the webhook signing secret.
        $string_to_sign = $received_timestamp . '.' . $raw_body;
        $computed_hash = hash_hmac('sha256', $string_to_sign, $this->getPlugin()->getConfig('webhook_secret'));

        // Securely compare the signatures (timing-safe).
        if (!hash_equals($computed_hash, $received_signature)) {
            $this->getPlugin()->logError("IPN: Invalid signature.");
            http_response_code(400);
            echo "Invalid signature";
            return false;
        }

        $this->validateIpnVersion();

        $hasDisputeStatus = $this->isSupportedDisputeStatus($this->getDisputeStatus());
        if ($this->getGatewayTransactionId() === '' || $this->getExternalReference() === '' || (!isset($this->parsedRequest['status']) && !$hasDisputeStatus)) {
            $this->getPlugin()->logError("IPN: Missing required fields.", $this->getSafeWebhookLogContext(array('reason' => 'missing_required_fields')));
            throw new Am_Exception_Paysystem("Missing required fields");
        }

        return true;
    }

    public function validateTerms()
    {
        return true;
    }

    public function validateStatus()
    {
        if ($this->ipnVersion === 2) {
            if (
                !isset($this->parsedRequest['status'])
                || !is_int($this->parsedRequest['status'])
                || !in_array($this->parsedRequest['status'], array(-2, -1, 0, 1, 2, 3, 4), true)
            ) {
                $this->getPlugin()->logError(
                    'IPN: Invalid v2 status field.',
                    $this->getSafeWebhookLogContext(array('reason' => 'invalid_status_field'))
                );
                return false;
            }
            return true;
        }
        if ($this->isSupportedDisputeStatus($this->getDisputeStatus())) {
            return true;
        }
        if (!isset($this->parsedRequest['status']) || !is_numeric($this->parsedRequest['status'])) {
            $this->getPlugin()->logError("IPN: Invalid status field.", $this->getSafeWebhookLogContext(array('reason' => 'invalid_status_field')));
            return false;
        }
        $status = (int)$this->parsedRequest['status'];
        // Status is now an integer
        return in_array($status, [-2, -1, 0, 1, 2, 3, 4]);
    }

    public function findInvoiceId()
    {
        return $this->getExternalReference();
    }

    public function getUniqId()
    {
        return $this->ipnVersion === 2
            ? $this->getV2ReceiptTransactionId()
            : $this->getGatewayTransactionId();
    }

    public function getReceiptId()
    {
        return $this->getGatewayTransactionId();
    }

    public function processValidated()
    {
        if ($this->ipnVersion === 2) {
            PaymentGatewayAppIpnV2State::process(
                $this->invoice,
                $this->getPlugin()->getDi()->db,
                $this->getGatewayTransactionId(),
                $this->parsedRequest,
                $this->rawRequestBody,
                function () {
                    return $this->isPaymentEffectReady();
                },
                function () {
                    return $this->applyPaymentEffect();
                }
            );
            echo "OK";
            http_response_code(200);
            return;
        }

        $this->processLegacyV1();
        echo "OK";
        http_response_code(200);
    }

    // PG-242: remove this adapter when v1 delivery and manual replay are retired.
    private function processLegacyV1()
    {
        $db = $this->getPlugin()->getDi()->db;
        $lockName = PaymentGatewayAppInvoiceSynchronization::acquire($this->invoice, $db);
        try {
            $this->invoice->refresh();
            if (
                PaymentGatewayAppCheckoutAttempt::matchesSignedEvent($this->invoice, $this->parsedRequest)
                && !PaymentGatewayAppIpnV2State::hasAcceptedTransaction($this->invoice, $this->getGatewayTransactionId(), $this->parsedRequest)
            ) {
                $this->applyPaymentEffect();
            }
        } finally {
            PaymentGatewayAppInvoiceSynchronization::release($db, $lockName);
        }
    }

    private function isPaymentEffectReady()
    {
        $status = isset($this->parsedRequest['status']) && is_numeric($this->parsedRequest['status'])
            ? (int)$this->parsedRequest['status']
            : null;
        if ($status === 2) {
            return $this->hasExistingRefundReceipt(InvoiceRefund::VOID)
                || $this->invoice->status == Invoice::PAID;
        }
        if ($status === 3) {
            return $this->hasExistingRefundReceipt(InvoiceRefund::REFUND)
                || $this->invoice->status == Invoice::PAID;
        }
        return true;
    }

    private function applyPaymentEffect()
    {
        $status = isset($this->parsedRequest['status']) && is_numeric($this->parsedRequest['status'])
            ? (int)$this->parsedRequest['status']
            : null;
        $disputeStatus = $this->ipnVersion === 2 ? '' : $this->getDisputeStatus();
        if ($this->isSupportedDisputeStatus($disputeStatus)) {
            $this->logDisputeUpdate($disputeStatus);
            if ($disputeStatus !== 'won') {
                $this->addChargebackIdempotently();
            }
            return;
        }

        switch ($status) {
            case 0: // pending
            case -1: // initiated
                // do nothing for pending/initiated
                return true;
            case 1: // successful
                if (
                    $this->invoice->status != Invoice::PAID
                    && ($this->ipnVersion !== 2 || !$this->hasExistingPaymentReceipt())
                ) {
                    $this->invoice->addPayment($this);
                }
                return true;
            case 2: // failed
                if ($this->ipnVersion === 2 && $this->hasExistingRefundReceipt(InvoiceRefund::VOID)) {
                    return true;
                }
                if ($this->invoice->status == Invoice::PAID) {
                    $this->invoice->addVoid($this, $this->getReceiptId());
                    return true;
                }
                return $this->ipnVersion !== 2;
            case 3: // refunded
                if ($this->ipnVersion === 2 && $this->hasExistingRefundReceipt(InvoiceRefund::REFUND)) {
                    return true;
                }
                if ($this->invoice->status == Invoice::PAID) {
                    $this->invoice->addRefund($this, $this->getReceiptId());
                    return true;
                }
                return $this->ipnVersion !== 2;
            case 4: // chargeback
                if ($disputeStatus === 'won') {
                    return true;
                }
                $this->addChargebackIdempotently();
                return true;
            case -2: // cancelled
                if ($this->invoice->status != Invoice::CANCELLED && $this->invoice->status != Invoice::PAID) {
                    $this->invoice->setCancelled(true);
                }
                return true;
            default:
                // Do nothing for other statuses
                return true;
        }
    }
}
