<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Support;

use stdClass;

/**
 * Type-safe database row property extractors for PHPStan max soundness across PostgreSQL and SQLite drivers.
 */
final class DbRow
{
    public static function str(stdClass $row, string $column, string $default = ''): string
    {
        $vars = get_object_vars($row);
        $value = $vars[$column] ?? null;
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $default;
    }

    public static function nullableStr(stdClass $row, string $column): ?string
    {
        $vars = get_object_vars($row);
        $value = $vars[$column] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    public static function int(stdClass $row, string $column, int $default = 0): int
    {
        $vars = get_object_vars($row);
        $value = $vars[$column] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }

        return $default;
    }

    public static function nullableInt(stdClass $row, string $column): ?int
    {
        $vars = get_object_vars($row);
        $value = $vars[$column] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    public static function bool(stdClass $row, string $column): bool
    {
        $vars = get_object_vars($row);
        $value = $vars[$column] ?? false;
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 't', 'yes'], true);
        }

        return false;
    }
}
