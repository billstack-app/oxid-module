<?php

/**
 * CI only: seeds the contract-run shop through OXID's own models and checkout logic.
 *
 * Usage:
 *   php seed.php <shop-dir> <state-dir> setup            articles, variants, categories, SEO data, buyer, vouchers
 *   php seed.php <shop-dir> <state-dir> scenario <name>  one order per process (fresh registry caches)
 *   php seed.php <shop-dir> <state-dir> api-key          prints the module's API key
 *
 * Every scenario writes <state-dir>/scenario-<name>.json for the contract test.
 * Buyer data uses the reserved example.invalid domain.
 *
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

if ($argc < 4) {
    fwrite(STDERR, "usage: php seed.php <shop-dir> <state-dir> setup|scenario <name>|api-key\n");
    exit(2);
}

$shopDir = rtrim($argv[1], '/');
$stateDir = rtrim($argv[2], '/');
$command = $argv[3];

require $shopDir . '/source/bootstrap.php';
require __DIR__ . '/lib/SeedOrder.php';

const BS_USER_ID = 'bsseeduser000000000000000000001';
const BS_ADDRESS_ID = 'bsseedaddress0000000000000000001';
const BS_ART_19 = 'bsseedart19';
const BS_ART_07 = 'bsseedart07';
const BS_ART_00 = 'bsseedart00';
const BS_VAR_PARENT = 'bsseedvarparent';
const BS_VAR_S = 'bsseedvars';
const BS_VAR_M = 'bsseedvarm';
const BS_ART_CUP = 'bsseedcup';
const BS_ART_PLAIN = 'bsseedplain';
const BS_CAT_CUPS = 'bsseedcatcups';
const BS_CAT_KIDS = 'bsseedcatkids';
const BS_CAT_GIFTS = 'bsseedcatgifts';
const BS_CAT_ARCHIVE = 'bsseedcatarchive';
const BS_CAT_PRICE = 'bsseedcatprice';
const BS_VOUCHER_SERIES = 'bsseedvoucherseries5';
const BS_DISCOUNT_ID = 'bsseeddiscount10';
const BS_DELIVERY_SET = 'oxidstandard';
const BS_WRAP_ID = '81b40cf210343d625.49755120';
const BS_CARD_ID = '81b40cf0cd383d3a9.70988998';

if (!is_dir($stateDir)) {
    mkdir($stateDir, 0777, true);
}

try {
    switch ($command) {
        case 'setup':
            bs_setup($stateDir);
            break;
        case 'scenario':
            if (!isset($argv[4])) {
                throw new InvalidArgumentException('scenario name missing');
            }
            bs_run_scenario($argv[4], $stateDir);
            break;
        case 'api-key':
            $key = \OxidEsales\Eshop\Core\Registry::getConfig()->getShopConfVar('billstackApiKey', null, 'module:billstack_connector');
            echo is_string($key) ? $key : '';
            break;
        default:
            throw new InvalidArgumentException('unknown command ' . $command);
    }
} catch (\Throwable $exception) {
    fwrite(STDERR, get_class($exception) . ': ' . $exception->getMessage() . "\n" . $exception->getTraceAsString() . "\n");
    exit(1);
}

function bs_field($value)
{
    return new \OxidEsales\Eshop\Core\Field($value, \OxidEsales\Eshop\Core\Field::T_RAW);
}

function bs_db()
{
    return \OxidEsales\Eshop\Core\DatabaseProvider::getDb(\OxidEsales\Eshop\Core\DatabaseProvider::FETCH_MODE_ASSOC);
}

function bs_write_state($stateDir, $name, array $data)
{
    file_put_contents($stateDir . '/' . $name . '.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * Header totals, change time and the cancelled line's stored amounts.
 */
function bs_cancel_snapshot($orderId, $lineId)
{
    $header = bs_db()->getRow(
        'SELECT UNIX_TIMESTAMP(OXTIMESTAMP) AS header_timestamp, OXTOTALBRUTSUM AS brut_sum, OXTOTALNETSUM AS net_sum,'
        . ' OXTOTALORDERSUM AS order_sum, OXARTVAT1 AS vat_rate_1, OXARTVATPRICE1 AS vat_amount_1, OXARTVAT2 AS vat_rate_2,'
        . ' OXARTVATPRICE2 AS vat_amount_2, OXDELCOST AS delivery_cost, OXTRANSSTATUS AS trans_status FROM oxorder WHERE OXID = ?',
        [$orderId]
    );
    $line = bs_db()->getRow(
        'SELECT UNIX_TIMESTAMP(OXTIMESTAMP) AS line_timestamp, OXSTORNO AS storno, OXAMOUNT AS amount, OXBRUTPRICE AS line_gross,'
        . ' OXNETPRICE AS line_net, OXVATPRICE AS line_vat FROM oxorderarticles WHERE OXID = ?',
        [$lineId]
    );

    return ['header' => $header, 'cancelled_line' => $line];
}

