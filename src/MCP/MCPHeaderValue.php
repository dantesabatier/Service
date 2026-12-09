<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use function Sabatier\Foundation\string_has_prefix;
use function Sabatier\Foundation\string_has_suffix;

/** @internal */
final class MCPHeaderValue
{
    private const string base64Prefix = "=?base64?";
    private const string base64Suffix = "?=";

    public string $encoded {
        get => $this->isPlain ? $this->value : sprintf("%s%s%s", self::base64Prefix, base64_encode($this->value), self::base64Suffix);
    }
    public ?string $decoded {
        get {
            if (!$this->isSentinel) {
                return $this->value;
            }
            $decoded = self::base64Prefix
                    |> strlen(...)
                    |> (fn(int $x): string => substr($this->value, $x, -strlen(self::base64Suffix)))
                    |> (fn(string $x): string|false => base64_decode($x, true));
            return $decoded === false ? null : $decoded;
        }
    }
    private bool $isSentinel {
        get => $this->isSentinel ??= string_has_prefix($this->value, self::base64Prefix) && string_has_suffix($this->value, self::base64Suffix);
    }
    private bool $isPlain {
        get => $this->isPlain ??= $this->value !== "" && ctype_print($this->value) && trim($this->value) === $this->value && !$this->isSentinel;
    }

    /** @param string $value */
    public function __construct(private readonly string $value)
    {
    }
}
