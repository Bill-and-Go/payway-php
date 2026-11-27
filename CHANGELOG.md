# Changelog

All notable changes to `bill-and-go/payway` (`basilbook/payway` until 0.1.1). Versions follow [Semantic Versioning](https://semver.org/)
and move in step with the npm twin, `@bill-and-go/payway`: the same version for the same calls and the
same behavior.


## 0.1.1

Renamed: the package is `bill-and-go/payway` on Packagist, from `github.com/Bill-and-Go/payway-php`, made
by bill&go. `basilbook/payway` is abandoned for it. Nothing else changed: the namespace, the calls and
their behavior are as in 0.1.0. To move, `composer remove basilbook/payway` and `composer require
bill-and-go/payway`.
## 0.2.0 — 2026-11-19

Payouts, from ABA's documentation (not yet confirmed by an answer from ABA; see the README). The same
change as `@bill-and-go/payway` 0.2.0.

- `addPayoutBeneficiary`, `setPayoutBeneficiaryStatus` and `payout`: whitelist a beneficiary, switch it on or off, and pay the beneficiaries out (`['payee' => …, 'amount' => …]`, minor units).
- `generateQr(…, payout: …)`: split a QR's payment among beneficiaries; they must add up to the QR's amount.
- `PaywayConfig` `payoutKey`: ABA's RSA public key for payouts. A payout or whitelist call without it is a `PaywayConfigException`, sent nothing.
- `PaywayInputException` gains the problems `payee`, `amount`, `beneficiaries`, `status` and `tranId` (a payout's `tran_id` over 20 characters; its beneficiaries over 1000 characters once encrypted).
- A payout is paid only on status code `0`, as ABA's payout page says; any other code is a `PaywayRefusedException`.
- Results `PaywayBeneficiary`, `PaywayPayout`, `PaywayPaidBeneficiary`; constants `PaywayClient::PAYOUT_MINIMUM`, `::PAYOUT_MAX_BENEFICIARIES`.

## 0.1.0 — 2026-11-16

The first release: the same calls as `@bill-and-go/payway` 0.1.0, checked against the TypeScript's test
vectors.

- `PaywayClient`: `generateQr` (KHQR text, or an image with `format: 'image'`), `checkQr`, `checkTransaction`, `refundedSoFar`, `refund`, `checkRefundDetails`, over PSR-18.
- Signing: `PaywayClient::hash`, `reqTime`, `merchantAuth`, `refundPublicKey`, `refundPem`, `tranId`.
- Links kept only on ABA and PayWay: `abaDeeplink`, `checkoutUrl` (no user, no port, no space, control character or backslash).
- Typed errors: `PaywayInputException`, `PaywayRefusedException`, `PaywayUnreachableException`, `PaywayConfigException` (a refund with no refund key, or one that is not an RSA public key).
