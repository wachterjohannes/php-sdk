<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Server\Extension\Files;

use Mcp\Schema\Extension\Files\FileInput;

/**
 * A file the tool may read, after every check has passed.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class UploadedFile
{
    /**
     * @param \Closure(): string $reader returns the bytes
     */
    public function __construct(
        public readonly FileInput $input,
        private readonly \Closure $reader,
    ) {
    }

    public function contents(): string
    {
        return ($this->reader)();
    }
}
