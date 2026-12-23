<?php

/**
 * Billstack connector for OXID eShop 6.1 to 6.5.
 *
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

$sMetadataVersion = '2.0';

$aModule = [
    'id' => 'billstack_connector',
    'title' => [
        'de' => 'Billstack Connector',
        'en' => 'Billstack Connector',
    ],
    'description' => [
        'de' => 'Stellt Billstack eine mit Schlüssel geschützte JSON-Schnittstelle bereit: Bestellungen lesen, Versand mit Sendungsnummer melden, Bestände setzen, Artikel und Kategorien lesen und Titel, Texte, Preis, Lieferstatus, Kategorien und SEO-Angaben bestehender Artikel ändern.',
        'en' => 'Provides Billstack with a key-protected JSON endpoint: read orders, report shipments with tracking codes, set stock, read articles and categories and change title, texts, price, delivery status, categories and SEO data of existing articles.',
    ],
    'version' => '1.2.1',
    'author' => 'Billstack',
    'url' => '',
    'email' => '',
    'controllers' => [
        'billstack_api' => \Billstack\OxidModule\Controller\ApiController::class,
    ],
    'settings' => [
        [
            'group' => 'billstack_main',
            'name' => 'billstackApiKey',
            'type' => 'str',
            'value' => '',
        ],
    ],
    'events' => [
        'onActivate' => '\Billstack\OxidModule\Core\Events::onActivate',
    ],
];
