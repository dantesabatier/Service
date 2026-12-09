<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Response;

use JsonSerializable;
use Override;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\MCP\MCPCacheHint;
use const Sabatier\Service\MCPServerInfoMetaKey;

/** @internal */
final readonly class StatelessResult implements JsonSerializable
{
    private const string complete = "complete";

    /**
     * @param JsonSerializable $result
     * @param ServerInfo $serverInfo
     * @param MCPCacheHint $cacheHint
     */
    public function __construct(private JsonSerializable $result, private ServerInfo $serverInfo, private MCPCacheHint $cacheHint = new MCPCacheHint())
    {
    }

    #[Override]
    public function jsonSerialize(): Dictionary
    {
        /** @var iterable<string, mixed> $fields */
        $fields = $this->result->jsonSerialize();
        $result = new Dictionary(["resultType" => self::complete]);
        $result->merge($fields);
        if ($this->result instanceof CacheableResult) {
            $result->merge(["ttlMs" => $this->cacheHint->timeToLive, "cacheScope" => MCPCacheHint::scope]);
        }
        $meta = $result["_meta"];
        $result["_meta"] = new Dictionary(is_iterable($meta) ? $meta : [])->merging([MCPServerInfoMetaKey => $this->serverInfo]);
        return $result;
    }
}
