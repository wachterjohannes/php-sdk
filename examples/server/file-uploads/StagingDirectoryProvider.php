<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Example\Server\FileUploads;

use Mcp\Schema\Extension\Files\FileInput;
use Mcp\Schema\Extension\Files\UploadTarget;
use Mcp\Server\Extension\Files\IssuedUpload;
use Mcp\Server\Extension\Files\UploadedFile;
use Mcp\Server\Extension\Files\UploadTargetProviderInterface;
use Mcp\Server\RequestContext;

/**
 * Stages uploads in a directory. The upload endpoint is yours: it must write the bytes it receives to
 * `$directory/<reference>` and accept one write of the declared size.
 *
 * A real server would hand out pre-signed URLs of an object store instead.
 */
final class StagingDirectoryProvider implements UploadTargetProviderInterface
{
    public function __construct(
        private readonly string $directory,
        private readonly string $uploadBaseUrl,
    ) {
    }

    public function issue(FileInput $file, RequestContext $context): IssuedUpload
    {
        $reference = bin2hex(random_bytes(16));

        return new IssuedUpload(
            new UploadTarget(
                fileId: $file->id,
                credentials: 'omit',
                url: rtrim($this->uploadBaseUrl, '/').'/'.$reference,
                headers: ['Content-Type' => $file->mimeType],
                expiresAt: gmdate('Y-m-d\TH:i:s\Z', time() + 300),
            ),
            $reference,
        );
    }

    public function confirm(FileInput $file, string $reference): ?UploadedFile
    {
        $path = $this->directory.'/'.basename($reference);

        // The size is checked again here: the client's metadata is only a claim.
        if (!is_file($path) || filesize($path) !== $file->size) {
            return null;
        }

        return new UploadedFile($file, static fn (): string => (string) file_get_contents($path));
    }
}
