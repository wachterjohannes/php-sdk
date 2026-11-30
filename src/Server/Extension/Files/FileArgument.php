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
use Mcp\Schema\Extension\Files\FileInputDescriptor;
use Mcp\Server\Capability\Attribute\Schema;

/**
 * Marks a tool parameter as a file argument. Publishes the `x-mcp-file` schema.
 *
 * The parameter receives the raw argument. Pass it to {@see FileUploads::receive()}.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class FileArgument extends Schema
{
    /**
     * @param list<string>|null $accept        media types or dot-prefixed extensions for a file picker
     * @param int|null          $maxSize       maximum decoded size of each file in bytes
     * @param bool              $requireDigest the tool needs a SHA-256 digest of the file
     */
    public function __construct(?array $accept = null, ?int $maxSize = null, bool $requireDigest = false, ?string $description = null)
    {
        parent::__construct(
            definition: FileInput::schema(new FileInputDescriptor($accept, $maxSize), $requireDigest) + (null !== $description ? ['description' => $description] : []),
        );
    }
}