function bs_cancel_measurements(array $before, array $after, $flow)
{
    return [
        'flow' => $flow,
        'header_timestamp_before' => (int) $before['header']['header_timestamp'],
        'header_timestamp_after' => (int) $after['header']['header_timestamp'],
        'header_timestamp_changed' => (int) $before['header']['header_timestamp'] !== (int) $after['header']['header_timestamp'],
        'line_timestamp_changed' => (int) $before['cancelled_line']['line_timestamp'] !== (int) $after['cancelled_line']['line_timestamp'],
        'before' => $before,
        'after' => $after,
    ];
}

function bs_save_article($id, array $values, $longDescription)
{
    // Lazy loading stays on: then BaseModel::__set registers every field set below for the
    // INSERT/UPDATE, independent of OXID's field-name file cache.
    $article = oxNew(\OxidEsales\Eshop\Application\Model\Article::class);
    $article->setSkipAssign(true);
    if (!$article->load($id)) {
        $article->setId($id);
    }
    foreach ($values as $column => $value) {
        $name = 'oxarticles__' . $column;
        $article->$name = bs_field($value);
    }
    $article->setArticleLongDesc($longDescription);
    $article->save();
}

function bs_save_category($id, $parentId, $title, $active, $priceTo = 0)
{
    $category = oxNew(\OxidEsales\Eshop\Application\Model\Category::class);
    if (!$category->load($id)) {
        $category->setId($id);
    }
    $category->oxcategories__oxparentid = bs_field($parentId);
    $category->oxcategories__oxshopid = bs_field(1);
    $category->oxcategories__oxtitle = bs_field($title);
    $category->oxcategories__oxactive = bs_field($active);
    $category->oxcategories__oxpriceto = bs_field($priceTo);
    $category->save();
}

/**
 * One row of oxobject2category, as Admin\ArticleExtendAjax::addCat() writes it.
 */
function bs_assign_category($articleId, $categoryId, $time)
{
    $assignment = oxNew(\OxidEsales\Eshop\Application\Model\Object2Category::class);
    $assignment->setId(md5($articleId . $categoryId . '1'));
    $assignment->setProductId($articleId);
    $assignment->setCategoryId($categoryId);
    $assignment->oxobject2category__oxtime = bs_field($time);
    $assignment->save();
}

/**
 * Has the shop generate the article's URL, as the first page view does.
 */
function bs_generate_seo_url($articleId)
{
    $article = oxNew(\OxidEsales\Eshop\Application\Model\Article::class);
    if (!$article->load($articleId)) {
        throw new RuntimeException('article missing: ' . $articleId);
    }

    return \OxidEsales\Eshop\Core\Registry::get(\OxidEsales\Eshop\Application\Model\SeoEncoderArticle::class)->getArticleMainUri($article, 0);
}

/**
 * Categories, a customisable article with SEO data, and an article without either.
 */
