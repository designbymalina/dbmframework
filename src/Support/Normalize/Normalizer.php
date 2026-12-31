<?php

/**
 * Application: DbM Framework
 * A lightweight PHP framework for building web applications.
 *
 * @author Artur Malinowski
 * @copyright Design by Malina (All Rights Reserved)
 * @license MIT
 * @link https://www.dbm.org.pl
 */

declare(strict_types=1);

namespace Dbm\Support\Normalize;

/**
 * Provides reusable methods for normalizing common data values.
 *
 * Normalization ensures consistent value representation without
 * performing validation or sanitization.
 */
final class Normalizer
{
    /**
     * Normalize a string by trimming leading and trailing whitespace.
     *
     * Non-string values are converted to an empty string.
     */
    public static function string(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /**
     * Normalize a string and return null when the result is empty.
     *
     * Useful for optional fields that should be stored as NULL
     * instead of an empty string.
     */
    public static function nullableString(mixed $value): ?string
    {
        $value = self::string($value);

        return $value === '' ? null : $value;
    }

    /**
     * Normalize a string to lowercase using multibyte character support.
     */
    public static function lowercase(mixed $value): string
    {
        return mb_strtolower(self::string($value));
    }
}
