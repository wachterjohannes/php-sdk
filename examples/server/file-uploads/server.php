<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

require_once dirname(__DIR__).'/bootstrap.php';
chdir(__DIR__);

use Mcp\Example\Server\FileUploads\StagingDirectoryProvider;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Extension\Files\FileInputDescriptor;
use Mcp\Schema\Extension\Files\FilesExtension;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server\Extension\Files\FileArgument;
use Mcp\Server\Extension\Files\FileUploads;
use Mcp\Server\RequestContext;
use Mcp\Server\Server;
use Mcp\Server\Stateless\OriginatingRequestBinder;

/*
 * A server that takes a file through the File Uploads extension (io.modelcontextprotocol/files).
 *
 * The extension is an experimental draft for protocol revision 2026-07-28. A small file travels inline in the call.
 * A larger one goes out of band: the server answers with an upload request, the client sends the bytes to the
 * target and retries the call.
 *
 *     php -S 127.0.0.1:8000 examples/server/file-uploads/server.php
 *     php examples/client/file_uploads_client.php
 */

const MAX_FILE_SIZE = 10 * 1024 * 1024;
const ACCEPT = ['text/plain', 'text/csv', 'application/pdf'];

$staging = getenv('MCP_FILES_STAGING_DIR') ?: sys_get_temp_dir().'/mcp-file-uploads-example';
if (!is_dir($staging)) {
    mkdir($staging, 0o700, true);
}

$uploads = new FileUploads(
    new FilesExtension(upload: true, maxInlineBytes: 64 * 1024),
    new StagingDirectoryProvider($staging, getenv('MCP_FILES_UPLOAD_BASE_URL') ?: 'https://upload.example.com/staging'),
);

$server = Server::builder()
    ->setServerInfo('File Uploads Demo', '1.0.0')
    ->setLogger(logger())
    ->setCapabilities(new ServerCapabilities(tools: true))
    ->enableExtension(new FilesExtension(upload: true, maxInlineBytes: 64 * 1024))

    // The key signs the requestState of an upload request. The binder ties it to the tool, its arguments and the caller.
    ->setRequestState(getenv('MCP_REQUEST_STATE_KEY') ?: str_repeat('example-development-key-', 2), binder: new OriginatingRequestBinder())

    ->addTool(
        static function (
            RequestContext $context,
            string $folder,
            #[FileArgument(accept: ACCEPT, maxSize: MAX_FILE_SIZE)]
            array $file,
        ) use ($uploads): mixed {
            $received = $uploads->receive($context, [$file], new FileInputDescriptor(ACCEPT, MAX_FILE_SIZE));

            // A rejection or an upload request: return it as it is.
            if (!is_array($received)) {
                return $received;
            }

            $saved = array_values($received)[0];

            return new CallToolResult([new TextContent(sprintf(
                'Saved "%s" (%d bytes, sha-256 %s) to %s.',
                $saved->input->name ?? $saved->input->id,
                strlen($saved->contents()),
                substr(hash('sha256', $saved->contents()), 0, 12),
                $folder,
            ))]);
        },
        name: 'save_to_folder',
        description: 'Saves a file to a folder',
    )
    ->build();

shutdown($server->run(transport()));