function bs_setup_listing(array $base)
{
    // The web server must not find URLs of this process in the SEO file cache.
    \OxidEsales\Eshop\Core\Registry::getConfig()->setConfigParam('blEnableSeoCache', false);

    bs_save_category(BS_CAT_CUPS, 'oxrootid', 'Billstack Tassen & Becher', 1);
    bs_save_category(BS_CAT_KIDS, BS_CAT_CUPS, 'Für Kinder', 1);
    bs_save_category(BS_CAT_GIFTS, 'oxrootid', 'Billstack Geschenke', 1);
    bs_save_category(BS_CAT_ARCHIVE, 'oxrootid', 'Billstack Archiv', 0);
    bs_save_category(BS_CAT_PRICE, 'oxrootid', 'Billstack bis 1 Euro', 1, 1);

    bs_save_article(BS_ART_CUP, $base + [
        'oxartnum' => 'BS-SEED-CUP', 'oxean' => '', 'oxtitle' => 'Billstack Namenstasse',
        'oxshortdesc' => 'Seed article, customisable', 'oxprice' => 14.90, 'oxvat' => null,
        'oxstock' => 25, 'oxweight' => 0.4, 'oxisconfigurable' => 1,
    ], '<p>Tasse mit Namen</p>');
    bs_save_article(BS_ART_PLAIN, $base + [
        'oxartnum' => 'BS-SEED-PLAIN', 'oxean' => '', 'oxtitle' => 'Billstack ohne Kategorie',
        'oxshortdesc' => 'Seed article without category and SEO data', 'oxprice' => 1.00, 'oxvat' => null,
        'oxstock' => 5, 'oxweight' => 0,
    ], '');

    bs_assign_category(BS_ART_CUP, BS_CAT_KIDS, 0);
    bs_assign_category(BS_ART_CUP, BS_CAT_GIFTS, time() - 1000);
    bs_assign_category(BS_VAR_PARENT, BS_CAT_GIFTS, 0);

    $urls = [];
    foreach (['cup' => BS_ART_CUP, 'art07' => BS_ART_07, 'var_parent' => BS_VAR_PARENT, 'var_s' => BS_VAR_S] as $name => $articleId) {
        $urls[$name] = bs_generate_seo_url($articleId);
    }

    // Keywords and description through OXID's own encoder, so the table holds what a shop holds.
    $texts = ['keywords' => 'Tasse, Größe & Farbe, "Kinder"', 'description' => 'Für Groß & Klein: eine Tasse mit "Namen" und Oma\'s Gruß'];
    $article = oxNew(\OxidEsales\Eshop\Application\Model\Article::class);
    $article->load(BS_ART_CUP);
    \OxidEsales\Eshop\Core\Registry::get(\OxidEsales\Eshop\Application\Model\SeoEncoderArticle::class)->addSeoEntry(
        BS_ART_CUP,
        1,
        0,
        \OxidEsales\Eshop\Core\Registry::getUtilsUrl()->appendUrl($article->getBaseStdLink(0, true, false), ['cnid' => BS_CAT_KIDS]),
        $urls['cup'],
        'oxarticle',
        0,
        $texts['keywords'],
        $texts['description'],
        BS_CAT_KIDS,
        true
    );

    return [
        'categories' => [
            'cups' => BS_CAT_CUPS, 'kids' => BS_CAT_KIDS, 'gifts' => BS_CAT_GIFTS,
            'archive' => BS_CAT_ARCHIVE, 'price' => BS_CAT_PRICE,
        ],
        'seo_urls' => $urls,
        'seo_texts' => $texts,
    ];
}

