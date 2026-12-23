<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\Cursor;
use Billstack\OxidModule\Core\Db;
use Billstack\OxidModule\Core\Format;

/**
 * Reads orders exactly as stored, without recalculation. Every amount OXID keeps on the
 * header and on the lines is exposed, so the caller can rebuild the money itself.
 */
class OrderReader
{
    const HEADER_COLUMNS = [
        'OXID', 'OXSHOPID', 'OXUSERID', 'OXORDERDATE', 'OXORDERNR',
        'OXBILLCOMPANY', 'OXBILLEMAIL', 'OXBILLFNAME', 'OXBILLLNAME', 'OXBILLSTREET', 'OXBILLSTREETNR',
        'OXBILLADDINFO', 'OXBILLUSTID', 'OXBILLCITY', 'OXBILLCOUNTRYID', 'OXBILLSTATEID', 'OXBILLZIP',
        'OXBILLFON', 'OXBILLFAX', 'OXBILLSAL',
        'OXDELCOMPANY', 'OXDELFNAME', 'OXDELLNAME', 'OXDELSTREET', 'OXDELSTREETNR', 'OXDELADDINFO',
        'OXDELCITY', 'OXDELCOUNTRYID', 'OXDELSTATEID', 'OXDELZIP', 'OXDELFON', 'OXDELFAX', 'OXDELSAL',
        'OXPAYMENTID', 'OXPAYMENTTYPE',
        'OXTOTALNETSUM', 'OXTOTALBRUTSUM', 'OXTOTALORDERSUM',
        'OXARTVAT1', 'OXARTVATPRICE1', 'OXARTVAT2', 'OXARTVATPRICE2',
        'OXDELCOST', 'OXDELVAT', 'OXPAYCOST', 'OXPAYVAT', 'OXWRAPCOST', 'OXWRAPVAT',
        'OXGIFTCARDCOST', 'OXGIFTCARDVAT', 'OXCARDID', 'OXDISCOUNT', 'OXVOUCHERDISCOUNT',
        'OXBILLNR', 'OXBILLDATE', 'OXTRACKCODE', 'OXSENDDATE', 'OXREMARK',
        'OXCURRENCY', 'OXCURRATE', 'OXFOLDER', 'OXTRANSID', 'OXPAYID', 'OXXID', 'OXPAID',
        'OXSTORNO', 'OXTRANSSTATUS', 'OXLANG', 'OXDELTYPE', 'OXISNETTOMODE',
    ];

    const LINE_COLUMNS = [
        'OXID', 'OXORDERID', 'OXAMOUNT', 'OXARTID', 'OXARTNUM', 'OXTITLE', 'OXSHORTDESC', 'OXSELVARIANT',
        'OXNETPRICE', 'OXBRUTPRICE', 'OXVATPRICE', 'OXVAT', 'OXPRICE', 'OXBPRICE', 'OXNPRICE',
        'OXWRAPID', 'OXSTORNO', 'OXISBUNDLE', 'OXPERSPARAM',
    ];

    /** @var string[] */
    private $paymentNames = [];

    /** @var string[] */
    private $deliveryNames = [];

