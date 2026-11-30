<?php
// Runs inside WordPress with GetPaid and this plugin active: wp eval-file tests/admin-scripts-test.php
// The connection check script runs the check, registers the webhook when it is missing and prints its result
// under the page's tabs. It must load on GetPaid's settings page only, not on every wp-admin page
// (it showed "GetPaid: ..." status messages on other plugins' settings pages).
if (!defined('ABSPATH')) { exit; }

$failures = 0;
$check = function (bool $ok, string $label) use (&$failures) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) { $failures++; }
};

$gateway = new CoinsnapGP_Gateway();
$loaded = function (string $hook) use ($gateway) {
    foreach (['coinsnapgp-connection-check', 'coinsnapgp-admin-fields'] as $handle) { wp_dequeue_script($handle); wp_deregister_script($handle); }
    $gateway->enqueueAdminScripts($hook);
    return wp_script_is('coinsnapgp-connection-check', 'enqueued');
};

$check($loaded('index.php') === false, 'dashboard: the connection check script is not loaded');
$check($loaded('give_forms_page_give-settings') === false, 'another plugin\'s settings page: not loaded');
$check($loaded('options-general.php') === false, 'WordPress settings: not loaded');
$check($loaded('getpaid_page_wpinv-settings') === true, 'GetPaid settings page: loaded');

echo $failures === 0 ? "ALL PASSED\n" : "FAILURES: {$failures}\n";
if ($failures > 0) { exit(1); }