function bs_setup($stateDir)
{
    $base = [
        'oxshopid' => 1,
        'oxactive' => 1,
        'oxstockflag' => 1,
        'oxissearch' => 1,
    ];

    bs_save_article(BS_ART_19, $base + [
        'oxartnum' => 'BS-SEED-19', 'oxean' => '4006381333931', 'oxtitle' => 'Billstack Seed 19 %',
        'oxshortdesc' => 'Seed article, standard VAT', 'oxprice' => 10.00, 'oxvat' => null,
        'oxstock' => 100, 'oxweight' => 0.5,
    ], '<p>Seed long description 19 %</p>');
    bs_save_article(BS_ART_07, $base + [
        'oxartnum' => 'BS-SEED-07', 'oxean' => '4006381333948', 'oxtitle' => 'Billstack Seed 7 %',
        'oxshortdesc' => 'Seed article, reduced VAT', 'oxprice' => 5.35, 'oxvat' => 7,
        'oxstock' => 100, 'oxweight' => 0.25,
    ], '<p>Seed long description 7 %</p>');
    bs_save_article(BS_ART_00, $base + [
        'oxartnum' => 'BS-SEED-00', 'oxean' => '', 'oxtitle' => 'Billstack Seed 0 %',
        'oxshortdesc' => 'Seed article, zero VAT', 'oxprice' => 3.00, 'oxvat' => 0,
        'oxstock' => 100, 'oxweight' => 0,
    ], '');
    bs_save_article(BS_VAR_PARENT, $base + [
        'oxartnum' => 'BS-SEED-VAR', 'oxtitle' => 'Billstack Seed Shirt', 'oxshortdesc' => 'Seed variant parent',
        'oxprice' => 11.00, 'oxvat' => null, 'oxstock' => 0, 'oxvarname' => 'Größe', 'oxweight' => 0.2,
        'oxisconfigurable' => 1,
    ], '<p>Parent long description, inherited by the variants</p>');
    bs_save_article(BS_VAR_S, $base + [
        'oxparentid' => BS_VAR_PARENT, 'oxartnum' => 'BS-SEED-VAR-S', 'oxtitle' => '', 'oxshortdesc' => '',
        'oxprice' => 0, 'oxvat' => null, 'oxstock' => 50, 'oxvarselect' => 'S', 'oxsort' => 1,
    ], '');
    bs_save_article(BS_VAR_M, $base + [
        'oxparentid' => BS_VAR_PARENT, 'oxartnum' => 'BS-SEED-VAR-M', 'oxtitle' => '', 'oxshortdesc' => '',
        'oxprice' => 12.50, 'oxvat' => null, 'oxstock' => 50, 'oxvarselect' => 'M', 'oxsort' => 2,
    ], '');

    $listing = bs_setup_listing($base);

    $user = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
    if (!$user->load(BS_USER_ID)) {
        $user->setId(BS_USER_ID);
    }
    $user->oxuser__oxactive = bs_field(1);
    $user->oxuser__oxrights = bs_field('user');
    $user->oxuser__oxshopid = bs_field(1);
    $user->oxuser__oxusername = bs_field('buyer@example.invalid');
    $user->oxuser__oxfname = bs_field('Erika');
    $user->oxuser__oxlname = bs_field('Beispiel');
    $user->oxuser__oxsal = bs_field('MRS');
    $user->oxuser__oxstreet = bs_field('Musterstraße');
    $user->oxuser__oxstreetnr = bs_field('1');
    $user->oxuser__oxzip = bs_field('12345');
    $user->oxuser__oxcity = bs_field('Musterstadt');
    $user->oxuser__oxcountryid = bs_field('a7c40f631fc920687.20179984');
    $user->oxuser__oxboni = bs_field(1000);
    $user->setPassword(bin2hex(random_bytes(12)));
    $user->save();
    $user->addToGroup('oxidnewcustomer');

    $address = oxNew(\OxidEsales\Eshop\Application\Model\Address::class);
    if (!$address->load(BS_ADDRESS_ID)) {
        $address->setId(BS_ADDRESS_ID);
    }
    $address->oxaddress__oxuserid = bs_field(BS_USER_ID);
    $address->oxaddress__oxfname = bs_field('Max');
    $address->oxaddress__oxlname = bs_field('Empfänger');
    $address->oxaddress__oxsal = bs_field('MR');
    $address->oxaddress__oxcompany = bs_field('Beispiel GmbH');
    $address->oxaddress__oxstreet = bs_field('Lieferweg');
    $address->oxaddress__oxstreetnr = bs_field('2');
    $address->oxaddress__oxzip = bs_field('54321');
    $address->oxaddress__oxcity = bs_field('Beispielort');
    $address->oxaddress__oxcountryid = bs_field('a7c40f631fc920687.20179984');
    $address->save();

    $series = oxNew(\OxidEsales\Eshop\Application\Model\VoucherSerie::class);
    if (!$series->load(BS_VOUCHER_SERIES)) {
        $series->setId(BS_VOUCHER_SERIES);
    }
    $series->oxvoucherseries__oxshopid = bs_field(1);
    $series->oxvoucherseries__oxserienr = bs_field('BS-SEED-5EUR');
    $series->oxvoucherseries__oxseriedescription = bs_field('Billstack seed: 5 EUR absolute');
    $series->oxvoucherseries__oxdiscount = bs_field(5.00);
    $series->oxvoucherseries__oxdiscounttype = bs_field('absolute');
    $series->oxvoucherseries__oxbegindate = bs_field(date('Y-m-d H:i:s', time() - 86400));
    $series->oxvoucherseries__oxenddate = bs_field(date('Y-m-d H:i:s', time() + 30 * 86400));
    $series->oxvoucherseries__oxallowsameseries = bs_field(1);
    $series->oxvoucherseries__oxallowotherseries = bs_field(1);
    $series->oxvoucherseries__oxallowuseanother = bs_field(1);
    $series->oxvoucherseries__oxminimumvalue = bs_field(0);
    $series->oxvoucherseries__oxcalculateonce = bs_field(1);
    $series->save();

    for ($index = 1; $index <= 3; $index++) {
        $voucher = oxNew(\OxidEsales\Eshop\Application\Model\Voucher::class);
        $voucherId = 'bsseedvoucher' . $index;
        if (!$voucher->load($voucherId)) {
            $voucher->setId($voucherId);
        }
        $voucher->oxvouchers__oxvouchernr = bs_field('BSSEED5-' . $index);
        $voucher->oxvouchers__oxvoucherserieid = bs_field(BS_VOUCHER_SERIES);
        $voucher->save();
    }

    $stock = bs_db()->getAll(
        'SELECT OXID AS id, OXSTOCK AS stock, OXVARSTOCK AS varstock, OXVARCOUNT AS varcount FROM oxarticles WHERE OXID IN (?, ?, ?)',
        [BS_VAR_PARENT, BS_VAR_S, BS_VAR_M]
    );
    bs_write_state($stateDir, 'setup', [
        'articles' => [
            'art19' => BS_ART_19, 'art07' => BS_ART_07, 'art00' => BS_ART_00,
            'var_parent' => BS_VAR_PARENT, 'var_s' => BS_VAR_S, 'var_m' => BS_VAR_M,
            'cup' => BS_ART_CUP, 'plain' => BS_ART_PLAIN,
        ],
        'listing' => $listing,
        'user_id' => BS_USER_ID,
        'variant_rows_after_setup' => $stock,
        'config' => [
            'blEnterNetPrice' => \OxidEsales\Eshop\Core\Registry::getConfig()->getConfigParam('blEnterNetPrice'),
            'blShowNetPrice' => \OxidEsales\Eshop\Core\Registry::getConfig()->getConfigParam('blShowNetPrice'),
            'blUseStock' => \OxidEsales\Eshop\Core\Registry::getConfig()->getConfigParam('blUseStock'),
            'dDefaultVAT' => \OxidEsales\Eshop\Core\Registry::getConfig()->getConfigParam('dDefaultVAT'),
            'blDeliveryVatOnTop' => \OxidEsales\Eshop\Core\Registry::getConfig()->getConfigParam('blDeliveryVatOnTop'),
            'blPaymentVatOnTop' => \OxidEsales\Eshop\Core\Registry::getConfig()->getConfigParam('blPaymentVatOnTop'),
            'blWrappingVatOnTop' => \OxidEsales\Eshop\Core\Registry::getConfig()->getConfigParam('blWrappingVatOnTop'),
            'timezone' => date_default_timezone_get(),
        ],
    ]);
    echo "setup done\n";
}

