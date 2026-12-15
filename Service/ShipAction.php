<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\ApiException;
use Billstack\OxidModule\Core\Db;
use Billstack\OxidModule\Core\Format;
use Billstack\OxidModule\Core\Http;
use Billstack\OxidModule\Core\Input;
use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Core\Email;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Registry;

/**
 * POST ship: marks an order as shipped the way the OXID admin does ("Jetzt versenden").
 *
 * The first call sets OXSENDDATE and may send the shop's own shipping mail. Every later call
 * only appends a new tracking code and never sends a mail again. With `replaces_tracking_code`
 * the new code takes the place of a cancelled one in OXTRACKCODE; a replacement never sends a
 * mail. The order row is locked while it is read and written, so two parallel calls cannot
 * both count as the first one.
 */
class ShipAction implements Action
{
    const FIELDS = ['order_id', 'tracking_code', 'replaces_tracking_code', 'shipped_at', 'send_mail'];

    public function handle(): array
    {
        $body = Http::jsonBody();
        Input::onlyKeys($body, self::FIELDS);
        $orderId = Input::oxid(isset($body['order_id']) ? $body['order_id'] : null, 'invalid_order_id');
        $trackingCode = $this->trackingCode(isset($body['tracking_code']) ? $body['tracking_code'] : null);
        $replacesCode = $this->replacesTrackingCode(
            isset($body['replaces_tracking_code']) ? $body['replaces_tracking_code'] : null,
            $trackingCode
        );
        $shippedAt = $this->shippedAt(isset($body['shipped_at']) ? $body['shipped_at'] : null);
        $sendMail = $this->sendMail(array_key_exists('send_mail', $body) ? $body['send_mail'] : false);

        $db = Db::connection();
        $db->startTransaction();
        try {
            $outcome = $this->applyLocked($orderId, $trackingCode, $replacesCode, $shippedAt);
            $db->commitTransaction();
        } catch (\Throwable $exception) {
            $db->rollbackTransaction();
            throw $exception;
        }

        $mailSent = false;
        // A replacement never mails: the shipping mail belongs to the first shipment.
        if (!$outcome['already_shipped'] && !$outcome['tracking_replaced'] && $sendMail && $outcome['order'] !== null) {
            $mailSent = $this->sendShippingMail($outcome['order']);
        }

        $stored = Db::row(
            'SELECT OXSENDDATE AS oxsenddate, OXTRACKCODE AS oxtrackcode FROM oxorder WHERE OXID = ? AND OXSHOPID = ?',
            [$orderId, Db::shopId()]
        );
        $storedCodes = $stored === null ? '' : (string) $stored['oxtrackcode'];

        return [
            'order_id' => $orderId,
            'already_shipped' => $outcome['already_shipped'],
            'shipped_at' => $stored === null ? null : Format::dateTimeUtc($stored['oxsenddate']),
            'tracking_code' => $storedCodes,
            'tracking_codes' => TrackingCodes::split($storedCodes),
            'tracking_added' => $outcome['tracking_added'],
            'tracking_replaced' => $outcome['tracking_replaced'],
            'tracking_truncated' => $outcome['tracking_truncated'],
            'mail_requested' => $sendMail,
            'mail_sent' => $mailSent,
        ];
    }

