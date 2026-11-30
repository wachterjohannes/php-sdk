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

use Psr\Http\Message\StreamInterface;

/**
 * Where the client reads the bytes of the files it uploads, by `FileInput.id`.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
interface FileSourceInterface
{
    /**
     * Returns null when the source does not know the file.
     */
    public function open(string $fileId): ?StreamInterface;
}
