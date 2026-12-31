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

namespace Dbm\Infrastructure\Cookie;

use InvalidArgumentException;

class CookieManager
{
    /**
     * Sets a cookie.
     *
     * @param string $cookieName
     * @param string $cookieValue
     * @param int    $expiry    Lifetime in seconds.
     * @param bool   $secure    HTTPS only.
     * @param bool   $httpOnly  Not accessible through JavaScript.
     * @param string $sameSite  Lax, Strict or None.
     * @param string $path      Cookie path.
     * @param string $domain    Cookie domain.
     */
    public function setCookie(
        string $cookieName,
        string $cookieValue,
        int $expiry = 86400,
        bool $secure = true,
        bool $httpOnly = true,
        string $sameSite = 'Lax',
        string $path = '/',
        string $domain = ''
    ): void {
        $this->validateCookieName($cookieName);

        // Preserve the original behavior: do not set empty values.
        if ($cookieValue === '') {
            return;
        }

        $sameSite = $this->normalizeSameSite($sameSite);

        if ($sameSite === 'None') {
            $secure = true;
        }

        setcookie($cookieName, $cookieValue, [
            'expires' => time() + $expiry,
            'path' => $path,
            'domain' => $domain,
            'secure' => $secure,
            'httponly' => $httpOnly,
            'samesite' => $sameSite,
        ]);

        // Keep the cookie available during the current request,
        // matching the behavior of the previous implementation.
        $_COOKIE[$cookieName] = $cookieValue;
    }

    /**
     * Retrieves a cookie value.
     */
    public function getCookie(string $cookieName): ?string
    {
        $value = $_COOKIE[$cookieName] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Deletes a cookie.
     *
     * The path and domain must match the attributes used when
     * the cookie was originally created.
     */
    public function unsetCookie(
        string $cookieName,
        bool $secure = true,
        bool $httpOnly = true,
        string $sameSite = 'Lax',
        string $path = '/',
        string $domain = ''
    ): void {
        $this->validateCookieName($cookieName);

        $sameSite = $this->normalizeSameSite($sameSite);

        if ($sameSite === 'None') {
            $secure = true;
        }

        setcookie($cookieName, '', [
            'expires' => time() - 3600,
            'path' => $path,
            'domain' => $domain,
            'secure' => $secure,
            'httponly' => $httpOnly,
            'samesite' => $sameSite,
        ]);

        unset($_COOKIE[$cookieName]);
    }

    /**
     * Validates the cookie name.
     */
    private function validateCookieName(string $cookieName): void
    {
        if ($cookieName === '') {
            throw new InvalidArgumentException(
                'Cookie name cannot be empty.'
            );
        }
    }

    /**
     * Normalizes and validates the SameSite attribute.
     */
    private function normalizeSameSite(string $sameSite): string
    {
        $sameSite = ucfirst(strtolower($sameSite));

        if (!in_array($sameSite, ['Lax', 'Strict', 'None'], true)) {
            throw new InvalidArgumentException(
                'Invalid SameSite value. Allowed values: Lax, Strict, None.'
            );
        }

        return $sameSite;
    }
}
