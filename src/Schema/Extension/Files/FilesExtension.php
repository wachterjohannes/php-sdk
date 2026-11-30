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

use Mcp\Schema\Extension\AbstractExtension;
use Mcp\Schema\Extension\ExtensionIdentifier;

/**
 * The File Uploads and Downloads extension (io.modelcontextprotocol/files).
 *
 * The same class declares the settings of both peers. A server sets `upload`
 * and `maxInlineBytes`, a client sets `upload` and `download`.
 *
 * Assumption: the extension is an experimental draft and can change.
 *
 * @see https://github.com/modelcontextprotocol/experimental-ext-file-uploads/blob/main/specification/draft/file-uploads.md
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class FilesExtension extends AbstractExtension
{
    public const EXTENSION_ID = 'io.modelcontextprotocol/files';

    /**
     * @param bool     $upload         the peer supports out-of-band uploads and the `upload_required` result
     * @param bool     $download       the client accepts download targets
     * @param int|null $maxInlineBytes the largest total size of inline `data` a server accepts in one request
     */
    public function __construct(
        public readonly bool $upload = false,
        public readonly bool $download = false,
        public readonly ?int $maxInlineBytes = null,
    ) {
    }

    public function getId(): ExtensionIdentifier
    {
        return new ExtensionIdentifier(self::EXTENSION_ID);
    }

    /**
     * @return array{upload?: \stdClass, download?: \stdClass, maxInlineBytes?: int}
     */
    public function getCapabilities(): array
    {
        $settings = [];

        if ($this->upload) {
            $settings['upload'] = new \stdClass();
        }

        if ($this->download) {
            $settings['download'] = new \stdClass();
        }

        if (null !== $this->maxInlineBytes) {
            $settings['maxInlineBytes'] = $this->maxInlineBytes;
        }

        return $settings;
    }

    /**
     * Reads the settings a peer declared. Unknown fields are ignored.
     *
     * @param array<string, mixed>|\stdClass|null $settings
     */
    public static function fromSettings(array|\stdClass|null $settings): self
    {
        $settings = (array) $settings;
        $max = $settings['maxInlineBytes'] ?? null;

        return new self(
            \array_key_exists('upload', $settings),
            \array_key_exists('download', $settings),
            \is_int($max) && $max >= 0 ? $max : null,
        );
    }
}
