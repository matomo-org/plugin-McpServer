<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace Matomo\Dependencies\McpServer\Mcp\Server\Handler\Request;

use Matomo\Dependencies\McpServer\Mcp\Schema\Enum\ProtocolVersion;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Request;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Response;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\DiscoverRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\DiscoverResult;
use Matomo\Dependencies\McpServer\Mcp\Server\Configuration;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\SessionInterface;
/**
 * @implements RequestHandlerInterface<DiscoverResult>
 *
 * @author Björn Meyer <b.meyer@shopware.com>
 */
final class DiscoverHandler implements RequestHandlerInterface
{
    /**
     * @param list<ProtocolVersion> $supportedVersions the modern revisions the dispatcher answers for
     */
    public function __construct(public readonly Configuration $configuration, public readonly array $supportedVersions)
    {
    }
    public function supports(Request $request) : bool
    {
        return $request instanceof DiscoverRequest;
    }
    /**
     * @return Response<DiscoverResult>
     */
    public function handle(Request $request, SessionInterface $session) : Response
    {
        \assert($request instanceof DiscoverRequest);
        return new Response($request->getId(), new DiscoverResult($this->supportedVersions, $this->configuration->capabilities, $this->configuration->instructions));
    }
}
