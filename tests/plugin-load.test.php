<?php

declare(strict_types=1);

class Am_Paysystem_Abstract
{
    public const STATUS_PRODUCTION = 1;
    public const REPORTS_NOT_RECURRING = 0;
}

class Am_Paysystem_Transaction_Incoming_Thanks
{
}

class Am_Paysystem_Transaction_Incoming
{
}

require dirname(__DIR__) . '/payment-gateway-app.php';

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, $message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

function assertTrueValue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

assertTrueValue(class_exists('Am_Paysystem_PaymentGatewayApp'), 'The aMember plugin class must load.');
assertTrueValue(class_exists('PaymentGatewayAppApiErrorContext'), 'The pure API error context helper must load.');

$plugin = new ReflectionClass('Am_Paysystem_PaymentGatewayApp');
foreach (array('formatCustomerApiError', 'logGatewayApiError') as $method) {
    assertSameValue(1, count(array_filter(
        $plugin->getMethods(ReflectionMethod::IS_PRIVATE),
        static fn (ReflectionMethod $candidate): bool => $candidate->getName() === $method
    )), $method . ' must be declared exactly once.');
}

$providers = array();
for ($index = 0; $index < 25; $index++) {
    $providers[] = 'provider-' . $index;
}

$context = PaymentGatewayAppApiErrorContext::parse(array(
    'error' => array(
        'code' => 'CHECKOUT_RESTRICTED_BY_CUSTOMER_HOLD',
        'requestID' => "request-123\r\nInjected",
        'customerRiskHold' => array(
            'id' => 'hold-123',
            'action' => 'allow_provider_types',
            'reason' => "risk-review\nsecret@example.test",
        ),
        'allowedProviderTypes' => array_merge(array('wire', 'wise', 'wire'), $providers),
        'allowedProviderIds' => array('provider:one', str_repeat('x', 65), array('invalid')),
        'authorization' => 'Bearer must-not-log',
        'billingAddress' => array('email' => 'secret@example.test'),
        'message' => 'Raw backend message must not reach the customer or logs.',
    ),
), 409);

assertSameValue('CHECKOUT_RESTRICTED_BY_CUSTOMER_HOLD', $context['code'], 'The nested typed code must be parsed.');
assertSameValue('', $context['requestId'], 'Identifiers containing control characters must be rejected.');
assertSameValue('hold-123', $context['customerRiskHoldId'], 'Nested hold IDs must be parsed.');
assertSameValue('allow_provider_types', $context['customerRiskAction'], 'Known hold actions must be parsed.');
assertSameValue(20, count($context['allowedProviderTypes']), 'Provider lists must be deduplicated and capped at 20 values.');
assertSameValue(array('provider:one'), $context['allowedProviderIds'], 'Oversized and non-scalar provider IDs must be discarded.');

$logContext = PaymentGatewayAppApiErrorContext::logContext($context);
assertTrueValue(!array_key_exists('message', $logContext), 'Raw backend messages must never be logged.');
assertTrueValue(!array_key_exists('authorization', $logContext), 'Credentials must never be logged.');
assertTrueValue(!array_key_exists('billingAddress', $logContext), 'Billing data must never be logged.');

$customerMessage = PaymentGatewayAppApiErrorContext::customerMessage(
    $context,
    'Payment session creation failed due to an unexpected gateway response.'
);
assertTrueValue(str_contains($customerMessage, 'Only bank transfer payment methods are available'), 'Restricted holds need static customer guidance.');
assertTrueValue(!str_contains($customerMessage, 'Raw backend message'), 'Backend messages must not reach customers.');

$blocked = PaymentGatewayAppApiErrorContext::parse(array(
    'code' => 'CHECKOUT_BLOCKED_BY_CUSTOMER_HOLD',
    'requestId' => 'request_456',
), 409);
assertSameValue(
    'Payment cannot be started because this customer account is under merchant review. Please contact support. Request ID: request_456',
    PaymentGatewayAppApiErrorContext::customerMessage($blocked, 'fallback'),
    'Blocked holds need a static message with a sanitized request ID.'
);

