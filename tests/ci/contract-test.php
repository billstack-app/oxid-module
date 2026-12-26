<?php

/**
 * CI only: contract test of billstack/oxid-module against a running OXID shop.
 *
 * Calls every action over HTTP, stores each response body unmodified below
 * BS_FIXTURES_DIR, checks the contract, and writes the measured answers to BS_FINDINGS_FILE.
 * Exit code 1 when a contract check fails. Cent differences between lines and header are
 * reported in the findings (and as warnings), they do not fail the run: they describe OXID.
 *
 * Environment: BS_BASE_URL, BS_API_KEY, BS_STATE_DIR, BS_FIXTURES_DIR, BS_FINDINGS_FILE,
 * BS_MAIL_DIR, BS_OXID_VERSION, BS_MODULE_DIR, BS_SHOP_DIR, BS_MEDIA_DIR, BS_MEDIA_LOG, DB_HOST,
 * DB_PORT, DB_NAME, DB_USER, DB_PASS.
 *
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

error_reporting(E_ALL);

require __DIR__ . '/lib/picture-checks.php';

$bs = [
    'base_url' => rtrim(bs_env('BS_BASE_URL'), '/'),
    'key' => trim(bs_env('BS_API_KEY')),
    'state_dir' => rtrim(bs_env('BS_STATE_DIR'), '/'),
    'fixtures_dir' => rtrim(bs_env('BS_FIXTURES_DIR'), '/'),
    'findings_file' => bs_env('BS_FINDINGS_FILE'),
    'mail_dir' => rtrim(bs_env('BS_MAIL_DIR'), '/'),
    'oxid_version' => bs_env('BS_OXID_VERSION'),
    'module_dir' => rtrim(bs_env('BS_MODULE_DIR'), '/'),
    'shop_dir' => rtrim(bs_env('BS_SHOP_DIR'), '/'),
    'media_dir' => rtrim(bs_env('BS_MEDIA_DIR'), '/'),
    'media_log' => bs_env('BS_MEDIA_LOG'),
];

$GLOBALS['bs_failures'] = [];
$GLOBALS['bs_warnings'] = [];
$GLOBALS['bs_passed'] = 0;
$GLOBALS['bs_findings'] = [];

$pdo = new PDO(
    'mysql:host=' . bs_env('DB_HOST') . ';port=' . bs_env('DB_PORT') . ';dbname=' . bs_env('DB_NAME') . ';charset=utf8',
    bs_env('DB_USER'),
    bs_env('DB_PASS'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$setup = bs_state($bs, 'setup');
$scenarios = [];
foreach (glob($bs['state_dir'] . '/scenario-*.json') as $file) {
    $data = json_decode(file_get_contents($file), true);
    $scenarios[$data['scenario']] = $data;
}
ksort($scenarios);
$expectedScenarios = [
    'delivery_address', 'discount', 'gift_wrapping', 'line_cancelled', 'line_cancelled_model_only', 'net_mode',
    'order_cancelled', 'payment_aborted', 'personalization', 'personalization_corrupt', 'plain_gross', 'prepayment_unpaid', 'shipping_payment_cost',
    'three_vat_rates', 'variant', 'voucher',
];
$missingScenarios = array_values(array_diff($expectedScenarios, array_keys($scenarios)));
bs_check($missingScenarios === [], 'all ' . count($expectedScenarios) . ' scenarios were seeded' . ($missingScenarios ? ' (missing: ' . implode(', ', $missingScenarios) . ')' : ''));

// ---------------------------------------------------------------- key from onActivate
bs_check((bool) preg_match('/^[0-9a-f]{40}$/', $bs['key']), 'onActivate generated a 40-character hex key');

// ---------------------------------------------------------------- authentication
$authCases = [
    ['GET', 'ping', [], null],
    ['GET', 'orders', [], null],
    ['GET', 'order', ['id' => 'x'], null],
    ['POST', 'ship', [], ['order_id' => 'x']],
    ['POST', 'stock', [], ['items' => []]],
    ['GET', 'products', [], null],
    ['GET', 'product', ['id' => 'x'], null],
    ['POST', 'product_update', [], ['id' => 'x']],
    ['GET', 'categories', [], null],
    ['GET', 'product_pictures', ['id' => 'x'], null],
    ['POST', 'picture_upload', [], ['url' => 'https://media.billstack.app/x.jpg', 'name' => 'x.jpg']],
    ['POST', 'product_pictures_update', [], ['id' => 'x', 'expected' => [], 'files' => ['x.jpg']]],
    ['GET', 'does_not_exist', [], null],
];
foreach ($authCases as $case) {
    list($method, $action, $query, $body) = $case;
    foreach (['wrong' => str_repeat('0', 40), 'missing' => null] as $label => $key) {
        $response = bs_request($bs, $method, $action, $query, $body, $key);
        bs_check($response['status'] === 401, "$action with $label key answers 401 (got {$response['status']})");
        bs_check($response['body'] === '{"error":"unauthorized"}', "$action with $label key has the exact 401 body");
        bs_check(bs_is_json_response($response), "$action with $label key is JSON with charset utf-8");
        if ($action === 'ping') {
            bs_fixture($bs, "auth/$label-key.json", $response);
        }
    }
}

// ---------------------------------------------------------------- routing errors
$response = bs_request($bs, 'GET', 'does_not_exist');
bs_expect_error($response, 404, 'unknown_action', 'unknown action');
bs_fixture($bs, 'errors/unknown-action.json', $response);
$response = bs_request($bs, 'GET', 'ship');
bs_expect_error($response, 405, 'method_not_allowed', 'GET on ship');
bs_fixture($bs, 'errors/method-not-allowed.json', $response);
$response = bs_request($bs, 'POST', 'ship', [], null, false, 'not json');
bs_expect_error($response, 422, 'invalid_json', 'ship with a non-JSON body');
bs_fixture($bs, 'errors/invalid-json.json', $response);

// ---------------------------------------------------------------- ping
$response = bs_request($bs, 'GET', 'ping');
bs_fixture($bs, 'ping/ok.json', $response);
$ping = $response['json'];
bs_check($response['status'] === 200, 'ping answers 200');
bs_check(is_array($ping) && $ping['contract'] === 1, 'ping reports contract 1');
$aModule = [];
include $bs['module_dir'] . '/metadata.php';
bs_check(is_array($ping) && $ping['module_version'] === $aModule['version'], 'ping module_version matches metadata.php');
$expectedShop = $bs['oxid_version'];
bs_check(
    is_array($ping) && (strpos($expectedShop, '.') !== false && substr_count($expectedShop, '.') === 2
        ? $ping['shop_version'] === $expectedShop
        : strpos((string) $ping['shop_version'], $expectedShop . '.') === 0),
    'ping shop_version fits ' . $expectedShop . ' (got ' . (is_array($ping) ? $ping['shop_version'] : '?') . ')'
);
bs_check(is_array($ping) && $ping['edition'] === 'CE', 'ping edition is CE');
bs_check(is_array($ping) && is_bool($ping['enter_net_price']) && is_bool($ping['show_net_price']), 'ping price mode flags are booleans');

// ---------------------------------------------------------------- orders: every scenario
$moneyRows = [];
foreach ($scenarios as $name => $scenario) {
    $response = bs_request($bs, 'GET', 'order', ['id' => $scenario['order_id']]);
    bs_fixture($bs, "order/$name.json", $response);
    bs_check($response['status'] === 200, "order $name answers 200");
    if (!is_array($response['json']) || !isset($response['json']['order'])) {
        continue;
    }
    $order = $response['json']['order'];
    bs_check_money_format($order, "order $name");
    bs_check($order['id'] === $scenario['order_id'], "order $name returns its id");
    bs_check($order['billing_address']['country_iso2'] === 'DE', "order $name billing country is ISO alpha-2");
    bs_check($order['billing_address']['email'] === 'buyer@example.invalid', "order $name exposes the buyer e-mail");
    $moneyRows[$name] = bs_money_identity($order);
}

// The header rule OXID follows, and which lines OXTOTALBRUTSUM counts. Expected line sets come
// from the cancel paths in oxideshop_ce (Admin\OrderArticle::storno recalculates the header,
// OrderArticle::cancelOrderArticle and Order::cancelOrder do not).
$expectedBasis = ['line_cancelled' => 'non_cancelled', 'line_cancelled_model_only' => 'all', 'order_cancelled' => 'all'];
foreach ($moneyRows as $name => $row) {
    bs_check($row['header_delta'] === 0, "order $name: order_sum = brut_sum + delivery + payment + wrapping + gift card - voucher - discount (delta {$row['header_delta']} cent)");
    $expected = isset($expectedBasis[$name]) ? $expectedBasis[$name] : 'lines';
    bs_check($row['basis'] === $expected, "order $name: brut_sum is the line_gross sum over the $expected lines (got {$row['basis']})");
}

$response = bs_request($bs, 'GET', 'order', ['id' => 'bsdoesnotexist']);
bs_expect_error($response, 404, 'order_not_found', 'unknown order');
bs_fixture($bs, 'order/not-found.json', $response);
$response = bs_request($bs, 'GET', 'order');
bs_expect_error($response, 422, 'invalid_id', 'order without id');

foreach (['personalization', 'personalization_corrupt'] as $name) {
    if (!isset($scenarios[$name])) {
        continue;
    }
    $order = bs_get_order($bs, $scenarios[$name]['order_id']);
    // Lines come ordered by their random OXID.
    $expected = array_map('bs_json', $scenarios[$name]['measurements']['expected']);
    $actual = $order === null ? [] : array_map('bs_json', array_column($order['lines'], 'personalization'));
    sort($expected);
    sort($actual);
    bs_check($actual === $expected, "order $name: personalization per line as entered (" . implode(' ', $actual) . ')');
}
if (isset($scenarios['delivery_address'])) {
    $order = bs_get_order($bs, $scenarios['delivery_address']['order_id']);
    bs_check($order !== null && $order['has_delivery_address'] === true && $order['delivery_address']['city'] === 'Beispielort', 'separate delivery address is exposed');
}
if (isset($scenarios['plain_gross'])) {
    $order = bs_get_order($bs, $scenarios['plain_gross']['order_id']);
    bs_check($order !== null && $order['has_delivery_address'] === false && $order['delivery_address']['street'] === '', 'order without delivery address exposes an empty delivery block');
    bs_check($order !== null && $order['paid_at'] !== null, 'paid order has paid_at');
}
if (isset($scenarios['prepayment_unpaid'])) {
    $order = bs_get_order($bs, $scenarios['prepayment_unpaid']['order_id']);
    bs_check($order !== null && $order['paid_at'] === null && $order['payment']['type'] === 'oxidpayadvance', 'unpaid prepayment order has paid_at null');
}

// ---------------------------------------------------------------- orders: paging
$seededIds = [];
foreach ($scenarios as $scenario) {
    $seededIds[$scenario['order_id']] = 0;
}
$cursor = null;
$page = 0;
$allIds = [];
do {
    $page++;
    $query = ['limit' => '2'];
    if ($cursor !== null) {
        $query['cursor'] = $cursor;
    }
    $response = bs_request($bs, 'GET', 'orders', $query);
    bs_fixture($bs, sprintf('orders/limit-2-page-%03d.json', $page), $response);
    if ($response['status'] !== 200 || !is_array($response['json'])) {
        bs_check(false, "orders page $page answers 200");
        break;
    }
    $json = $response['json'];
    bs_check(count($json['orders']) <= 2, "orders page $page respects limit 2");
    foreach ($json['orders'] as $order) {
        $allIds[] = $order['id'];
        if (isset($seededIds[$order['id']])) {
            $seededIds[$order['id']]++;
        }
    }
    $cursor = $json['next_cursor'];
} while ($json['has_more'] && $page < 200);
bs_check(count($allIds) === count(array_unique($allIds)), 'paging with limit=2 returns no order twice');
$missing = [];
foreach ($seededIds as $id => $count) {
    if ($count !== 1) {
        $missing[] = "$id seen $count times";
    }
}
bs_check($missing === [], 'paging with limit=2 returns every seeded order exactly once' . ($missing ? ' (' . implode('; ', $missing) . ')' : ''));
if ($cursor !== null) {
    $response = bs_request($bs, 'GET', 'orders', ['cursor' => $cursor, 'limit' => '2']);
    bs_fixture($bs, 'orders/after-last-page.json', $response);
    bs_check($response['status'] === 200 && $response['json']['orders'] === [] && $response['json']['next_cursor'] === $cursor && $response['json']['has_more'] === false, 'a cursor after the last order returns an empty page and the same cursor');
}
$response = bs_request($bs, 'GET', 'orders');
bs_fixture($bs, 'orders/default-limit.json', $response);
bs_check($response['status'] === 200 && count($response['json']['orders']) === count($allIds), 'orders with the default limit returns all seeded orders on one page');
$response = bs_request($bs, 'GET', 'orders', ['cursor' => 'not-a-cursor']);
bs_expect_error($response, 422, 'invalid_cursor', 'orders with a broken cursor');
bs_fixture($bs, 'orders/invalid-cursor.json', $response);
$response = bs_request($bs, 'GET', 'orders', ['limit' => '101']);
bs_expect_error($response, 422, 'invalid_limit', 'orders with limit 101');
$response = bs_request($bs, 'GET', 'orders', ['limit' => '0']);
bs_expect_error($response, 422, 'invalid_limit', 'orders with limit 0');
$response = bs_request($bs, 'GET', 'orders', ['since' => (string) (time() + 3600)]);
bs_check($response['status'] === 200 && $response['json']['orders'] === [], 'orders since a future time is empty');

// ---------------------------------------------------------------- orders: empty OXTIMESTAMP
// Some shops reset oxorder.OXTIMESTAMP after the checkout; the stored dates count then. Works on
// the seeded rows and puts them back, so the fixtures above and below stay the same.
$emptyIds = [];
foreach (['discount', 'net_mode', 'plain_gross', 'voucher'] as $name) {
    if (isset($scenarios[$name])) {
        $emptyIds[] = $scenarios[$name]['order_id'];
    }
}
if (count($emptyIds) === 4) {
    $sqlMode = bs_db_value($pdo, 'SELECT @@SESSION.sql_mode', []);
    $pdo->exec("SET SESSION sql_mode = ''");
    $rowsBefore = bs_order_rows($pdo, $emptyIds);

    // Whole days back, older than the other seeded orders, on a day with today's UTC offset: the
    // module corrects the difference between PHP's and MySQL's zone with the offset of the moment.
    $ordered = time() - 7200;
    do {
        $ordered -= 86400;
    } while (date('Z', $ordered) !== date('Z') || date('Z', $ordered + 7200) !== date('Z'));
    $later = $ordered + 600;
    $latest = $ordered + 1200;
    $future = time() + 2 * 86400;
    $since = (string) ($ordered - 1);
    $id = $emptyIds[0];

    bs_set_order_times($pdo, $id, null, $ordered, null, null);
    $response = bs_request($bs, 'GET', 'orders', ['since' => $since]);
    $listed = bs_listed_orders($response, $id);
    bs_check($response['status'] === 200 && count($listed) === 1, 'an order with an empty OXTIMESTAMP is listed exactly once (got ' . count($listed) . ')');
    bs_check(count($listed) === 1 && $listed[0]['updated_at'] === bs_utc($ordered) && $listed[0]['order_date'] === bs_utc($ordered), 'without OXTIMESTAMP updated_at is the order date');
    bs_check(count($listed) === 1 && bs_get_order($bs, $id) === $listed[0], 'order and orders agree on an order with an empty OXTIMESTAMP');
    $response = bs_request($bs, 'GET', 'orders', ['since' => $since, 'limit' => '1']);
    bs_fixture($bs, 'orders/empty-timestamp.json', $response);
    bs_check(count(bs_listed_orders($response, $id)) === 1, 'the order with an empty OXTIMESTAMP sorts by its order date');
    $afterOrdered = (string) $response['json']['next_cursor'];
    $response = bs_request($bs, 'GET', 'orders', ['cursor' => $afterOrdered]);
    bs_check($response['status'] === 200 && bs_listed_orders($response, $id) === [], 'a cursor after the order does not list it again');

    bs_set_order_times($pdo, $id, null, $ordered, null, $later);
    $response = bs_request($bs, 'GET', 'orders', ['cursor' => $afterOrdered, 'limit' => '1']);
    $listed = bs_listed_orders($response, $id);
    bs_check(count($listed) === 1 && $listed[0]['updated_at'] === bs_utc($later) && $listed[0]['shipped_at'] === bs_utc($later), 'without OXTIMESTAMP a send date lists the order again, updated_at is shipped_at');
    $afterSent = (string) $response['json']['next_cursor'];
    $response = bs_request($bs, 'GET', 'orders', ['cursor' => $afterSent]);
    bs_check($response['status'] === 200 && bs_listed_orders($response, $id) === [], 'a cursor after the send date does not list it again');

    bs_set_order_times($pdo, $id, null, $ordered, $latest, $later);
    $response = bs_request($bs, 'GET', 'orders', ['cursor' => $afterSent, 'limit' => '1']);
    $listed = bs_listed_orders($response, $id);
    bs_check(count($listed) === 1 && $listed[0]['updated_at'] === bs_utc($latest) && $listed[0]['paid_at'] === bs_utc($latest), 'without OXTIMESTAMP a payment date lists the order again, updated_at is paid_at');

    bs_set_order_times($pdo, $id, null, $ordered, $future, $later);
    $listed = bs_listed_orders(bs_request($bs, 'GET', 'orders', ['since' => $since]), $id);
    bs_check(count($listed) === 1 && $listed[0]['paid_at'] === bs_utc($future) && $listed[0]['updated_at'] === bs_utc($later), 'a payment date in the future does not hide the order, updated_at is the send date');
    bs_set_order_times($pdo, $id, null, $ordered, $future, $future);
    $listed = bs_listed_orders(bs_request($bs, 'GET', 'orders', ['since' => $since]), $id);
    bs_check(count($listed) === 1 && $listed[0]['updated_at'] === bs_utc($ordered), 'payment and send date in the future leave the order date as updated_at');

    // The two orders with the same date are split by the page border.
    $sameDate = [$emptyIds[1], $emptyIds[2]];
    sort($sameDate, SORT_STRING);
    bs_set_order_times($pdo, $emptyIds[0], null, $ordered, null, null);
    bs_set_order_times($pdo, $sameDate[0], null, $ordered, null, $later);
    bs_set_order_times($pdo, $sameDate[1], null, $later, null, null);
    bs_set_order_times($pdo, $emptyIds[3], null, $latest, null, null);
    $query = ['since' => $since, 'limit' => '2'];
    $page = 0;
    $listedIds = [];
    do {
        $page++;
        $response = bs_request($bs, 'GET', 'orders', $query);
        if ($response['status'] !== 200 || !is_array($response['json'])) {
            bs_check(false, "orders with empty OXTIMESTAMP page $page answers 200");
            break;
        }
        $listedIds = array_merge($listedIds, array_column($response['json']['orders'], 'id'));
        $query = ['cursor' => $response['json']['next_cursor'], 'limit' => '2'];
    } while ($response['json']['has_more'] && $page < 200);
    bs_check(
        array_values(array_intersect($listedIds, $emptyIds)) === [$emptyIds[0], $sameDate[0], $sameDate[1], $emptyIds[3]],
        'paging with limit=2 lists four orders with an empty OXTIMESTAMP exactly once, by date and then OXID'
    );
    bs_check(count($listedIds) === count($seededIds) && array_diff(array_keys($seededIds), $listedIds) === [], 'paging over empty and filled OXTIMESTAMP lists every seeded order exactly once');

    bs_set_order_times($pdo, $id, $ordered, $ordered - 600, null, $later);
    $order = bs_get_order($bs, $id);
    bs_check($order !== null && $order['shipped_at'] === bs_utc($later) && $order['updated_at'] === bs_utc($ordered), 'a filled OXTIMESTAMP stays updated_at, also with a later send date');
    $response = bs_request($bs, 'GET', 'orders', ['since' => (string) ($ordered + 1)]);
    bs_check($response['status'] === 200 && bs_listed_orders($response, $id) === [], 'a filled OXTIMESTAMP alone decides the place in the paging');

    foreach ($rowsBefore as $row) {
        $statement = $pdo->prepare('UPDATE oxorder SET OXTIMESTAMP = ?, OXORDERDATE = ?, OXPAID = ?, OXSENDDATE = ? WHERE OXID = ?');
        $statement->execute([$row['OXTIMESTAMP'], $row['OXORDERDATE'], $row['OXPAID'], $row['OXSENDDATE'], $row['OXID']]);
    }
    bs_check(count($rowsBefore) === 4 && bs_order_rows($pdo, $emptyIds) === $rowsBefore, 'the order rows are back to their seeded state');
    $pdo->prepare('SET SESSION sql_mode = ?')->execute([(string) $sqlMode]);
}

// ---------------------------------------------------------------- ship
if (isset($scenarios['plain_gross'])) {
    $orderId = $scenarios['plain_gross']['order_id'];
    $mailsBefore = bs_mail_count($bs);
    $response = bs_request($bs, 'POST', 'ship', [], ['order_id' => $orderId, 'tracking_code' => 'BSTEST0000001', 'send_mail' => true]);
    bs_fixture($bs, 'ship/first.json', $response);
    $json = $response['json'];
    bs_check($response['status'] === 200 && $json['already_shipped'] === false && $json['mail_sent'] === true && $json['tracking_codes'] === ['BSTEST0000001'], 'first ship sets the tracking code and sends the mail');
    $mailsAfterFirst = bs_mail_count($bs);
    bs_check($mailsAfterFirst === $mailsBefore + 1, 'first ship produced exactly one mail (' . ($mailsAfterFirst - $mailsBefore) . ')');
    $sendDate = bs_db_value($pdo, 'SELECT OXSENDDATE FROM oxorder WHERE OXID = ?', [$orderId]);
    $shipTimestamp = bs_db_value($pdo, 'SELECT UNIX_TIMESTAMP(OXTIMESTAMP) FROM oxorder WHERE OXID = ?', [$orderId]);
    bs_check(strpos((string) $sendDate, '0000-00-00') !== 0, 'first ship stored OXSENDDATE');
    $lastMail = bs_last_mail($bs);
    bs_check($lastMail !== null && strpos($lastMail, 'buyer@example.invalid') !== false, 'the shipping mail is addressed to the buyer');

    sleep(1);
    $response = bs_request($bs, 'POST', 'ship', [], ['order_id' => $orderId, 'tracking_code' => 'BSTEST0000001', 'send_mail' => true]);
    bs_fixture($bs, 'ship/repeat.json', $response);
    $json = $response['json'];
    bs_check($response['status'] === 200 && $json['already_shipped'] === true && $json['mail_sent'] === false && $json['tracking_added'] === false, 'repeated ship changes nothing and sends no mail');
    bs_check(bs_mail_count($bs) === $mailsAfterFirst, 'repeated ship produced no mail');
    bs_check(bs_db_value($pdo, 'SELECT OXSENDDATE FROM oxorder WHERE OXID = ?', [$orderId]) === $sendDate, 'repeated ship kept OXSENDDATE');
    $repeatTimestamp = bs_db_value($pdo, 'SELECT UNIX_TIMESTAMP(OXTIMESTAMP) FROM oxorder WHERE OXID = ?', [$orderId]);
    bs_check($repeatTimestamp === $shipTimestamp, 'repeated ship did not touch the order row (OXTIMESTAMP unchanged)');

    $response = bs_request($bs, 'POST', 'ship', [], ['order_id' => $orderId, 'tracking_code' => 'BSTEST0000002', 'send_mail' => true]);
    bs_fixture($bs, 'ship/second-code.json', $response);
    $json = $response['json'];
    bs_check($response['status'] === 200 && $json['tracking_added'] === true && $json['mail_sent'] === false && $json['tracking_code'] === 'BSTEST0000001,BSTEST0000002', 'a second tracking code is appended without a mail');
    bs_check(bs_mail_count($bs) === $mailsAfterFirst, 'second tracking code produced no mail');
    bs_check(bs_db_value($pdo, 'SELECT OXSENDDATE FROM oxorder WHERE OXID = ?', [$orderId]) === $sendDate, 'second tracking code kept OXSENDDATE');

    $response = bs_request($bs, 'POST', 'ship', [], ['order_id' => $orderId, 'tracking_code' => str_repeat('L', 110), 'send_mail' => false]);
    bs_fixture($bs, 'ship/column-full.json', $response);
    $json = $response['json'];
    bs_check($response['status'] === 200 && $json['tracking_truncated'] === true && $json['tracking_added'] === false && $json['tracking_code'] === 'BSTEST0000001,BSTEST0000002', 'a code that does not fit OXTRACKCODE is reported, not cut');

    $response = bs_request($bs, 'GET', 'order', ['id' => $orderId]);
    bs_fixture($bs, 'order/plain_gross-after-ship.json', $response);
    $GLOBALS['bs_findings'][] = '**Shipping mail.** ' . ($mailsAfterFirst - $mailsBefore) . ' mail(s) after the first ship call, '
        . (bs_mail_count($bs) - $mailsAfterFirst) . ' after the repeat, the second code and the full column together (file-based sendmail stub on the web server).';

    // Replacing a cancelled label's code (1.1.0). OXTRACKCODE is BSTEST0000001,BSTEST0000002 here.
    $mailsBeforeReplace = bs_mail_count($bs);
    $response = bs_request($bs, 'POST', 'ship', [], ['order_id' => $orderId, 'tracking_code' => 'BSTEST0000003', 'replaces_tracking_code' => 'BSTEST0000001', 'send_mail' => true]);
    bs_fixture($bs, 'ship/replace.json', $response);
    $json = $response['json'];
    bs_check($response['status'] === 200 && $json['tracking_replaced'] === true && $json['tracking_added'] === false && $json['mail_sent'] === false && $json['tracking_code'] === 'BSTEST0000003,BSTEST0000002', 'a replacement takes the place of the cancelled code without a mail');
    bs_check(bs_db_value($pdo, 'SELECT OXSENDDATE FROM oxorder WHERE OXID = ?', [$orderId]) === $sendDate, 'a replacement kept OXSENDDATE');
    $replaceTimestamp = bs_db_value($pdo, 'SELECT UNIX_TIMESTAMP(OXTIMESTAMP) FROM oxorder WHERE OXID = ?', [$orderId]);

    sleep(1);
    $response = bs_request($bs, 'POST', 'ship', [], ['order_id' => $orderId, 'tracking_code' => 'BSTEST0000003', 'replaces_tracking_code' => 'BSTEST0000001', 'send_mail' => true]);
    bs_fixture($bs, 'ship/replace-repeat.json', $response);
    $json = $response['json'];
    bs_check($response['status'] === 200 && $json['tracking_replaced'] === false && $json['tracking_added'] === false && $json['tracking_codes'] === ['BSTEST0000003', 'BSTEST0000002'], 'a repeated replacement changes nothing and still answers the new code');
    bs_check(bs_db_value($pdo, 'SELECT UNIX_TIMESTAMP(OXTIMESTAMP) FROM oxorder WHERE OXID = ?', [$orderId]) === $replaceTimestamp, 'a repeated replacement did not touch the order row (OXTIMESTAMP unchanged)');

    $response = bs_request($bs, 'POST', 'ship', [], ['order_id' => $orderId, 'tracking_code' => 'BSTEST0000004', 'replaces_tracking_code' => 'BSTEST0000099', 'send_mail' => false]);
    bs_fixture($bs, 'ship/replace-old-missing.json', $response);
    $json = $response['json'];
    bs_check($response['status'] === 200 && $json['tracking_replaced'] === false && $json['tracking_added'] === true && $json['tracking_code'] === 'BSTEST0000003,BSTEST0000002,BSTEST0000004', 'a cancelled code not on the order appends the new one');

    $response = bs_request($bs, 'POST', 'ship', [], ['order_id' => $orderId, 'tracking_code' => 'BSTEST0000004', 'replaces_tracking_code' => 'BSTEST0000002', 'send_mail' => false]);
    bs_fixture($bs, 'ship/replace-new-present.json', $response);
    $json = $response['json'];
    bs_check($response['status'] === 200 && $json['tracking_replaced'] === true && $json['tracking_added'] === false && $json['tracking_code'] === 'BSTEST0000003,BSTEST0000004', 'a cancelled code next to an already stored new one only drops out');
    bs_check(bs_mail_count($bs) === $mailsBeforeReplace, 'replacements produced no mail');
    bs_check(bs_db_value($pdo, 'SELECT OXSENDDATE FROM oxorder WHERE OXID = ?', [$orderId]) === $sendDate, 'replacements kept OXSENDDATE');
}
if (isset($scenarios['variant'])) {
    $mailsBefore = bs_mail_count($bs);
    $response = bs_request($bs, 'POST', 'ship', [], ['order_id' => $scenarios['variant']['order_id'], 'shipped_at' => '2026-11-30T09:30:00Z', 'send_mail' => false]);
    bs_fixture($bs, 'ship/without-tracking.json', $response);
    $json = $response['json'];
    bs_check($response['status'] === 200 && $json['shipped_at'] === '2026-11-30T09:30:00Z' && $json['tracking_codes'] === [] && $json['mail_sent'] === false, 'ship without tracking stores shipped_at (UTC round trip) and sends no mail when not asked');
    bs_check(bs_mail_count($bs) === $mailsBefore, 'ship with send_mail false produced no mail');
}
if (isset($scenarios['order_cancelled'])) {
    $response = bs_request($bs, 'POST', 'ship', [], ['order_id' => $scenarios['order_cancelled']['order_id'], 'tracking_code' => 'X1', 'send_mail' => true]);
    bs_expect_error($response, 422, 'order_cancelled', 'ship of a cancelled order');
    bs_fixture($bs, 'ship/order-cancelled.json', $response);
}
if (isset($scenarios['payment_aborted'])) {
    $response = bs_request($bs, 'POST', 'ship', [], ['order_id' => $scenarios['payment_aborted']['order_id'], 'tracking_code' => 'X2', 'send_mail' => true]);
    bs_expect_error($response, 422, 'order_not_finished', 'ship of an unfinished order');
    bs_fixture($bs, 'ship/order-not-finished.json', $response);
}
$response = bs_request($bs, 'POST', 'ship', [], ['order_id' => 'bsdoesnotexist', 'tracking_code' => 'X3', 'send_mail' => true]);
bs_expect_error($response, 404, 'order_not_found', 'ship of an unknown order');
bs_fixture($bs, 'ship/not-found.json', $response);
$response = bs_request($bs, 'POST', 'ship', [], ['order_id' => 'x', 'tracking_code' => 'A,B']);
bs_expect_error($response, 422, 'invalid_tracking_code', 'ship with a comma in the tracking code');
bs_fixture($bs, 'ship/invalid-tracking-code.json', $response);
$response = bs_request($bs, 'POST', 'ship', [], ['order_id' => 'x', 'tracking' => 'A']);
bs_expect_error($response, 422, 'unknown_field', 'ship with an unknown field');
bs_fixture($bs, 'ship/unknown-field.json', $response);
$response = bs_request($bs, 'POST', 'ship', [], ['order_id' => 'x', 'replaces_tracking_code' => 'A']);
bs_expect_error($response, 422, 'invalid_replaces_tracking_code', 'ship replacing a code without a tracking code');
bs_fixture($bs, 'ship/replace-without-tracking-code.json', $response);
$response = bs_request($bs, 'POST', 'ship', [], ['order_id' => 'x', 'tracking_code' => 'B', 'replaces_tracking_code' => 'A,C']);
bs_expect_error($response, 422, 'invalid_replaces_tracking_code', 'ship replacing a code with a comma');

// ---------------------------------------------------------------- stock
$variantS = $setup['articles']['var_s'];
$variantM = $setup['articles']['var_m'];
$parent = $setup['articles']['var_parent'];
$art19 = $setup['articles']['art19'];
$response = bs_request($bs, 'POST', 'stock', [], ['items' => [['id' => $variantS, 'stock' => 7], ['id' => $art19, 'stock' => '42']]]);
bs_fixture($bs, 'stock/first.json', $response);
$json = $response['json'];
bs_check($response['status'] === 200 && $json['results'][0]['status'] === 'ok' && $json['results'][0]['changed'] === true && $json['results'][0]['stock'] === '7', 'stock sets a variant');
bs_check($response['status'] === 200 && $json['results'][1]['status'] === 'ok' && $json['results'][1]['stock'] === '42', 'stock sets a simple article from a numeric string');
$variantSum = (float) bs_db_value($pdo, 'SELECT COALESCE(SUM(OXSTOCK), 0) FROM oxarticles WHERE OXPARENTID = ? AND OXACTIVE = 1 AND OXSTOCK > 0', [$parent]);
$varStock = (float) bs_db_value($pdo, 'SELECT OXVARSTOCK FROM oxarticles WHERE OXID = ?', [$parent]);
bs_check(abs($variantSum - $varStock) < 0.001, "variant stock write updated the parent's OXVARSTOCK ($varStock, expected $variantSum)");
$variantTimestamp = bs_db_value($pdo, 'SELECT UNIX_TIMESTAMP(OXTIMESTAMP) FROM oxarticles WHERE OXID = ?', [$variantS]);
sleep(1);
$response = bs_request($bs, 'POST', 'stock', [], ['items' => [['id' => $variantS, 'stock' => 7], ['id' => $art19, 'stock' => 42]]]);
bs_fixture($bs, 'stock/repeat.json', $response);
$json = $response['json'];
bs_check($response['status'] === 200 && $json['results'][0]['changed'] === false && $json['results'][1]['changed'] === false, 'repeated stock call changes nothing');
bs_check(bs_db_value($pdo, 'SELECT UNIX_TIMESTAMP(OXTIMESTAMP) FROM oxarticles WHERE OXID = ?', [$variantS]) === $variantTimestamp, 'repeated stock call did not touch the article row');
$response = bs_request($bs, 'POST', 'stock', [], ['items' => [
    ['id' => 'bsdoesnotexist', 'stock' => 1],
    ['id' => $variantM, 'stock' => -1],
    ['id' => $variantM, 'stock' => 'abc'],
    ['id' => '', 'stock' => 1],
    ['id' => $variantM, 'stock' => 3.5],
    ['id' => $variantM, 'stock' => 4],
]]);
bs_fixture($bs, 'stock/mixed.json', $response);
$statuses = is_array($response['json']) ? array_column($response['json']['results'], 'status') : [];
bs_check($statuses === ['not_found', 'invalid_stock', 'invalid_stock', 'invalid_id', 'ok', 'duplicate_id'], 'stock reports a result per item (' . implode(',', $statuses) . ')');
$GLOBALS['bs_findings'][] = '**Fractional variant stock.** After variant M = 3.5 the parent OXVARSTOCK (INT(5)) holds '
    . bs_db_value($pdo, 'SELECT OXVARSTOCK FROM oxarticles WHERE OXID = ?', [$parent])
    . ', the sum of active variant OXSTOCK > 0 is '
    . bs_db_value($pdo, 'SELECT COALESCE(SUM(OXSTOCK), 0) FROM oxarticles WHERE OXPARENTID = ? AND OXACTIVE = 1 AND OXSTOCK > 0', [$parent]) . '.';
$tooMany = [];
for ($index = 0; $index < 201; $index++) {
    $tooMany[] = ['id' => 'x' . $index, 'stock' => 1];
}
$response = bs_request($bs, 'POST', 'stock', [], ['items' => $tooMany]);
bs_expect_error($response, 422, 'too_many_items', 'stock with 201 items');
bs_fixture($bs, 'stock/too-many-items.json', $response);
$response = bs_request($bs, 'POST', 'stock', [], ['items' => []]);
bs_expect_error($response, 422, 'no_items', 'stock without items');

// ---------------------------------------------------------------- products
// Rows changed during the current second are held back by design; let the stock writes age.
sleep(2);
$checksumsBeforeReads = bs_checksums($pdo);
$cursor = null;
$page = 0;
$products = [];
$duplicateProducts = [];
do {
    $page++;
    $query = ['limit' => '100'];
    if ($cursor !== null) {
        $query['cursor'] = $cursor;
    }
    $response = bs_request($bs, 'GET', 'products', $query);
    bs_fixture($bs, sprintf('products/page-%03d.json', $page), $response);
    if ($response['status'] !== 200 || !is_array($response['json'])) {
        bs_check(false, "products page $page answers 200");
        break;
    }
    foreach ($response['json']['products'] as $product) {
        if (isset($products[$product['id']])) {
            $duplicateProducts[] = $product['id'];
        }
        $products[$product['id']] = $product;
    }
    $cursor = $response['json']['next_cursor'];
} while ($response['json']['has_more'] && $page < 100);
bs_check($duplicateProducts === [], 'products paging returns no article twice' . ($duplicateProducts ? ' (' . implode(', ', $duplicateProducts) . ')' : ''));
$articleCount = (int) bs_db_value($pdo, 'SELECT COUNT(*) FROM oxarticles WHERE OXSHOPID = 1', []);
bs_check(count($products) === $articleCount, 'products paging returns every article and variant (' . count($products) . " of $articleCount)");
$response = bs_request($bs, 'GET', 'products', ['limit' => '2']);
bs_fixture($bs, 'products/limit-2.json', $response);
$badPrices = [];
foreach ($products as $product) {
    if (!preg_match('/^\d+\.\d{2}$/', $product['price']) || ($product['vat_rate'] !== null && !preg_match('/^\d+\.\d{2}$/', $product['vat_rate']))) {
        $badPrices[] = $product['id'];
    }
}
bs_check($badPrices === [], 'every product price and VAT rate is a two-decimal string' . ($badPrices ? ' (' . implode(', ', array_slice($badPrices, 0, 10)) . ')' : ''));
if (isset($products[$setup['articles']['art07']])) {
    $product = $products[$setup['articles']['art07']];
    bs_check($product['vat_rate'] === '7.00' && $product['vat_rate_own'] === '7.00', 'own VAT rate 7 % is reported');
}
if (isset($products[$art19])) {
    $product = $products[$art19];
    bs_check($product['vat_rate'] === ($ping['default_vat_rate'] ?? null) && $product['vat_rate_own'] === null, 'article without own VAT reports the shop default');
    bs_check($product['ean'] === '4006381333931' && $product['article_number'] === 'BS-SEED-19', 'EAN and article number are reported');
}
if (isset($products[$variantS])) {
    $product = $products[$variantS];
    bs_check($product['parent_id'] === $parent && $product['price'] === '11.00' && $product['price_inherited'] === true && $product['variant_selection'] === 'S', 'variant inherits the parent price and reports parent id and selection');
}
$withImages = 0;
foreach ($products as $product) {
    if ($product['images'] !== []) {
        $withImages++;
        bs_check(strpos($product['images'][0], 'http') === 0, 'image URLs are absolute');
        break;
    }
}
bs_check($withImages > 0, 'demo articles expose image URLs');

// ---------------------------------------------------------------- product (single read)
// `product` and `products` share one reader; these equality checks keep them from drifting.
$response = bs_request($bs, 'GET', 'product', ['id' => $art19]);
bs_fixture($bs, 'product/simple.json', $response);
bs_check($response['status'] === 200 && bs_is_json_response($response), 'product of a simple article answers 200 JSON');
bs_check(is_array($response['json']) && array_keys($response['json']) === ['product', 'variants'], 'product answers {product, variants}');
bs_check(isset($products[$art19]) && $response['json']['product'] === $products[$art19], 'product of a simple article equals its products item key for key');
bs_check($response['json']['variants'] === [], 'product of a simple article has no variants');

$expectedVariants = array_values(array_filter($products, function ($item) use ($parent) {
    return $item['parent_id'] === $parent;
}));
$response = bs_request($bs, 'GET', 'product', ['id' => $parent]);
bs_fixture($bs, 'product/parent.json', $response);
bs_check($response['status'] === 200 && isset($products[$parent]) && $response['json']['product'] === $products[$parent], 'product of a variant parent equals its products item');
bs_check(
    array_column($response['json']['variants'], 'id') === array_column($expectedVariants, 'id')
    && count($expectedVariants) === 2 && in_array($variantS, array_column($expectedVariants, 'id'), true) && in_array($variantM, array_column($expectedVariants, 'id'), true),
    'product of a variant parent lists exactly the seeded variants in products order (' . implode(', ', array_column($response['json']['variants'], 'id')) . ')'
);
bs_check($response['json']['variants'] === $expectedVariants, 'each variant in product equals its products item');

$response = bs_request($bs, 'GET', 'product', ['id' => $variantS]);
bs_fixture($bs, 'product/variant.json', $response);
bs_check(
    $response['status'] === 200 && isset($products[$variantS]) && $response['json']['product'] === $products[$variantS]
    && $response['json']['product']['parent_id'] === $parent && $response['json']['variants'] === [],
    'product of a variant returns the variant with parent_id and no variants'
);

$response = bs_request($bs, 'GET', 'product', ['id' => 'bsdoesnotexist']);
bs_expect_error($response, 404, 'product_not_found', 'product of an unknown article');
bs_fixture($bs, 'product/not-found.json', $response);
$response = bs_request($bs, 'GET', 'product');
bs_expect_error($response, 422, 'invalid_id', 'product without id');
bs_fixture($bs, 'product/missing-id.json', $response);
$response = bs_request($bs, 'POST', 'product', ['id' => $art19], []);
bs_expect_error($response, 405, 'method_not_allowed', 'POST on product');
bs_fixture($bs, 'product/method-not-allowed.json', $response);

// ---------------------------------------------------------------- product_update
$beforeUpdate = time() - 1;
$update = [
    'id' => $art19,
    'title' => 'Billstack Testartikel – Größe & "Qualität"',
    'short_description' => 'Kurztext <b>fett</b>',
    'long_description' => '<p>Langtext mit Umlauten äöü &amp; Sonderzeichen</p>',
    'price' => '12.34',
];
$rowsBefore = bs_article_rows($pdo, [$art19, $parent, $variantS, $variantM]);
$response = bs_request($bs, 'POST', 'product_update', [], $update);
bs_fixture($bs, 'product_update/simple.json', $response);
$stored = is_array($response['json']) && isset($response['json']['product']) ? $response['json']['product'] : null;
bs_check(
    $response['status'] === 200 && $stored !== null
    && $stored['title'] === $update['title'] && $stored['short_description'] === $update['short_description']
    && $stored['long_description'] === $update['long_description'] && $stored['price'] === $update['price'],
    'product_update reads back exactly what was sent'
);
bs_check(bs_db_value($pdo, 'SELECT OXTITLE FROM oxarticles WHERE OXID = ?', [$art19]) === $update['title'], 'product_update stored the title in OXTITLE');
bs_check_written_columns($pdo, $rowsBefore, $art19, ['OXTITLE', 'OXSHORTDESC', 'OXPRICE'], 'simple article (title, short, long, price)');

$rowsBefore = bs_article_rows($pdo, [$parent, $variantS, $variantM]);
$variantTitleBefore = $rowsBefore[$variantS]['OXTITLE'];
$variantLongBefore = bs_db_value($pdo, 'SELECT OXLONGDESC FROM oxartextends WHERE OXID = ?', [$variantS]);
$response = bs_request($bs, 'POST', 'product_update', [], ['id' => $variantS, 'price' => '9.99']);
bs_fixture($bs, 'product_update/variant-price.json', $response);
bs_check($response['status'] === 200 && $response['json']['product']['price'] === '9.99', 'product_update sets a variant price');
bs_check(bs_db_value($pdo, 'SELECT OXTITLE FROM oxarticles WHERE OXID = ?', [$variantS]) === $variantTitleBefore, 'variant update did not copy the parent title');
$variantLong = bs_db_value($pdo, 'SELECT OXLONGDESC FROM oxartextends WHERE OXID = ?', [$variantS]);
bs_check($variantLong === $variantLongBefore && ($variantLong === null || $variantLong === ''), 'variant update did not copy the parent long description');
bs_check_written_columns($pdo, $rowsBefore, $variantS, ['OXPRICE'], 'variant (price)');
bs_check_written_columns($pdo, $rowsBefore, $variantM, [], 'sibling variant during the variant price update');

$rowsBefore = bs_article_rows($pdo, [$parent, $variantS, $variantM]);
$parentLongBefore = bs_db_value($pdo, 'SELECT OXLONGDESC FROM oxartextends WHERE OXID = ?', [$parent]);
$response = bs_request($bs, 'POST', 'product_update', [], ['id' => $parent, 'short_description' => 'Parent short text, set by Billstack']);
bs_fixture($bs, 'product_update/parent-short-description.json', $response);
bs_check(
    $response['status'] === 200 && $response['json']['product']['short_description'] === 'Parent short text, set by Billstack'
    && $response['json']['product']['title'] === $rowsBefore[$parent]['OXTITLE'],
    'product_update on a variant parent reads back the short text and keeps the title'
);
bs_check(bs_db_value($pdo, 'SELECT OXLONGDESC FROM oxartextends WHERE OXID = ?', [$parent]) === $parentLongBefore, 'parent update kept its long description');
bs_check_written_columns($pdo, $rowsBefore, $parent, ['OXSHORTDESC'], 'variant parent (short text)');
bs_check_written_columns($pdo, $rowsBefore, $variantS, [], 'variant S during the parent update');
bs_check_written_columns($pdo, $rowsBefore, $variantM, [], 'variant M during the parent update');

$response = bs_request($bs, 'POST', 'product_update', [], ['id' => $art19, 'price' => '1.234']);
bs_expect_error($response, 422, 'invalid_price', 'product_update with three decimals');
bs_fixture($bs, 'product_update/invalid-price.json', $response);
$response = bs_request($bs, 'POST', 'product_update', [], ['id' => $art19]);
bs_expect_error($response, 422, 'no_fields', 'product_update without fields');
$response = bs_request($bs, 'POST', 'product_update', [], ['id' => 'bsdoesnotexist', 'price' => '1.00']);
bs_expect_error($response, 404, 'product_not_found', 'product_update of an unknown article');
bs_fixture($bs, 'product_update/not-found.json', $response);

sleep(2);
$response = bs_request($bs, 'GET', 'products', ['since' => (string) $beforeUpdate]);
bs_fixture($bs, 'products/since-update.json', $response);
$sinceIds = is_array($response['json']) ? array_column($response['json']['products'], 'id') : [];
bs_check(in_array($art19, $sinceIds, true) && in_array($variantS, $sinceIds, true), 'products since the update contain the changed articles');
$sinceItems = [];
if (is_array($response['json'])) {
    foreach ($response['json']['products'] as $item) {
        $sinceItems[$item['id']] = $item;
    }
}

// `product` after product_update: the stored values, and still the same item as `products`.
$response = bs_request($bs, 'GET', 'product', ['id' => $art19]);
bs_fixture($bs, 'product/after-update-simple.json', $response);
$item = is_array($response['json']) ? $response['json']['product'] : null;
bs_check(
    $item !== null && $item['title'] === $update['title'] && $item['short_description'] === $update['short_description']
    && $item['long_description'] === $update['long_description'] && $item['price'] === $update['price'] && $item['price_inherited'] === false,
    'product reads back the simple article as updated'
);
bs_check(isset($sinceItems[$art19]) && $item === $sinceItems[$art19], 'product after the update equals the products item of the simple article');

$response = bs_request($bs, 'GET', 'product', ['id' => $variantS]);
bs_fixture($bs, 'product/after-update-variant.json', $response);
$item = is_array($response['json']) ? $response['json']['product'] : null;
bs_check(
    $item !== null && $item['price'] === '9.99' && $item['price_inherited'] === false && $item['title'] === $variantTitleBefore
    && $item['parent_id'] === $parent && $response['json']['variants'] === [],
    'product reads back the variant price and keeps the variant title'
);
bs_check(isset($sinceItems[$variantS]) && $item === $sinceItems[$variantS], 'product after the update equals the products item of the variant');

$response = bs_request($bs, 'GET', 'product', ['id' => $parent]);
bs_fixture($bs, 'product/after-update-parent.json', $response);
$item = is_array($response['json']) ? $response['json']['product'] : null;
bs_check(
    $item !== null && $item['short_description'] === 'Parent short text, set by Billstack' && $item['title'] === $rowsBefore[$parent]['OXTITLE'],
    'product reads back the parent short text'
);
bs_check(isset($sinceItems[$parent]) && $item === $sinceItems[$parent], 'product after the update equals the products item of the parent');
$variantIds = is_array($response['json']) ? array_column($response['json']['variants'], 'id') : [];
bs_check(count($variantIds) === 2 && in_array($variantS, $variantIds, true) && in_array($variantM, $variantIds, true), 'parent still lists both variants after the updates');

// ---------------------------------------------------------------- listing data: read
$cup = $setup['articles']['cup'];
$plain = $setup['articles']['plain'];
$categories = $setup['listing']['categories'];
$seoUrls = $setup['listing']['seo_urls'];
$seoTexts = $setup['listing']['seo_texts'];
$kidsPath = 'Billstack Tassen & Becher > Für Kinder';

$response = bs_request($bs, 'GET', 'product', ['id' => $cup]);
bs_fixture($bs, 'product/customisable.json', $response);
$item = is_array($response['json']) && isset($response['json']['product']) ? $response['json']['product'] : [];
bs_check(isset($products[$cup]) && $item === $products[$cup], 'product with categories and SEO data equals its products item');
bs_check($item !== [] && $item['configurable'] === true, 'configurable article is reported');
bs_check($item !== [] && $item['stock_flag'] === 1, 'stock_flag is an int');
bs_check(
    $item !== [] && $item['categories'] === [['id' => $categories['kids'], 'title' => $kidsPath], ['id' => $categories['gifts'], 'title' => 'Billstack Geschenke']]
    && $item['main_category_id'] === $categories['kids'],
    'categories come with their path, the main category first'
);
bs_check($item !== [] && $item['seo_url'] === $seoUrls['cup'] && preg_match('/^[A-Za-z0-9\/-]+\.html$/', $item['seo_url']) === 1, 'seo_url is the URL the shop generated for the main category (' . $seoUrls['cup'] . ')');
bs_check($item !== [] && $item['seo_keywords'] === $seoTexts['keywords'] && $item['seo_description'] === $seoTexts['description'], 'keywords and description are delivered decoded');
bs_check(
    strpos((string) bs_db_value($pdo, 'SELECT OXKEYWORDS FROM oxobject2seodata WHERE OXOBJECTID = ?', [$cup]), 'Größe &amp; Farbe, &quot;Kinder&quot;') !== false,
    'OXID stores the keywords HTML-encoded'
);
bs_check(isset($products[$parent]) && $products[$parent]['configurable'] === true && $products[$variantS]['configurable'] === false, 'configurable is the own value, a variant does not inherit it');
bs_check($products[$parent]['main_category_id'] === $categories['gifts'], 'variant parent reports its category');
bs_check(
    $products[$variantS]['categories'] === [] && $products[$variantS]['main_category_id'] === null && $products[$variantS]['seo_url'] === $seoUrls['var_s'],
    'variant reports no categories of its own, its seo_url is the one below the parent category (' . $seoUrls['var_s'] . ')'
);

$response = bs_request($bs, 'GET', 'product', ['id' => $plain]);
bs_fixture($bs, 'product/without-category.json', $response);
$item = is_array($response['json']) && isset($response['json']['product']) ? $response['json']['product'] : [];
bs_check(
    $item !== [] && $item['configurable'] === false && $item['categories'] === [] && $item['main_category_id'] === null
    && $item['seo_url'] === null && $item['seo_keywords'] === '' && $item['seo_description'] === '',
    'article without category and SEO data reports empty values, seo_url null'
);
$badCategories = [];
foreach ($products as $product) {
    $titles = array_column($product['categories'], 'title');
    $firstId = $product['categories'] === [] ? null : $product['categories'][0]['id'];
    if ($product['main_category_id'] !== $firstId || in_array('', $titles, true)) {
        $badCategories[] = $product['id'];
    }
}
bs_check($badCategories === [], 'main_category_id is the first category of every article and every category has a title' . ($badCategories ? ' (' . implode(', ', array_slice($badCategories, 0, 10)) . ')' : ''));

$response = bs_request($bs, 'GET', 'categories');
bs_fixture($bs, 'categories/all.json', $response);
$listed = [];
if (is_array($response['json']) && isset($response['json']['categories'])) {
    foreach ($response['json']['categories'] as $category) {
        $listed[$category['id']] = $category;
    }
}
bs_check($response['status'] === 200 && is_array($response['json']) && array_keys($response['json']) === ['categories'], 'categories answers {categories}');
bs_check(isset($listed[$categories['kids']]) && $listed[$categories['kids']] === ['id' => $categories['kids'], 'title' => $kidsPath, 'active' => true], 'categories lists a subcategory with its path');
bs_check(isset($listed[$categories['archive']]) && $listed[$categories['archive']]['active'] === false, 'categories lists an inactive category with active false');
bs_check(!isset($listed[$categories['price']]), 'categories leaves out a price category');
$categoryCount = (int) bs_db_value($pdo, 'SELECT COUNT(*) FROM oxcategories WHERE OXSHOPID = 1 AND OXPRICETO = 0', []);
bs_check(count($listed) === $categoryCount, 'categories lists every assignable category (' . count($listed) . " of $categoryCount)");
$response = bs_request($bs, 'POST', 'categories', [], []);
bs_expect_error($response, 405, 'method_not_allowed', 'POST on categories');
bs_check(bs_checksums($pdo) === $checksumsBeforeReads, 'products, product and categories wrote nothing (SEO and category tables unchanged)');

// ---------------------------------------------------------------- listing data: SEO texts
$before = bs_listing_state($pdo, $cup);
$description = 'Schöne Tasse für Groß & Klein, "handgemacht", Oma\'s Liebling';
$product = bs_update($bs, 'seo-description', ['id' => $cup, 'seo_description' => $description]);
$after = bs_listing_state($pdo, $cup);
bs_check($product['seo_description'] === $description && $product['seo_keywords'] === $seoTexts['keywords'], 'seo_description round trip with umlauts, & and quotes, keywords unchanged');
bs_check_only_changed($before, $after, ['oxobject2seodata'], 'seo_description alone');
bs_check($after['oxobject2seodata'][0]['OXKEYWORDS'] === $before['oxobject2seodata'][0]['OXKEYWORDS'], 'seo_description alone keeps the stored keywords byte for byte');

$before = $after;
$keywords = 'Tasse, Löwe & Bär, "Name"';
$product = bs_update($bs, 'seo-keywords', ['id' => $cup, 'seo_keywords' => $keywords]);
$after = bs_listing_state($pdo, $cup);
bs_check($product['seo_keywords'] === $keywords && $product['seo_description'] === $description && $product['seo_url'] === $seoUrls['cup'], 'seo_keywords round trip with umlauts, & and quotes, description and URL unchanged');
bs_check_only_changed($before, $after, ['oxobject2seodata'], 'seo_keywords alone');
bs_check($after['oxseo'][0]['OXFIXED'] === $before['oxseo'][0]['OXFIXED'], 'seo_keywords alone keeps the URL generated by the shop unfixed');

// Before the first shop page is opened below: a page view may generate URLs for other articles.
$product = bs_update($bs, 'seo-keywords-without-url', ['id' => $plain, 'seo_keywords' => 'Ohne Kategorie']);
bs_check($product['seo_keywords'] === 'Ohne Kategorie' && $product['seo_url'] === null, 'keywords of an article without a URL are stored, seo_url stays null');
bs_check(bs_rows($pdo, 'SELECT * FROM oxseo WHERE OXOBJECTID = ?', [$plain]) === [], 'keywords alone create no SEO URL');

// ---------------------------------------------------------------- listing data: SEO URL
$before = $after;
$firstUrl = 'Billstack-Test/Namenstasse-Neu.html';
$product = bs_update($bs, 'seo-url', ['id' => $cup, 'seo_url' => $firstUrl]);
$after = bs_listing_state($pdo, $cup);
bs_check($product['seo_url'] === $firstUrl && $product['seo_keywords'] === $keywords && $product['seo_description'] === $description, 'seo_url is stored as sent, both texts stay');
bs_check_only_changed($before, $after, ['oxseo'], 'seo_url alone');
$row = bs_rows($pdo, 'SELECT * FROM oxseo WHERE OXOBJECTID = ? AND OXPARAMS = ?', [$cup, $categories['kids']]);
bs_check(count($row) === 1 && (int) $row[0]['OXFIXED'] === 1 && (int) $row[0]['OXEXPIRED'] === 0 && strpos($row[0]['OXSTDURL'], 'cnid=' . $categories['kids']) !== false, 'the new URL is fixed, not expired, and its standard URL carries the category');
bs_check_redirect($bs, $seoUrls['cup'], $firstUrl, 'the URL the shop had generated');
$page = bs_shop_page($bs, $firstUrl);
bs_check(!in_array($page['status'], [0, 301, 404], true), "the new URL is known to the shop (HTTP {$page['status']})");

$before = bs_listing_state($pdo, $cup);
$product = bs_update($bs, 'seo-url-repeat', ['id' => $cup, 'seo_url' => $firstUrl]);
bs_check_only_changed($before, bs_listing_state($pdo, $cup), [], 'the stored seo_url sent again');

$product = bs_update($bs, 'seo-url-cleaned', ['id' => $cup, 'seo_url' => '/Billstack-Test/Größe & Name']);
$cleanedUrl = (string) $product['seo_url'];
bs_check(preg_match('/^Billstack-Test\/[A-Za-z0-9-]+\.html$/', $cleanedUrl) === 1, "OXID cleans a URL with umlauts, spaces and & ($cleanedUrl)");
bs_check_redirect($bs, $firstUrl, $cleanedUrl, 'the previous URL');
bs_check_redirect($bs, $seoUrls['cup'], $cleanedUrl, 'the URL before the previous one');
$GLOBALS['bs_findings'][] = "**SEO URL.** Sent `/Billstack-Test/Größe & Name`, stored `$cleanedUrl`. The page behind a new URL answered HTTP {$page['status']}.";

$takenUrl = $seoUrls['art07'];
$ownerBefore = bs_listing_state($pdo, $setup['articles']['art07']);
$product = bs_update($bs, 'seo-url-taken', ['id' => $cup, 'seo_url' => $takenUrl]);
$suffixedUrl = (string) $product['seo_url'];
bs_check($suffixedUrl !== $takenUrl && strpos($suffixedUrl, basename($takenUrl, '.html')) === 0 && substr($suffixedUrl, -5) === '.html', "a URL taken by another article is stored with OXID's suffix ($takenUrl -> $suffixedUrl)");
bs_check(bs_listing_state($pdo, $setup['articles']['art07']) === $ownerBefore, 'the article that owns the URL keeps it');
$before = bs_listing_state($pdo, $cup);
$product = bs_update($bs, 'seo-url-taken-repeat', ['id' => $cup, 'seo_url' => $takenUrl]);
bs_check($product['seo_url'] === $suffixedUrl, 'the taken URL sent again gives the same stored URL');
bs_check(bs_without_timestamps($before) === bs_without_timestamps(bs_listing_state($pdo, $cup)), 'the taken URL sent again changes no stored value');

// An article without a category.
$plainUrl = 'Billstack-Test/Ohne-Kategorie-A.html';
$product = bs_update($bs, 'seo-url-without-category', ['id' => $plain, 'seo_url' => $plainUrl]);
bs_check($product['seo_url'] === $plainUrl && $product['seo_keywords'] === 'Ohne Kategorie', 'seo_url of an article without a category is stored');
$product = bs_update($bs, 'seo-url-without-category-change', ['id' => $plain, 'seo_url' => 'Billstack-Test/Ohne-Kategorie-B.html']);
bs_check_redirect($bs, $plainUrl, 'Billstack-Test/Ohne-Kategorie-B.html', 'the previous URL of an article without a category');
$product = bs_update($bs, 'seo-url-without-category-taken', ['id' => $plain, 'seo_url' => $takenUrl]);
$plainSuffixed = $product['seo_url'];
$product = bs_update($bs, 'seo-url-without-category-taken-repeat', ['id' => $plain, 'seo_url' => $takenUrl, 'seo_keywords' => 'Ohne Kategorie, neu']);
bs_check($plainSuffixed !== null && $product['seo_url'] === $plainSuffixed && $product['seo_keywords'] === 'Ohne Kategorie, neu', 'a taken URL sent again without a category keeps the stored URL and still stores the keywords');
$row = bs_rows($pdo, 'SELECT OXFIXED, OXEXPIRED FROM oxseo WHERE OXOBJECTID = ? AND OXPARAMS = ?', [$plain, '']);
bs_check(count($row) === 1 && (int) $row[0]['OXFIXED'] === 1 && (int) $row[0]['OXEXPIRED'] === 0, 'and leaves the row fixed and not expired');

// ---------------------------------------------------------------- listing data: stock flag
foreach ([2, 3, 4, 1] as $flag) {
    $rowsBefore = bs_article_rows($pdo, [$cup]);
    $product = bs_update($bs, 'stock-flag-' . $flag, ['id' => $cup, 'stock_flag' => $flag]);
    bs_check($product['stock_flag'] === $flag, "stock_flag $flag is stored");
    bs_check_written_columns($pdo, $rowsBefore, $cup, ['OXSTOCKFLAG'], "simple article (stock_flag $flag)");
}
$rowsBefore = bs_article_rows($pdo, [$parent, $variantS, $variantM]);
$longBefore = bs_db_value($pdo, 'SELECT OXLONGDESC FROM oxartextends WHERE OXID = ?', [$variantM]);
$product = bs_update($bs, 'variant-stock-flag', ['id' => $variantM, 'stock_flag' => 4]);
bs_check($product['stock_flag'] === 4 && $product['title'] === $rowsBefore[$variantM]['OXTITLE'], 'stock_flag of a variant is stored, its title is not taken from the parent');
bs_check(bs_db_value($pdo, 'SELECT OXLONGDESC FROM oxartextends WHERE OXID = ?', [$variantM]) === $longBefore, 'stock_flag of a variant keeps its long description');
bs_check_written_columns($pdo, $rowsBefore, $variantM, ['OXSTOCKFLAG'], 'variant (stock_flag)');
bs_check_written_columns($pdo, $rowsBefore, $parent, [], 'variant parent during the stock_flag update');

// ---------------------------------------------------------------- listing data: categories
$before = bs_listing_state($pdo, $cup);
$timesBefore = array_column($before['oxobject2category'], 'OXTIME', 'OXCATNID');
$product = bs_update($bs, 'categories-add', ['id' => $cup, 'categories' => [$categories['archive'], $categories['gifts'], $categories['kids']]]);
$after = bs_listing_state($pdo, $cup);
$times = array_column($after['oxobject2category'], 'OXTIME', 'OXCATNID');
bs_check(array_column($product['categories'], 'id') === [$categories['kids'], $categories['gifts'], $categories['archive']] && $product['main_category_id'] === $categories['kids'], 'an added category goes to the end, the main category stays whatever the order of the request');
bs_check($times[$categories['kids']] === $timesBefore[$categories['kids']] && $times[$categories['gifts']] === $timesBefore[$categories['gifts']], 'remaining assignments keep their OXTIME');
bs_check($product['seo_url'] === $suffixedUrl, 'a fixed URL stays when a category is added');
bs_check_only_changed($before, $after, ['oxseo', 'oxobject2category'], 'categories alone (change time of the article included)');

$before = $after;
$product = bs_update($bs, 'categories-repeat', ['id' => $cup, 'categories' => [$categories['kids'], $categories['gifts'], $categories['archive']]]);
bs_check_only_changed($before, bs_listing_state($pdo, $cup), [], 'the stored categories sent again');

$product = bs_update($bs, 'categories-remove-main', ['id' => $cup, 'categories' => [$categories['archive'], $categories['gifts']]]);
bs_check($product['main_category_id'] === $categories['gifts'] && array_column($product['categories'], 'id') === [$categories['gifts'], $categories['archive']], 'when the main category goes, the oldest remaining one takes its place');
bs_check((string) bs_db_value($pdo, 'SELECT OXTIME FROM oxobject2category WHERE OXOBJECTID = ? AND OXCATNID = ?', [$cup, $categories['gifts']]) === '0', 'the new main category has OXTIME 0 as the admin sets it');
bs_check($product['seo_url'] === null, 'a new main category has no URL until the shop generates one or one is sent');
$product = bs_update($bs, 'seo-url-new-main-category', ['id' => $cup, 'seo_url' => $suffixedUrl]);
bs_check($product['seo_url'] === $suffixedUrl, 'the URL of the former main category can be taken over without a suffix');

$before = bs_listing_state($pdo, $cup);
$response = bs_request($bs, 'POST', 'product_update', [], ['id' => $cup, 'title' => 'Darf nicht gespeichert werden', 'categories' => [$categories['kids'], 'bsdoesnotexist']]);
bs_expect_error($response, 422, 'category_not_found', 'product_update with an unknown category');
bs_fixture($bs, 'product_update/category-not-found.json', $response);
bs_check(is_array($response['json']) && isset($response['json']['categories']) && $response['json']['categories'] === ['bsdoesnotexist'], 'category_not_found names the unknown ids');
bs_check_only_changed($before, bs_listing_state($pdo, $cup), [], 'an unknown category');

$product = bs_update($bs, 'categories-empty', ['id' => $cup, 'categories' => []]);
bs_check($product['categories'] === [] && $product['main_category_id'] === null && bs_rows($pdo, 'SELECT * FROM oxobject2category WHERE OXOBJECTID = ?', [$cup]) === [], 'an empty list removes every category');

// A URL the shop generated itself expires with a category change, like after a change in the admin.
$product = bs_update($bs, 'categories-generated-url', ['id' => $parent, 'categories' => [$categories['gifts'], $categories['cups']]]);
bs_check($product['main_category_id'] === $categories['gifts'] && $product['seo_url'] === null, 'a generated URL is null after a category change until the shop generates it again');

$all = [
    'id' => $cup,
    'title' => 'Billstack Namenstasse, neu',
    'short_description' => 'Alles in einem Aufruf',
    'long_description' => '<p>Neu &amp; schön</p>',
    'price' => '15.90',
    'stock_flag' => 4,
    'categories' => [$categories['cups'], $categories['gifts']],
    'seo_url' => 'Billstack-Test/Alles-Neu.html',
    'seo_keywords' => 'Alles, neu',
    'seo_description' => 'Alles in einem Aufruf geändert',
];
$rowsBefore = bs_article_rows($pdo, [$cup]);
$product = bs_update($bs, 'all-fields', $all);
$different = [];
foreach ($all as $key => $value) {
    $stored = $key === 'categories' ? array_column($product['categories'], 'id') : $product[$key];
    if ($stored !== $value) {
        $different[] = $key;
    }
}
bs_check($different === [], 'product_update with every field stores every field' . ($different ? ' (differs: ' . implode(', ', $different) . ')' : ''));
bs_check($product['main_category_id'] === $categories['cups'], 'without a remaining category the first one of the list becomes the main category');
bs_check_written_columns($pdo, $rowsBefore, $cup, ['OXTITLE', 'OXSHORTDESC', 'OXPRICE', 'OXSTOCKFLAG'], 'every field');

$response = bs_request($bs, 'GET', 'product', ['id' => $cup]);
bs_fixture($bs, 'product/after-update-customisable.json', $response);

// ---------------------------------------------------------------- listing data: validation
$invalid = [
    ['stock_flag', 0, 'invalid_stock_flag'],
    ['stock_flag', 5, 'invalid_stock_flag'],
    ['stock_flag', '2', 'invalid_stock_flag'],
    ['stock_flag', null, 'invalid_stock_flag'],
    ['categories', 'x', 'invalid_categories'],
    ['categories', null, 'invalid_categories'],
    ['categories', [''], 'invalid_categories'],
    ['categories', [['id' => 'x']], 'invalid_categories'],
    ['categories', ['main' => $categories['kids']], 'invalid_categories'],
    ['seo_url', '', 'invalid_seo_url'],
    ['seo_url', '/', 'invalid_seo_url'],
    ['seo_url', 'https://example.invalid/x.html', 'invalid_seo_url'],
    ['seo_url', 'x.html?a=b', 'invalid_seo_url'],
    ['seo_url', 7, 'invalid_seo_url'],
    ['seo_url', str_repeat('x', 2001), 'seo_url_too_long'],
    ['seo_keywords', ['x'], 'invalid_seo_keywords'],
    ['seo_keywords', str_repeat('ä', 10001), 'seo_keywords_too_long'],
    ['seo_description', null, 'invalid_seo_description'],
    ['seo_description', str_repeat('ä', 10001), 'seo_description_too_long'],
];
$before = bs_listing_state($pdo, $cup);
$fixtureNames = [];
foreach ($invalid as $case) {
    list($field, $value, $code) = $case;
    $response = bs_request($bs, 'POST', 'product_update', [], ['id' => $cup, $field => $value]);
    bs_expect_error($response, 422, $code, "product_update with $field " . substr((string) json_encode($value), 0, 40));
    if (!isset($fixtureNames[$code])) {
        $fixtureNames[$code] = true;
        bs_fixture($bs, 'product_update/' . str_replace('_', '-', $code) . '.json', $response);
    }
}
bs_check_only_changed($before, bs_listing_state($pdo, $cup), [], 'refused values');

// ---------------------------------------------------------------- pictures
bs_check_pictures($bs, $pdo, $setup);

// ---------------------------------------------------------------- findings
bs_write_findings($bs, $pdo, $setup, $scenarios, $moneyRows);

echo "\npassed: {$GLOBALS['bs_passed']}, failed: " . count($GLOBALS['bs_failures']) . ', warnings: ' . count($GLOBALS['bs_warnings']) . "\n";
foreach ($GLOBALS['bs_warnings'] as $warning) {
    echo "::warning::" . $warning . "\n";
}
foreach ($GLOBALS['bs_failures'] as $failure) {
    echo "::error::" . $failure . "\n";
}
exit(count($GLOBALS['bs_failures']) === 0 ? 0 : 1);

// ================================================================ helpers

function bs_env($name)
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        fwrite(STDERR, "missing environment variable $name\n");
        exit(2);
    }

    return $value;
}

function bs_state(array $bs, $name)
{
    $file = $bs['state_dir'] . '/' . $name . '.json';
    if (!is_file($file)) {
        fwrite(STDERR, "missing seed state $file\n");
        exit(2);
    }

    return json_decode(file_get_contents($file), true);
}

function bs_check($condition, $message)
{
    if ($condition) {
        $GLOBALS['bs_passed']++;
        echo "ok   $message\n";

        return;
    }
    $GLOBALS['bs_failures'][] = $message;
    echo "FAIL $message\n";
}

/**
 * @param string|null|false $key null: no header, false: the configured key
 * @param string|null $rawBody sent verbatim instead of JSON-encoding $body
 */
