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
 * A SHA-256 digest over the original bytes of a file.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class FileDigest implements \JsonSerializable
{
    public const ALGORITHM = 'sha-256';

    /**
     * @param string $value base64url, no padding
     */
    public function __construct(public readonly string $value)
    {
        if (1 !== preg_match('/^[A-Za-z0-9_-]{43}$/', $value)) {
            throw new InvalidArgumentException('A sha-256 digest must be 43 base64url characters without padding.');
        }
    }

    public static function fromBytes(string $bytes): self
    {
        return new self(rtrim(strtr(base64_encode(hash('sha256', $bytes, true)), '+/', '-_'), '='));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if (self::ALGORITHM !== ($data['algorithm'] ?? null) || !\is_string($data['value'] ?? null)) {
            throw new InvalidArgumentException('A digest needs the algorithm "sha-256" and a string "value".');
        }

        return new self($data['value']);
    }

    public function matches(string $bytes): bool
    {
        return hash_equals($this->value, self::fromBytes($bytes)->value);
    }

    /**
     * @return array{algorithm: string, value: string}
     */
    public function jsonSerialize(): array
    {
        return ['algorithm' => self::ALGORITHM, 'value' => $this->value];
    }
}
