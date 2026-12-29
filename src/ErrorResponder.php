<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Override;
use Sabatier\Foundation\CompareOptions;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Error;
use Sabatier\Foundation\InternalInconsistencyException;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Networking\HTTPURLResponse;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Foundation\Set;
use Sabatier\Service\OAuth\OAuthConfiguration;
use Throwable;
use function Sabatier\Foundation\string_is_equal;
use const Sabatier\Foundation\LocalizedDescriptionKey;
use const Sabatier\Foundation\LocalizedFailureReasonErrorKey;
use const Sabatier\Foundation\URLErrorBadServerResponse;
use const Sabatier\Foundation\URLErrorDomain;

/** @internal */
final class ErrorResponder extends Responder
{
    #[Override]
    public Response $response {
        get {
            try {
                if ($this->isSessionEnabled) {
                    $this->session->start();
                }
                $userInfo = null;
                $request = $this->request;
                $throwable = $this->throwable;
                $statusCode = HTTPStatusCode::internalServerError;
                $localizedDescription = HTTPURLResponse::localizedString($statusCode);
                $localizedFailureReason = $this->isDevelopmentMode ? $throwable->getMessage() : "";
                if ($throwable instanceof InternalInconsistencyException) {
                    if ($throwable instanceof InvalidRequestException) {
                        $statusCode = $throwable->getCode();
                    }
                    $localizedDescription = $throwable->error->localizedDescription;
                    $localizedFailureReason = $throwable->error->localizedFailureReason;
                    $userInfo = $throwable->error->userInfo;
                }
                $body = new Dictionary(["error" => new Error(URLErrorDomain, URLErrorBadServerResponse, new Dictionary([LocalizedDescriptionKey => $localizedDescription, LocalizedFailureReasonErrorKey => $localizedFailureReason])->merging($userInfo ?? []))]);
                $headerFields = new Dictionary();
                if ($throwable instanceof UnauthorizedException) {
                    $scheme = AuthenticationScheme::tryFrom($request->authorizationHeader->name) ?? AuthenticationScheme::basic;
                    // The client of a separate refresh token is a browser sending credentials, which may answer a Basic challenge with its own sign-in dialog over the page.
                    if ($scheme === AuthenticationScheme::basic && $this->isRefreshTokenSeparate) {
                        $scheme = AuthenticationScheme::bearer;
                    }
                    $realm = $request->url->host ?? "";
                    $schemeHeader = match ($scheme) {
                        AuthenticationScheme::digest => sprintf("Digest realm=\"%s\", uri=\"%s\", algorithm=\"SHA-256\", nonce=\"%s\", qop=\"auth\", opaque=\"%s\"", $realm, $request->url->path, ProcessInfo::processInfo()->globallyUniqueString, base64_encode($realm)),
                        AuthenticationScheme::bearer => sprintf("Bearer realm=\"%s\", error=\"%s\", error_description=\"%s\"", $realm, $localizedDescription, $localizedFailureReason ?? ""),
                        default => sprintf("%s realm=\"%s\"", $scheme->value, $realm),
                    };
                    $headerFields["WWW-Authenticate"] = $this->resourceMetadataChallenge ?? $schemeHeader;
                }
                if ($throwable instanceof TooManyRequestsException) {
                    $headerFields["Retry-After"] = (string)$throwable->retryAfter;
                }
                return new ResponsePipeline(new Set([JSONTransformer::class, ResponseHeaderSanitizerTransformer::class, RateLimitHeaderTransformer::class, SecurityHeadersTransformer::class, CORSResponseTransformer::class]), $this->transformerContext)->process(
                    new Response($request->url, $statusCode, $headerFields, $body)
                );
            } finally {
                if ($this->isSessionEnabled) {
                    $this->session->commit();
                }
            }
        }
    }
    private bool $isDevelopmentMode {
        get => $this->isDevelopmentMode ??= $this->environment[ApplicationEnvironmentKey] === ApplicationEnvironmentDevelopment;
    }
    /** @var string|null An MCP client starts the authorization from this challenge whatever it presented, and tells a refused token from an absent one by `invalid_token`, the code RFC 6750 gives it. */
    private ?string $resourceMetadataChallenge {
        get {
            if (isset($this->resourceMetadataChallenge)) {
                return $this->resourceMetadataChallenge;
            }
            $request = $this->request;
            $configuration = new OAuthConfiguration($this->environment);
            if (!string_is_equal($request->url->path, MCPEndpointPath, CompareOptions::caseInsensitive) || !$configuration->isEnabled) {
                return null;
            }
            $error = $request->authorizationHeader->scheme === AuthenticationScheme::bearer ? "error=\"invalid_token\", " : "";
            return $this->resourceMetadataChallenge = "Bearer {$error}resource_metadata=\"$configuration->resourceMetadataURL\"";
        }
    }
    private Throwable $throwable;

    public function handle(Throwable $throwable): never
    {
        $currentUsername = $this->currentUsername ?? "anonymous";
        error_log("$this->debugDescription $currentUsername $this->request $throwable");
        $this->throwable = $throwable;
        $this->response->send();
    }
}
