<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Schema\Extension;

use Mcp\Schema\JsonRpc\ResultInterface;

/**
 * A result an extension defines with its own `resultType`.
 *
 * A tool handler may return one from `tools/call`. The server sends it as it is
 * and does not treat it as tool output.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
interface ExtensionResultInterface extends ResultInterface
{
}
