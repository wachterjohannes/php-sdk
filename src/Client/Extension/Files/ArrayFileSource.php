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

use Http\Discovery\Psr17FactoryDiscovery;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Files on disk and in memory, by `FileInput.id`.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class ArrayFileSource implements FileSourceInterface
{
    private readonly StreamFactoryInterface $streams;

    /**
     * @param array<string, string> $paths the files on disk
     * @param array<string, string> $bytes the files in memory
     */
    public function __construct(
        private readonly array $paths = [],
        private readonly array $bytes = [],
        ?StreamFactoryInterface $streams = null,
    ) {
        $this->streams = $streams ?? Psr17FactoryDiscovery::findStreamFactory();
    }

    public function open(string $fileId): ?StreamInterface
    {
        if (isset($this->bytes[$fileId])) {
            return $this->streams->createStream($this->bytes[$fileId]);
        }

        if (isset($this->paths[$fileId]) && is_file($this->paths[$fileId])) {
            return $this->streams->createStreamFromFile($this->paths[$fileId], 'rb');
        }

        return null;
    }
}