/**
 * Places one order through Basket + Order::finalizeOrder, like the checkout's last step.
 */
function bs_place_order(array $options)
{
    $config = \OxidEsales\Eshop\Core\Registry::getConfig();
    $session = \OxidEsales\Eshop\Core\Registry::getSession();

    if (!empty($options['net_mode'])) {
        // B2B display mode: the basket and the order are calculated net (OXISNETTOMODE = 1).
        $config->setConfigParam('blShowNetPrice', true);
    }

    $user = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
    if (!$user->load(BS_USER_ID)) {
        throw new RuntimeException('seed user missing, run setup first');
    }
    $user->setUser($user);
    $session->setVariable('usr', $user->getId());

    $_GET = [];
    $_POST = [];
    $session->deleteVariable('deladrid');
    if (!empty($options['delivery_address'])) {
        $_POST['deladrid'] = BS_ADDRESS_ID;
        $session->setVariable('deladrid', BS_ADDRESS_ID);
    }

    $basket = oxNew(\OxidEsales\Eshop\Application\Model\Basket::class);
    $basket->setBasketUser($user);
    foreach ($options['items'] as $item) {
        $params = null;
        if (isset($item['params'])) {
            // What BasketComponent::toBasket() passes on: the escaped request parameter "persparam".
            $params = $item['params'];
            $config->checkParamSpecialChars($params);
        }
        $basketItem = $basket->addToBasket($item['id'], $item['amount'], null, $params);
        if (!$basketItem) {
            throw new RuntimeException('addToBasket failed for ' . $item['id']);
        }
        if (!empty($item['wrap'])) {
            $basketItem->setWrapping($item['wrap']);
        }
    }
    $basket->setShipping(BS_DELIVERY_SET);
    $basket->setPayment($options['payment']);
    if (!empty($options['card'])) {
        $basket->setCardId($options['card']);
        $basket->setCardMessage('Viel Freude damit.');
    }
    $basket->calculateBasket(true);

    if (!empty($options['voucher'])) {
        $basket->addVoucher($options['voucher']);
        $basket->calculateBasket(true);
        if (count($basket->getVouchers()) !== 1) {
            throw new RuntimeException('voucher ' . $options['voucher'] . ' was not accepted by the basket');
        }
    }

    // The order step posts this hash; Order::validateDeliveryAddress() compares it.
    $addressHash = $user->getEncodedDeliveryAddress();
    if (!empty($options['delivery_address'])) {
        $address = oxNew(\OxidEsales\Eshop\Application\Model\Address::class);
        $address->load(BS_ADDRESS_ID);
        $addressHash .= $address->getEncodedDeliveryAddress();
    }
    $_POST['sDeliveryAddressMD5'] = $addressHash;

    $orderId = \OxidEsales\Eshop\Core\Registry::getUtilsObject()->generateUId();
    $session->setVariable('sess_challenge', $orderId);

    $order = new BillstackSeedOrder();
    $order->abortPayment = !empty($options['abort_payment']);
    $state = null;
    $aborted = false;
    try {
        $state = $order->finalizeOrder($basket, $user);
    } catch (BillstackSeedPaymentAborted $exception) {
        $aborted = true;
    }

    if (!$aborted && $state !== \OxidEsales\Eshop\Application\Model\Order::ORDER_STATE_OK
        && $state !== \OxidEsales\Eshop\Application\Model\Order::ORDER_STATE_MAILINGERROR) {
        throw new RuntimeException('finalizeOrder returned state ' . var_export($state, true));
    }

    $row = bs_db()->getRow('SELECT OXTRANSSTATUS AS trans_status, OXORDERNR AS order_number FROM oxorder WHERE OXID = ?', [$orderId]);

    return [
        'order_id' => $orderId,
        'finalize_state' => $state,
        'payment_aborted' => $aborted,
        'status_log' => $order->statusLog,
        'order_mail_error' => $order->mailError,
        'trans_status_in_db' => $row ? $row['trans_status'] : null,
        'order_number' => $row ? (int) $row['order_number'] : null,
        'net_mode_requested' => !empty($options['net_mode']),
    ];
}

