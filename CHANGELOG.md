# Changelog

## 1.1.0

- `ship` takes the optional `replaces_tracking_code`: the new tracking code takes the place of a cancelled label's code in `OXTRACKCODE` instead of being appended. A replacement never changes the send date and never sends a mail; a repeat changes nothing. The answer carries `tracking_replaced`. New 422 code `invalid_replaces_tracking_code`.
- Contract version stays 1 (additive change). `ping` reports `module_version` 1.1.0.

## 1.0.0

- First release: JSON endpoint `index.php?cl=billstack_api` with contract version 1 and the actions `ping`, `orders`, `order`, `ship`, `stock`, `products`, `product` (one article with its variants) and `product_update`.
- API key in the module settings, generated on the first activation.
- Supports OXID eShop 6.1 to 6.5 (CE and PE) on PHP 7.1 and newer.
