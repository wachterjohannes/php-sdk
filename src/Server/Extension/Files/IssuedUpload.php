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

use Mcp\Schema\Extension\Files\UploadTarget;

/**
 * An upload target and the server's own reference to what it points at.
 *
 * The reference travels in the signed `requestState` and comes back to
 * {@see UploadTargetProviderInterface::confirm()}. It is not shown to the client.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class IssuedUpload
{
    public function __construct(
        public readonly UploadTarget $target,
        public readonly string $reference,
    ) {
    }
}
