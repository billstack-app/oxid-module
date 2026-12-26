# Billstack Connector für OXID eShop 6

Dieses Modul verbindet einen OXID eShop 6 mit Billstack. Es stellt im Shop eine Schnittstelle bereit, über die Billstack

- neue und geänderte Bestellungen abholt, samt der Personalisierung je Position (zum Beispiel dem Namen auf einer Tasse),
- den Versand mit Sendungsnummer zurückmeldet (auf Wunsch mit der Versandmail des Shops, je Bestellung genau einmal),
- Bestände von Artikeln und Varianten setzt,
- Artikel und Varianten liest, alle seitenweise oder einen einzelnen mit seinen Varianten (Texte, Preis, Steuersatz, Bestand, Lieferstatus, EAN, Bilder, Kategorien, SEO-Angaben, „personalisierbar“),
- die Kategorien des Shops liest,
- Titel, Kurztext, Langtext, Preis, Lieferstatus, Kategorien, SEO-URL, Keywords und Meta-Beschreibung bestehender Artikel ändert. Eine geänderte SEO-URL leitet der Shop von der alten Adresse weiter, wie nach einer Änderung im OXID-Admin,
- die Bilder bestehender Artikel und Varianten ersetzt. Die Dateien der bisherigen Bilder bleiben im Shop liegen.

Neue Artikel legen Sie weiter im OXID-Admin an. Das Modul antwortet nur auf Anfragen, die den Schlüssel aus den Moduleinstellungen mitschicken. Selbst ruft es nur eine einzige fremde Adresse auf, und nur auf eine solche Anfrage hin: Wenn Sie in Billstack Bilder zu einem Artikel übertragen, lädt es diese Bilder von `https://media.billstack.app` in Ihren Shop. Nutzungsdaten sendet es nicht.

## Voraussetzungen

- OXID eShop 6.1 bis 6.5, Community oder Professional Edition
- PHP 7.1 oder neuer
- Installation per Composer im Shop
- Der Shop ist öffentlich über `https://` erreichbar
- Nur zum Übertragen von Bildern: Der Shop darf in den Ordner `out/pictures` schreiben, Ihr Server darf Adressen mit `https://` aufrufen, und die PHP-Erweiterung `curl` ist aktiv

Nicht unterstützt: OXID eShop 6.0 und 7, Subshops der Enterprise Edition, eine zweite Shopsprache (das Modul arbeitet immer in der Standardsprache des Shops).

## Installation

1. Im Hauptverzeichnis des Shops (dort, wo die `composer.json` des Shops liegt):

   ```bash
   composer require billstack/oxid-module
   ```

2. Im OXID-Admin unter **Erweiterungen > Module** den Eintrag **Billstack Connector** öffnen und **Aktivieren** klicken.

   Ab OXID 6.2 geht das auch auf der Konsole:

   ```bash
   vendor/bin/oe-console oe:module:activate billstack_connector
   ```

   Erscheint das Modul ab OXID 6.2 nach `composer require` nicht in der Liste, die Modulkonfiguration nachinstallieren (Befehl aus der OXID-Dokumentation, Abschnitt Troubleshooting):

   ```bash
   vendor/bin/oe-console oe:module:install-configuration source/modules/billstack/connector
   ```

3. Beim ersten Aktivieren erzeugt das Modul einen zufälligen Schlüssel mit 40 Zeichen.

## Den Schlüssel finden

Im OXID-Admin unter **Erweiterungen > Module > Billstack Connector**, Reiter mit den Moduleinstellungen, Gruppe **Billstack**, Feld **API-Schlüssel**. Diesen Wert zusammen mit der Shop-Adresse in Billstack beim Verbinden des Shops eintragen.

Sie können den Schlüssel jederzeit durch einen eigenen ersetzen. Er muss mindestens 32 Zeichen lang sein, sonst lehnt das Modul jede Anfrage ab. Nach einer Änderung den neuen Schlüssel auch in Billstack eintragen. Ein vorhandener Schlüssel bleibt beim erneuten Aktivieren erhalten.

