<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Schema\Extension\Files;

use Mcp\Schema\Exception\InvalidArgumentException;
use Mcp\Schema\Extension\Files\DownloadTarget;
use Mcp\Schema\Extension\Files\FileDigest;
use Mcp\Schema\Extension\Files\FileInput;
use Mcp\Schema\Extension\Files\FileInputDescriptor;
use Mcp\Schema\Extension\Files\FilesExtension;
use Mcp\Schema\Extension\Files\UploadRequiredResult;
use Mcp\Schema\Extension\Files\UploadTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FilesSchemaTest extends TestCase
{
    public function testExtensionCapabilities(): void
    {
        $server = new FilesExtension(upload: true, maxInlineBytes: 1048576);

        $this->assertSame('io.modelcontextprotocol/files', (string) $server->getId());
        $this->assertSame('{"upload":{},"maxInlineBytes":1048576}', json_encode($server->getCapabilities()));
        $this->assertSame('{"upload":{},"download":{}}', json_encode((new FilesExtension(true, true))->getCapabilities()));
        $this->assertSame('[]', json_encode((new FilesExtension())->getCapabilities()));
    }

    public function testSettingsAreReadAndUnknownFieldsIgnored(): void
    {
        $settings = FilesExtension::fromSettings(['upload' => new \stdClass(), 'maxInlineBytes' => 10, 'revision' => 'x']);

        $this->assertTrue($settings->upload);
        $this->assertFalse($settings->download);
        $this->assertSame(10, $settings->maxInlineBytes);
        $this->assertFalse(FilesExtension::fromSettings(null)->upload);
    }

    public function testDigestRoundTrip(): void
    {
        $digest = FileDigest::fromBytes('hello');

        $this->assertSame('LPJNul-wow4m6DsqxbninhsWHlwfp0JecwQzYpOLmCQ', $digest->value);
        $this->assertTrue($digest->matches('hello'));
        $this->assertFalse($digest->matches('hellO'));
        $this->assertSame(['algorithm' => 'sha-256', 'value' => $digest->value], $digest->jsonSerialize());
    }

    public function testDigestRejectsPaddedValue(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FileDigest('LPJNul-wow4m6DsqxbninhsWHlwfp0JecwQzYpOLmCQ=');
    }

    public function testFileInputFromBytes(): void
    {
        $inline = FileInput::fromBytes('f1', 'abc', 'text/plain', 'a.txt');

        $this->assertSame('YWJj', $inline->data);
        $this->assertSame('abc', $inline->decode());
        $this->assertSame(3, $inline->size);

        $outOfBand = FileInput::fromBytes('f2', 'abc', inline: false);
        $this->assertFalse($outOfBand->isInline());
        $this->assertArrayNotHasKey('data', $outOfBand->jsonSerialize());

        $empty = FileInput::fromBytes('f3', '');
        $this->assertTrue($empty->isEmpty());
        $this->assertNull($empty->data);
    }

    public function testFileInputFromArrayRoundTrip(): void
    {
        $data = ['id' => 'file-1', 'mimeType' => 'application/pdf', 'size' => 41204133, 'name' => 'Q3 report.pdf'];

        $this->assertSame($data, FileInput::fromArray($data)->jsonSerialize());
    }

    public function testUndecodableDataIsNull(): void
    {
        $this->assertNull((new FileInput('f', 'text/plain', 3, data: '***'))->decode());
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidFiles')]
    public function testInvalidFileInput(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        FileInput::fromArray($data);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidFiles(): iterable
    {
        yield 'no id' => [['mimeType' => 'a/b', 'size' => 1]];
        yield 'empty id' => [['id' => '', 'mimeType' => 'a/b', 'size' => 1]];
        yield 'long id' => [['id' => str_repeat('a', 129), 'mimeType' => 'a/b', 'size' => 1]];
        yield 'negative size' => [['id' => 'a', 'mimeType' => 'a/b', 'size' => -1]];
        yield 'float size' => [['id' => 'a', 'mimeType' => 'a/b', 'size' => 1.5]];
        yield 'null data' => [['id' => 'a', 'mimeType' => 'a/b', 'size' => 1, 'data' => null]];
    }

    public function testSchemaCarriesTheKeyword(): void
    {
        $schema = FileInput::schema(new FileInputDescriptor(['application/pdf'], 157286400));

        $this->assertSame('object', $schema['type']);
        $this->assertSame('{"accept":["application\/pdf"],"maxSize":157286400}', json_encode($schema['x-mcp-file']));
        $this->assertSame(['id', 'mimeType', 'size'], $schema['required']);
        $this->assertSame(['id', 'mimeType', 'size', 'digest'], FileInput::schema(requireDigest: true)['required']);
        $this->assertSame('{}', json_encode(FileInput::schema()['x-mcp-file']));
    }

    public function testDescriptorAccept(): void
    {
        $descriptor = new FileInputDescriptor(['application/pdf', 'image/*', '.csv']);

        $this->assertTrue($descriptor->accepts('application/pdf; charset=binary'));
        $this->assertTrue($descriptor->accepts('image/png'));
        $this->assertTrue($descriptor->accepts('text/plain', 'Data.CSV'));
        $this->assertFalse($descriptor->accepts('text/plain', 'a.txt'));
        $this->assertTrue((new FileInputDescriptor())->accepts('anything/at-all'));
    }

    public function testUploadRequiredResultFromSpecExample(): void
    {
        $wire = [
            'resultType' => 'upload_required',
            'uploads' => [[
                'fileId' => 'file-1',
                'url' => 'https://upload.example.com/u/01JD3V7K2M?sig=abc',
                'headers' => ['Content-Type' => 'application/pdf'],
                'credentials' => 'omit',
                'expiresAt' => '2026-11-04T18:30:00Z',
            ]],
            'requestState' => 'state',
        ];

        $result = UploadRequiredResult::fromArray($wire);

        $this->assertSame('PUT', $result->uploads[0]->method);
        $this->assertSame($wire, json_decode((string) json_encode($result), true));
    }

    public function testFormTarget(): void
    {
        $target = UploadTarget::fromArray([
            'fileId' => 'file-1',
            'url' => 'https://upload.example.com/',
            'method' => 'POST',
            'form' => ['fields' => [['name' => 'key', 'value' => 'staging/1']], 'fileField' => 'file'],
            'credentials' => 'omit',
        ]);

        $this->assertNotNull($target->form);
        $this->assertSame('file', $target->form->fileField);
    }

    public function testNullMembersCountAsAbsent(): void
    {
        $target = UploadTarget::fromArray(['fileId' => 'f', 'url' => 'https://a.example/x', 'path' => null, 'credentials' => 'omit', 'method' => null]);

        $this->assertSame('PUT', $target->method);
    }

    /**
     * @param array<string, mixed> $target
     */
    #[DataProvider('invalidTargets')]
    public function testInvalidUploadTargets(array $target): void
    {
        $this->expectException(InvalidArgumentException::class);

        UploadTarget::fromArray($target + ['fileId' => 'f', 'credentials' => 'omit']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidTargets(): iterable
    {
        yield 'neither url nor path' => [[]];
        yield 'both url and path' => [['url' => 'https://a.example/x', 'path' => '/up']];
        yield 'http url' => [['url' => 'http://a.example/x']];
        yield 'userinfo' => [['url' => 'https://user:pw@a.example/x']];
        yield 'relative url' => [['url' => '/x']];
        yield 'dot segment' => [['path' => '/a/../b']];
        yield 'trailing slash' => [['path' => '/a/']];
        yield 'query in path' => [['path' => '/a?b=1']];
        yield 'authorization header' => [['url' => 'https://a.example/x', 'headers' => ['Authorization' => 'Bearer x']]];
        yield 'cookie header' => [['url' => 'https://a.example/x', 'headers' => ['cookie' => 'a=b']]];
        yield 'forbidden header' => [['url' => 'https://a.example/x', 'headers' => ['Host' => 'evil']]];
        yield 'invalid header value' => [['url' => 'https://a.example/x', 'headers' => ['X-A' => "a\r\nb"]]];
        yield 'forwarded header on path' => [['path' => '/up', 'headers' => ['X-Forwarded-For' => '1.1.1.1']]];
        yield 'forwarded header on include' => [['url' => 'https://a.example/x', 'credentials' => 'include', 'headers' => ['Forwarded' => 'for=1']]];
        yield 'bad credentials' => [['url' => 'https://a.example/x', 'credentials' => 'always']];
        yield 'unknown member' => [['url' => 'https://a.example/x', 'extra' => 1]];
        yield 'bad expiry' => [['url' => 'https://a.example/x', 'expiresAt' => '2026-11-04 18:30:00']];
        yield 'expiry without zone' => [['url' => 'https://a.example/x', 'expiresAt' => '2026-11-04T18:30:00']];
        yield 'form with PUT' => [['url' => 'https://a.example/x', 'form' => ['fields' => [], 'fileField' => 'file']]];
        yield 'form with content-type' => [['url' => 'https://a.example/x', 'method' => 'POST', 'headers' => ['Content-Type' => 'a/b'], 'form' => ['fields' => [], 'fileField' => 'file']]];
        yield 'form field named like file field' => [['url' => 'https://a.example/x', 'method' => 'POST', 'form' => ['fields' => [['name' => 'file', 'value' => 'x']], 'fileField' => 'file']]];
        yield 'form value with newline' => [['url' => 'https://a.example/x', 'method' => 'POST', 'form' => ['fields' => [['name' => 'k', 'value' => "a\nb"]], 'fileField' => 'file']]];
        yield 'form field name with quote' => [['url' => 'https://a.example/x', 'method' => 'POST', 'form' => ['fields' => [['name' => 'k"', 'value' => 'x']], 'fileField' => 'file']]];
        yield 'bad method' => [['url' => 'https://a.example/x', 'method' => 'DELETE']];
    }

    public function testUploadRequiredRejectsDuplicateAndEmpty(): void
    {
        $target = new UploadTarget('f', 'omit', 'https://a.example/x');

        try {
            new UploadRequiredResult([], 's');
            $this->fail('An empty upload list must be refused.');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(InvalidArgumentException::class);

        new UploadRequiredResult([$target, $target], 's');
    }

    public function testDownloadsFromResultMeta(): void
    {
        $meta = ['io.modelcontextprotocol/files' => ['downloads' => [[
            'name' => 'q3-orders.csv',
            'mimeType' => 'text/csv',
            'size' => 209715200,
            'url' => 'https://download.example.com/d/01JD3V9P4Q?sig=abc',
            'credentials' => 'omit',
            'expiresAt' => '2026-11-04T18:30:00Z',
        ]]]];

        $downloads = DownloadTarget::listFromMeta($meta);

        $this->assertCount(1, $downloads);
        $this->assertSame('q3-orders.csv', $downloads[0]->name);
        $this->assertSame([], DownloadTarget::listFromMeta(null));
        $this->assertSame([], DownloadTarget::listFromMeta(['other' => []]));
    }

    public function testInvalidDownloadIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DownloadTarget::listFromMeta(['io.modelcontextprotocol/files' => ['downloads' => [['mimeType' => 'a/b', 'size' => 1, 'url' => 'http://a.example/x', 'credentials' => 'omit']]]]);
    }
}
