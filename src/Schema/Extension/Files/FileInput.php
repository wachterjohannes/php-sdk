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
 * The value of a file argument: metadata plus, for an inline transfer, the bytes.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class FileInput implements \JsonSerializable
{
    /**
     * @param string          $id       1 to 128 characters, unique within the call
     * @param string          $mimeType "application/octet-stream" if unknown
     * @param int             $size     decoded size in bytes
     * @param string|null     $data     RFC 4648 base64 of the bytes. Absent means an out-of-band upload when size is greater than 0
     * @param FileDigest|null $digest   SHA-256 over the original bytes
     */
    public function __construct(
        public readonly string $id,
        public readonly string $mimeType,
        public readonly int $size,
        public readonly ?string $name = null,
        public readonly ?string $data = null,
        public readonly ?FileDigest $digest = null,
    ) {
        $length = \strlen($id);
        if ($length < 1 || $length > 128) {
            throw new InvalidArgumentException('A file id must have 1 to 128 characters.');
        }

        if ($size < 0) {
            throw new InvalidArgumentException('A file size must not be negative.');
        }
    }

    /**
     * Describes a file held in memory. Inline when `$inline` is true, otherwise metadata only.
     */
    public static function fromBytes(string $id, string $bytes, string $mimeType = 'application/octet-stream', ?string $name = null, bool $inline = true, bool $withDigest = false): self
    {
        return new self(
            $id,
            $mimeType,
            \strlen($bytes),
            $name,
            $inline && '' !== $bytes ? base64_encode($bytes) : null,
            $withDigest ? FileDigest::fromBytes($bytes) : null,
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $data): self
    {
        if (!\is_string($data['id'] ?? null) || !\is_string($data['mimeType'] ?? null) || !\is_int($data['size'] ?? null)) {
            throw new InvalidArgumentException('A file needs a string "id", a string "mimeType" and an integer "size".');
        }

        foreach (['name', 'data'] as $key) {
            if (\array_key_exists($key, $data) && !\is_string($data[$key])) {
                throw new InvalidArgumentException(\sprintf('The file member "%s" must be a string.', $key));
            }
        }

        $digest = $data['digest'] ?? null;
        if (null !== $digest && !\is_array($digest)) {
            throw new InvalidArgumentException('The file member "digest" must be an object.');
        }

        return new self(
            $data['id'],
            $data['mimeType'],
            $data['size'],
            $data['name'] ?? null,
            $data['data'] ?? null,
            null !== $digest ? FileDigest::fromArray($digest) : null,
        );
    }

    /**
     * The JSON schema a server publishes for a file argument.
     *
     * @return array<string, mixed>
     */
    public static function schema(?FileInputDescriptor $descriptor = null, bool $requireDigest = false): array
    {
        $required = ['id', 'mimeType', 'size'];
        if ($requireDigest) {
            $required[] = 'digest';
        }

        return [
            'type' => 'object',
            FileInputDescriptor::KEYWORD => (object) ($descriptor?->jsonSerialize() ?? []),
            'properties' => [
                'id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                'name' => ['type' => 'string'],
                'mimeType' => ['type' => 'string'],
                'size' => ['type' => 'integer', 'minimum' => 0],
                'digest' => [
                    'type' => 'object',
                    'properties' => [
                        'algorithm' => ['const' => FileDigest::ALGORITHM],
                        'value' => ['type' => 'string'],
                    ],
                    'required' => ['algorithm', 'value'],
                ],
                'data' => ['type' => 'string'],
            ],
            'required' => $required,
        ];
    }

    public function isEmpty(): bool
    {
        return 0 === $this->size;
    }

    public function isInline(): bool
    {
        return null !== $this->data;
    }

    /**
     * The decoded bytes of an inline file, or null when the data is absent or not valid base64.
     */
    public function decode(): ?string
    {
        if (null === $this->data) {
            return null;
        }

        $bytes = base64_decode($this->data, true);

        return false === $bytes ? null : $bytes;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $data = ['id' => $this->id, 'mimeType' => $this->mimeType, 'size' => $this->size];

        if (null !== $this->name) {
            $data['name'] = $this->name;
        }

        if (null !== $this->digest) {
            $data['digest'] = $this->digest;
        }

        if (null !== $this->data) {
            $data['data'] = $this->data;
        }

        return $data;
    }
}
