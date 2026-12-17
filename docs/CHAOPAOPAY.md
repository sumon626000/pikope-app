# ChaoPaoPay deposits

Admin: `/admin/chaopaopay` under Payments & reports. Configure merchant ID,
API key and webhook secret there. Existing saved secrets are retained when
password fields are left empty, and are never rendered in the admin HTML.
Merchant login and withdrawal passwords are not used or stored by this integration.

Only PayIn is implemented. Enabled ChaoPaoPay takes precedence over ZiniPay
for the local payment option. bKash (101), Nagad (102) and Rocket (103) use
the existing deposit min/max, coin conversion and pack bonus settings.

Endpoints:

- Authenticated POST `/deposit/chaopaopay/start`: bdt, methodCode, optional packId/qty.
- Authenticated POST `/deposit/chaopaopay/finish`: depositId, owned by that user.
- POST `/webhooks/chaopaopay`: provider HMAC-SHA256 signature_v2 callback.
- GET `/deposit/chaopaopay/return`: browser return, never proof of payment.

The callback validates the documented canonical signature, then independently
queries the merchant transaction status. Credit requires completed PayIn,
matching order, transaction, BDT currency, exact order/paid amount, and fee/net
reconciliation. No credit for partial payment, a redirect or client-supplied status.
Database row locks and a single transaction protect the wallet, ledger, deposit
record and recorded gateway fee. Full paid coins plus applicable pack bonus are
credited as playable coins, with the actual merchant fee recorded in Finance
separately. Financial reporting includes ChaoPaoPay deposits and reconciliation.

The expected merchant PayIn fee is 7%; the backend records the fee returned by
the verified gateway transaction rather than assuming every payment has that fee.

Provider reference: https://chaopaopay.com/docs/ (reviewed 2026-12-17).

Validation: `backend/tests/chaopaopay_integration.php` uses only local
`chaopao_test` on port 3399. Existing finance integration tests also run on their
separate local database. Live authentication check uses the read-only merchant
balance endpoint and does not create a payment or move funds. A real completed
payment and callback still require payment through the provider's checkout.

Checkout URLs require HTTPS, matching order/currency/amount and a transaction ID.
The exact external checkout host `pay.fstqbs4qvv.com` is also allowed: it was
observed in the authenticated status response for an existing merchant order.
Other external domains, user-info and nonstandard ports remain rejected.
Run `php backend/tests/chaopaopay_checkout_test.php` for isolated URL validation checks.