## Entfernen

1. Das Modul im Admin unter **Erweiterungen > Module > Billstack Connector** deaktivieren, ab OXID 6.2 alternativ:

   ```bash
   vendor/bin/oe-console oe:module:deactivate billstack_connector
   ```

2. Das Paket entfernen:

   ```bash
   composer remove billstack/oxid-module
   ```

3. Ab OXID 6.2 entfernt das OXID-Composer-Plugin dabei laut OXID-Dokumentation auch die Modulkonfiguration. Bleibt sie stehen, gibt es ab OXID 6.2.3 den Befehl:

   ```bash
   vendor/bin/oe-console oe:module:uninstall-configuration billstack_connector
   ```

   Bleibt der Ordner `source/modules/billstack/connector` danach bestehen, kann er gelöscht werden.

4. Die Verbindung in Billstack trennen.

## Lizenz

GPL-3.0-only, siehe `LICENSE`.

---

# API contract v1 (English)

## Endpoint and authentication

```
https://<shop>/index.php?cl=billstack_api&fnc=<action>&skipSession=1
```

- Every request sends the key in the header `X-Billstack-Key`. The module compares it with `hash_equals`. When the stored key is empty or shorter than 32 characters, every request is rejected.
- A wrong or missing key gives HTTP 401 with exactly `{"error":"unauthorized"}`. The key is checked before the action, so unknown actions also answer 401 without a valid key.
- `skipSession=1` is recommended: OXID then does not start a frontend session. The module also strips `Set-Cookie` from its responses.
- If the module is not active, OXID does not know the controller and redirects to the start page (HTML). Callers should treat any non-JSON answer as "module not reachable".

## Response conventions

- Every response is JSON with `Content-Type: application/json; charset=utf-8`, and the request ends there; no shop template is rendered.
- Money: string with exactly two decimals (`"12.30"`), never a JSON number. Values are the stored OXID doubles, rounded to two decimals.
- VAT rates: string with two decimals (`"19.00"`), or `null` when the column is NULL.
- Quantities, stock and weight: string without trailing zeros (`"2"`, `"1.5"`), because OXID stores them as doubles.
- Times: ISO-8601 in UTC (`"2026-11-30T09:30:00Z"`). OXID writes DATETIME columns in the shop's PHP time zone (`date_default_timezone_set` in `config.inc.php`); the module converts with that zone. OXID's empty dates (`0000-00-00 00:00:00`, `0000-00-00`) are `null`. `bill_date` is a calendar date `YYYY-MM-DD`.
- Countries: ISO 3166-1 alpha-2 from `oxcountry.OXISOALPHA2`, never the internal country id.
- Texts are in the shop's default language (`sDefaultLang`).

## Errors

| HTTP | `error` | When |
|---|---|---|
| 401 | `unauthorized` | key missing, wrong, or no usable key stored |
| 404 | `unknown_action` | `fnc` is not one of the actions below |
| 404 | `order_not_found`, `product_not_found` | id does not exist in this shop |
| 405 | `method_not_allowed` | wrong HTTP method; body has `allowed`, header `Allow` |
| 409 | `pictures_changed`, `product_derived` | since 1.3.0: only `product_pictures_update`, nothing was changed |
| 422 | see each action | validation failure; some errors carry extra keys (`max`, `max_length`, `max_bytes`, `fields`, `files`, `trans_status`, `categories`) |
| 500 | `internal_error` | unexpected failure; details go to the shop log only |
| 500 | `pictures_not_writable`, `curl_missing` | since 1.3.0: the shop's server is not set up for pictures; the merchant has to fix that |
| 502 | `picture_not_loaded` | since 1.3.0: only `picture_upload` |

Common 422 codes: `invalid_json`, `body_too_large`, `unknown_field` (with `fields`), `invalid_limit` (with `max`), `invalid_cursor`, `invalid_since`, `invalid_id`.

## Paging

`orders` and `products` page with an opaque `cursor`:

