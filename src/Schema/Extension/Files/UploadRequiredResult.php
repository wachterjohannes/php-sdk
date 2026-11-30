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
use Mcp\Schema\Extension\ExtensionResultInterface;

/**
 * Tells the client to upload files out of band and then retry the call.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class UploadRequiredResult implements ExtensionResultInterface
{
    public const RESULT_TYPE = 'upload_required';

    /**
     * @param list<UploadTarget> $uploads      one target for each file the client sends out of band
     * @param string             $requestState opaque to the client, which echoes it on the retry
     */
    public function __construct(
        public readonly array $uploads,
        public readonly string $requestState,
    ) {
        if ([] === $uploads) {
            throw new InvalidArgumentException('An upload request needs at least one target.');
        }

        $seen = [];
        foreach ($uploads as $target) {
            if (isset($seen[$target->fileId])) {
                throw new InvalidArgumentException(\sprintf('The file "%s" has more than one upload target.', $target->fileId));
            }
            $seen[$target->fileId] = true;
        }
    }

    /**
     * @param array<string, mixed> $data the `result` of the response
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $data): self
    {
        if (self::RESULT_TYPE !== ($data['resultType'] ?? null) || !\is_array($data['uploads'] ?? null) || !\is_string($data['requestState'] ?? null)) {
            throw new InvalidArgumentException('An upload request needs the resultType "upload_required", an "uploads" list and a string "requestState".');
        }

        $uploads = [];
        foreach ($data['uploads'] as $entry) {
            if (!\is_array($entry)) {
                throw new InvalidArgumentException('An upload entry must be an object.');
            }
            $uploads[] = UploadTarget::fromArray($entry);
        }

        return new self($uploads, $data['requestState']);
    }

    /**
     * @return array{resultType: string, uploads: list<UploadTarget>, requestState: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'resultType' => self::RESULT_TYPE,
            'uploads' => $this->uploads,
            'requestState' => $this->requestState,
        ];
    }
}