function bs_request(array $bs, $method, $action, array $query = [], $body = null, $key = false, $rawBody = null)
{
    $url = $bs['base_url'] . '/index.php?' . http_build_query(array_merge(['cl' => 'billstack_api', 'fnc' => $action, 'skipSession' => '1'], $query));
    $headers = ['Accept: application/json'];
    if ($key === false) {
        $headers[] = 'X-Billstack-Key: ' . $bs['key'];
    } elseif (is_string($key)) {
        $headers[] = 'X-Billstack-Key: ' . $key;
    }
    $content = $rawBody;
    if ($content === null && $body !== null) {
        $content = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $options = [
        'method' => $method,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 120,
        'protocol_version' => 1.1,
    ];
    if ($content !== null) {
        $headers[] = 'Content-Type: application/json';
        $options['content'] = $content;
    }
    $headers[] = 'Connection: close';
    $options['header'] = implode("\r\n", $headers);

    $responseBody = @file_get_contents($url, false, stream_context_create(['http' => $options]));
    $responseHeaders = isset($http_response_header) ? $http_response_header : [];
    $status = 0;
    if (isset($responseHeaders[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', $responseHeaders[0], $match)) {
        $status = (int) $match[1];
    }
    $responseBody = $responseBody === false ? '' : $responseBody;

    return [
        'status' => $status,
        'headers' => $responseHeaders,
        'body' => $responseBody,
        'json' => json_decode($responseBody, true),
        'request' => $method . ' ' . $action,
    ];
}

function bs_is_json_response(array $response)
{
    foreach ($response['headers'] as $header) {
        if (stripos($header, 'Content-Type:') === 0) {
            return stripos($header, 'application/json; charset=utf-8') !== false;
        }
    }

    return false;
}

function bs_expect_error(array $response, $status, $code, $label)
{
    bs_check(
        $response['status'] === $status && is_array($response['json']) && isset($response['json']['error']) && $response['json']['error'] === $code,
        "$label answers $status $code (got {$response['status']} " . substr($response['body'], 0, 120) . ')'
    );
    bs_check(bs_is_json_response($response), "$label is JSON with charset utf-8");
}

function bs_fixture(array $bs, $relativePath, array $response)
{
    $file = $bs['fixtures_dir'] . '/' . $relativePath;
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, $response['body']);
}

function bs_get_order(array $bs, $orderId)
{
    $response = bs_request($bs, 'GET', 'order', ['id' => $orderId]);

    return is_array($response['json']) && isset($response['json']['order']) ? $response['json']['order'] : null;
}

function bs_db_value(PDO $pdo, $sql, array $params)
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $value = $statement->fetchColumn();

    return $value === false ? null : (string) $value;
}

/**
 * @return array[]
 */
function bs_rows(PDO $pdo, $sql, array $params)
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchAll();
}

