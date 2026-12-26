<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Support;

use JsonException;
use Vaulter\Pdf\Data\PdfProblem;

final class CanonicalJson
{
    public static function encode(mixed $value): string
    {
        $normalized = self::normalize($value);

        try {
            return json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            throw new PdfProblem('invalid_layer_input', 422, 'Payload cannot be encoded as canonical JSON.');
        }
    }

    public static function sha256(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    /**
     * @param  int<1, max>          $maxDepth
     * @return array<string, mixed>
     */
    public static function decodeObject(string $raw, int $maxDepth = 32): array
    {
        if (trim($raw) === '') {
            throw new PdfProblem('invalid_layer_input', 422, 'Request body must be a JSON object.');
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, $maxDepth, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PdfProblem('invalid_layer_input', 422, 'Malformed or overly nested JSON payload.');
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new PdfProblem('invalid_layer_input', 422, 'Request body must be a JSON object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            if (is_float($value) && (!is_finite($value))) {
                throw new PdfProblem('invalid_layer_input', 422, 'Non-finite numeric values are forbidden.');
            }

            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::normalize(...), $value);
        }

        $copy = [];
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            $copy[(string) $key] = self::normalize($value[$key]);
        }

        return $copy;
    }
}
