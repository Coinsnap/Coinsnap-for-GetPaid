<?php
// Runs inside WordPress with GetPaid and this plugin active: wp eval-file tests/api-reason-test.php
// When the payment server refuses the webhook or the invoice, its reason must reach the log and the settings
// page (escaped, short), while the buyer keeps seeing the generic message. The settings notice says
// "connected" only when a webhook is connected.
if (!defined('ABSPATH')) { exit; }

$failures = 0;
$check = function (bool $ok, string $label) use (&$failures) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) { $failures++; }
};

$gateway = new CoinsnapGP_Gateway();
$webhookReply = [400, ['message' => 'Webhook URL must be a valid HTTPS URL.']];
$invoiceReply = [403, ['message' => 'Merchant account cannot accept new payments at the moment.']];
$sent = [];
$fake = function ($pre, $args, $url) use (&$webhookReply, &$invoiceReply, &$sent, $gateway) {
    $method = $args['method'] ?? 'GET';
    $sent[] = $args;
    $reply = function ($body, $code = 200) use ($args, $url) {
        $response = ['headers' => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary(['content-type' => 'application/json']),
            'body' => wp_json_encode($body), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
        do_action('http_api_debug', $response, 'response', 'Requests', $args, $url); // WordPress does this after every real request
        return $response;
    };
    if (strpos($url, 'coingecko') !== false) {
        return $reply(['rates' => ['btc' => ['value' => 1], 'eur' => ['value' => 90000]]]);
    }
    if (preg_match('~/webhooks$~', $url) && $method === 'GET') {
        return $reply(['message' => 'No webhooks found.'], 400);
    }
    if (preg_match('~/webhooks$~', $url) && $method === 'POST') {
        return $reply($webhookReply[1], $webhookReply[0]);
    }
    if (preg_match('~/invoices$~', $url) && $method === 'POST') {
        return $reply($invoiceReply[1], $invoiceReply[0]);
    }
    return $reply(['storeId' => 'STORE1', 'name' => 'Store']);
};
add_filter('pre_http_request', $fake, 10, 3);
$refused = function () { throw new \RuntimeException('back'); };
add_action('getpaid_checkout_invoice_exception', $refused, 1);

$logFile = tempnam(sys_get_temp_dir(), 'cs-log');
$oldLog = ini_get('error_log');
ini_set('log_errors', '1');
ini_set('error_log', $logFile);
$log = function () use ($logFile) { return (string) file_get_contents($logFile); };

$settingsBefore = get_option('wpinv_settings');
$webhookBefore = get_option('wpinv_settings_coinsnap_webhook');
$settings = array_merge((array) $settingsBefore, ['coinsnap_provider' => 'coinsnap', 'coinsnap_api_key' => 'SECRET-API-KEY', 'coinsnap_store_id' => 'STORE1']);
update_option('wpinv_settings', $settings);
$GLOBALS['wpinv_options'] = $settings;
delete_option('wpinv_settings_coinsnap_webhook');
delete_option('coinsnapgp_webhook_error');

try {
    // 1. Webhook refused: the reason is logged and kept for the settings page.
    $ok = $gateway->registerWebhook($gateway->getApiUrl(), $gateway->getApiKey(), $gateway->getStoreId());
    $check($ok === false, 'refused webhook: registerWebhook fails');
    $check(strpos($log(), '(status 400): Webhook URL must be a valid HTTPS URL.') !== false, 'refused webhook: status and reason are logged');
    $check(CoinsnapGP_Gateway::lastApiErrorText() === '(status 400): Webhook URL must be a valid HTTPS URL.', 'refused webhook: the reason is available for the connection status');
    $notice = $gateway->connectionNotice(true);
    $check($notice[0] === 'error' && strpos($notice[1], 'no webhook is connected') !== false, 'settings notice: not "connected" while no webhook is connected');
    $check(strpos($notice[1], 'Webhook URL must be a valid HTTPS URL.') !== false, 'settings notice: says why the webhook is missing');
    $check($gateway->connectionNotice(false)[0] === 'error', 'settings notice: error when the store cannot be read');

    // 2. Another refusal: the store's webhook limit. Markup is removed, long text is cut.
    $webhookReply = [403, ['message' => 'This store has reached its webhook limit. Please contact support to raise it.']];
    $gateway->registerWebhook($gateway->getApiUrl(), $gateway->getApiKey(), $gateway->getStoreId());
    $check(strpos($gateway->connectionNotice(true)[1], '(status 403): This store has reached its webhook limit.') !== false, 'webhook limit: the settings notice names it');
    $webhookReply = [400, ['message' => '<script>alert(1)</script>' . str_repeat('x', 400)]];
    $gateway->registerWebhook($gateway->getApiUrl(), $gateway->getApiKey(), $gateway->getStoreId());
    $text = CoinsnapGP_Gateway::lastApiErrorText();
    $check(strpos($text, '<') === false && strlen($text) <= 220, 'reason: plain text, at most about 200 characters');

    // 3. Webhook accepted: the notice says connected and the old reason is gone.
    $webhookReply = [200, ['id' => '7', 'secret' => 'WEBHOOK-SECRET', 'url' => $gateway->get_webhook_url(), 'events' => ['New']]];
    $ok = $gateway->registerWebhook($gateway->getApiUrl(), $gateway->getApiKey(), $gateway->getStoreId());
    $notice = $gateway->connectionNotice(true);
    $check($ok === true && $notice[0] === 'success' && get_option('coinsnapgp_webhook_error') === false, 'accepted webhook: the notice says connected, no old reason kept');

    // 4. Invoice refused: reason in the log, the buyer is sent back with the generic message only.
    $item = new WPInv_Item();
    $item->set_name('Consulting hour');
    $item->set_price(10);
    $item->set_status('publish');
    $item->save();
    $invoice = new WPInv_Invoice();
    $invoice->set_email('ana@example.com');
    $invoice->set_currency('EUR');
    $formItem = new GetPaid_Form_Item($item->get_id());
    $formItem->set_price(10);
    $formItem->set_quantity(1);
    $invoice->add_item($formItem);
    $invoice->recalculate_total();
    $invoice->save();
    wpinv_clear_errors();
    try {
        $gateway->process_payment(wpinv_get_invoice($invoice->get_id()), [], null);
        $result = 'none';
    } catch (\RuntimeException $e) {
        $result = $e->getMessage();
    }
    $errors = wp_json_encode(wpinv_get_errors());
    $check($result === 'back', 'refused invoice: the buyer is sent back to checkout');
    $check(strpos($log(), 'the invoice could not be created (status 403): Merchant account cannot accept new payments at the moment.') !== false, 'refused invoice: status and reason are logged');
    $check(strpos($errors, 'The payment could not be started. Please try again later.') !== false && strpos($errors, 'Merchant account') === false, 'refused invoice: the buyer sees only the generic message');

    // 5. Nothing secret in the log.
    $ours = implode("\n", preg_grep('/Coinsnap/', explode("\n", $log()))); // the plugin's lines; PHP's mail log also writes here
    $check($ours !== '' && strpos($ours, 'SECRET-API-KEY') === false && strpos($ours, 'WEBHOOK-SECRET') === false && strpos($ours, 'ana@example.com') === false, 'log: no API key, webhook secret or buyer data');
} finally {
    remove_filter('pre_http_request', $fake, 10);
    remove_action('getpaid_checkout_invoice_exception', $refused, 1);
    ini_set('error_log', (string) $oldLog);
    @unlink($logFile);
    update_option('wpinv_settings', $settingsBefore);
    $GLOBALS['wpinv_options'] = $settingsBefore;
    delete_option('coinsnapgp_webhook_error');
    if ($webhookBefore === false) { delete_option('wpinv_settings_coinsnap_webhook'); } else { update_option('wpinv_settings_coinsnap_webhook', $webhookBefore, false); }
    if (isset($invoice)) { wp_delete_post($invoice->get_id(), true); }
    if (isset($item)) { wp_delete_post($item->get_id(), true); }
}

echo $failures === 0 ? "ALL PASSED\n" : "FAILURES: {$failures}\n";
if ($failures > 0) { exit(1); }