/**
 * The orders of a list answer with this id.
 *
 * @return array[]
 */
function bs_listed_orders(array $response, $orderId)
{
    $orders = is_array($response['json']) && isset($response['json']['orders']) ? $response['json']['orders'] : [];

    return array_values(array_filter($orders, function (array $order) use ($orderId) {
        return $order['id'] === $orderId;
    }));
}

/**
 * Complete oxorder rows.
 *
 * @param string[] $orderIds
 */
function bs_order_rows(PDO $pdo, array $orderIds)
{
    $placeholders = implode(', ', array_fill(0, count($orderIds), '?'));

    return bs_rows($pdo, 'SELECT * FROM oxorder WHERE OXID IN (' . $placeholders . ') ORDER BY OXID', $orderIds);
}

/**
 * Sets the four times of an order, given in Unix seconds; null stores OXID's empty date. The
 * DATETIME columns are written like OXID does, with date() in PHP's time zone. OXTIMESTAMP is
 * always named, otherwise MySQL would set it to the current time.
 */
function bs_set_order_times(PDO $pdo, $orderId, $timestamp, $ordered, $paid, $sent)
{
    $dates = [];
    foreach ([$ordered, $paid, $sent] as $time) {
        $dates[] = $time === null ? '0000-00-00 00:00:00' : date('Y-m-d H:i:s', $time);
    }
    $sql = 'UPDATE oxorder SET OXTIMESTAMP = ' . ($timestamp === null ? "'0000-00-00 00:00:00'" : 'FROM_UNIXTIME(' . (int) $timestamp . ')')
        . ', OXORDERDATE = ?, OXPAID = ?, OXSENDDATE = ? WHERE OXID = ?';
    $pdo->prepare($sql)->execute(array_merge($dates, [$orderId]));
}