    /**
     * Runs inside the transaction with the order row locked.
     *
     * @throws ApiException
     */
    private function applyLocked(string $orderId, string $trackingCode, string $replacesCode, string $shippedAt): array
    {
        $row = Db::row(
            'SELECT OXSENDDATE AS oxsenddate, OXTRACKCODE AS oxtrackcode, OXSTORNO AS oxstorno,'
            . ' OXTRANSSTATUS AS oxtransstatus FROM oxorder WHERE OXID = ? AND OXSHOPID = ? FOR UPDATE',
            [$orderId, Db::shopId()]
        );
        if ($row === null) {
            throw ApiException::notFound('order_not_found');
        }
        if (Format::flag($row['oxstorno'])) {
            throw ApiException::unprocessable('order_cancelled');
        }
        if ((string) $row['oxtransstatus'] !== 'OK') {
            throw ApiException::unprocessable('order_not_finished', ['trans_status' => (string) $row['oxtransstatus']]);
        }

        $alreadyShipped = !Format::isEmptyDate($row['oxsenddate']);
        $codes = TrackingCodes::split((string) $row['oxtrackcode']);
        $trackingAdded = false;
        $trackingReplaced = false;
        $trackingTruncated = false;
        $joined = TrackingCodes::join($codes);
        $replaced = TrackingCodes::replace($codes, $replacesCode, $trackingCode);
        if ($replaced !== null) {
            // The cancelled code is on the order: the new one takes its place (or, when the
            // new one is there already, the cancelled one only drops out).
            $candidate = TrackingCodes::join($replaced);
            if (TrackingCodes::fits($candidate)) {
                $joined = $candidate;
                $trackingReplaced = true;
            } else {
                $trackingTruncated = true;
            }
        } elseif ($trackingCode !== '' && !in_array($trackingCode, $codes, true)) {
            $candidate = TrackingCodes::join(array_merge($codes, [$trackingCode]));
            if (TrackingCodes::fits($candidate)) {
                $joined = $candidate;
                $trackingAdded = true;
            } else {
                $trackingTruncated = true;
            }
        }

        $order = null;
        if (!$alreadyShipped || $trackingAdded || $trackingReplaced) {
            $order = oxNew(Order::class);
            if (!$order->load($orderId)) {
                throw ApiException::notFound('order_not_found');
            }
            // Order::assign() turns OXSENDDATE into a display format and Order::_update()
            // converts it back; an explicit DB-format value passes through unchanged.
            $order->oxorder__oxsenddate = new Field(
                $alreadyShipped ? (string) $row['oxsenddate'] : $shippedAt,
                Field::T_RAW
            );
            if ($trackingAdded || $trackingReplaced) {
                $order->oxorder__oxtrackcode = new Field($joined, Field::T_RAW);
            }
            $order->save();
        }

        return [
            'already_shipped' => $alreadyShipped,
            'tracking_added' => $trackingAdded,
            'tracking_replaced' => $trackingReplaced,
            'tracking_truncated' => $trackingTruncated,
            'order' => $alreadyShipped ? null : $order,
        ];
    }

    /**
     * Sends OXID's own "Ihre Bestellung wurde versandt" mail, as the admin does with "sendmail".
     */
    private function sendShippingMail(Order $order): bool
    {
        $config = Registry::getConfig();
        $wasAdmin = $config->isAdmin();
        try {
            $email = oxNew(Email::class);

            return (bool) $email->sendSendedNowMail($order);
        } catch (\Throwable $exception) {
            Registry::getLogger()->warning('billstack_connector: shipping mail failed', [
                'order_id' => $order->getId(),
                'exception' => get_class($exception),
            ]);

            return false;
        } finally {
            // Email::sendSendedNowMail() leaves the config in admin mode.
            $config->setAdminMode($wasAdmin);
        }
    }

    /**
     * @param mixed $raw
     *
     * @throws ApiException
     */
    private function trackingCode($raw): string
    {
        if ($raw === null) {
            return '';
        }
        if (!is_string($raw)) {
            throw ApiException::unprocessable('invalid_tracking_code');
        }
        $code = trim($raw);
        if (preg_match('/[\x00-\x1F\x7F,]/', $code)) {
            throw ApiException::unprocessable('invalid_tracking_code');
        }
        if (!TrackingCodes::fits($code)) {
            throw ApiException::unprocessable('tracking_code_too_long', ['max_length' => TrackingCodes::COLUMN_LENGTH]);
        }

        return $code;
    }

    /**
     * The cancelled code the new one replaces: one code checked like `tracking_code`, and only
     * together with a `tracking_code`. Every failure is `invalid_replaces_tracking_code`.
     *
     * @param mixed $raw
     *
     * @throws ApiException
     */
    private function replacesTrackingCode($raw, string $trackingCode): string
    {
        if ($raw === null) {
            return '';
        }
        if (!is_string($raw) || $trackingCode === '') {
            throw ApiException::unprocessable('invalid_replaces_tracking_code');
        }
        $code = trim($raw);
        if ($code === '' || preg_match('/[\x00-\x1F\x7F,]/', $code) || !TrackingCodes::fits($code)) {
            throw ApiException::unprocessable('invalid_replaces_tracking_code');
        }

        return $code;
    }

    /**
     * ISO-8601 with offset, converted to the shop's local time as OXID stores it.
     *
     * @param mixed $raw
     *
     * @throws ApiException
     */
    private function shippedAt($raw): string
    {
        $shopZone = new \DateTimeZone(date_default_timezone_get());
        if ($raw === null || $raw === '') {
            return date('Y-m-d H:i:s', Registry::getUtilsDate()->getTime());
        }
        if (!is_string($raw) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $raw)) {
            throw ApiException::unprocessable('invalid_shipped_at');
        }
        try {
            $moment = new \DateTime($raw);
        } catch (\Exception $exception) {
            throw ApiException::unprocessable('invalid_shipped_at');
        }
        $moment->setTimezone($shopZone);

        return $moment->format('Y-m-d H:i:s');
    }

    /**
     * @param mixed $raw
     *
     * @throws ApiException
     */
    private function sendMail($raw): bool
    {
        if (!is_bool($raw)) {
            throw ApiException::unprocessable('invalid_send_mail');
        }

        return $raw;
    }
}
