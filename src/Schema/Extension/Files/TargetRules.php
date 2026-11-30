<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Schema\Extension\Files;

use Mcp\Schema\Exception\InvalidArgumentException;

/**
 * The structural rules every upload and download target must meet.
 *
 * Network-level rules (addresses, redirects, credentials) belong to the client that performs the transfer.
 *
 * @internal
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class TargetRules
{
    private const FORBIDDEN_HEADERS = [
        'accept-charset', 'accept-encoding', 'access-control-request-headers', 'access-control-request-method',
        'connection', 'content-length', 'cookie', 'cookie2', 'date', 'dnt', 'expect', 'host', 'keep-alive',
        'origin', 'referer', 'set-cookie', 'te', 'trailer', 'transfer-encoding', 'upgrade', 'via', 'authorization',
    ];

    private const ROUTING_HEADERS = [
        'forwarded', 'x-original-url', 'x-rewrite-url', 'x-http-method-override', 'x-http-method', 'x-method-override',
    ];

    /**
     * @param array<string, mixed> $data
     * @param list<string>         $allowed
     */
    public static function onlyKnownMembers(array $data, array $allowed): void
    {
        foreach (array_keys($data) as $key) {
            if (!\in_array($key, $allowed, true)) {
                throw new InvalidArgumentException(\sprintf('The target has the unknown member "%s".', $key));
            }
        }
    }

    public static function checkLocation(?string $url, ?string $path): void
    {
        if ((null === $url) === (null === $path)) {
            throw new InvalidArgumentException('A target needs exactly one of "url" and "path".');
        }

        if (null !== $path) {
            if (1 !== preg_match('#^(?:/[A-Za-z0-9._~-]+)+$#', $path) || \in_array(true, array_map(static fn (string $s): bool => '.' === $s || '..' === $s, explode('/', $path)), true)) {
                throw new InvalidArgumentException('A target path must be one or more segments of letters, digits, "-", "_", "~" and ".", and none may be "." or "..".');
            }

            return;
        }

        $parts = parse_url((string) $url);
        if (false === $parts || 'https' !== ($parts['scheme'] ?? null) || '' === ($parts['host'] ?? '')) {
            throw new InvalidArgumentException('A target url must be an absolute https URL.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('A target url must not contain userinfo.');
        }
    }

    /**
     * @param array<string, mixed> $headers
     *
     * @return array<string, string>
     */
    public static function checkHeaders(array $headers, bool $restricted): array
    {
        $checked = [];

        foreach ($headers as $name => $value) {
            $name = (string) $name;
            $lower = strtolower($name);

            if (!\is_string($value) || 1 !== preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/", $name) || 1 !== preg_match('/^[\x20-\x7E\x80-\xFF\t]*$/', $value)) {
                throw new InvalidArgumentException(\sprintf('The target header "%s" is not valid.', $name));
            }

            if (\in_array($lower, self::FORBIDDEN_HEADERS, true) || str_starts_with($lower, 'proxy-') || str_starts_with($lower, 'sec-')) {
                throw new InvalidArgumentException(\sprintf('The target header "%s" is not allowed.', $name));
            }

            if ($restricted && (\in_array($lower, self::ROUTING_HEADERS, true) || str_starts_with($lower, 'x-forwarded-'))) {
                throw new InvalidArgumentException(\sprintf('The target header "%s" is not allowed on a path or include target.', $name));
            }

            $checked[$name] = $value;
        }

        return $checked;
    }

    public static function checkExpiry(?string $expiresAt): void
    {
        if (null === $expiresAt) {
            return;
        }

        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:[Zz]|[+-]\d{2}:\d{2})$/', $expiresAt) || false === strtotime($expiresAt)) {
            throw new InvalidArgumentException('expiresAt must be an RFC 3339 timestamp with a time zone.');
        }
    }

    /**
     * @return 'omit'|'include'
     */
    public static function checkCredentials(mixed $credentials): string
    {
        if ('omit' === $credentials) {
            return 'omit';
        }

        if ('include' === $credentials) {
            return 'include';
        }

        throw new InvalidArgumentException('credentials must be "omit" or "include".');
    }

    /**
     * A member whose value is null counts as absent.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function withoutNulls(array $data): array
    {
        return array_filter($data, static fn (mixed $v): bool => null !== $v);
    }
}
