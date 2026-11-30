<?php

/**
 * CI only. Loaded after the shop's bootstrap.php.
 *
 * An order that runs the unchanged OXID checkout (Order::finalizeOrder) and records the
 * OXTRANSSTATUS transitions. With $abortPayment it stops where an external payment page
 * would take over (after the order row is saved as NOT_FINISHED), like a buyer who leaves
 * PayPal and never returns.
 *
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

class BillstackSeedPaymentAborted extends \RuntimeException
{
}

class BillstackSeedOrder extends \OxidEsales\Eshop\Application\Model\Order
{
    /** @var string[] */
    public $statusLog = [];

    /** @var bool */
    public $abortPayment = false;

    /** @var string|null */
    public $mailError = null;

    protected function _setOrderStatus($sStatus)
    {
        $this->statusLog[] = 'status:' . $sStatus;
        parent::_setOrderStatus($sStatus);
    }

    protected function _insert()
    {
        $value = isset($this->oxorder__oxtransstatus) ? $this->oxorder__oxtransstatus->value : '';
        $this->statusLog[] = 'insert:' . $value;

        return parent::_insert();
    }

    protected function _executePayment(\OxidEsales\Eshop\Application\Model\Basket $oBasket, $oUserpayment)
    {
        if ($this->abortPayment) {
            $this->statusLog[] = 'payment:aborted';
            throw new BillstackSeedPaymentAborted('Simulated: buyer left the external payment page.');
        }
        $this->statusLog[] = 'payment:executed';

        return parent::_executePayment($oBasket, $oUserpayment);
    }

    protected function _sendOrderByEmail($oUser = null, $oBasket = null, $oPayment = null)
    {
        try {
            return parent::_sendOrderByEmail($oUser, $oBasket, $oPayment);
        } catch (\Throwable $exception) {
            $this->mailError = get_class($exception) . ': ' . $exception->getMessage();

            return self::ORDER_STATE_MAILINGERROR;
        }
    }
}
