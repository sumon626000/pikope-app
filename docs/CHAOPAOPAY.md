# ChaoPaoPay deposits

Admin: `/admin/chaopaopay` under Payments & reports. Configure merchant ID,
API key and webhook secret there. Existing saved secrets are retained when
password fields are left empty, and are never rendered in the admin HTML.
Merchant login and withdrawal passwords are not used or stored by this integration.

Enabled ChaoPaoPay takes precedence over ZiniPay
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

## Redeem payouts

Admin > Payments & reports > Redeem settings controls automatic payouts.
`autoPayoutEnabled` defaults off; `autoPayoutLimit` defaults to 1,000 BDT per
request. Amounts at or below the limit are queued and sent; amounts above it
remain pending for **Approve & pay** or **Reject**. A zero limit requires review
for every new request. Existing pending/approved requests are never automatically
converted or resent when the setting changes. 1 Piko coin always equals 1 BDT.

Win coins are held once when submitting. Both main and redeemable balances are
restored once on verified unpaid terminal failure. Timeouts, partial payouts and
unknown results hold the coins for verification. A timeout never causes a second
submission or an automatic refund. A durable queue claims each order before the
outbound request; duplicate callbacks and concurrent workers cannot submit it again.
Manual mark-paid, user cancellation and admin rejection cannot overlap a submitted
gateway payout. Unsent queued payouts can be cancelled and refunded by an admin.

Gateway funds are checked before sending. Insufficient balance leaves the request
queued. Add merchant balance, then use **Send queued payout**, or configure a
Hostinger cron job once per minute:

```sh
php /absolute/path/to/backend/bin/payout-worker.php
```

The worker also reconciles outstanding payouts using status queries. It cannot
be invoked over HTTP. Real-time signed callbacks use
`/webhooks/chaopaopay/payout`, followed by an independent authenticated status
lookup. Only a completed payout with matching order, transaction, amount,
currency and recipient amount is recorded as Paid. Fees from that status lookup
are recorded separately in Finance; callback-only fee fields are not trusted.
Existing app history and admin reports include those paid records.

Web/APK show the admin's automatic limit, Processing/Paid states, and refresh
outstanding redeems. New clients send a replay-safe request key; legacy clients
also receive the previous matching request during a 60-second double-submit window.

`backend/tests/payout_integration.php` requires isolated `payout_test` on local
port 3399. It prohibits network calls, uses simulated provider responses, and
tests limit boundaries, main/win balances, duplicate and concurrent submission,
callback verification, timeout recovery, partial payments and atomic accounting.
No live payouts are issued by these tests. Merchant payout fees and channel limits
must be verified with the provider before enabling live automatic transfers.
