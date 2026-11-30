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
 * The value of `x-mcp-file` in a tool's input schema.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class FileInputDescriptor implements \JsonSerializable
{
    public const KEYWORD = 'x-mcp-file';

    /**
     * @param list<string>|null $accept  media types or dot-prefixed extensions for a file picker
     * @param int|null          $maxSize maximum decoded size of each file in bytes
     */
    public function __construct(
        public readonly ?array $accept = null,
        public readonly ?int $maxSize = null,
    ) {
        if (null !== $maxSize && $maxSize < 0) {
            throw new InvalidArgumentException('maxSize must not be negative.');
        }
    }

    /**
     * Whether the declared `accept` list allows a file. No list allows everything.
     *
     * Entries are exact media types, `type/*` wildcards or dot-prefixed extensions.
     */
    public function accepts(string $mimeType, ?string $name = null): bool
    {
        if (null === $this->accept || [] === $this->accept) {
            return true;
        }

        $mimeType = strtolower(trim(explode(';', $mimeType)[0]));

        foreach ($this->accept as $pattern) {
            $pattern = strtolower($pattern);

            if ('.' === ($pattern[0] ?? '')) {
                if (null !== $name && str_ends_with(strtolower($name), $pattern)) {
                    return true;
                }
            } elseif (str_ends_with($pattern, '/*')) {
                if (str_starts_with($mimeType, substr($pattern, 0, -1))) {
                    return true;
                }
            } elseif ($pattern === $mimeType) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{accept?: list<string>, maxSize?: int}
     */
    public function jsonSerialize(): array
    {
        $data = [];

        if (null !== $this->accept) {
            $data['accept'] = $this->accept;
        }

        if (null !== $this->maxSize) {
            $data['maxSize'] = $this->maxSize;
        }

        return $data;
    }
}
