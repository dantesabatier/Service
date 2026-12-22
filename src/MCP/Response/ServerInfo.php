<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP\Response;

use JsonSerializable;
use Override;

/** @internal */
final readonly class ServerInfo implements JsonSerializable
{
    /**
     * @param string $name
     * @param string $version
     */
    public function __construct(public string $name, public string $version)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return ["name" => $this->name, "version" => $this->version];
    }
}