- First call without `cursor`. Optional `since` (Unix seconds) starts at that change time instead of the beginning; it is ignored when `cursor` is given.
- `limit`: 1 to 100, default 100.
- The answer carries `next_cursor` and `has_more`. Send `next_cursor` back unchanged. When a page is empty, `next_cursor` is the cursor that was sent (or `null` on a first call without `since`).
- Order: change time ascending, then OXID. The change time comes from `UNIX_TIMESTAMP(OXTIMESTAMP)`, so there is no time zone arithmetic while paging (exception: orders with an empty `OXTIMESTAMP`, below).
- Rows changed during the current second are held back until the next call, so a row changed in the same second as the last delivered row cannot slip behind the cursor. A row that changes again later shows up again; callers must be idempotent.
- `orders`: change time is `oxorder.OXTIMESTAMP`. `products`: the later of `oxarticles.OXTIMESTAMP` and `oxartextends.OXTIMESTAMP` (a long-text change counts).
- Orders with an empty `OXTIMESTAMP` (`0000-00-00 00:00:00`; some shops reset it after the checkout), since 1.2.1: change time is the latest of `OXORDERDATE`, `OXPAID` and `OXSENDDATE`, converted from the shop's PHP time zone. A payment or send date in the future is left out. Limit: a change that sets none of these dates, such as a cancellation or a second tracking code, does not show up in `orders`; `order` always reads the current state.

## Actions

### `ping` (GET)

| key | type | meaning |
|---|---|---|
| `contract` | int | contract version, `1` |
| `module_version` | string | module version |
| `shop_version` | string | OXID compilation version, e.g. `6.1.3` |
| `edition` | string | `CE`, `PE` or `EE` |
| `php_version` | string | |
| `shop_id` | int | |
| `language` | int | default language id the module works in |
| `enter_net_price` | bool | `blEnterNetPrice`: article prices are entered net |
| `show_net_price` | bool | `blShowNetPrice`: shop calculates baskets net (B2B) |
| `default_currency` | string\|null | first entry of `aCurrencies` |
| `default_vat_rate` | string\|null | `dDefaultVAT` |
| `timezone` | string | PHP time zone used for DATETIME columns |
| `server_time` | string | current time, UTC |

### `orders` (GET)

Parameters: `cursor`, `since`, `limit`. Answer: `{"orders": [<order>...], "next_cursor": string|null, "has_more": bool}`.

Every order of the shop is returned, including unfinished ones (`trans_status` other than `OK`) and cancelled ones.

### `order` (GET)

Parameter: `id` (OXID of the order). Answer: `{"order": <order>}`.

### Order object

