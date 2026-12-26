# Changelog

## 1.3.0

- New action `product_pictures` (GET): the own pictures of an article or variant as stored in `OXPIC1` to `OXPIC12`, and how many pictures the shop shows.
- New action `picture_upload` (POST): loads one JPEG of at most 20 MB from `https://media.billstack.app` into the shop's picture folder. This is the only outgoing request of the module; other hosts, ports and redirects are refused.
- New action `product_pictures_update` (POST): replaces the pictures of an existing article or variant in one save, only while the article shows no picture the caller does not know. `OXTHUMB` and `OXICON` are emptied, so the shop makes both from the first picture. No picture file is deleted.
- New answer statuses: 409 (`pictures_changed`, `product_derived`) and 502 (`picture_not_loaded`). New 500 codes `curl_missing` and `pictures_not_writable`.
- Contract version stays 1 (additive change). `ping` reports `module_version` 1.3.0.

## 1.2.1

- `orders` and `order`: an order whose `OXTIMESTAMP` the shop has reset to `0000-00-00 00:00:00` is no longer missed. Its change time and `updated_at` are now the latest of `OXORDERDATE`, `OXPAID` and `OXSENDDATE`; before, it stayed behind every cursor. Orders with a filled `OXTIMESTAMP` are unchanged.
- Contract version stays 1. `ping` reports `module_version` 1.2.1.

## 1.2.0

- `orders` and `order`: lines carry `personalization`, the decoded `OXPERSPARAM` as a list of `{key, value}`. An unreadable value gives an empty list.
- `products` and `product`: new keys `configurable`, `categories` (with their path), `main_category_id`, `seo_url`, `seo_keywords` and `seo_description`. Reading never makes the shop generate an SEO URL; without a current one `seo_url` is `null`.
- New action `categories` (GET): the categories an article can be assigned to, with path and active flag.
- `product_update` takes the optional `stock_flag`, `categories`, `seo_url`, `seo_keywords` and `seo_description` and answers with all of them as stored. A changed SEO URL is stored as in the OXID admin, so the shop redirects the previous one with a 301. New 422 codes `invalid_stock_flag`, `invalid_categories`, `category_not_found`, `invalid_seo_url`, `seo_url_too_long`, `invalid_seo_keywords`, `seo_keywords_too_long`, `invalid_seo_description`, `seo_description_too_long`.
- `product_update` saves the article itself only when one of its own fields was sent.
- Contract version stays 1 (additive change). `ping` reports `module_version` 1.2.0.

## 1.1.0

- `ship` takes the optional `replaces_tracking_code`: the new tracking code takes the place of a cancelled label's code in `OXTRACKCODE` instead of being appended. A replacement never changes the send date and never sends a mail; a repeat changes nothing. The answer carries `tracking_replaced`. New 422 code `invalid_replaces_tracking_code`.
- Contract version stays 1 (additive change). `ping` reports `module_version` 1.1.0.

## 1.0.0

- First release: JSON endpoint `index.php?cl=billstack_api` with contract version 1 and the actions `ping`, `orders`, `order`, `ship`, `stock`, `products`, `product` (one article with its variants) and `product_update`.
- API key in the module settings, generated on the first activation.
- Supports OXID eShop 6.1 to 6.5 (CE and PE) on PHP 7.1 and newer.