function bs_line_id($orderId, $articleId)
{
    return (string) bs_db()->getOne('SELECT OXID FROM oxorderarticles WHERE OXORDERID = ? AND OXARTID = ?', [$orderId, $articleId]);
}

function bs_run_scenario($name, $stateDir)
{
    $config = \OxidEsales\Eshop\Core\Registry::getConfig();
    $notes = [];
    $measurements = [];

    switch ($name) {
        case 'plain_gross':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'items' => [['id' => BS_ART_19, 'amount' => 2]],
            ]);
            // Payment received, entered like the admin's "Bezahlt am" field.
            $order = oxNew(\OxidEsales\Eshop\Application\Model\Order::class);
            $order->load($result['order_id']);
            $order->oxorder__oxpaid = bs_field(date('Y-m-d H:i:s', \OxidEsales\Eshop\Core\Registry::getUtilsDate()->getTime()));
            $order->oxorder__oxsenddate = bs_field('0000-00-00 00:00:00');
            $order->save();
            $notes[] = 'OXPAID set after checkout through Order::save(), as the admin order form does.';
            break;

        case 'net_mode':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'net_mode' => true,
                'items' => [['id' => BS_ART_19, 'amount' => 3], ['id' => BS_ART_07, 'amount' => 3]],
            ]);
            $notes[] = 'blShowNetPrice = true for this checkout only (prices entered gross, blEnterNetPrice unchanged).';
            break;

        case 'three_vat_rates':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'items' => [['id' => BS_ART_19, 'amount' => 1], ['id' => BS_ART_07, 'amount' => 1], ['id' => BS_ART_00, 'amount' => 1]],
            ]);
            break;

        case 'voucher':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'voucher' => 'BSSEED5-1',
                'items' => [['id' => BS_ART_19, 'amount' => 2], ['id' => BS_ART_07, 'amount' => 2]],
            ]);
            $notes[] = 'Voucher series BS-SEED-5EUR: 5.00 absolute, basket holds 19 % and 7 % lines.';
            break;

        case 'discount':
            $discount = oxNew(\OxidEsales\Eshop\Application\Model\Discount::class);
            if (!$discount->load(BS_DISCOUNT_ID)) {
                $discount->setId(BS_DISCOUNT_ID);
            }
            $discount->oxdiscount__oxshopid = bs_field(1);
            $discount->oxdiscount__oxactive = bs_field(1);
            $discount->oxdiscount__oxtitle = bs_field('Billstack seed 10 %');
            $discount->oxdiscount__oxamount = bs_field(1);
            $discount->oxdiscount__oxamountto = bs_field(999999);
            $discount->oxdiscount__oxprice = bs_field(0);
            $discount->oxdiscount__oxpriceto = bs_field(999999);
            $discount->oxdiscount__oxaddsumtype = bs_field('%');
            $discount->oxdiscount__oxaddsum = bs_field(10);
            $discount->oxdiscount__oxsort = bs_field(99990);
            $discount->save();
            try {
                $result = bs_place_order([
                    'payment' => 'oxidpayadvance',
                    'items' => [['id' => BS_ART_19, 'amount' => 2], ['id' => BS_ART_07, 'amount' => 2]],
                ]);
            } finally {
                $discount->oxdiscount__oxactive = bs_field(0);
                $discount->save();
            }
            $notes[] = 'Basket discount 10 % without article or category assignment (header OXDISCOUNT), deactivated afterwards.';
            break;

        case 'shipping_payment_cost':
            $result = bs_place_order([
                'payment' => 'oxidcashondel',
                'items' => [['id' => BS_ART_19, 'amount' => 1]],
            ]);
            $notes[] = 'Cash on delivery (7.50 payment cost) plus the demo data shipping rule for Germany.';
            break;

        case 'gift_wrapping':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'card' => BS_CARD_ID,
                'items' => [['id' => BS_ART_19, 'amount' => 2, 'wrap' => BS_WRAP_ID]],
            ]);
            $notes[] = 'Demo wrapping "Gelbe Sterne" on the line, demo greeting card "Haifisch" on the order.';
            break;

        case 'line_cancelled':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'items' => [['id' => BS_ART_19, 'amount' => 1], ['id' => BS_ART_07, 'amount' => 2]],
            ]);
            $orderId = $result['order_id'];
            $lineId = bs_line_id($orderId, BS_ART_07);
            $snapshotBefore = bs_cancel_snapshot($orderId, $lineId);
            sleep(2);
            // An admin session never holds this order's id as checkout challenge. Left in place,
            // finalizeOrder() inside recalculateOrder() answers ORDER_STATE_ORDEREXISTS and the
            // recalculation is rolled back (first contract run).
            \OxidEsales\Eshop\Core\Registry::getSession()->deleteVariable('sess_challenge');
            // Same steps as Admin\OrderArticle::storno() in oxideshop_ce 6.3.3 / 6.14.4.
            $orderArticle = oxNew(\OxidEsales\Eshop\Application\Model\OrderArticle::class);
            $orderArticle->load($lineId);
            $orderArticle->oxorderarticles__oxstorno->setValue(1);
            if ($config->getConfigParam('blUseStock')) {
                $orderArticle->updateArticleStock($orderArticle->oxorderarticles__oxamount->value, $config->getConfigParam('blAllowNegativeStock'));
            }
            bs_db()->execute('UPDATE oxorderarticles SET OXSTORNO = ? WHERE OXID = ?', [1, $lineId]);
            $order = oxNew(\OxidEsales\Eshop\Application\Model\Order::class);
            $order->load($orderId);
            $order->recalculateOrder();
            $snapshotAfter = bs_cancel_snapshot($orderId, $lineId);
            if ((string) $snapshotAfter['header']['brut_sum'] === (string) $snapshotBefore['header']['brut_sum']) {
                throw new RuntimeException('recalculateOrder() did not change OXTOTALBRUTSUM, the recalculation did not happen');
            }
            $measurements = bs_cancel_measurements($snapshotBefore, $snapshotAfter, 'admin: OrderArticle storno + Order::recalculateOrder()');
            break;

        case 'line_cancelled_model_only':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'items' => [['id' => BS_ART_19, 'amount' => 1], ['id' => BS_ART_07, 'amount' => 2]],
            ]);
            $orderId = $result['order_id'];
            $lineId = bs_line_id($orderId, BS_ART_07);
            $snapshotBefore = bs_cancel_snapshot($orderId, $lineId);
            sleep(2);
            $orderArticle = oxNew(\OxidEsales\Eshop\Application\Model\OrderArticle::class);
            $orderArticle->load($lineId);
            $orderArticle->cancelOrderArticle();
            $snapshotAfter = bs_cancel_snapshot($orderId, $lineId);
            $measurements = bs_cancel_measurements($snapshotBefore, $snapshotAfter, 'model: OrderArticle::cancelOrderArticle() without recalculation');
            break;

        case 'order_cancelled':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'items' => [['id' => BS_ART_19, 'amount' => 1], ['id' => BS_ART_07, 'amount' => 1]],
            ]);
            $order = oxNew(\OxidEsales\Eshop\Application\Model\Order::class);
            $order->load($result['order_id']);
            $order->cancelOrder();
            $notes[] = 'Cancelled with Order::cancelOrder(), as Admin\OrderList::cancelOrder() does.';
            break;

        case 'variant':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'items' => [['id' => BS_VAR_S, 'amount' => 1], ['id' => BS_VAR_M, 'amount' => 1]],
            ]);
            $notes[] = 'Variant S inherits the parent price (own OXPRICE 0), variant M has its own price.';
            break;

        case 'prepayment_unpaid':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'items' => [['id' => BS_ART_19, 'amount' => 1]],
            ]);
            break;

        case 'payment_aborted':
            $stockBefore = (string) bs_db()->getOne('SELECT OXSTOCK FROM oxarticles WHERE OXID = ?', [BS_ART_19]);
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'abort_payment' => true,
                'items' => [['id' => BS_ART_19, 'amount' => 1]],
            ]);
            $measurements['stock_before'] = $stockBefore;
            $measurements['stock_after'] = (string) bs_db()->getOne('SELECT OXSTOCK FROM oxarticles WHERE OXID = ?', [BS_ART_19]);
            $notes[] = 'Order::_executePayment() interrupted after the order row was saved, like a buyer who leaves an external payment page.';
            $notes[] = 'Stock of the ordered article before/after: ' . $measurements['stock_before'] . ' / ' . $measurements['stock_after'] . '.';
            break;

        case 'delivery_address':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'delivery_address' => true,
                'items' => [['id' => BS_ART_19, 'amount' => 1]],
            ]);
            break;

        case 'personalization':
            $items = [
                ['id' => BS_ART_CUP, 'amount' => 1, 'params' => ['details' => 'Zoë & Jürgen "Größe" <3 \\ O\'Neil']],
                ['id' => BS_ART_CUP, 'amount' => 2, 'params' => ['details' => "Max\nMustermann"]],
                ['id' => BS_ART_07, 'amount' => 1, 'params' => ['details' => 'Lotte', 'Schrift & Farbe' => 'Grün', '2' => 'Zeile 2']],
                ['id' => BS_ART_19, 'amount' => 1],
            ];
            $result = bs_place_order(['payment' => 'oxidpayadvance', 'items' => $items]);
            $measurements['expected'] = [
                [['key' => 'details', 'value' => 'Zoë & Jürgen "Größe" <3 \\ O\'Neil']],
                [['key' => 'details', 'value' => "Max\nMustermann"]],
                [['key' => 'details', 'value' => 'Lotte'], ['key' => 'Schrift & Farbe', 'value' => 'Grün'], ['key' => '2', 'value' => 'Zeile 2']],
                [],
            ];
            $notes[] = 'Lines with OXPERSPARAM as the article page sends it (escaped request parameter): one key, a line break, several keys, none.';
            break;

        case 'personalization_corrupt':
            $result = bs_place_order([
                'payment' => 'oxidpayadvance',
                'items' => [
                    ['id' => BS_ART_CUP, 'amount' => 1, 'params' => ['details' => 'Kaputt']],
                    ['id' => BS_ART_07, 'amount' => 1, 'params' => ['details' => 'Verschachtelt']],
                ],
            ]);
            // Written past the models: a value cut off in the middle, and one with nested parts.
            $values = [
                BS_ART_CUP => 'a:1:{s:7:"details";s:20:"Kapu',
                BS_ART_07 => serialize(['details' => 'Lotte', 'list' => ['a', 'b'], 'object' => new stdClass(), 'empty' => '', 'none' => null, 'number' => 7]),
            ];
            foreach ($values as $articleId => $value) {
                bs_db()->execute('UPDATE oxorderarticles SET OXPERSPARAM = ? WHERE OXID = ?', [$value, bs_line_id($result['order_id'], $articleId)]);
            }
            $measurements['expected'] = [
                [],
                [['key' => 'details', 'value' => 'Lotte'], ['key' => 'number', 'value' => '7']],
            ];
            $notes[] = 'OXPERSPARAM overwritten in the table: one truncated value, one with nested, empty and numeric parts.';
            break;

        default:
            throw new InvalidArgumentException('unknown scenario ' . $name);
    }

    $result['scenario'] = $name;
    $result['notes'] = $notes;
    $result['measurements'] = $measurements;
    $result['trans_status_final'] = (string) bs_db()->getOne('SELECT OXTRANSSTATUS FROM oxorder WHERE OXID = ?', [$result['order_id']]);
    bs_write_state($stateDir, 'scenario-' . $name, $result);
    echo $name . ': ' . $result['order_id'] . ' ' . $result['trans_status_final'] . "\n";
}
