<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Server\Extension\Files;

use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Extension\Files\FileDigest;
use Mcp\Schema\Extension\Files\FileInput;
use Mcp\Schema\Extension\Files\FileInputDescriptor;
use Mcp\Schema\Extension\Files\FilesExtension;
use Mcp\Schema\Extension\Files\UploadRequiredResult;
use Mcp\Schema\Extension\Files\UploadTarget;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\RequestMeta;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Exception\MissingRequiredClientCapabilityException;
use Mcp\Server\Extension\Files\FileUploads;
use Mcp\Server\Extension\Files\IssuedUpload;
use Mcp\Server\Extension\Files\UploadedFile;
use Mcp\Server\Extension\Files\UploadTargetProviderInterface;
use Mcp\Server\RequestContext;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;
use Mcp\Server\Stateless\InputContext;
use Mcp\Server\Stateless\RequestStateCodec;
use PHPUnit\Framework\TestCase;

class FileUploadsTest extends TestCase
{
    public function testInlineFileIsReturned(): void
    {
        $result = $this->uploads()->receive($this->context(), [FileInput::fromBytes('a', 'hello', 'text/plain', 'a.txt')]);

        $this->assertIsArray($result);
        $this->assertSame('hello', $result['a']->contents());
    }

    public function testEmptyFileNeedsNoData(): void
    {
        $result = $this->uploads()->receive($this->context(), [FileInput::fromBytes('a', '')]);

        $this->assertIsArray($result);
        $this->assertSame('', $result['a']->contents());
    }

    public function testEmptyFileMustNotCarryDataOrAWrongDigest(): void
    {
        $uploads = $this->uploads();

        $this->assertRejected($uploads->receive($this->context(), [new FileInput('a', 'text/plain', 0, data: base64_encode('x'))]));
        $this->assertRejected($uploads->receive($this->context(), [new FileInput('a', 'text/plain', 0, digest: FileDigest::fromBytes('x'))]));
        $this->assertIsArray($uploads->receive($this->context(), [new FileInput('a', 'text/plain', 0, digest: FileDigest::fromBytes(''))]));
    }

    public function testRawArrayArgumentsAreAccepted(): void
    {
        $result = $this->uploads()->receive($this->context(), [['id' => 'a', 'mimeType' => 'text/plain', 'size' => 2, 'data' => base64_encode('hi')]]);

        $this->assertIsArray($result);
        $this->assertSame('hi', $result['a']->contents());
    }

    public function testInlineIsRefusedWithoutMaxInlineBytes(): void
    {
        $result = (new FileUploads(new FilesExtension()))->receive($this->context(), [FileInput::fromBytes('a', 'hello')]);

        $this->assertRejected($result);
    }

    public function testInlineTotalIsLimited(): void
    {
        $result = (new FileUploads(new FilesExtension(maxInlineBytes: 8)))->receive($this->context(), [
            FileInput::fromBytes('a', 'hello'),
            FileInput::fromBytes('b', 'world'),
        ]);

        $this->assertRejected($result);
    }

    public function testDataMustMatchSizeAndDigest(): void
    {
        $uploads = $this->uploads();

        $this->assertRejected($uploads->receive($this->context(), [new FileInput('a', 'text/plain', 99, data: base64_encode('hello'))]));
        $this->assertRejected($uploads->receive($this->context(), [new FileInput('a', 'text/plain', 5, data: '***')]));
        $this->assertRejected($uploads->receive($this->context(), [new FileInput('a', 'text/plain', 5, data: base64_encode('hello'), digest: FileDigest::fromBytes('other'))]));
        $this->assertIsArray($uploads->receive($this->context(), [new FileInput('a', 'text/plain', 5, data: base64_encode('hello'), digest: FileDigest::fromBytes('hello'))]));
    }

    public function testDescriptorLimitsAreEnforced(): void
    {
        $uploads = $this->uploads();
        $descriptor = new FileInputDescriptor(['application/pdf'], 4);

        $this->assertRejected($uploads->receive($this->context(), [FileInput::fromBytes('a', 'toolong', 'application/pdf')], $descriptor));
        $this->assertRejected($uploads->receive($this->context(), [FileInput::fromBytes('a', 'abc', 'text/plain')], $descriptor));
        $this->assertIsArray($uploads->receive($this->context(), [FileInput::fromBytes('a', 'abc', 'application/pdf')], $descriptor));
    }

    public function testDuplicateIdsAndMalformedValuesAreRejected(): void
    {
        $uploads = $this->uploads();

        $this->assertRejected($uploads->receive($this->context(), [FileInput::fromBytes('a', 'x'), FileInput::fromBytes('a', 'y')]));
        $this->assertRejected($uploads->receive($this->context(), [['id' => 'a']]));
    }

