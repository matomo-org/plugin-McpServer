<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace Matomo\Dependencies\McpServer\Mcp\Client\Auth;

use Matomo\Dependencies\McpServer\Mcp\Client\Exception\InvalidArgumentException;
use Matomo\Dependencies\McpServer\Mcp\Schema\Exception\InvalidArgumentException as SchemaInvalidArgumentException;
use Matomo\Dependencies\McpServer\Mcp\Schema\SecureUrl as SchemaSecureUrl;
/**
 * @internal
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 */
final class SecureUrl
{
    /**
     * @return array{scheme: string, host: string, port?: int, path?: string, query?: string, fragment?: string}
     *
     * @throws InvalidArgumentException
     */
    public static function parse(mixed $url, string $label) : array
    {
        try {
            return SchemaSecureUrl::parse($url, $label);
        } catch (SchemaInvalidArgumentException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
    }
    public static function isLoopback(string $url) : bool
    {
        return SchemaSecureUrl::isLoopback($url);
    }
    public static function isPrivateNetwork(string $url) : bool
    {
        return SchemaSecureUrl::isPrivateNetwork($url);
    }
}
