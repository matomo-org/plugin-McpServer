<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace Matomo\Dependencies\McpServer\Mcp\Server\Extension;

use Matomo\Dependencies\McpServer\Mcp\Schema\Extension\ExtensionInterface;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\ResultInterface;
use Matomo\Dependencies\McpServer\Mcp\Server\Handler\Request\RequestHandlerInterface;
/**
 * An extension that answers the methods it defines when enabled on a server.
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
interface ServerExtensionInterface extends ExtensionInterface
{
    /**
     * The handlers serving the methods of {@see self::getMessages()}.
     *
     * @return iterable<RequestHandlerInterface<ResultInterface>>
     */
    public function getRequestHandlers() : iterable;
}