function bs_utc($time)
{
    return gmdate('Y-m-d\TH:i:s\Z', $time);
}

/**
 * Content checksums of the tables a GET must leave alone.
 */
function bs_checksums(PDO $pdo)
{
    return $pdo->query('CHECKSUM TABLE oxseo, oxseohistory, oxobject2seodata, oxobject2category')->fetchAll();
}

/**
 * Every stored row product_update can touch for one article, by table.
 */
function bs_listing_state(PDO $pdo, $articleId)
{
    return [
        'oxarticles' => bs_rows($pdo, 'SELECT * FROM oxarticles WHERE OXID = ?', [$articleId]),
        'oxartextends' => bs_rows($pdo, 'SELECT * FROM oxartextends WHERE OXID = ?', [$articleId]),
        'oxseo' => bs_rows($pdo, 'SELECT * FROM oxseo WHERE OXOBJECTID = ? ORDER BY OXLANG, OXPARAMS', [$articleId]),
        'oxobject2seodata' => bs_rows($pdo, 'SELECT * FROM oxobject2seodata WHERE OXOBJECTID = ? ORDER BY OXLANG', [$articleId]),
        'oxobject2category' => bs_rows($pdo, 'SELECT * FROM oxobject2category WHERE OXOBJECTID = ? ORDER BY OXID', [$articleId]),
    ];
}

