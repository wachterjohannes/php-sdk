<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Server\Extension\Files;

use Mcp\Schema\Extension\Files\FileInput;
use Mcp\Server\RequestContext;

/**
 * The storage behind out-of-band uploads.
 *
 * Issue targets that write to a staging location, enforce the declared size and accept one write.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
interface UploadTargetProviderInterface
{
    /**
     * Issues a target for a file the client will send out of band. The file passed every check that needs no bytes.
     */
    public function issue(FileInput $file, RequestContext $context): IssuedUpload;

    /**
     * Confirms that the bytes of a file arrived, re-checks their size and, if the tool restricts the type, their type, and returns them.
     *
     * Returns null when they did not arrive or fail a check. The tool must not run then.
     */
    public function confirm(FileInput $file, string $reference): ?UploadedFile;
}