| key | source |
|---|---|
| `id` | `OXID` |
| `order_number` | `OXORDERNR` (int; `0` while unfinished) |
| `shop_id`, `user_id`, `language` | `OXSHOPID`, `OXUSERID`, `OXLANG` |
| `order_date` | `OXORDERDATE` |
| `updated_at` | `OXTIMESTAMP`; since 1.2.1, when that is empty: the latest of `OXORDERDATE`, `OXPAID` and `OXSENDDATE` (see [Paging](#paging)) |
| `trans_status` | `OXTRANSSTATUS` (`OK`, `NOT_FINISHED`, ...) |
| `cancelled` | `OXSTORNO` |
| `folder` | `OXFOLDER` |
| `paid_at` | `OXPAID` |
| `shipped_at` | `OXSENDDATE` |
| `tracking_code` | `OXTRACKCODE` as stored |
| `tracking_codes` | `OXTRACKCODE` split at commas |
| `is_net_mode` | `OXISNETTOMODE` |
| `currency`, `currency_rate` | `OXCURRENCY`, `OXCURRATE` (decimal string) |
| `remark` | `OXREMARK` |
| `bill_number`, `bill_date` | `OXBILLNR`, `OXBILLDATE` |
| `totals.order_sum` | `OXTOTALORDERSUM` |
| `totals.brut_sum`, `totals.net_sum` | `OXTOTALBRUTSUM`, `OXTOTALNETSUM` |
| `totals.voucher_discount`, `totals.discount` | `OXVOUCHERDISCOUNT`, `OXDISCOUNT` |
| `totals.vat_rate_1`, `totals.vat_amount_1` | `OXARTVAT1`, `OXARTVATPRICE1` |
| `totals.vat_rate_2`, `totals.vat_amount_2` | `OXARTVAT2`, `OXARTVATPRICE2` |
| `delivery.type`, `delivery.name` | `OXDELTYPE`, delivery set title |
| `delivery.cost`, `delivery.vat_rate` | `OXDELCOST` (gross), `OXDELVAT` (rate) |
| `payment.type`, `payment.name` | `OXPAYMENTTYPE`, payment title |
| `payment.cost`, `payment.vat_rate` | `OXPAYCOST` (gross), `OXPAYVAT` (rate) |
| `payment.user_payment_id`, `payment.transaction_id`, `payment.pay_id`, `payment.xid` | `OXPAYMENTID`, `OXTRANSID`, `OXPAYID`, `OXXID` |
| `wrapping.cost`, `wrapping.vat_rate` | `OXWRAPCOST` (gross), `OXWRAPVAT` (rate) |
| `gift_card.id`, `gift_card.cost`, `gift_card.vat_rate` | `OXCARDID`, `OXGIFTCARDCOST` (gross), `OXGIFTCARDVAT` (rate) |
| `vouchers[]` | `number`, `series_id`, `discount` from `oxvouchers` of this order |
| `billing_address` | `email` (`OXBILLEMAIL`), `company`, `salutation`, `first_name`, `last_name`, `street`, `street_number`, `additional_info`, `zip`, `city`, `country_iso2`, `state_id`, `phone`, `fax`, `vat_id` (`OXBILLUSTID`) |
| `delivery_address` | the raw `OXDEL*` block with the same keys (no `email`, no `vat_id`); empty strings when the buyer gave no separate address |
| `has_delivery_address` | `OXDELSTREET` or `OXDELCITY` is not empty; otherwise the billing address is the delivery address |
| `lines[]` | see below |

Line object:

| key | source |
|---|---|
| `id` | `OXID` of `oxorderarticles` |
| `article_id`, `article_number` | `OXARTID`, `OXARTNUM` (not unique in OXID) |
| `title`, `short_description`, `variant_selection` | `OXTITLE`, `OXSHORTDESC`, `OXSELVARIANT` |
| `amount` | `OXAMOUNT` |
| `unit_price_gross`, `unit_price_net` | `OXBPRICE`, `OXNPRICE` |
| `line_gross`, `line_net`, `line_vat` | `OXBRUTPRICE`, `OXNETPRICE`, `OXVATPRICE` |
| `vat_rate` | `OXVAT` |
| `base_price` | `OXPRICE` |
| `wrap_id` | `OXWRAPID` |
| `is_bundle` | `OXISBUNDLE` |
| `cancelled` | `OXSTORNO` |
| `personalization` | since 1.2.0: `OXPERSPARAM`, what the buyer typed on the article page |

`personalization` is a list of `{"key": string, "value": string}` in the stored order, `[]` when there is none. OXID's own templates use the key `details`; other keys come from the shop's template or modules. OXID stores the PHP-serialised, HTML-encoded form; keys and values are delivered decoded (a line break as line break). Nested and empty values are left out, an unreadable value gives `[]`.

Notes on OXID's data model: all amounts are doubles; delivery, payment, wrapping and gift card costs are stored gross with a VAT rate column; the header has only two VAT slots; vouchers and basket discounts exist only on the header, line amounts stay undiscounted.

### `ship` (POST)

JSON body:

| key | type | required | meaning |
|---|---|---|---|
| `order_id` | string | yes | OXID of the order |
| `tracking_code` | string\|null | no | one code, no commas, at most 128 characters |
| `replaces_tracking_code` | string\|null | no | since 1.1.0: the code of a cancelled label that `tracking_code` replaces; checked like `tracking_code`, only together with it |
| `shipped_at` | string | no | ISO-8601 with offset; default now |
| `send_mail` | bool | no | send OXID's own shipping mail on the first shipment; default `false` |

Behaviour: the first call sets `OXSENDDATE` (and the tracking code) through the OXID order model and sends the shipping mail when `send_mail` is true. A call for an order that already has a send date never changes the date and never sends a mail. A new, different tracking code is appended to `OXTRACKCODE` comma-separated; the same code twice changes nothing. When the appended list would exceed the 128 characters of `OXTRACKCODE`, nothing is stored and `tracking_truncated` is `true`.

Replacing (since 1.1.0): when `replaces_tracking_code` is in `OXTRACKCODE`, `tracking_code` takes its place in the same locked write; when `tracking_code` is there already, the cancelled code only drops out. `tracking_replaced` is then `true` and `tracking_added` is `false`. When the cancelled code is not in `OXTRACKCODE`, the call behaves as without the key (the new code is appended). A replaced list that would exceed the 128 characters is not stored either (`tracking_truncated`). A replacement never changes `OXSENDDATE` and never sends a mail. A repeat after a lost answer finds the cancelled code gone and the new one stored: nothing changes, both flags are `false`. A module before 1.1.0 refuses the key with `unknown_field`; callers send it only to a module whose `ping` reports `module_version` 1.1.0 or newer.

Answer:

| key | type |
|---|---|
| `order_id` | string |
| `already_shipped` | bool, the order had a send date before this call |
| `shipped_at` | string\|null, stored send date |
| `tracking_code` | string, stored `OXTRACKCODE` |
| `tracking_codes` | string[] |
| `tracking_added` | bool, the new code was appended |
| `tracking_replaced` | bool, since 1.1.0: the new code took the place of `replaces_tracking_code` |
| `tracking_truncated` | bool |
| `mail_requested` | bool |
| `mail_sent` | bool, OXID reported the mail as sent |

422 codes: `invalid_order_id`, `invalid_tracking_code`, `tracking_code_too_long` (with `max_length`), `invalid_replaces_tracking_code` (not a code, or sent without `tracking_code`), `invalid_shipped_at`, `invalid_send_mail`, `order_cancelled`, `order_not_finished` (with `trans_status`). 404: `order_not_found`.

### `stock` (POST)

JSON body: `{"items": [{"id": "<article or variant OXID>", "stock": 12}, ...]}`, 1 to 200 items, `stock` as number or numeric string, not negative, at most four decimals.

Every item is written through `Article::reduceStock()`, the OXID model method that also recalculates the parent's `OXVARSTOCK` for variants. An item whose stock already has the target value is not written.

Answer: `{"results": [...]}` in the order of the request. Each result has `id` and `status`:

| status | extra keys |
|---|---|
| `ok` | `changed` (bool), `previous_stock`, `stock` |
| `not_found` | |
| `invalid_id`, `invalid_stock`, `invalid_item` | |
| `duplicate_id` | the id appeared earlier in the same request; only the first is applied |

422 codes for the whole request: `no_items`, `too_many_items` (with `max`).

### `products` (GET)

Parameters: `cursor`, `since`, `limit`. Answer: `{"products": [<product>...], "next_cursor": string|null, "has_more": bool}`. Articles and variants, active and inactive.

| key | meaning |
|---|---|
| `id`, `parent_id` | `OXID`, `OXPARENTID` (`null` for articles without parent) |
| `article_number`, `ean` | `OXARTNUM`, `OXEAN` |
| `title`, `short_description`, `long_description` | own values in the default language; variants usually leave them empty and show the parent's |
| `price` | effective price: own `OXPRICE`, or the parent's when a variant has none; net when `enter_net_price` is true |
| `price_inherited` | `price` comes from the parent |
| `vat_rate` | effective rate as OXID resolves it (article, category, shop default) |
| `vat_rate_own` | `OXVAT`, `null` when not set |
| `stock`, `stock_flag` | `OXSTOCK`, `OXSTOCKFLAG` (1 standard, 2 offline when sold out, 3 not orderable when sold out, 4 external) |
| `variant_stock`, `variant_count` | `OXVARSTOCK`, `OXVARCOUNT` on parents |
| `weight` | `OXWEIGHT` in kg |
| `active` | `OXACTIVE` |
| `configurable` | bool, since 1.2.0: `OXISCONFIGURABLE` ("can be customised"), the own value of the row; OXID does not pass it on to variants |
| `variant_name`, `variant_selection` | `OXVARNAME` (parent), `OXVARSELECT` (variant) |
| `images` | absolute URLs of the master pictures 1 to 12 that exist |
| `updated_at` | change time used for paging |
| `categories` | since 1.2.0: list of `{"id", "title"}`, the main category first; `title` is the path in the default language (`Tassen > Kinder`) |
| `main_category_id` | string\|null, since 1.2.0: the category with the lowest `OXTIME` |
| `seo_url` | string\|null, since 1.2.0: path relative to the shop as OXID stores it (`Tassen/Kinder/Namenstasse.html`) |
| `seo_keywords`, `seo_description` | string, since 1.2.0: keywords and meta description, decoded; `""` when not set |

Notes on the keys of 1.2.0:

- `categories` and `main_category_id` are the own assignments of the row. Variants normally have none; the shop shows them in the categories of the parent.
- OXID keeps one SEO URL per article and category. `seo_url` is the one the shop links the article with: below its main category, for a variant below the main category of its parent, and the one without category when there is none.
- `seo_url` is `null` while the shop has no current URL: it generates one the first time it links the article. That is also the case after a change of the title or the categories in the OXID admin, which marks the generated URLs as expired; a URL that was fixed by hand (or by `product_update`) stays. Reading never generates a URL.
- A change of only categories or SEO data moves neither `updated_at` nor the paging position, because OXID does not touch `OXTIMESTAMP` of the article. `product` always reads the current state.

### `product` (GET)

Parameter: `id` (OXID of an article or variant). Answer: `{"product": <product>, "variants": [<product>...]}`.

- `product` has exactly the keys and values of the item `products` returns for the same id (same reader, same inheritance rules).
- `variants`: for a variant parent all its variants, in the order `products` returns them; for every other article, including a variant, an empty list. A variant comes back with its `parent_id`.
- Like `products`, `product` returns active and inactive articles; check `active`.
- Unlike `products`, an article changed during the current second is returned as well (no paging, nothing is held back).

Errors: 422 `invalid_id` (missing or malformed `id`), 404 `product_not_found`, 405 on any method other than GET.

### `product_update` (POST)

JSON body: `id` (required) and at least one of the fields below. A field that is not sent stays as it is. Only existing articles can be changed; new articles are created in the OXID admin.

| key | type | meaning |
|---|---|---|
| `title`, `short_description` | string | max 255 characters each |
| `long_description` | string | max 65535 bytes, HTML allowed |
| `price` | string\|number | at most two decimals, not negative, in the shop's entry mode |
| `stock_flag` | int | since 1.2.0: 1 to 4, see `products` |
| `categories` | string[] | since 1.2.0: the complete list of category ids, in any order; `[]` removes the article from every category |
| `seo_url` | string | since 1.2.0: path relative to the shop, max 2000 characters, not empty, without `://`, `?` and `#` |
| `seo_keywords`, `seo_description` | string | since 1.2.0: plain text, max 10000 characters each; `""` clears the text |

The article is saved through the OXID article model in the default language. Everything in one call is stored together or not at all. Answer: `{"product": {"id", "title", "short_description", "long_description", "price", "stock_flag", "updated_at", "categories", "main_category_id", "seo_url", "seo_keywords", "seo_description"}}` with the values as stored after the save, for the caller to compare (`price` is the own price of the article; the keys from `stock_flag` on, except `updated_at`, since 1.2.0).

Categories: assignments that stay are not touched, so the main category stays, whatever the order of the list. When it is removed, the oldest remaining assignment becomes the main category; when none remains, the first id of the list. As in the OXID admin, the change marks the SEO URLs of the article as expired. For a variant its own assignments are changed, the shop shows it in the categories of its parent.

SEO URL: stored the way the OXID admin does, for the main category (after a change of `categories` in the same call, for the new one) and as fixed, so the shop does not generate it again. The shop answers the previous URL with a 301 to the new one; only the URL below a former main category stays valid beside the new one, as after the same change in the admin. A different value in the answer is not an error: OXID replaces umlauts and characters it does not allow, adds `.html`, and adds a suffix when another page has the URL already; slashes at both ends are dropped. The stored URL sent again changes nothing. Keywords and description alone leave the URL alone. OXID removes HTML tags from both texts.

422 codes: `invalid_id`, `no_fields`, `invalid_title`, `title_too_long`, `invalid_short_description`, `short_description_too_long`, `invalid_long_description`, `long_description_too_long`, `invalid_price`, `invalid_stock_flag`, `invalid_categories`, `category_not_found` (with `categories`, the unknown ids; nothing is stored), `invalid_seo_url`, `seo_url_too_long`, `invalid_seo_keywords`, `seo_keywords_too_long`, `invalid_seo_description`, `seo_description_too_long` (the `_too_long` codes with `max_length`). 404: `product_not_found`.

A module before 1.2.0 refuses the new keys with `unknown_field`; callers send them only to a module whose `ping` reports `module_version` 1.2.0 or newer.

### `categories` (GET)

Since 1.2.0. No parameters, no paging. Answer: `{"categories": [{"id": string, "title": string, "active": bool}, ...]}`, ordered by `title`, the path as in `products`.

- Every category of the shop an article can be assigned to, active and inactive. `active` is the own flag of the category; a category below an inactive one is not visible in the shop either.
- Price categories are left out, as in the category selection of the OXID admin: their articles follow from the price.

A module before 1.2.0 answers 404 `unknown_action`.

### `product_pictures` (GET)

Since 1.3.0. Parameter: `id` (OXID of an article or variant). Answer: `{"id": string, "pictures": [{"file": string, "url": string|null}, ...], "max": int}`.

- `pictures` are the filled columns `OXPIC1` to `OXPIC12` in this order, without gaps; `nopic.jpg` counts as empty. `file` is the stored value, `url` the address `products` lists under `images`, `null` when the shop has no such file.
- Only the own pictures: a variant that shows the pictures of its parent answers an empty list. `images` in `products` and `product` contains the inherited ones.
- `max` is the number of pictures the shop shows (`iPicCount`; OXID's default is 7 in 6.1 and 12 in 6.5), at most 12. `pictures` can be longer when the setting was lowered later.

Errors: 422 `invalid_id`, 404 `product_not_found`.

### `picture_upload` (POST)

Since 1.3.0. Loads one picture into the shop. No article changes; `product_pictures_update` assigns the file.

| key | type | meaning |
|---|---|---|
| `url` | string | has to start with `https://media.billstack.app/`; no other host, port or credentials. A redirect is not followed |
| `name` | string | file name in the shop: letters, digits and hyphens, not starting with a hyphen, then `.jpg`; at most 128 characters |

Only JPEG, at most 20 MB (the transfer stops there), at most 5 seconds to connect and 20 seconds in total. The file is stored as `out/pictures/master/product/1/<name>`. When a valid JPEG with this name is there already, nothing is loaded: a name has to stand for one picture for good.

Answer: `{"file": string, "width": int, "height": int, "bytes": int, "loaded": bool}`; `loaded` is `false` when the file was there already.

| HTTP | `error` | When |
|---|---|---|
| 422 | `picture_url_not_allowed` | `url` missing or any other address |
| 422 | `invalid_name` | `name` missing or not allowed |
| 422 | `picture_too_large` | more than 20 MB, with `max_bytes` |
| 422 | `picture_not_supported` | the file is no JPEG |
| 502 | `picture_not_loaded` | with `status`, the HTTP status of the answer (`null` without one; a redirect counts as not loaded), and `curl_errno`, cURL's error number (`0` when only the status was wrong) |
| 500 | `pictures_not_writable` | the shop cannot write to `out/pictures` |
| 500 | `curl_missing` | PHP has no cURL |

### `product_pictures_update` (POST)

Since 1.3.0. Replaces the pictures of one existing article or variant.

| key | type | meaning |
|---|---|---|
| `id` | string | OXID of the article or variant |
| `expected` | string[] | every `file` the caller knows from `product_pictures`; `[]` when there was none |
| `files` | string[] | the complete new list in the order of the shop, 1 to `max` entries: names from `picture_upload` or values the article has today |

- `expected` protects pictures the caller has not seen: when the article has one that is not in the list, nothing is changed (`pictures_changed`). A listed one that is gone by now does not matter.
- Every file is copied into the folder of its position first. Then the article is saved once: `OXPIC1` and following hold the new list, the remaining picture columns are empty, and so are `OXTHUMB` and `OXICON`, for which the shop then uses the first picture. Nothing else of the article changes, except the change time and the variant totals OXID recalculates with every save.
- No picture file is ever deleted: another article may use it.
- When the article has exactly these pictures already, nothing is saved, whatever `expected` says, and `changed` is `false`; `OXTHUMB` and `OXICON` stay as they are then. A repeat after a lost answer is therefore safe.
- Variants keep their own pictures when the parent changes; a variant without own ones shows the new ones of the parent. OXID also fills the empty positions of a variant from its parent when both have the same first picture.
- A shop that delivers its pictures from another host (`sAltImageUrl`) has to bring the new files there itself.

Answer: `{"product": <answer of product_pictures>, "changed": bool}` with the pictures as stored afterwards.

| HTTP | `error` | When |
|---|---|---|
| 404 | `product_not_found` | id does not exist in this shop |
| 409 | `pictures_changed` | with `product`, the answer of `product_pictures` as of now |
| 409 | `product_derived` | the article belongs to another shop of the Enterprise Edition |
| 422 | `invalid_id`, `invalid_expected`, `invalid_files` | missing or malformed value |
| 422 | `no_pictures` | `files` missing or empty: the last picture cannot be removed |
| 422 | `duplicate_pictures` | with `files`, the names that are in the list twice |
| 422 | `too_many_pictures` | with `max` |
| 422 | `picture_missing` | with `files`, the names the shop has no file for |
| 422 | `picture_name_taken` | with `files`: a stored picture was moved to a position where another picture has the same name (OXID keeps names unique per position only); upload it under a new name |
| 500 | `pictures_not_writable` | the shop cannot write to `out/pictures` |

After each of these errors the article has the pictures it had before. A module before 1.3.0 answers 404 `unknown_action` to the three picture actions; callers use them only when `ping` reports `module_version` 1.3.0 or newer.

## Development

`.github/workflows/contract.yml` installs OXID 6.1.3 (PHP 7.3) and 6.5 (PHP 8.1) with demo data, seeds orders through OXID's checkout (`tests/ci/seed.php`) and runs `tests/ci/contract-test.php` against the module. The response bodies are uploaded as the artifact `fixtures-<version>`, the measured answers as `findings-<version>`.

The pictures of the test come from `tests/ci/media-server.py`, a local proxy that answers for `https://media.billstack.app` with a certificate of its own. Only the PHP process of the test shop uses it (`https_proxy`) and trusts that certificate (`openssl.cafile`); the module has no switch for it.

OXID 6.1 needs Composer 1, for which packagist.org no longer serves metadata. The 6.1.3 shop is therefore installed from the lock file in `tests/ci/shop-6.1.3/`, generated with Composer 2 (`composer update --no-install --no-plugins --no-scripts --ignore-platform-reqs`, advisory blocking off). Regenerate it the same way when that `composer.json` changes.