function bs_without_timestamps(array $state)
{
    foreach ($state as $table => $rows) {
        foreach (array_keys($rows) as $index) {
            unset($state[$table][$index]['OXTIMESTAMP']);
        }
    }

    return $state;
}

/**
 * @param string[] $tables exactly the tables that may differ, OXTIMESTAMP included
 */
function bs_check_only_changed(array $before, array $after, array $tables, $label, $action = 'product_update')
{
    $changed = [];
    foreach ($before as $table => $rows) {
        if ($rows !== $after[$table]) {
            $changed[] = $table;
        }
    }
    bs_check(
        $changed === $tables,
        "$action, $label: changed " . ($tables === [] ? 'nothing' : 'only ' . implode(', ', $tables))
        . ($changed === $tables ? '' : ' (changed: ' . ($changed === [] ? 'nothing' : implode(', ', $changed)) . ')')
    );
}

/**
 * Sends product_update, stores the answer as a fixture and compares it with `product`.
 *
 * @return array the answered product; every key null when the call failed
 */
function bs_update(array $bs, $fixture, array $body)
{
    $keys = [
        'id', 'title', 'short_description', 'long_description', 'stock_flag', 'updated_at',
        'categories', 'main_category_id', 'seo_url', 'seo_keywords', 'seo_description',
    ];
    $response = bs_request($bs, 'POST', 'product_update', [], $body);
    bs_fixture($bs, "product_update/$fixture.json", $response);
    $ok = $response['status'] === 200 && is_array($response['json']) && isset($response['json']['product']);
    bs_check($ok, "product_update $fixture answers 200" . ($ok ? '' : " (got {$response['status']} " . substr($response['body'], 0, 120) . ')'));
    if (!$ok) {
        return array_merge(array_fill_keys($keys, null), ['price' => null, 'categories' => []]);
    }
    $product = $response['json']['product'];
    $read = bs_request($bs, 'GET', 'product', ['id' => $body['id']]);
    $item = is_array($read['json']) && isset($read['json']['product']) ? $read['json']['product'] : [];
    $different = [];
    foreach ($keys as $key) {
        if (!array_key_exists($key, $product) || !array_key_exists($key, $item) || $product[$key] !== $item[$key]) {
            $different[] = $key;
        }
    }
    bs_check($different === [], "product_update $fixture answers what product reads afterwards" . ($different ? ' (differs: ' . implode(', ', $different) . ')' : ''));

    return $product;
}

