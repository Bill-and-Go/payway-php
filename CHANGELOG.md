# Changelog

All notable changes to `basilbook/payway`. Versions follow [Semantic Versioning](https://semver.org/)
and move in step with the npm twin, `@basilbook/payway`: the same version for the same calls and the
same behavior.

## 0.1.0 (unreleased)

The first release: the same calls as `@basilbook/payway` 0.1.0, checked against the TypeScript's test
vectors.

- `PaywayClient`: `generateQr` (KHQR text, or an image with `format: 'image'`), `checkQr`, `checkTransaction`, `refundedSoFar`, `refund`, `checkRefundDetails`, over PSR-18.
- Signing: `PaywayClient::hash`, `reqTime`, `merchantAuth`, `refundPublicKey`, `refundPem`, `tranId`.
- Links kept only on ABA and PayWay: `abaDeeplink`, `checkoutUrl` (no user, no port, no space, control character or backslash).
- Typed errors: `PaywayInputException`, `PaywayRefusedException`, `PaywayUnreachableException`, `PaywayConfigException` (a refund with no refund key, or one that is not an RSA public key).
