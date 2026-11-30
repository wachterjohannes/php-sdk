<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Client\Extension\Files;

use Mcp\Client\Exception\InvalidArgumentException;

/**
 * Which servers' targets the client sends files to.
 *
 * Assumption: the client does not resolve addresses, so the operator names the allowed origins instead of
 * relying on the IANA special-purpose check of the draft. A target on another origin is refused.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class FileTransferPolicy
{
    /** @var list<string> */
    private readonly array $origins;

    /**
     * @param list<string> $allowedOrigins   https origins such as "https://upload.example.com"
     * @param int|null     $maxDownloadBytes the largest file the client saves, in addition to the target's own size
     */
    public function __construct(
        array $allowedOrigins,
        public readonly ?int $maxDownloadBytes = null,
    ) {
        $origins = [];
        foreach ($allowedOrigins as $origin) {
            $origins[] = self::originOf($origin) ?? throw new InvalidArgumentException(\sprintf('"%s" is not an https origin.', $origin));
        }
        $this->origins = $origins;
    }

    public function allows(string $url): bool
    {
        $origin = self::originOf($url);

        return null !== $origin && \in_array($origin, $this->origins, true);
    }

    private static function originOf(string $url): ?string
    {
        $parts = parse_url($url);
        if (false === $parts || 'https' !== ($parts['scheme'] ?? null) || '' === ($parts['host'] ?? '')) {
            return null;
        }

        return 'https://'.strtolower($parts['host']).(isset($parts['port']) && 443 !== $parts['port'] ? ':'.$parts['port'] : '');
    }
}
