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

use Mcp\Client\Exception\InvalidArgumentException;
use Mcp\Client\Exception\RuntimeException;
use Mcp\Client\Stateless\ResultContinuationInterface;
use Mcp\Schema\Extension\Files\FileInput;
use Mcp\Schema\Extension\Files\UploadRequiredResult;

/**
 * Uploads the files an `upload_required` result asks for, so the client can retry the call.
 *
 * Assumption: the files of a call are the objects in its arguments that have the shape of a FileInput and no `data`.
 * The host must have the user's approval to send them before it makes the call.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class UploadContinuation implements ResultContinuationInterface
{
    public function __construct(
        private readonly FileTransfer $transfer,
        private readonly FileSourceInterface $source,
    ) {
    }

    public function supports(array $result): bool
    {
        return UploadRequiredResult::RESULT_TYPE === ($result['resultType'] ?? null);
    }

    public function handle(array $result, array $params): void
    {
        try {
            $request = UploadRequiredResult::fromArray($result);
        } catch (\Mcp\Schema\Exception\InvalidArgumentException $e) {
            throw new InvalidArgumentException('The upload request is invalid: '.$e->getMessage(), 0, $e);
        }

        $files = self::pendingFiles($params['arguments'] ?? []);
        $targets = [];
        foreach ($request->uploads as $target) {
            $targets[$target->fileId] = $target;
        }

        if ([] !== array_diff_key($files, $targets) || [] !== array_diff_key($targets, $files)) {
            throw new RuntimeException('The upload request does not match the files of the call.');
        }

        foreach ($files as $id => $file) {
            $bytes = $this->source->open($id) ?? throw new RuntimeException(\sprintf('No bytes for the file "%s".', $id));
            $this->transfer->upload($targets[$id], $file, $bytes);
        }
    }

    /**
     * @return array<string, FileInput>
     */
    private static function pendingFiles(mixed $value): array
    {
        $found = [];
        $walk = static function (mixed $node) use (&$walk, &$found): void {
            if ($node instanceof \JsonSerializable) {
                $node = json_decode((string) json_encode($node), true);
            }

            $node = $node instanceof \stdClass ? (array) $node : $node;
            if (!\is_array($node)) {
                return;
            }

            if (\is_string($node['id'] ?? null) && \is_string($node['mimeType'] ?? null) && \is_int($node['size'] ?? null)) {
                if ($node['size'] > 0 && !\array_key_exists('data', $node)) {
                    try {
                        $file = FileInput::fromArray(json_decode((string) json_encode($node), true));
                    } catch (\Mcp\Schema\Exception\InvalidArgumentException) {
                        return;
                    }
                    $found[$file->id] = $file;
                }

                return;
            }

            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($value);

        return $found;
    }
}
