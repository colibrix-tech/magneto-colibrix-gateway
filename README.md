# Colibrix Gateway for Magento 2.4.x

Magento 2.4.x payment module with two hosted redirect methods:

- `Colibrix Gateway Card`
- `Colibrix Gateway APM`

- thin Magento 2 adapter layer
- dedicated services for API, payload, token, state, and persistence handling
- signed webhook validation
- single-use checkout token before payment initialization
- replay protection via webhook digest storage
- safe customer-facing return/error rendering

## Install into Magento 2.4.x

1. Copy `src/app/code/Colibrix/Gateway` into `app/code/Colibrix/Gateway` of the Magento root.
2. Run:
   - `bin/magento module:enable Colibrix_Gateway`
   - `bin/magento setup:upgrade`
   - `bin/magento cache:flush`
3. Open `Stores -> Configuration -> Sales -> Payment Methods`.
4. Configure `Colibrix Gateway - General`: `API Base URL`, `Test Mode`, `Debug Logging`.
5. Enable `Colibrix Gateway - Card` and/or `Colibrix Gateway - APM`. Each method has its own `Project ID`, `API Key` and `Signature Key`. A method is shown at checkout only when these three values are set.

## Upgrade to 2.5.0

APM has its own Project ID, API Key and Signature Key. They are empty after the update, and APM is not shown at checkout until you enter them. The Card method keeps the values that were saved before the update. A callback for an APM order created before the update fails when the APM credentials are empty.

## Endpoints

- Checkout start: `/colibrix/payment/start`
- Redirect/init: `/colibrix/payment/redirect`
- Return: `/colibrix/payment/result`
- Webhook: `/colibrix/payment/webhook`

## Local test environment

This branch ships its own `docker-compose.yml` and `docker/` directory for Magento 2.4.x.

Default behavior:

- starts PHP 8.2 + Apache + MySQL 8 + OpenSearch + Redis + MailHog
- downloads a Magento Open Source 2.4.7-p1 source archive on first boot
- installs Composer dependencies inside the container
- overlays this module into the Magento document root on container start

Default ports:

- Storefront: `http://localhost:8247`
- MailHog: `http://localhost:8248`
- MySQL: `localhost:33247`

## Notes

- The module uses `mg2-order-{increment_id}` as `tracking_id`.
- Return flow accepts a success redirect without a valid signed token only when a local payment attempt already exists for the same order and method.
- Webhook remains the source of truth for final payment state transitions.