/**
 * A shop page by its SEO URL, without following redirects.
 */
function bs_shop_page(array $bs, $seoUrl)
{
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 120,
        'protocol_version' => 1.1,
        'header' => 'Connection: close',
    ]]);
    @file_get_contents($bs['base_url'] . '/' . $seoUrl, false, $context);
    $page = ['status' => 0, 'location' => ''];
    foreach (isset($http_response_header) ? $http_response_header : [] as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match)) {
            $page['status'] = (int) $match[1];
        } elseif (stripos($header, 'Location:') === 0) {
            $page['location'] = trim(substr($header, 9));
        }
    }

    return $page;
}

function bs_check_redirect(array $bs, $oldUrl, $newUrl, $label)
{
    $page = bs_shop_page($bs, $oldUrl);
    bs_check(
        $page['status'] === 301 && $page['location'] === $bs['base_url'] . '/' . $newUrl,
        "$label answers 301 to the new one ($oldUrl -> $newUrl" . ($page['status'] === 301 ? '' : ", got HTTP {$page['status']}") . ", Location {$page['location']})"
    );
}

/**
 * Complete oxarticles rows by OXID.
 */
function bs_article_rows(PDO $pdo, array $ids)
{
    $statement = $pdo->prepare('SELECT * FROM oxarticles WHERE OXID IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
    $statement->execute(array_values($ids));
    $rows = [];
    foreach ($statement->fetchAll() as $row) {
        $rows[$row['OXID']] = $row;
    }

    return $rows;
}

/**
 * product_update may change only the sent columns, OXTIMESTAMP, and the columns OXID itself
 * maintains on Article::save()/onChange(): the variant aggregates (_setVarMinMaxPrice,
 * _onChangeUpdateStock, _onChangeUpdateVarCount) and the four parent-dependent flags
 * (_assignParentDependFields, _updateParentDependFields).
 */
function bs_check_written_columns(PDO $pdo, array $rowsBefore, $articleId, array $sentColumns, $label, $action = 'product_update')
{
    $maintained = [
        'OXTIMESTAMP', 'OXVARMINPRICE', 'OXVARMAXPRICE', 'OXVARSTOCK', 'OXVARCOUNT',
        'OXNONMATERIAL', 'OXFREESHIPPING', 'OXISDOWNLOADABLE', 'OXSHOWCUSTOMAGREEMENT',
    ];
    $after = bs_article_rows($pdo, [$articleId]);
    if (!isset($rowsBefore[$articleId], $after[$articleId])) {
        bs_check(false, "$action $label: row $articleId found before and after");

        return;
    }
    $changed = [];
    foreach ($after[$articleId] as $column => $value) {
        if (!array_key_exists($column, $rowsBefore[$articleId]) || $rowsBefore[$articleId][$column] !== $value) {
            $changed[] = $column;
        }
    }
    $unexpected = array_values(array_diff($changed, $sentColumns, $maintained));
    $notWritten = array_values(array_diff($sentColumns, $changed));
    bs_check($unexpected === [], "$action $label: no column besides the sent ones changed" . ($unexpected ? ' (also changed: ' . implode(', ', $unexpected) . ')' : ''));
    bs_check($notWritten === [], "$action $label: every sent column changed" . ($notWritten ? ' (unchanged: ' . implode(', ', $notWritten) . ')' : ''));
    $GLOBALS['bs_findings'][] = "**$action, $label.** Changed oxarticles columns of $articleId: "
        . ($changed === [] ? 'none' : '`' . implode('`, `', $changed) . '`') . '.';
}

function bs_mail_count(array $bs)
{
    usleep(300000);
    $files = glob($bs['mail_dir'] . '/*.eml');

    return is_array($files) ? count($files) : 0;
}

function bs_last_mail(array $bs)
{
    $files = glob($bs['mail_dir'] . '/*.eml');
    if (!is_array($files) || $files === []) {
        return null;
    }
    sort($files);

    return file_get_contents($files[count($files) - 1]);
}

function bs_cents($money)
{
    if (!is_string($money) || !preg_match('/^(-?)(\d+)\.(\d{2})$/', $money, $match)) {
        return null;
    }
    $cents = (int) $match[2] * 100 + (int) $match[3];

    return $match[1] === '-' ? -$cents : $cents;
}

function bs_check_money_format(array $order, $label)
{
    $values = [
        $order['totals']['order_sum'], $order['totals']['brut_sum'], $order['totals']['net_sum'],
        $order['totals']['voucher_discount'], $order['totals']['discount'],
        $order['totals']['vat_amount_1'], $order['totals']['vat_amount_2'],
        $order['delivery']['cost'], $order['payment']['cost'], $order['wrapping']['cost'], $order['gift_card']['cost'],
    ];
    foreach ($order['lines'] as $line) {
        $values[] = $line['unit_price_gross'];
        $values[] = $line['unit_price_net'];
        $values[] = $line['line_gross'];
        $values[] = $line['line_net'];
        $values[] = $line['line_vat'];
    }
    $bad = [];
    foreach ($values as $value) {
        if (bs_cents($value) === null) {
            $bad[] = var_export($value, true);
        }
    }
    bs_check($bad === [], "$label: every amount is a string with two decimals" . ($bad ? ' (' . implode(', ', $bad) . ')' : ''));
}

/**
 * Lines + extra costs - discounts against OXTOTALORDERSUM, in cents.
 */
function bs_money_identity(array $order)
{
    $activeLines = 0;
    $allLines = 0;
    $lineVatByRate = [];
    $activeLineNet = 0;
    foreach ($order['lines'] as $line) {
        $allLines += bs_cents($line['line_gross']);
        if (!$line['cancelled']) {
            $activeLines += bs_cents($line['line_gross']);
            $activeLineNet += bs_cents($line['line_net']);
            $rate = (string) $line['vat_rate'];
            $lineVatByRate[$rate] = (isset($lineVatByRate[$rate]) ? $lineVatByRate[$rate] : 0) + bs_cents($line['line_vat']);
        }
    }
    $costs = bs_cents($order['delivery']['cost']) + bs_cents($order['payment']['cost'])
        + bs_cents($order['wrapping']['cost']) + bs_cents($order['gift_card']['cost']);
    $discounts = bs_cents($order['totals']['voucher_discount']) + bs_cents($order['totals']['discount']);
    $total = bs_cents($order['totals']['order_sum']);
    $brutSum = bs_cents($order['totals']['brut_sum']);

    // Which lines the header's OXTOTALBRUTSUM was calculated from.
    if ($activeLines === $allLines) {
        $basis = $allLines === $brutSum ? 'lines' : 'none';
    } elseif ($activeLines === $brutSum) {
        $basis = 'non_cancelled';
    } elseif ($allLines === $brutSum) {
        $basis = 'all';
    } else {
        $basis = 'none';
    }

    return [
        'header_delta' => $brutSum + $costs - $discounts - $total,
        'basis' => $basis,
        'trans_status' => $order['trans_status'],
        'cancelled' => $order['cancelled'],
        'is_net_mode' => $order['is_net_mode'],
        'lines_active' => $activeLines,
        'lines_all' => $allLines,
        'lines_active_net' => $activeLineNet,
        'costs' => $costs,
        'discounts' => $discounts,
        'order_sum' => $total,
        'brut_sum' => bs_cents($order['totals']['brut_sum']),
        'net_sum' => bs_cents($order['totals']['net_sum']),
        'delta_active' => $activeLines + $costs - $discounts - $total,
        'delta_all' => $allLines + $costs - $discounts - $total,
        'line_vat_by_rate' => $lineVatByRate,
        'header_vat' => [
            (string) $order['totals']['vat_rate_1'] => bs_cents($order['totals']['vat_amount_1']),
            (string) $order['totals']['vat_rate_2'] => bs_cents($order['totals']['vat_amount_2']),
        ],
    ];
}

function bs_eur($cents)
{
    if ($cents === null) {
        return 'n/a';
    }
    $sign = $cents < 0 ? '-' : '';
    $cents = abs($cents);

    return $sign . intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
}

/**
 * Money columns whose stored double has more than two decimals.
 */
function bs_raw_precision(PDO $pdo, $orderId)
{
    $found = [];
    $headerColumns = ['OXTOTALNETSUM', 'OXTOTALBRUTSUM', 'OXTOTALORDERSUM', 'OXARTVATPRICE1', 'OXARTVATPRICE2', 'OXDELCOST', 'OXPAYCOST', 'OXWRAPCOST', 'OXGIFTCARDCOST', 'OXDISCOUNT', 'OXVOUCHERDISCOUNT'];
    $statement = $pdo->prepare('SELECT ' . implode(', ', $headerColumns) . ' FROM oxorder WHERE OXID = ?');
    $statement->execute([$orderId]);
    $row = $statement->fetch();
    if ($row) {
        foreach ($headerColumns as $column) {
            if (abs((float) $row[$column] - round((float) $row[$column], 2)) > 0.0000001) {
                $found[] = "oxorder.$column=" . $row[$column];
            }
        }
    }
    $lineColumns = ['OXNETPRICE', 'OXBRUTPRICE', 'OXVATPRICE', 'OXPRICE', 'OXBPRICE', 'OXNPRICE'];
    $statement = $pdo->prepare('SELECT OXARTNUM, ' . implode(', ', $lineColumns) . ' FROM oxorderarticles WHERE OXORDERID = ?');
    $statement->execute([$orderId]);
    foreach ($statement->fetchAll() as $line) {
        foreach ($lineColumns as $column) {
            if (abs((float) $line[$column] - round((float) $line[$column], 2)) > 0.0000001) {
                $found[] = $line['OXARTNUM'] . '.' . $column . '=' . $line[$column];
            }
        }
    }

    return $found;
}

function bs_write_findings(array $bs, PDO $pdo, array $setup, array $scenarios, array $moneyRows)
{
    $out = [];
    $out[] = '# Findings OXID ' . $bs['oxid_version'];
    $out[] = '';
    $out[] = 'Measured by `tests/ci/contract-test.php` against a fresh OXID CE shop with demo data. Amounts in EUR, deltas in cents.';
    $out[] = '';
    $out[] = '## Shop';
    $out[] = '';
    $out[] = '- PHP ' . PHP_VERSION . ', shop settings at seed time: `' . json_encode($setup['config'], JSON_UNESCAPED_SLASHES) . '`';
    $activation = $bs['state_dir'] . '/activation.txt';
    $out[] = '- Module activation: ' . (is_file($activation) ? trim(file_get_contents($activation)) : 'not recorded');
    $out[] = '';
    $out[] = '## Money identity per scenario';
    $out[] = '';
    $out[] = 'Header rule: order_sum = brut_sum + delivery + payment + wrapping + gift card - voucher_discount - discount ("header delta").';
    $out[] = 'brut_sum is the sum of line_gross over the lines the header was last calculated with ("header counts"):';
    $out[] = '`lines` = no cancelled line, `non_cancelled` = cancelled lines left out, `all` = cancelled lines still included.';
    $out[] = '';
    $out[] = '| scenario | trans_status | order cancelled | net mode | lines (non-cancelled) | lines (all) | brut_sum | costs | discounts | order_sum | header delta | header counts |';
    $out[] = '|---|---|---|---|---|---|---|---|---|---|---|---|';
    foreach ($moneyRows as $name => $row) {
        $out[] = sprintf(
            '| %s | %s | %s | %s | %s | %s | %s | %s | %s | %s | %d | %s |',
            $name,
            $row['trans_status'],
            $row['cancelled'] ? 'yes' : 'no',
            $row['is_net_mode'] ? 'yes' : 'no',
            bs_eur($row['lines_active']),
            bs_eur($row['lines_all']),
            bs_eur($row['brut_sum']),
            bs_eur($row['costs']),
            bs_eur($row['discounts']),
            bs_eur($row['order_sum']),
            $row['header_delta'],
            $row['basis']
        );
    }
    $out[] = '';
    $out = array_merge($out, bs_cancel_findings($scenarios, $moneyRows));
    $out[] = '## Stored doubles with more than two decimals';
    $out[] = '';
    foreach ($scenarios as $name => $scenario) {
        $precision = bs_raw_precision($pdo, $scenario['order_id']);
        $out[] = '- ' . $name . ': ' . ($precision === [] ? 'none' : '`' . implode('`, `', $precision) . '`');
    }
    $out[] = '';
    $out[] = '## Questions';
    $out[] = '';

    if (isset($moneyRows['net_mode'])) {
        $row = $moneyRows['net_mode'];
        $out[] = '**Net-mode cents.** Order `net_mode` (blShowNetPrice on, prices entered gross): OXISNETTOMODE=' . ($row['is_net_mode'] ? '1' : '0')
            . ', lines gross ' . bs_eur($row['lines_active']) . ', lines net ' . bs_eur($row['lines_active_net'])
            . ', OXTOTALBRUTSUM ' . bs_eur($row['brut_sum']) . ', OXTOTALNETSUM ' . bs_eur($row['net_sum'])
            . ', OXTOTALORDERSUM ' . bs_eur($row['order_sum']) . ', identity delta ' . $row['delta_active'] . ' cent(s).';
        $out[] = '';
    }
    if (isset($moneyRows['discount'])) {
        $row = $moneyRows['discount'];
        $out[] = '**Discount with several VAT rates.** Order `discount` (10 % basket discount, 19 % and 7 % lines): OXDISCOUNT ' . bs_eur($row['discounts'])
            . ' on the header only; line VAT by rate ' . bs_json($row['line_vat_by_rate']) . ' (lines keep their undiscounted VAT), header VAT slots ' . bs_json($row['header_vat'])
            . '. Identity delta ' . $row['delta_active'] . ' cent(s).';
        $out[] = '';
    }
    if (isset($moneyRows['voucher'])) {
        $row = $moneyRows['voucher'];
        $out[] = '**Voucher with several VAT rates.** Order `voucher` (5.00 absolute): OXVOUCHERDISCOUNT ' . bs_eur($row['discounts'])
            . '; line VAT by rate ' . bs_json($row['line_vat_by_rate']) . ', header VAT slots ' . bs_json($row['header_vat']) . '.';
        $out[] = '';
    }
    if (isset($moneyRows['three_vat_rates'])) {
        $row = $moneyRows['three_vat_rates'];
        $out[] = '**More than two VAT rates on the header.** Order `three_vat_rates` (19 %, 7 %, 0 %): line VAT by rate ' . bs_json($row['line_vat_by_rate'])
            . ', header slots OXARTVAT1/2 with OXARTVATPRICE1/2 ' . bs_json($row['header_vat'])
            . '. A rate that is not in the two header slots exists only on the lines.';
        $out[] = '';
    }
    foreach (['line_cancelled', 'line_cancelled_model_only'] as $name) {
        if (isset($scenarios[$name]['measurements']['header_timestamp_changed'])) {
            $measure = $scenarios[$name]['measurements'];
            $out[] = '**Line cancel vs. header OXTIMESTAMP (' . $measure['flow'] . ').** Header OXTIMESTAMP '
                . ($measure['header_timestamp_changed'] ? 'changed' : 'did NOT change')
                . ' (' . $measure['header_timestamp_before'] . ' -> ' . $measure['header_timestamp_after'] . '), line OXTIMESTAMP '
                . (!empty($measure['line_timestamp_changed']) ? 'changed' : 'did NOT change') . '.';
            $out[] = '';
        }
    }
    $out[] = '**Lifecycle of OXTRANSSTATUS.** Recorded inside Order::finalizeOrder() (insert = value of the first INSERT):';
    $out[] = '';
    foreach ($scenarios as $name => $scenario) {
        $out[] = '- ' . $name . ': `' . implode(' -> ', $scenario['status_log']) . '`, in DB afterwards `' . $scenario['trans_status_final'] . '`, OXORDERNR ' . $scenario['order_number']
            . ($scenario['order_mail_error'] ? ', order mail error: ' . $scenario['order_mail_error'] : '');
    }
    $out[] = '';
    $out[] = '**Console step on 6.1.** See "Module activation" above.';
    $out[] = '';
    foreach ($GLOBALS['bs_findings'] as $line) {
        $out[] = $line;
        $out[] = '';
    }
    $out[] = '## Contract checks';
    $out[] = '';
    $out[] = '- passed: ' . $GLOBALS['bs_passed'] . ', failed: ' . count($GLOBALS['bs_failures']);
    foreach ($GLOBALS['bs_failures'] as $failure) {
        $out[] = '- FAIL: ' . $failure;
    }
    foreach ($GLOBALS['bs_warnings'] as $warning) {
        $out[] = '- warning: ' . $warning;
    }
    $out[] = '';
    $out[] = '## Seed notes';
    $out[] = '';
    foreach ($scenarios as $name => $scenario) {
        if ($scenario['notes'] !== []) {
            $out[] = '- ' . $name . ': ' . implode(' ', $scenario['notes']);
        }
    }

    if (!is_dir(dirname($bs['findings_file']))) {
        mkdir(dirname($bs['findings_file']), 0777, true);
    }
    file_put_contents($bs['findings_file'], implode("\n", $out) . "\n");
}

/**
 * The cancelled-line section of the findings, built only from measured values.
 */
function bs_cancel_findings(array $scenarios, array $moneyRows)
{
    $out = [];
    $out[] = '## Cancelled lines: rebuilding OXTOTALORDERSUM';
    $out[] = '';
    $out[] = '| case | flow | header brut_sum / order_sum before | after | header OXTIMESTAMP | cancelled line OXSTORNO before / after | line amount, gross, net, VAT before | after | header counts |';
    $out[] = '|---|---|---|---|---|---|---|---|---|';
    $keepsAmounts = true;
    foreach (['line_cancelled', 'line_cancelled_model_only'] as $name) {
        if (!isset($scenarios[$name]['measurements']['before'], $scenarios[$name]['measurements']['after'])) {
            continue;
        }
        $measure = $scenarios[$name]['measurements'];
        $before = $measure['before'];
        $after = $measure['after'];
        $lineBefore = bs_line_amounts($before['cancelled_line']);
        $lineAfter = bs_line_amounts($after['cancelled_line']);
        $keepsAmounts = $keepsAmounts && $lineBefore === $lineAfter;
        $out[] = sprintf(
            '| %s | %s | %s / %s | %s / %s | %s | %s / %s | %s | %s | %s |',
            $name,
            $measure['flow'],
            bs_eur(bs_cents(bs_money_text($before['header']['brut_sum']))),
            bs_eur(bs_cents(bs_money_text($before['header']['order_sum']))),
            bs_eur(bs_cents(bs_money_text($after['header']['brut_sum']))),
            bs_eur(bs_cents(bs_money_text($after['header']['order_sum']))),
            $measure['header_timestamp_changed'] ? 'changed' : 'unchanged',
            $before['cancelled_line']['storno'],
            $after['cancelled_line']['storno'],
            $lineBefore,
            $lineAfter,
            isset($moneyRows[$name]) ? $moneyRows[$name]['basis'] : 'n/a'
        );
    }
    if (isset($moneyRows['order_cancelled'])) {
        $row = $moneyRows['order_cancelled'];
        $out[] = sprintf(
            '| order_cancelled | Order::cancelOrder() | n/a | %s / %s | n/a | all lines 1 | n/a | kept (lines all %s) | %s |',
            bs_eur($row['brut_sum']),
            bs_eur($row['order_sum']),
            bs_eur($row['lines_all']),
            $row['basis']
        );
    }
    $out[] = '';

    $headerRuleHolds = true;
    foreach ($moneyRows as $row) {
        $headerRuleHolds = $headerRuleHolds && $row['header_delta'] === 0;
    }
    $basis = function ($name) use ($moneyRows) {
        return isset($moneyRows[$name]) ? $moneyRows[$name]['basis'] : 'n/a';
    };
    $out[] = '**Rule for importers (from the rows above).**';
    $out[] = '';
    $out[] = '- order_sum = brut_sum + delivery + payment + wrapping + gift card - voucher_discount - discount: '
        . ($headerRuleHolds ? 'held for every scenario.' : 'did NOT hold for every scenario, see the table above.');
    $out[] = '- A cancelled line gets OXSTORNO = 1 and ' . ($keepsAmounts ? 'keeps its quantity and all its amounts (nothing is zeroed).' : 'does NOT keep all of its amounts, see the table.');
    $out[] = '- Admin line cancel (storno + recalculateOrder): header counts `' . $basis('line_cancelled') . '`.';
    $out[] = '- OrderArticle::cancelOrderArticle() alone: header counts `' . $basis('line_cancelled_model_only') . '`.';
    $out[] = '- Whole order cancelled (Order::cancelOrder, header OXSTORNO = 1, every line OXSTORNO = 1): header counts `' . $basis('order_cancelled') . '`.';
    $out[] = '- So the line set is not fixed. Rebuild order_sum from the lines with cancelled = false when their line_gross sum equals brut_sum,'
        . ' otherwise from all lines (their sum then equals brut_sum); add delivery, payment, wrapping and gift card, subtract voucher_discount and discount.'
        . ' If neither line sum equals brut_sum, the order was changed in a way this run did not cover.';
    $out[] = '';

    return $out;
}

/**
 * @param mixed $value
 */
function bs_money_text($value)
{
    return number_format(round((float) $value, 2), 2, '.', '');
}

function bs_line_amounts(array $line)
{
    return rtrim(rtrim(number_format((float) $line['amount'], 4, '.', ''), '0'), '.')
        . ' x, ' . bs_money_text($line['line_gross']) . ', ' . bs_money_text($line['line_net']) . ', ' . bs_money_text($line['line_vat']);
}

function bs_json($value)
{
    return '`' . json_encode($value, JSON_UNESCAPED_SLASHES) . '`';
}