$aliases = PaymentGatewayAppApiErrorContext::parse(array(
    'id' => 'unrelated-id',
    'holdId' => 'unrelated-hold',
    'action' => 'manual_review',
    'reason' => 'lost_dispute',
    'chargeback' => array('gatewayTransactionId' => 'unrelated-transaction'),
), '409');
assertSameValue(409, $aliases['httpStatus'], 'The aMember HTTP status field must retain its camelCase name.');
foreach (array('transactionId', 'customerRiskHoldId', 'customerRiskAction', 'customerRiskReason') as $field) {
    assertSameValue('', $aliases[$field], 'Unrelated aliases must not widen the aMember context for ' . $field);
}
assertTrueValue(!array_key_exists('http_status', $aliases), 'WooCommerce field names must not reach aMember metadata.');

$precedence = PaymentGatewayAppApiErrorContext::parse(array(
    'requestId' => null,
    'error' => array('requestId' => 'nested-request', 'amount' => '12.50'),
    'customerRiskReason' => 'manual-review',
));
assertSameValue('', $precedence['requestId'], 'An explicit null must keep its existing precedence over a nested alias.');
assertSameValue(12.5, $precedence['amount'], 'Numeric error metadata must retain its existing numeric representation.');
assertSameValue('', $precedence['customerRiskReason'], 'Only the established aMember reason values are retained.');
assertSameValue('accepted_dispute', PaymentGatewayAppApiErrorContext::parse(array('customerRiskReason' => 'accepted_dispute'))['customerRiskReason'], 'The accepted dispute reason must remain supported.');

$boundedJson = str_pad('{"requestId":"at-limit"}', PaymentGatewayAppApiErrorContext::MAX_JSON_LENGTH, ' ');
assertSameValue('at-limit', PaymentGatewayAppApiErrorContext::parse($boundedJson)['requestId'], 'A valid response exactly at the byte limit must remain readable.');
assertSameValue('', PaymentGatewayAppApiErrorContext::parse($boundedJson . ' ')['requestId'], 'One byte beyond the limit must discard the response.');
$metadata = PaymentGatewayAppApiErrorContext::logContext(array('requestId' => ''), array(
    'requestId' => 'extra-request',
    'code' => 'KNOWN_CODE',
    'source' => 'unrelated',
    'response_code' => 409,
));
assertSameValue(array('code' => 'KNOWN_CODE'), $metadata, 'aMember log precedence and metadata names must survive the shared implementation.');

$standaloneFile = tempnam(sys_get_temp_dir(), 'amember-single-file-');
try {
    assertTrueValue(copy(dirname(__DIR__) . '/payment-gateway-app.php', $standaloneFile), 'The installable plugin must be copied on its own.');
    $probe = <<<'PHP'
class Am_Paysystem_Abstract { const STATUS_PRODUCTION = 1; const REPORTS_NOT_RECURRING = 0; }
class Am_Paysystem_Transaction_Incoming_Thanks {}
class Am_Paysystem_Transaction_Incoming {}
require $argv[1];
$items = array();
PaymentGatewayAppCheckoutAmounts::appendLine($items, 'Free product', 2, 0, 'goods', true);
PaymentGatewayAppCheckoutAmounts::appendLine($items, 'Membership', 1, 1250, 'digital_service');
PaymentGatewayAppCheckoutAmounts::validateTotal($items, 1250);
if (count($items) !== 2 || PaymentGatewayAppCheckoutAmounts::minorUnits('12.50', 'EUR') !== 1250) { exit(1); }
if (PaymentGatewayAppApiErrorContext::parse(array('requestId' => 'standalone'))['requestId'] !== 'standalone') { exit(2); }
PHP;
    $process = proc_open(array(PHP_BINARY, '-r', $probe, $standaloneFile), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    assertTrueValue(is_resource($process), 'The standalone plugin probe must start.');
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    assertSameValue(0, proc_close($process), 'The plugin must work when installed as one PHP file. ' . $stderr);
    assertSameValue('', $stdout, 'Loading the standalone plugin must not emit a response.');
} finally {
    unlink($standaloneFile);
}

echo "aMember plugin load and API error contract: PASS\n";
