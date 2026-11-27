<?php

declare(strict_types=1);

namespace BasilBook\Payway;

/** A KHQR for one amount, as PayWay hands it back (`PaywayQr` in `@bill-and-go/payway`). */
final class PaywayQr
{
    public const FROM_PAYWAY = 'payway';
    public const DRAWN = 'drawn';

    /**
     * @param string                 $tranId      The `tran_id`: your reference, what PayWay's callback and check-transaction name.
     * @param string                 $qr          The KHQR text a bank app scans (`qrString`).
     * @param \DateTimeImmutable     $expiresAt   When bank apps stop taking it.
     * @param string|null            $deeplink    ABA's app link (`abapay_deeplink`): on the same phone it opens ABA Mobile on this payment. Only ever an ABA address.
     * @param string|null            $checkoutUrl PayWay's own checkout page for this QR (`checkout_qr_url`): https on PayWay's host only.
     * @param string|null            $image       With format 'image': the QR as a `data:` URL — PayWay's own image when it sent one, else drawn from `qr`.
     * @param 'payway'|'drawn'|null  $imageFrom   Where `image` came from.
     */
    public function __construct(
        public readonly string $tranId,
        public readonly string $qr,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly ?string $deeplink = null,
        public readonly ?string $checkoutUrl = null,
        public readonly ?string $image = null,
        public readonly ?string $imageFrom = null,
    ) {
    }
}