    /**
     * Orders whose change time (see changeTime()) lies after the cursor, oldest change first.
     *
     * Rows changed during the current second are left for the next call, so a row updated
     * later in the same second as the last delivered row can never fall behind the cursor.
     *
     * @return array{orders: array[], next_cursor: string|null, has_more: bool}
     */
    public function changedSince(Cursor $cursor, int $limit, bool $cursorGiven): array
    {
        $ts = self::changeTime();
        $sql = 'SELECT ' . Db::select('o', self::HEADER_COLUMNS) . ', ' . $ts . ' AS bs_changed,'
            . ' bc.OXISOALPHA2 AS bs_bill_iso2, dc.OXISOALPHA2 AS bs_del_iso2'
            . ' FROM oxorder o'
            . ' LEFT JOIN oxcountry bc ON bc.OXID = o.OXBILLCOUNTRYID'
            . ' LEFT JOIN oxcountry dc ON dc.OXID = o.OXDELCOUNTRYID'
            . ' WHERE o.OXSHOPID = ?'
            . ' AND ' . $ts . ' < UNIX_TIMESTAMP()'
            . ' AND (' . $ts . ' > ? OR (' . $ts . ' = ? AND BINARY o.OXID > BINARY ?))'
            . ' ORDER BY bs_changed ASC, BINARY o.OXID ASC'
            . ' LIMIT ' . ((int) $limit + 1);

        $rows = Db::all($sql, [Db::shopId(), $cursor->getTimestamp(), $cursor->getTimestamp(), $cursor->getId()]);
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $next = $cursorGiven ? $cursor->encode() : null;
        if ($rows !== []) {
            $last = $rows[count($rows) - 1];
            $next = (new Cursor((int) $last['bs_changed'], (string) $last['oxid']))->encode();
        }

        return [
            'orders' => $this->hydrate($rows),
            'next_cursor' => $next,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @return array|null
     */
    public function findOne(string $orderId)
    {
        $sql = 'SELECT ' . Db::select('o', self::HEADER_COLUMNS) . ', ' . self::changeTime() . ' AS bs_changed,'
            . ' bc.OXISOALPHA2 AS bs_bill_iso2, dc.OXISOALPHA2 AS bs_del_iso2'
            . ' FROM oxorder o'
            . ' LEFT JOIN oxcountry bc ON bc.OXID = o.OXBILLCOUNTRYID'
            . ' LEFT JOIN oxcountry dc ON dc.OXID = o.OXDELCOUNTRYID'
            . ' WHERE o.OXID = ? AND o.OXSHOPID = ?';
        $row = Db::row($sql, [$orderId, Db::shopId()]);
        if ($row === null) {
            return null;
        }
        $orders = $this->hydrate([$row]);

        return $orders[0];
    }

    /**
     * SQL for the change time of an order (alias o) in whole Unix seconds.
     *
     * OXTIMESTAMP whenever it is filled. Some shops reset it to 0000-00-00 after the checkout,
     * which would keep the order behind every cursor; then the latest of order, payment and send
     * date counts. An empty date counts as 0, and so does a payment or send date in the future:
     * a typing error there would hold the order back until that day.
     */
    private static function changeTime(): string
    {
        $changed = self::seconds('OXTIMESTAMP');
        $ordered = self::localSeconds('OXORDERDATE');
        $paid = self::localSeconds('OXPAID');
        $sent = self::localSeconds('OXSENDDATE');

        return 'IF(' . $changed . ' > 0, ' . $changed . ', GREATEST(0, ' . $ordered
            . ', IF(' . $paid . ' <= UNIX_TIMESTAMP(), ' . $paid . ', 0)'
            . ', IF(' . $sent . ' <= UNIX_TIMESTAMP(), ' . $sent . ', 0)))';
    }

    /**
     * A DATETIME column in Unix seconds, 0 when it is empty.
     *
     * OXID writes these columns with date() in PHP's time zone, UNIX_TIMESTAMP() reads them in
     * the time zone of the MySQL session. The difference between the two current offsets corrects
     * that; it is 0 when both run in the same zone. In the contract run they differ: PHP is in
     * Europe/Berlin, the MySQL container in UTC. With different zones a date from the other side
     * of a daylight saving change comes out one hour off.
     */
    private static function localSeconds(string $column): string
    {
        $seconds = self::seconds($column);

        return 'IF(' . $seconds . ' > 0, ' . $seconds
            . ' + TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) - (' . (int) date('Z') . '), 0)';
    }

    /**
     * UNIX_TIMESTAMP() as a signed integer: the cursor compares for equality, and the time zone
     * correction must not underflow an unsigned value.
     */
    private static function seconds(string $column): string
    {
        return 'CAST(UNIX_TIMESTAMP(o.' . $column . ') AS SIGNED)';
    }

    /**
     * @param array[] $rows
     *
     * @return array[]
     */
    private function hydrate(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $orderIds = [];
        $paymentIds = [];
        $deliveryIds = [];
        foreach ($rows as $row) {
            $orderIds[] = (string) $row['oxid'];
            $paymentIds[] = (string) $row['oxpaymenttype'];
            $deliveryIds[] = (string) $row['oxdeltype'];
        }
        $lines = $this->loadLines($orderIds);
        $vouchers = $this->loadVouchers($orderIds);
        $this->loadNames($paymentIds, $deliveryIds);

        $orders = [];
        foreach ($rows as $row) {
            $id = (string) $row['oxid'];
            $orders[] = $this->mapOrder(
                $row,
                isset($lines[$id]) ? $lines[$id] : [],
                isset($vouchers[$id]) ? $vouchers[$id] : []
            );
        }

        return $orders;
    }

    private function mapOrder(array $row, array $lines, array $vouchers): array
    {
        $paymentType = (string) $row['oxpaymenttype'];
        $deliveryType = (string) $row['oxdeltype'];
        $deliveryStreet = trim((string) $row['oxdelstreet']);
        $deliveryCity = trim((string) $row['oxdelcity']);

        return [
            'id' => (string) $row['oxid'],
            'order_number' => (int) $row['oxordernr'],
            'shop_id' => (int) $row['oxshopid'],
            'user_id' => Format::text($row['oxuserid']),
            'language' => (int) $row['oxlang'],
            'order_date' => Format::dateTimeUtc($row['oxorderdate']),
            'updated_at' => Format::epochUtc($row['bs_changed']),
            'trans_status' => Format::text($row['oxtransstatus']),
            'cancelled' => Format::flag($row['oxstorno']),
            'folder' => Format::text($row['oxfolder']),
            'paid_at' => Format::dateTimeUtc($row['oxpaid']),
            'shipped_at' => Format::dateTimeUtc($row['oxsenddate']),
            'tracking_code' => Format::text($row['oxtrackcode']),
            'tracking_codes' => TrackingCodes::split((string) $row['oxtrackcode']),
            'is_net_mode' => Format::flag($row['oxisnettomode']),
            'currency' => Format::text($row['oxcurrency']),
            'currency_rate' => Format::decimal($row['oxcurrate'], 6),
            'remark' => Format::text($row['oxremark']),
            'bill_number' => Format::text($row['oxbillnr']),
            'bill_date' => Format::date($row['oxbilldate']),
            'totals' => [
                'order_sum' => Format::money($row['oxtotalordersum']),
                'brut_sum' => Format::money($row['oxtotalbrutsum']),
                'net_sum' => Format::money($row['oxtotalnetsum']),
                'voucher_discount' => Format::money($row['oxvoucherdiscount']),
                'discount' => Format::money($row['oxdiscount']),
                'vat_rate_1' => Format::rate($row['oxartvat1']),
                'vat_amount_1' => Format::money($row['oxartvatprice1']),
                'vat_rate_2' => Format::rate($row['oxartvat2']),
                'vat_amount_2' => Format::money($row['oxartvatprice2']),
            ],
            'delivery' => [
                'type' => $deliveryType,
                'name' => isset($this->deliveryNames[$deliveryType]) ? $this->deliveryNames[$deliveryType] : null,
                'cost' => Format::money($row['oxdelcost']),
                'vat_rate' => Format::rate($row['oxdelvat']),
            ],
            'payment' => [
                'type' => $paymentType,
                'name' => isset($this->paymentNames[$paymentType]) ? $this->paymentNames[$paymentType] : null,
                'cost' => Format::money($row['oxpaycost']),
                'vat_rate' => Format::rate($row['oxpayvat']),
                'user_payment_id' => Format::text($row['oxpaymentid']),
                'transaction_id' => Format::text($row['oxtransid']),
                'pay_id' => Format::text($row['oxpayid']),
                'xid' => Format::text($row['oxxid']),
            ],
            'wrapping' => [
                'cost' => Format::money($row['oxwrapcost']),
                'vat_rate' => Format::rate($row['oxwrapvat']),
            ],
            'gift_card' => [
                'id' => Format::text($row['oxcardid']),
                'cost' => Format::money($row['oxgiftcardcost']),
                'vat_rate' => Format::rate($row['oxgiftcardvat']),
            ],
            'vouchers' => $vouchers,
            'billing_address' => [
                'email' => Format::text($row['oxbillemail']),
                'company' => Format::text($row['oxbillcompany']),
                'salutation' => Format::text($row['oxbillsal']),
                'first_name' => Format::text($row['oxbillfname']),
                'last_name' => Format::text($row['oxbilllname']),
                'street' => Format::text($row['oxbillstreet']),
                'street_number' => Format::text($row['oxbillstreetnr']),
                'additional_info' => Format::text($row['oxbilladdinfo']),
                'zip' => Format::text($row['oxbillzip']),
                'city' => Format::text($row['oxbillcity']),
                'country_iso2' => Format::nullableText($row['bs_bill_iso2']),
                'state_id' => Format::text($row['oxbillstateid']),
                'phone' => Format::text($row['oxbillfon']),
                'fax' => Format::text($row['oxbillfax']),
                'vat_id' => Format::text($row['oxbillustid']),
            ],
            'has_delivery_address' => $deliveryStreet !== '' || $deliveryCity !== '',
            'delivery_address' => [
                'company' => Format::text($row['oxdelcompany']),
                'salutation' => Format::text($row['oxdelsal']),
                'first_name' => Format::text($row['oxdelfname']),
                'last_name' => Format::text($row['oxdellname']),
                'street' => Format::text($row['oxdelstreet']),
                'street_number' => Format::text($row['oxdelstreetnr']),
                'additional_info' => Format::text($row['oxdeladdinfo']),
                'zip' => Format::text($row['oxdelzip']),
                'city' => Format::text($row['oxdelcity']),
                'country_iso2' => Format::nullableText($row['bs_del_iso2']),
                'state_id' => Format::text($row['oxdelstateid']),
                'phone' => Format::text($row['oxdelfon']),
                'fax' => Format::text($row['oxdelfax']),
            ],
            'lines' => $lines,
        ];
    }

    /**
     * @param string[] $orderIds
     *
     * @return array[] lines grouped by order id
     */
    private function loadLines(array $orderIds): array
    {
        $sql = 'SELECT ' . Db::select('a', self::LINE_COLUMNS)
            . ' FROM oxorderarticles a'
            . ' WHERE a.OXORDERID IN (' . Db::placeholders(count($orderIds)) . ')'
            . ' ORDER BY a.OXORDERID ASC, BINARY a.OXID ASC';

        $grouped = [];
        foreach (Db::all($sql, $orderIds) as $row) {
            $grouped[(string) $row['oxorderid']][] = [
                'id' => (string) $row['oxid'],
                'article_id' => Format::text($row['oxartid']),
                'article_number' => Format::text($row['oxartnum']),
                'title' => Format::text($row['oxtitle']),
                'short_description' => Format::text($row['oxshortdesc']),
                'variant_selection' => Format::text($row['oxselvariant']),
                'amount' => Format::quantity($row['oxamount']),
                'unit_price_gross' => Format::money($row['oxbprice']),
                'unit_price_net' => Format::money($row['oxnprice']),
                'line_gross' => Format::money($row['oxbrutprice']),
                'line_net' => Format::money($row['oxnetprice']),
                'line_vat' => Format::money($row['oxvatprice']),
                'vat_rate' => Format::rate($row['oxvat']),
                'base_price' => Format::money($row['oxprice']),
                'wrap_id' => Format::text($row['oxwrapid']),
                'is_bundle' => Format::flag($row['oxisbundle']),
                'cancelled' => Format::flag($row['oxstorno']),
                'personalization' => Personalization::entries($row['oxpersparam']),
            ];
        }

        return $grouped;
    }

    /**
     * @param string[] $orderIds
     *
     * @return array[] vouchers grouped by order id
     */
    private function loadVouchers(array $orderIds): array
    {
        $sql = 'SELECT v.OXID AS oxid, v.OXORDERID AS oxorderid, v.OXVOUCHERNR AS oxvouchernr,'
            . ' v.OXVOUCHERSERIEID AS oxvoucherserieid, v.OXDISCOUNT AS oxdiscount'
            . ' FROM oxvouchers v'
            . ' WHERE v.OXORDERID IN (' . Db::placeholders(count($orderIds)) . ')'
            . ' ORDER BY v.OXORDERID ASC, BINARY v.OXID ASC';

        $grouped = [];
        foreach (Db::all($sql, $orderIds) as $row) {
            $grouped[(string) $row['oxorderid']][] = [
                'number' => Format::text($row['oxvouchernr']),
                'series_id' => Format::text($row['oxvoucherserieid']),
                'discount' => $row['oxdiscount'] === null ? null : Format::money($row['oxdiscount']),
            ];
        }

        return $grouped;
    }

    /**
     * Payment and delivery set titles in the base language, cached for the request.
     *
     * @param string[] $paymentIds
     * @param string[] $deliveryIds
     */
    private function loadNames(array $paymentIds, array $deliveryIds)
    {
        $paymentIds = array_values(array_diff(array_unique(array_filter($paymentIds, 'strlen')), array_keys($this->paymentNames)));
        if ($paymentIds !== []) {
            $sql = 'SELECT p.OXID AS oxid, p.OXDESC AS name FROM ' . Db::view('oxpayments') . ' p'
                . ' WHERE p.OXID IN (' . Db::placeholders(count($paymentIds)) . ')';
            foreach (Db::all($sql, $paymentIds) as $row) {
                $this->paymentNames[(string) $row['oxid']] = (string) $row['name'];
            }
        }

        $deliveryIds = array_values(array_diff(array_unique(array_filter($deliveryIds, 'strlen')), array_keys($this->deliveryNames)));
        if ($deliveryIds !== []) {
            $sql = 'SELECT d.OXID AS oxid, d.OXTITLE AS name FROM ' . Db::view('oxdeliveryset') . ' d'
                . ' WHERE d.OXID IN (' . Db::placeholders(count($deliveryIds)) . ')';
            foreach (Db::all($sql, $deliveryIds) as $row) {
                $this->deliveryNames[(string) $row['oxid']] = (string) $row['name'];
            }
        }
    }
}
