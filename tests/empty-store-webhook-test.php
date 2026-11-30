<?php
// Runs inside WordPress with GetPaid and this plugin active: wp eval-file tests/empty-store-webhook-test.php
// Coinsnap answers the webhook list of a store without webhooks with 400 {"message":"No webhooks found."},
// not with 200 []. That reply means "no webhook", so the webhook must be registered. Other errors stay errors.
if (!defined('ABSPATH')) { exit; }

$failures = 0;
$check = function (bool $ok, string $label) use (&$failures) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) { $failures++; }
};

$gateway = new CoinsnapGP_Gateway();
$calls = [];
$listStatus = 400;
$fake = function ($pre, $args, $url) use (&$calls, &$listStatus, $gateway) {
    $method = $args['method'] ?? 'GET';
    $calls[] = $method . ' ' . $url;
    $reply = function ($body, $code = 200) {
        return ['headers' => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary(['content-type' => 'application/json']),
            'body' => wp_json_encode($body), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
    };
    if (preg_match('~/webhooks$~', $url) && $method === 'GET') {
        return $listStatus === 400 ? $reply(['message' => 'No webhooks found.'], 400) : $reply(['message' => 'error'], $listStatus);
    }
    if (preg_match('~/webhooks$~', $url) && $method === 'POST') {
        return $reply(['id' => '7', 'secret' => 'NEWSECRET', 'url' => $gateway->get_webhook_url(), 'events' => ['New']]);
    }
    return $reply(['storeId' => 'fake-store', 'name' => 'Store']);
};
add_filter('pre_http_request', $fake, 10, 3);

$settingsBefore = get_option('wpinv_settings');
$webhookBefore = get_option('wpinv_settings_coinsnap_webhook');
wpinv_update_option('coinsnap_provider', 'coinsnap');
wpinv_update_option('coinsnap_store_id', 'fake-store');
wpinv_update_option('coinsnap_api_key', 'fake-key');
delete_option('wpinv_settings_coinsnap_webhook');

$posted = function () use (&$calls) {
    return count(array_filter($calls, function ($c) { return strpos($c, 'POST ') === 0 && substr($c, -9) === '/webhooks'; }));
};
// What the admin connection check does: look for the webhook, register it when it is missing.
$connect = function () use ($gateway) {
    try {
        if ($gateway->webhookExists($gateway->getApiUrl(), $gateway->getApiKey(), $gateway->getStoreId())) {
            return 'exists';
        }
        return $gateway->registerWebhook($gateway->getApiUrl(), $gateway->getApiKey(), $gateway->getStoreId()) ? 'registered' : 'register failed';
    } catch (\Throwable $e) {
        return 'error ' . $e->getCode();
    }
};

// 1. A store without webhooks (400 "No webhooks found."): the webhook is registered.
$result = $connect();
$check($result === 'registered', 'empty store: the webhook is registered (got: ' . $result . ')');
$check($posted() === 1, 'empty store: one webhook is created');
$check($gateway->webhookConnected(), 'empty store: checkout sees a connected webhook afterwards');

// 2. Real API errors on the list are still errors: nothing is created.
foreach ([401, 429, 500] as $status) {
    delete_option('wpinv_settings_coinsnap_webhook');
    $calls = [];
    $listStatus = $status;
    $result = $connect();
    $check($result === 'error ' . $status, $status . ' on the list stays an error (got: ' . $result . ')');
    $check($posted() === 0, $status . ' on the list: no webhook is created');
}

remove_filter('pre_http_request', $fake, 10);
update_option('wpinv_settings', $settingsBefore);
if ($webhookBefore === false) { delete_option('wpinv_settings_coinsnap_webhook'); } else { update_option('wpinv_settings_coinsnap_webhook', $webhookBefore, false); }

echo $failures === 0 ? "ALL PASSED\n" : "FAILURES: {$failures}\n";
if ($failures > 0) { exit(1); }
