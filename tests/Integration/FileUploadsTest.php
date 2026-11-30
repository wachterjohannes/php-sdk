<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Integration;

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
use Mcp\Tests\Support\ServerProcess;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Process\Process;

/**
 * The SDK's client against the file uploads example server, over real HTTP.
 *
 * The upload endpoint is played by a PSR-18 client that writes into the staging directory the server reads from.
 */
class FileUploadsTest extends TestCase
{
    private const SERVER = __DIR__.'/../../examples/server/file-uploads/server.php';

    private Process $server;
    private string $staging;
    private int $port;

    protected function setUp(): void
    {
        $this->staging = sys_get_temp_dir().'/mcp-files-it-'.bin2hex(random_bytes(4));
        mkdir($this->staging);
        $this->port = ServerProcess::findFreePort();

        $this->server = new Process(['php', '-S', \sprintf('127.0.0.1:%d', $this->port), self::SERVER], null, [
            'MCP_FILES_STAGING_DIR' => $this->staging,
            'MCP_FILES_UPLOAD_BASE_URL' => 'https://upload.example.com/staging',
        ]);
        $this->server->start();

        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            if (@fsockopen('127.0.0.1', $this->port, $errno, $error, 0.1)) {
                return;
            }
            usleep(50_000);
        }

        $this->fail(\sprintf('The example server did not start: %s', $this->server->getErrorOutput()));
    }

    protected function tearDown(): void
    {
        ServerProcess::stop($this->server);
        array_map('unlink', glob($this->staging.'/*') ?: []);
        rmdir($this->staging);
    }

    public function testASmallFileGoesInline(): void
    {
        $client = $this->connect(new StagingClient($this->staging), 'hello');

        $text = $this->call($client, FileInput::fromBytes('report', 'hello', 'text/plain', 'a.txt'));

        $this->assertStringContainsString('Saved "a.txt" (5 bytes', $text);
    }

    public function testALargerFileIsUploadedOutOfBandAndTheCallRetried(): void
    {
        $bytes = str_repeat('x', 100_000);
        $http = new StagingClient($this->staging);
        $client = $this->connect($http, $bytes);

        $text = $this->call($client, FileInput::fromBytes('report', $bytes, 'text/plain', 'big.txt', inline: false));

        $this->assertStringContainsString('Saved "big.txt" (100000 bytes', $text);
        $this->assertSame(1, $http->puts);
    }

    public function testNoRetryHappensWhenTheUploadFails(): void
    {
        $http = new StagingClient($this->staging, status: 500);
        $client = $this->connect($http, 'hello world');

        $this->expectException(\Throwable::class);

        $this->call($client, FileInput::fromBytes('report', 'hello world', 'text/plain', 'a.txt', inline: false));
    }

    public function testTheServerRejectsAFileThatTheUploadDoesNotMatch(): void
    {
        $client = $this->connect(new StagingClient($this->staging, truncate: true), 'hello world');

        $text = $this->call($client, FileInput::fromBytes('report', 'hello world', 'text/plain', 'a.txt', inline: false));

        $this->assertStringContainsString('did not arrive or failed a check', $text);
    }

    public function testTheServerRejectsAFileTypeItDoesNotAccept(): void
    {
        $client = $this->connect(new StagingClient($this->staging), 'x');

        $text = $this->call($client, FileInput::fromBytes('report', 'x', 'application/x-msdownload', 'a.exe'));

        $this->assertStringContainsString('type this tool does not accept', $text);
    }

    private function connect(ClientInterface $http, string $bytes): Client
    {
        $factory = new Psr17Factory();
        $client = Client::builder()
            ->setClientInfo('files-integration-client', '1.0.0')
            ->setProtocolVersion(ProtocolVersion::V2026_07_28)
            ->setRequestTimeout(10)
            ->enableExtension(new FilesExtension(upload: true))
            ->addResultContinuation(new UploadContinuation(
                new FileTransfer(new FileTransferPolicy(['https://upload.example.com']), $http, $factory, $factory),
                new ArrayFileSource(bytes: ['report' => $bytes]),
            ))
            ->build();
        $client->connect(new HttpTransport(\sprintf('http://127.0.0.1:%d/', $this->port)));

        return $client;
    }

    private function call(Client $client, FileInput $file): string
    {
        $result = $client->callTool('save_to_folder', ['folder' => 'reports', 'file' => $file]);
        $first = $result->content[0] ?? null;
        $this->assertInstanceOf(TextContent::class, $first);

        return $first->text;
    }
}

final class StagingClient implements ClientInterface
{
    public int $puts = 0;

    public function __construct(
        private readonly string $staging,
        private readonly int $status = 200,
        private readonly bool $truncate = false,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        ++$this->puts;

        if (200 === $this->status) {
            $bytes = (string) $request->getBody();
            file_put_contents($this->staging.'/'.basename($request->getUri()->getPath()), $this->truncate ? substr($bytes, 0, 3) : $bytes);
        }

        return new Response($this->status);
    }
}
