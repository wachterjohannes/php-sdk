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
 * Where a client fetches a file a tool produced. Listed in the `_meta` of a tool result.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class DownloadTarget implements \JsonSerializable
{
    /**
     * @param int                       $size        size in bytes after any Content-Encoding is removed
     * @param array<string, string>     $headers     headers the client sends with the GET
     * @param 'omit'|'include'          $credentials
     * @param array<string, mixed>|null $meta        not used for the transfer
     */
    public function __construct(
        public readonly string $mimeType,
        public readonly int $size,
        public readonly string $credentials,
        public readonly ?string $url = null,
        public readonly ?string $path = null,
        public readonly ?string $name = null,
        public readonly ?FileDigest $digest = null,
        public readonly array $headers = [],
        public readonly ?string $expiresAt = null,
        public readonly ?array $meta = null,
    ) {
        if ($size < 0) {
            throw new InvalidArgumentException('A download size must not be negative.');
        }

        TargetRules::checkLocation($url, $path);
        TargetRules::checkCredentials($credentials);
        TargetRules::checkExpiry($expiresAt);
        TargetRules::checkHeaders($headers, null !== $path || 'include' === $credentials);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $data): self
    {
        $data = TargetRules::withoutNulls($data);
        TargetRules::onlyKnownMembers($data, ['name', 'mimeType', 'size', 'digest', 'url', 'path', 'headers', 'credentials', 'expiresAt', '_meta']);

        foreach (['name', 'mimeType', 'url', 'path', 'expiresAt'] as $key) {
            if (isset($data[$key]) && !\is_string($data[$key])) {
                throw new InvalidArgumentException(\sprintf('The target member "%s" must be a string.', $key));
            }
        }

        if (!isset($data['mimeType']) || !\is_int($data['size'] ?? null)) {
            throw new InvalidArgumentException('A download target needs a string "mimeType" and an integer "size".');
        }

        foreach (['digest', 'headers', '_meta'] as $key) {
            if (isset($data[$key]) && !\is_array($data[$key])) {
                throw new InvalidArgumentException(\sprintf('The target member "%s" must be an object.', $key));
            }
        }

        return new self(
            $data['mimeType'],
            $data['size'],
            TargetRules::checkCredentials($data['credentials'] ?? null),
            $data['url'] ?? null,
            $data['path'] ?? null,
            $data['name'] ?? null,
            isset($data['digest']) ? FileDigest::fromArray($data['digest']) : null,
            $data['headers'] ?? [],
            $data['expiresAt'] ?? null,
            $data['_meta'] ?? null,
        );
    }

    /**
     * Reads the downloads from the `_meta` of a tool result. Returns an empty list when there are none.
     *
     * @param array<string, mixed>|null $resultMeta the `_meta` of a CallToolResult
     *
     * @return list<self>
     *
     * @throws InvalidArgumentException if a listed target is invalid
     */
    public static function listFromMeta(?array $resultMeta): array
    {
        $files = $resultMeta[FilesExtension::EXTENSION_ID] ?? null;
        $list = \is_array($files) ? ($files['downloads'] ?? null) : null;

        if (!\is_array($list)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $entry): self => self::fromArray(\is_array($entry) ? $entry : throw new InvalidArgumentException('A download entry must be an object.')),
            $list,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $data = [];

        if (null !== $this->name) {
            $data['name'] = $this->name;
        }

        $data['mimeType'] = $this->mimeType;
        $data['size'] = $this->size;

        if (null !== $this->digest) {
            $data['digest'] = $this->digest;
        }

        if (null !== $this->url) {
            $data['url'] = $this->url;
        }

        if (null !== $this->path) {
            $data['path'] = $this->path;
        }

        if ([] !== $this->headers) {
            $data['headers'] = $this->headers;
        }

        $data['credentials'] = $this->credentials;

        if (null !== $this->expiresAt) {
            $data['expiresAt'] = $this->expiresAt;
        }

        if (null !== $this->meta) {
            $data['_meta'] = $this->meta;
        }

        return $data;
    }
}
