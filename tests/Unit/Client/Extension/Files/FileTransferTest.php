<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Client\Extension\Files;

use Mcp\Client\Exception\RuntimeException;
use Mcp\Client\Extension\Files\ArrayFileSource;
use Mcp\Client\Extension\Files\FileTransfer;
use Mcp\Client\Extension\Files\FileTransferPolicy;
use Mcp\Client\Extension\Files\UploadContinuation;
use Mcp\Schema\Extension\Files\DownloadTarget;
use Mcp\Schema\Extension\Files\FileDigest;
use Mcp\Schema\Extension\Files\FileInput;
use Mcp\Schema\Extension\Files\UploadForm;
use Mcp\Schema\Extension\Files\UploadTarget;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class FileTransferTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mcp-files-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    public function testPutSendsTheBytesWithTheListedHeaders(): void
    {
        $http = new RecordingClient([new Response(200)]);
        $target = new UploadTarget('f', 'omit', 'https://upload.example.com/u/1?sig=x', headers: ['Content-Type' => 'application/pdf']);

        $this->transfer($http)->upload($target, FileInput::fromBytes('f', 'hello', inline: false), (new Psr17Factory())->createStream('hello'));

        $request = $http->requests[0];
        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame('hello', (string) $request->getBody());
        $this->assertSame('5', $request->getHeaderLine('Content-Length'));
        $this->assertSame('application/pdf', $request->getHeaderLine('Content-Type'));
        $this->assertFalse($request->hasHeader('Authorization'));
    }

    public function testPutIsRepeatedOnceAfterAServerError(): void
    {
        $http = new RecordingClient([new Response(503), new Response(200)]);

        $this->transfer($http)->upload(new UploadTarget('f', 'omit', 'https://upload.example.com/u'), FileInput::fromBytes('f', 'hello', inline: false), (new Psr17Factory())->createStream('hello'));

        $this->assertCount(2, $http->requests);
    }

    public function testPostIsNotRepeated(): void
    {
        $http = new RecordingClient([new Response(503), new Response(200)]);
        $target = new UploadTarget('f', 'omit', 'https://upload.example.com/u', method: 'POST');

        $this->expectException(RuntimeException::class);

        try {
            $this->transfer($http)->upload($target, FileInput::fromBytes('f', 'hello', inline: false), (new Psr17Factory())->createStream('hello'));
        } finally {
            $this->assertCount(1, $http->requests);
        }
    }

    public function testFormUploadSendsFieldsBeforeTheFile(): void
    {
        $http = new RecordingClient([new Response(204)]);
        $target = new UploadTarget('f', 'omit', 'https://upload.example.com/', method: 'POST', form: new UploadForm([['name' => 'key', 'value' => 'staging/1']], 'file'));

        $this->transfer($http)->upload($target, FileInput::fromBytes('f', 'hello', 'text/plain', 'dir/a"b.txt', inline: false), (new Psr17Factory())->createStream('hello'));

        $request = $http->requests[0];
        $this->assertMatchesRegularExpression('#^multipart/form-data; boundary=[0-9a-f]{32}$#', $request->getHeaderLine('Content-Type'));
        $body = (string) $request->getBody();
        $this->assertLessThan(strpos($body, 'name="file"'), strpos($body, 'name="key"'));
        $this->assertStringContainsString('filename="a%22b.txt"', $body);
        $this->assertStringContainsString("Content-Type: text/plain\r\n\r\nhello\r\n", $body);
    }

    public function testTargetsOutsideThePolicyAreRefused(): void
    {
        $http = new RecordingClient([new Response(200)]);

        try {
            $this->transfer($http)->upload(new UploadTarget('f', 'omit', 'https://evil.example.net/u'), FileInput::fromBytes('f', 'hello', inline: false), (new Psr17Factory())->createStream('hello'));
            $this->fail('A target on another origin must be refused.');
        } catch (RuntimeException) {
        }

        $this->assertSame([], $http->requests);
    }

    public function testIncludeAndPathTargetsAreNotSupported(): void
    {
        $file = FileInput::fromBytes('f', 'hello', inline: false);
        $stream = (new Psr17Factory())->createStream('hello');

        foreach ([new UploadTarget('f', 'include', 'https://upload.example.com/u'), new UploadTarget('f', 'omit', path: '/uploads')] as $target) {
            try {
                $this->transfer(new RecordingClient([]))->upload($target, $file, $stream);
                $this->fail('Unsupported target.');
            } catch (RuntimeException) {
            }
        }

        $this->addToAssertionCount(2);
    }

    public function testRedirectAndAuthFailuresFailTheTransfer(): void
    {
        foreach ([302, 401, 403] as $status) {
            try {
                $this->transfer(new RecordingClient([new Response($status)]))->upload(new UploadTarget('f', 'omit', 'https://upload.example.com/u'), FileInput::fromBytes('f', 'hello', inline: false), (new Psr17Factory())->createStream('hello'));
                $this->fail('Status '.$status.' must fail.');
            } catch (RuntimeException) {
            }
        }

        $this->addToAssertionCount(3);
    }

    public function testSizeMismatchFailsBeforeAnyRequest(): void
    {
        $http = new RecordingClient([new Response(200)]);

        try {
            $this->transfer($http)->upload(new UploadTarget('f', 'omit', 'https://upload.example.com/u'), FileInput::fromBytes('f', 'hello', inline: false), (new Psr17Factory())->createStream('hello world'));
            $this->fail('The declared size must hold.');
        } catch (RuntimeException) {
        }

        $this->assertSame([], $http->requests);
    }

    public function testExpiredTargetIsNotUsed(): void
    {
        $target = new UploadTarget('f', 'omit', 'https://upload.example.com/u', expiresAt: '2020-01-01T00:00:00Z');

        $this->expectException(RuntimeException::class);

        $this->transfer(new RecordingClient([]))->upload($target, FileInput::fromBytes('f', 'hello', inline: false), (new Psr17Factory())->createStream('hello'));
    }

    public function testDownloadIsCheckedAndSavedUnderASafeName(): void
    {
        $http = new RecordingClient([new Response(200, [], 'a,b')]);
        $target = new DownloadTarget('text/csv', 3, 'omit', 'https://upload.example.com/d/1', name: '../../.evil.csv', digest: FileDigest::fromBytes('a,b'));

        $path = $this->transfer($http)->download($target, $this->dir);

        $this->assertSame($this->dir.'/evil.csv', $path);
        $this->assertSame('a,b', file_get_contents($path));
        $this->assertSame(0o600, fileperms($path) & 0o777);
    }

    public function testDownloadFailingACheckLeavesNoFile(): void
    {
        $cases = [
            'too long' => [new Response(200, [], 'abcd'), 3, null],
            'too short' => [new Response(200, [], 'ab'), 3, null],
            'wrong digest' => [new Response(200, [], 'abc'), 3, FileDigest::fromBytes('xyz')],
            'not found' => [new Response(404), 3, null],
        ];

        foreach ($cases as $name => [$response, $size, $digest]) {
            try {
                $this->transfer(new RecordingClient([$response]))->download(new DownloadTarget('a/b', $size, 'omit', 'https://upload.example.com/d', name: 'f.bin', digest: $digest), $this->dir);
                $this->fail($name.' must fail.');
            } catch (RuntimeException) {
            }
        }

        $this->assertSame([], glob($this->dir.'/*'));
    }

    public function testDownloadNeverReplacesAnExistingFile(): void
    {
        file_put_contents($this->dir.'/f.bin', 'mine');

        try {
            $this->transfer(new RecordingClient([new Response(200, [], 'abc')]))->download(new DownloadTarget('a/b', 3, 'omit', 'https://upload.example.com/d', name: 'f.bin'), $this->dir);
            $this->fail('An existing file must stay.');
        } catch (RuntimeException) {
        }

        $this->assertSame('mine', file_get_contents($this->dir.'/f.bin'));
    }

    public function testContinuationUploadsEveryFileOfTheCall(): void
    {
        $http = new RecordingClient([new Response(200)]);
        $continuation = new UploadContinuation($this->transfer($http), new ArrayFileSource(bytes: ['file-1' => 'hello']));
        $result = ['resultType' => 'upload_required', 'requestState' => 's', 'uploads' => [['fileId' => 'file-1', 'url' => 'https://upload.example.com/u', 'credentials' => 'omit']]];
        $params = ['name' => 'save', 'arguments' => ['folderId' => 'x', 'file' => ['id' => 'file-1', 'mimeType' => 'text/plain', 'size' => 5]]];

        $this->assertTrue($continuation->supports($result));
        $this->assertFalse($continuation->supports(['resultType' => 'complete']));

        $continuation->handle($result, $params);

        $this->assertCount(1, $http->requests);
    }

    public function testContinuationReadsFilesFromObjectArguments(): void
    {
        $http = new RecordingClient([new Response(200)]);
        $continuation = new UploadContinuation($this->transfer($http), new ArrayFileSource(bytes: ['file-1' => 'hello']));
        $result = ['resultType' => 'upload_required', 'requestState' => 's', 'uploads' => [['fileId' => 'file-1', 'url' => 'https://upload.example.com/u', 'credentials' => 'omit']]];
        $params = ['name' => 'save', 'arguments' => (object) ['files' => [(object) ['id' => 'file-1', 'mimeType' => 'text/plain', 'size' => 5]]]];

        $continuation->handle($result, $params);

        $this->assertCount(1, $http->requests);
    }

    public function testContinuationRefusesTargetsThatDoNotMatchTheCall(): void
    {
        $http = new RecordingClient([new Response(200)]);
        $continuation = new UploadContinuation($this->transfer($http), new ArrayFileSource(bytes: ['file-1' => 'hello', 'other' => 'x']));
        $result = ['resultType' => 'upload_required', 'requestState' => 's', 'uploads' => [['fileId' => 'other', 'url' => 'https://upload.example.com/u', 'credentials' => 'omit']]];
        $params = ['name' => 'save', 'arguments' => ['file' => ['id' => 'file-1', 'mimeType' => 'text/plain', 'size' => 5]]];

        try {
            $continuation->handle($result, $params);
            $this->fail('A target for another file must be refused.');
        } catch (RuntimeException) {
        }

        $this->assertSame([], $http->requests);
    }

    private function transfer(RecordingClient $http): FileTransfer
    {
        $factory = new Psr17Factory();

        return new FileTransfer(new FileTransferPolicy(['https://upload.example.com']), $http, $factory, $factory);
    }
}

final class RecordingClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /**
     * @param list<ResponseInterface> $responses
     */
    public function __construct(private array $responses)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request->withBody((new Psr17Factory())->createStream((string) $request->getBody()));

        return array_shift($this->responses) ?? new Response(500);
    }
}