    public function testOutOfBandFileGetsAnUploadRequest(): void
    {
        $provider = new FakeProvider();
        $result = $this->uploads($provider)->receive($this->context(upload: true), [FileInput::fromBytes('a', 'hello', inline: false)]);

        $this->assertInstanceOf(UploadRequiredResult::class, $result);
        $this->assertSame('a', $result->uploads[0]->fileId);
        $this->assertSame(['a'], $provider->issued);

        $state = (new RequestStateCodec(self::KEY))->verify($result->requestState);
        $this->assertSame(['io.modelcontextprotocol/files' => ['a' => ['reference' => 'ref-a', 'size' => 5]]], $state['data'] ?? $state);
    }

    public function testRetryConfirmsTheBytesAndReturnsTheFiles(): void
    {
        $provider = new FakeProvider();
        $state = ['io.modelcontextprotocol/files' => ['a' => ['reference' => 'ref-a', 'size' => 5]]];
        $result = $this->uploads($provider)->receive($this->context(upload: true, state: $state), [FileInput::fromBytes('a', 'hello', inline: false)]);

        $this->assertIsArray($result);
        $this->assertSame('hello', $result['a']->contents());
        $this->assertSame([], $provider->issued, 'A retry must not issue a second upload request.');
    }

    public function testRetryWithBytesThatDidNotArriveDoesNotRunTheTool(): void
    {
        $provider = new FakeProvider(arrived: false);
        $state = ['io.modelcontextprotocol/files' => ['a' => ['reference' => 'ref-a', 'size' => 5]]];

        $this->assertRejected($this->uploads($provider)->receive($this->context(upload: true, state: $state), [FileInput::fromBytes('a', 'hello', inline: false)]));
        $this->assertSame([], $provider->issued);
    }

    public function testRetryWithOtherFilesIsRejected(): void
    {
        $state = ['io.modelcontextprotocol/files' => ['a' => ['reference' => 'ref-a', 'size' => 5]]];

        $this->assertRejected($this->uploads(new FakeProvider())->receive($this->context(upload: true, state: $state), [FileInput::fromBytes('b', 'hello', inline: false)]));
        $this->assertRejected($this->uploads(new FakeProvider())->receive($this->context(upload: true, state: $state), [FileInput::fromBytes('a', 'hello world', inline: false)]));
    }

    public function testOutOfBandNeedsTheClientToDeclareUpload(): void
    {
        $this->expectException(MissingRequiredClientCapabilityException::class);

        $this->uploads(new FakeProvider())->receive($this->context(upload: false), [FileInput::fromBytes('a', 'hello', inline: false)]);
    }

    public function testOutOfBandIsRefusedWithoutProviderOrInTheHandshakeEra(): void
    {
        $file = [FileInput::fromBytes('a', 'hello', inline: false)];

        $this->assertRejected($this->uploads()->receive($this->context(upload: true), $file));
        $this->assertRejected($this->uploads(new FakeProvider())->receive($this->context(modern: false), $file));
    }

    private const KEY = 'a-signing-key-of-at-least-32-bytes!!';

    private function uploads(?UploadTargetProviderInterface $provider = null): FileUploads
    {
        return new FileUploads(new FilesExtension(upload: null !== $provider, maxInlineBytes: 1024), $provider);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function context(bool $upload = false, array $state = [], bool $modern = true): RequestContext
    {
        $session = new Session(new InMemorySessionStore());
        $session->set(RequestStateCodec::class, new RequestStateCodec(self::KEY));

        if ($modern) {
            $extensions = $upload ? [FilesExtension::EXTENSION_ID => ['upload' => new \stdClass()]] : [];
            $session->set(RequestMeta::class, new RequestMeta('2026-07-28', new ClientCapabilities(extensions: $extensions)));
        }

        if ([] !== $state) {
            $session->set(InputContext::class, new InputContext([], $state));
        }

        return new RequestContext($session, (new CallToolRequest('save', []))->withId(1));
    }

    private function assertRejected(mixed $result): void
    {
        $this->assertInstanceOf(CallToolResult::class, $result);
        $this->assertTrue($result->isError);
    }
}

final class FakeProvider implements UploadTargetProviderInterface
{
    /** @var list<string> */
    public array $issued = [];

    public function __construct(private readonly bool $arrived = true)
    {
    }

    public function issue(FileInput $file, RequestContext $context): IssuedUpload
    {
        $this->issued[] = $file->id;

        return new IssuedUpload(new UploadTarget($file->id, 'omit', 'https://upload.example.com/'.$file->id), 'ref-'.$file->id);
    }

    public function confirm(FileInput $file, string $reference): ?UploadedFile
    {
        return $this->arrived ? new UploadedFile($file, static fn (): string => 'hello') : null;
    }
}
