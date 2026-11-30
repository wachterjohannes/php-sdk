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

use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Exception\InvalidArgumentException as SchemaInvalidArgumentException;
use Mcp\Schema\Extension\Files\FileInput;
use Mcp\Schema\Extension\Files\FileInputDescriptor;
use Mcp\Schema\Extension\Files\FilesExtension;
use Mcp\Schema\Extension\Files\UploadRequiredResult;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Exception\MissingRequiredClientCapabilityException;
use Mcp\Server\RequestContext;

/**
 * Receives the file arguments of a tool call.
 *
 * Call {@see self::receive()} first in the tool, once with every file argument of the call. It returns the files
 * once every check passed. Otherwise it returns the result the tool must return as it is: a rejection or an
 * upload request.
 *
 * Assumptions: out-of-band uploads need the modern era (2026-07-28) and a requestState key
 * ({@see \Mcp\Server\Builder::setRequestState()}). The binding of the requestState to the tool name,
 * arguments and principal comes from the configured binder, which should be the
 * {@see \Mcp\Server\Stateless\OriginatingRequestBinder}.
 *
 * Not covered yet: consuming a requestState once for tools that must not run twice, hiding `x-mcp-file` tools
 * from clients that did not declare the extension, and redacting inline `data` from the logs.
 *
 * @see https://github.com/modelcontextprotocol/experimental-ext-file-uploads/blob/main/specification/draft/file-uploads.md
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class FileUploads
{
    private const STATE_KEY = 'io.modelcontextprotocol/files';

    public function __construct(
        private readonly FilesExtension $settings,
        private readonly ?UploadTargetProviderInterface $provider = null,
    ) {
    }

    /**
     * @param list<FileInput|array<string, mixed>|\stdClass> $files      the raw values of the file arguments
     * @param FileInputDescriptor|null                       $descriptor the `x-mcp-file` of the arguments, if any
     *
     * @return array<string, UploadedFile>|UploadRequiredResult|CallToolResult the files by id, or the result to return
     */
    public function receive(RequestContext $context, array $files, ?FileInputDescriptor $descriptor = null): array|UploadRequiredResult|CallToolResult
    {
        $inputs = [];
        foreach ($files as $file) {
            try {
                $input = $file instanceof FileInput ? $file : FileInput::fromArray(json_decode((string) json_encode($file), true) ?? []);
            } catch (SchemaInvalidArgumentException $e) {
                return self::reject($e->getMessage());
            }

            if (isset($inputs[$input->id])) {
                return self::reject(\sprintf('The file id "%s" is used more than once.', $input->id));
            }
            $inputs[$input->id] = $input;
        }

        foreach ($inputs as $input) {
            if (null !== $error = $this->checkMetadata($input, $descriptor)) {
                return self::reject($error);
            }
        }

        $uploaded = [];
        $inlineTotal = 0;
        $outOfBand = [];

        foreach ($inputs as $id => $input) {
            if ($input->isEmpty()) {
                if (null !== $input->data && '' !== $input->data) {
                    return self::reject(\sprintf('The file "%s" is empty but carries data.', $id));
                }

                if (null !== $input->digest && !$input->digest->matches('')) {
                    return self::reject(\sprintf('The digest of file "%s" does not match its data.', $id));
                }

                $uploaded[$id] = new UploadedFile($input, static fn (): string => '');
                continue;
            }

            if (!$input->isInline()) {
                $outOfBand[$id] = $input;
                continue;
            }

            $bytes = $input->decode();
            if (null === $bytes || \strlen($bytes) !== $input->size) {
                return self::reject(\sprintf('The data of file "%s" is not valid base64 or does not match its size.', $id));
            }

            if (null !== $input->digest && !$input->digest->matches($bytes)) {
                return self::reject(\sprintf('The digest of file "%s" does not match its data.', $id));
            }

            $inlineTotal += \strlen($bytes);
            $uploaded[$id] = new UploadedFile($input, static fn (): string => $bytes);
        }

        if ($inlineTotal > ($this->settings->maxInlineBytes ?? 0)) {
            return self::reject('The inline files are larger than this server accepts in one request.');
        }

        if ([] === $outOfBand) {
            return $uploaded;
        }

        return $this->outOfBand($context, $outOfBand, $uploaded);
    }

    /**
     * @param array<string, FileInput>    $pending
     * @param array<string, UploadedFile> $uploaded
     *
     * @return array<string, UploadedFile>|UploadRequiredResult|CallToolResult
     */
    private function outOfBand(RequestContext $context, array $pending, array $uploaded): array|UploadRequiredResult|CallToolResult
    {
        if (!$this->settings->upload || null === $this->provider) {
            return self::reject('This server accepts files only inline.');
        }

        $capabilities = $context->getClientCapabilities();
        if (null === $capabilities) {
            return self::reject('Out-of-band uploads need protocol revision 2026-07-28.');
        }

        $declared = $capabilities->extensions[FilesExtension::EXTENSION_ID] ?? null;
        if (!FilesExtension::fromSettings(\is_array($declared) || $declared instanceof \stdClass ? $declared : null)->upload) {
            throw new MissingRequiredClientCapabilityException(new ClientCapabilities(extensions: [FilesExtension::EXTENSION_ID => (new FilesExtension(upload: true))->getCapabilities()]));
        }

        $record = $context->getInputContext()?->requestState()[self::STATE_KEY] ?? null;

        if (\is_array($record)) {
            return $this->confirm($pending, $uploaded, $record);
        }

        $targets = [];
        $references = [];
        foreach ($pending as $id => $input) {
            $issued = $this->provider->issue($input, $context);
            if ($issued->target->fileId !== $id) {
                throw new \Mcp\Server\Exception\LogicException(\sprintf('The upload target for file "%s" names the file "%s".', $id, $issued->target->fileId));
            }
            $targets[] = $issued->target;
            $references[$id] = ['reference' => $issued->reference, 'size' => $input->size];
        }

        return new UploadRequiredResult($targets, $context->mintRequestState([self::STATE_KEY => $references]));
    }

    /**
     * @param array<string, FileInput>    $pending
     * @param array<string, UploadedFile> $uploaded
     * @param array<array-key, mixed>     $record
     *
     * @return array<string, UploadedFile>|CallToolResult
     */
    private function confirm(array $pending, array $uploaded, array $record): array|CallToolResult
    {
        if (array_keys($record) !== array_keys($pending)) {
            return self::reject('The files of this call differ from the files the upload was issued for.');
        }

        foreach ($pending as $id => $input) {
            $entry = $record[$id] ?? null;
            if (!\is_array($entry) || !\is_string($entry['reference'] ?? null) || ($entry['size'] ?? null) !== $input->size) {
                return self::reject(\sprintf('The file "%s" differs from the file the upload was issued for.', $id));
            }

            $file = $this->provider?->confirm($input, $entry['reference']);
            if (null === $file) {
                return self::reject(\sprintf('The bytes of file "%s" did not arrive or failed a check.', $id));
            }

            $uploaded[$id] = $file;
        }

        return $uploaded;
    }

    private function checkMetadata(FileInput $input, ?FileInputDescriptor $descriptor): ?string
    {
        if (null !== $descriptor?->maxSize && $input->size > $descriptor->maxSize) {
            return \sprintf('The file "%s" is larger than the allowed %d bytes.', $input->id, $descriptor->maxSize);
        }

        if (null !== $descriptor && !$descriptor->accepts($input->mimeType, $input->name)) {
            return \sprintf('The file "%s" has a type this tool does not accept.', $input->id);
        }

        return null;
    }

    private static function reject(string $message): CallToolResult
    {
        return CallToolResult::error([new TextContent($message)]);
    }
}
