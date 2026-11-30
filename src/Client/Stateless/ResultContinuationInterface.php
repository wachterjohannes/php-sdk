<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Client\Stateless;

/**
 * Does the work an extension's own result type asks for, before the client retries the call.
 *
 * The client then sends the same call again with the `requestState` of the result. A handler runs at most
 * once per call. A second result of the same handler fails the call.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
interface ResultContinuationInterface
{
    /**
     * @param array<string, mixed> $result the `result` member of the response
     */
    public function supports(array $result): bool;

    /**
     * @param array<string, mixed> $result the `result` member of the response
     * @param array<string, mixed> $params the params the call was sent with
     *
     * @throws \Mcp\Client\Exception\ExceptionInterface if the work failed. The call fails and is not retried.
     */
    public function handle(array $result, array $params): void;
}
