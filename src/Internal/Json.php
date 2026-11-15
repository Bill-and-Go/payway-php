<?php

declare(strict_types=1);

namespace BasilBook\Payway\Internal;

/**
 * JSON as JavaScript's `JSON.stringify` writes it, so PHP sends PayWay the very bytes the
 * TypeScript does: no escaped slashes or Unicode, floats in their shortest form.
 *
 * @internal
 */
final class Json
{
    public static function encode(mixed $value): string
    {
        $was = ini_set('serialize_precision', '-1');
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } finally {
            if ($was !== false) {
                ini_set('serialize_precision', $was);
            }
        }
    }

    /** A reply's code as JavaScript's `String(x ?? '')` reads it: '00', 0 is '0', none is ''. */
    public static function code(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => \BasilBook\Khqr\Currency::jsNumber($value),
            default => '',
        };
    }
}
