<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Client;

use Mcp\Client\Configuration;
use Mcp\Client\Exception\RuntimeException;
use Mcp\Client\Protocol;
use Mcp\Client\State\ClientStateInterface;
use Mcp\Client\Stateless\ResultContinuationInterface;
use Mcp\Client\Transport\TransportInterface;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Implementation;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\MessageInterface;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use PHPUnit\Framework\TestCase;

final class ResultContinuationTest extends TestCase
{
    public function testTheCallIsRetriedWithTheRequestStateAfterTheWorkIsDone(): void
    {
        $continuation = new RecordingContinuation();
        $transport = new ContinuationTransport(['resultType' => 'ext_required', 'requestState' => 'state-1'], ['resultType' => 'complete']);

        $response = $this->protocol($transport, $continuation)->request(new CallToolRequest('save', ['a' => 1]), 5);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(1, $continuation->handled);
        $this->assertEquals(['name' => 'save', 'arguments' => (object) ['a' => 1]], $continuation->params);
        $this->assertCount(2, $transport->calls);
        $this->assertSame('state-1', $transport->calls[1]['params']['requestState']);
        $this->assertEquals(['a' => 1], $transport->calls[1]['params']['arguments']);
        $this->assertArrayNotHasKey('inputResponses', $transport->calls[1]['params']);
    }

    public function testAFailedContinuationFailsTheCallWithoutARetry(): void
    {
        $continuation = new RecordingContinuation(fail: true);
        $transport = new ContinuationTransport(['resultType' => 'ext_required', 'requestState' => 's'], ['resultType' => 'complete']);

        $response = $this->protocol($transport, $continuation)->request(new CallToolRequest('save', []), 5);

        $this->assertInstanceOf(Error::class, $response);
        $this->assertCount(1, $transport->calls);
    }

    public function testASecondResultOfTheSameTypeFailsTheCall(): void
    {
        $ask = ['resultType' => 'ext_required', 'requestState' => 's'];
        $transport = new ContinuationTransport($ask, $ask, ['resultType' => 'complete']);
        $continuation = new RecordingContinuation();

        $response = $this->protocol($transport, $continuation)->request(new CallToolRequest('save', []), 5);

        $this->assertInstanceOf(Error::class, $response);
        $this->assertSame(1, $continuation->handled);
        $this->assertCount(2, $transport->calls);
    }

    public function testResultsNoContinuationKnowsAreReturnedAsTheyAre(): void
    {
        $transport = new ContinuationTransport(['resultType' => 'other']);

        $response = $this->protocol($transport, new RecordingContinuation())->request(new CallToolRequest('save', []), 5);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame('other', $response->result['resultType']);
    }

    private function protocol(ContinuationTransport $transport, ResultContinuationInterface $continuation): Protocol
    {
        $protocol = new Protocol(resultContinuations: [$continuation]);
        $config = new Configuration(
            clientInfo: new Implementation('client-app', '1.0.0'),
            capabilities: new ClientCapabilities(),
            protocolVersion: ProtocolVersion::V2026_07_28,
            fallbackProtocolVersion: ProtocolVersion::V2025_11_25,
        );
        $protocol->connect($transport, $config);
        $protocol->initialize($config);

        return $protocol;
    }
}

final class RecordingContinuation implements ResultContinuationInterface
{
    public int $handled = 0;

    /** @var array<string, mixed> */
    public array $params = [];

    public function __construct(private readonly bool $fail = false)
    {
    }

    public function supports(array $result): bool
    {
        return 'ext_required' === ($result['resultType'] ?? null);
    }

    public function handle(array $result, array $params): void
    {
        ++$this->handled;
        $this->params = $params;

        if ($this->fail) {
            throw new RuntimeException('The work failed.');
        }
    }
}

final class ContinuationTransport implements TransportInterface
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];

    /** @var list<array<string, mixed>> */
    private array $results;

    private ClientStateInterface $state;

    /**
     * @param array<string, mixed> ...$results
     */
    public function __construct(array ...$results)
    {
        $this->results = array_values($results);
    }

    public function setState(ClientStateInterface $state): void
    {
        $this->state = $state;
    }

    public function send(string $data): void
    {
        /** @var array{id: int, method: string, params?: array<string, mixed>} $message */
        $message = json_decode($data, true);
        $id = $message['id'];

        if ('server/discover' === $message['method']) {
            $this->answer($id, ['resultType' => 'complete', 'supportedVersions' => [ProtocolVersion::V2026_07_28->value], 'capabilities' => []]);

            return;
        }

        $this->calls[] = $message;
        $this->answer($id, array_shift($this->results) ?? ['resultType' => 'complete']);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function answer(int $id, array $result): void
    {
        $this->state->storeResponse($id, ['jsonrpc' => MessageInterface::JSONRPC_VERSION, 'id' => $id, 'result' => $result]);
    }

    public function connect(): void
    {
    }

    public function close(): void
    {
    }

    public function runRequest(\Fiber $fiber, ?callable $onProgress = null): Response|Error
    {
        throw new \LogicException('Not used in this test.');
    }

    public function onInitialize(callable $callback): void
    {
    }

    public function onMessage(callable $callback): void
    {
    }

    public function onError(callable $callback): void
    {
    }

    public function onClose(callable $callback): void
    {
    }
}
