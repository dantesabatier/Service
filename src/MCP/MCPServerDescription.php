<?php

declare(strict_types=1);

namespace Sabatier\Service\MCP;

use Sabatier\Foundation\ProcessInfo;
use Sabatier\Service\Application;
use Sabatier\Service\LLMContextProvider;
use Sabatier\Service\MCP\Response\ServerCapabilities;
use Sabatier\Service\MCP\Response\ServerInfo;
use Sabatier\Service\MCP\Response\ToolsCapability;
use const Sabatier\Service\MCPServerNameDefault;
use const Sabatier\Service\MCPServerNameKey;
use const Sabatier\Service\MCPServerVersionDefault;
use const Sabatier\Service\MCPServerVersionKey;

/** @internal */
final class MCPServerDescription
{
    private(set) string $instructions {
        get => $this->instructions ??= $this->instructions(new MCPInstructionsProvider()->build());
    }
    private(set) ServerInfo $serverInfo {
        get => $this->serverInfo ??= new ServerInfo(ProcessInfo::processInfo()->environment[MCPServerNameKey] ?? MCPServerNameDefault, ProcessInfo::processInfo()->environment[MCPServerVersionKey] ?? MCPServerVersionDefault);
    }
    public ServerCapabilities $capabilities {
        get => new ServerCapabilities(new ToolsCapability(false));
    }

    private function instructions(string $instructions): string
    {
        $user = Application::shared()->authenticationManager->authentication->authenticatedUser;
        return $user instanceof LLMContextProvider ? "$instructions\n\n$user->llmContext" : $instructions;
    }
}
