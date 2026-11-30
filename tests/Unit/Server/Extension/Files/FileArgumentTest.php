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

use Mcp\Schema\Extension\Files\UploadRequiredResult;
use Mcp\Schema\Extension\Files\UploadTarget;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Tool;
use Mcp\Server\Capability\Discovery\DocBlockParser;
use Mcp\Server\Capability\Discovery\SchemaGenerator;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\Registry\ToolReference;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Extension\Files\FileArgument;
use Mcp\Server\Handler\Request\CallToolHandler;
use Mcp\Server\Session\SessionInterface;
use PHPUnit\Framework\TestCase;

class FileArgumentTest extends TestCase
{
    public function testTheAttributePublishesTheFileSchema(): void
    {
        $schema = $this->schema();
        $file = $schema['properties']['file'];

        $this->assertSame('object', $file['type']);
        $this->assertSame('{"accept":["application\/pdf"],"maxSize":1024}', json_encode($file['x-mcp-file']));
        $this->assertSame(['id', 'mimeType', 'size'], $file['required']);
        $this->assertContains('file', $schema['required']);
    }

    public function testToolWithTheKeywordIsValidAndValidatesFiles(): void
    {
        $schema = $this->schema();
        new Tool('save', null, $schema, null, null);
        $validator = new SchemaValidator();

        $valid = (object) ['folderId' => 'f', 'file' => (object) ['id' => 'a', 'mimeType' => 'application/pdf', 'size' => 3, 'data' => 'YWJj']];
        $this->assertSame([], $validator->validateAgainstJsonSchema($valid, $schema));

        $noSize = (object) ['folderId' => 'f', 'file' => (object) ['id' => 'a', 'mimeType' => 'application/pdf']];
        $this->assertNotSame([], $validator->validateAgainstJsonSchema($noSize, $schema));
    }

    public function testToolCallPassesAnUploadRequestThrough(): void
    {
        $result = new UploadRequiredResult([new UploadTarget('a', 'omit', 'https://upload.example.com/a')], 'state');
        $tool = new Tool('save', null, ['type' => 'object', 'properties' => []], null, null);
        $reference = new ToolReference($tool, static fn (): UploadRequiredResult => $result);

        $registry = $this->createMock(RegistryInterface::class);
        $registry->method('getTool')->willReturn($reference);
        $references = $this->createMock(ReferenceHandlerInterface::class);
        $references->method('handle')->willReturn($result);

        $request = CallToolRequest::fromArray(['jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1, 'params' => ['name' => 'save', 'arguments' => (object) []]]);
        $response = (new CallToolHandler($registry, $references))->handle($request, $this->createMock(SessionInterface::class));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame($result, $response->result);
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return (new SchemaGenerator(new DocBlockParser()))->generate(new \ReflectionMethod(FileArgumentFixture::class, 'save'));
    }
}

final class FileArgumentFixture
{
    /**
     * @param array<string, mixed> $file
     */
    public function save(string $folderId, #[FileArgument(accept: ['application/pdf'], maxSize: 1024)] array $file): void
    {
    }
}
