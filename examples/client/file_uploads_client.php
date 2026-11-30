<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * Sends files with the File Uploads extension (io.modelcontextprotocol/files), an experimental draft.
 *
 * A small file goes inline. A larger one goes out of band: this client uploads it to the target the server names
 * and retries the call without the caller doing anything. Only targets on an allowed origin are used.
 * The out-of-band call needs an upload endpoint behind that target. Without one it fails and prints why.
 *
 * Usage:
 *   1. Start the server: php -S 127.0.0.1:8000 examples/server/file-uploads/server.php
 *   2. Run this script:  php examples/client/file_uploads_client.php
 */

require_once __DIR__.'/../../vendor/autoload.php';

use Mcp\Client\Client;
use Mcp\Client\Extension\Files\ArrayFileSource;
use Mcp\Client\Extension\Files\FileTransfer;
use Mcp\Client\Extension\Files\FileTransferPolicy;
use Mcp\Client\Extension\Files\UploadContinuation;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Extension\Files\FileInput;
use Mcp\Schema\Extension\Files\FilesExtension;

$report = "Q3 report\n".str_repeat("line\n", 100);

$client = Client::builder()
    ->setClientInfo('file-uploads-example', '1.0.0')
    ->setProtocolVersion(ProtocolVersion::V2026_07_28)
    ->enableExtension(new FilesExtension(upload: true, download: true))
    ->addResultContinuation(new UploadContinuation(
        new FileTransfer(new FileTransferPolicy([getenv('MCP_FILES_ALLOWED_ORIGIN') ?: 'https://upload.example.com'])),
        new ArrayFileSource(bytes: ['report' => $report]),
    ))
    ->build();

$client->connect(new HttpTransport('http://127.0.0.1:8000/'));

try {
    $call = static function (FileInput $file) use ($client): string {
        $result = $client->callTool('save_to_folder', ['folder' => 'reports', 'file' => $file]);
        $text = $result->content[0] ?? null;

        return ($result->isError ? 'Error: ' : '').($text instanceof TextContent ? $text->text : '');
    };

    echo 'Inline: '.$call(FileInput::fromBytes('report', $report, 'text/plain', 'q3.txt'))."\n";

    // Needs an upload endpoint behind the target the server names, see MCP_FILES_UPLOAD_BASE_URL in the server example.
    try {
        echo 'Out of band: '.$call(FileInput::fromBytes('report', $report, 'text/plain', 'q3.txt', inline: false))."\n";
    } catch (Throwable $e) {
        echo 'Out of band failed: '.$e->getMessage()."\n";
    }
} finally {
    $client->disconnect();
}
