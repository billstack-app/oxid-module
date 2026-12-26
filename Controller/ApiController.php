<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Controller;

use Billstack\OxidModule\Core\ApiException;
use Billstack\OxidModule\Core\Http;
use Billstack\OxidModule\Core\Settings;
use Billstack\OxidModule\Service\CategoriesAction;
use Billstack\OxidModule\Service\OrderAction;
use Billstack\OxidModule\Service\OrdersAction;
use Billstack\OxidModule\Service\PictureUploadAction;
use Billstack\OxidModule\Service\PingAction;
use Billstack\OxidModule\Service\ProductAction;
use Billstack\OxidModule\Service\ProductPicturesAction;
use Billstack\OxidModule\Service\ProductPicturesUpdateAction;
use Billstack\OxidModule\Service\ProductsAction;
use Billstack\OxidModule\Service\ProductUpdateAction;
use Billstack\OxidModule\Service\ShipAction;
use Billstack\OxidModule\Service\StockAction;
use OxidEsales\Eshop\Core\Registry;

/**
 * Entry point: index.php?cl=billstack_api&fnc=<action>
 *
 * The whole request is answered from init(), before OXID would dispatch "fnc" to a method
 * or initialise the frontend components (basket, user, ...). Every response is JSON and
 * ends the request; no template is rendered.
 */
class ApiController extends \OxidEsales\Eshop\Application\Controller\FrontendController
{
    /** No frontend components (user, basket, language, ...) for API calls. */
    protected $_blLoadComponents = false;

    const ROUTES = [
        'ping' => ['GET', PingAction::class],
        'orders' => ['GET', OrdersAction::class],
        'order' => ['GET', OrderAction::class],
        'ship' => ['POST', ShipAction::class],
        'stock' => ['POST', StockAction::class],
        'products' => ['GET', ProductsAction::class],
        'product' => ['GET', ProductAction::class],
        'product_update' => ['POST', ProductUpdateAction::class],
        'categories' => ['GET', CategoriesAction::class],
        'product_pictures' => ['GET', ProductPicturesAction::class],
        'picture_upload' => ['POST', PictureUploadAction::class],
        'product_pictures_update' => ['POST', ProductPicturesUpdateAction::class],
    ];

    public function init()
    {
        $this->dispatch();
    }

    public function render()
    {
        $this->dispatch();
    }

    public function executeFunction($sFunction)
    {
        $this->dispatch();
    }

    private function dispatch()
    {
        try {
            $authorized = $this->isAuthorized();
        } catch (\Throwable $exception) {
            Registry::getLogger()->error('billstack_connector: reading the API key failed', [
                'exception' => get_class($exception),
            ]);
            Http::send(500, ['error' => 'internal_error']);
        }
        if (!$authorized) {
            Http::send(401, ['error' => 'unauthorized']);
        }

        try {
            $action = $this->getFncName();
            if (!is_string($action) || !isset(self::ROUTES[$action])) {
                throw new ApiException(404, 'unknown_action');
            }
            $method = self::ROUTES[$action][0];
            $class = self::ROUTES[$action][1];
            if (Http::method() !== $method) {
                throw new ApiException(405, 'method_not_allowed', ['allowed' => [$method]], ['Allow' => $method]);
            }
            $handler = new $class();
            $payload = $handler->handle();
        } catch (ApiException $exception) {
            Http::send($exception->getStatus(), $exception->toPayload(), $exception->getHeaders());
        } catch (\Throwable $exception) {
            Registry::getLogger()->error('billstack_connector: request failed', [
                'action' => is_string($this->getFncName()) ? $this->getFncName() : '',
                'exception' => get_class($exception),
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
            Http::send(500, ['error' => 'internal_error']);
        }

        Http::send(200, $payload);
    }

    private function isAuthorized(): bool
    {
        $stored = Settings::readApiKey();
        if (!Settings::isUsableKey($stored)) {
            return false;
        }
        $given = Http::header('X-Billstack-Key');
        if (!is_string($given) || $given === '') {
            return false;
        }

        return hash_equals($stored, trim($given));
    }
}
