<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Middleware;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\policy_evidence_interface\Service\McpAccessManager;
use Drupal\policy_evidence_interface\Service\McpActivityLogger;
use Drupal\policy_evidence_interface\Service\McpRateLimiter;
use Mcp\Server\Transport\ReadsBoundedBody;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Enforces rate limits, organisation quotas, and activity logging on /mcp.
 *
 * Tagged `mcp_server.transport_middleware` (priority 25, running after
 * mcp_server_oauth's ToolScopeMiddleware at priority 50) so every authorized
 * tools/call request is checked against McpRateLimiter + org tier rules and
 * recorded in McpActivityLogger.
 */
final class McpRateLimitMiddleware implements MiddlewareInterface {

  use ReadsBoundedBody;

  public function __construct(
    private readonly McpRateLimiter $rateLimiter,
    private readonly McpAccessManager $accessManager,
    private readonly McpActivityLogger $activityLogger,
    private readonly AccountProxyInterface $currentUser,
    private readonly ?ResponseFactoryInterface $responseFactory = NULL,
    private readonly ?StreamFactoryInterface $streamFactory = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface {
    if (strtoupper($request->getMethod()) !== 'POST' || !$this->hasJsonContentType($request)) {
      return $handler->handle($request);
    }

    $payload = $this->readPayload($request);
    if ($payload === []) {
      return $handler->handle($request);
    }

    $isBatch = array_is_list($payload);
    $messages = array_values(array_filter($isBatch ? $payload : [$payload], 'is_array'));

    $toolCalls = [];
    foreach ($messages as $message) {
      if (($message['method'] ?? NULL) === 'tools/call') {
        $name = $message['params']['name'] ?? NULL;
        if (is_string($name) && $name !== '') {
          $args = $message['params']['arguments'] ?? [];
          $toolCalls[] = [
            'id' => $message['id'] ?? NULL,
            'name' => $name,
            'arguments' => is_array($args) ? $args : [],
          ];
        }
      }
    }

    if ($toolCalls === []) {
      return $handler->handle($request);
    }

    $tier = $this->accessManager->resolveTier($this->currentUser);
    $organisation = (string) ($tier['role'] ?? 'default');
    $clientId = $this->resolveClientId($request, $tier);
    $uid = (int) $this->currentUser->id();
    $username = (string) ($this->currentUser->getAccountName() ?: 'anonymous');

    // Check org-tier tool allow-list and rate/quota limits before dispatch.
    foreach ($toolCalls as $call) {
      $toolName = $call['name'];
      $shortName = str_starts_with($toolName, 'tool_api__')
        ? substr($toolName, strlen('tool_api__'))
        : $toolName;

      if ($tier !== NULL && !empty($tier['allowed_tools']) && is_array($tier['allowed_tools'])) {
        $allowed = array_values(array_filter(array_map('strval', $tier['allowed_tools'])));
        if (
          $allowed !== [] &&
          !in_array('*', $allowed, TRUE) &&
          !in_array($toolName, $allowed, TRUE) &&
          !in_array($shortName, $allowed, TRUE)
        ) {
          $reason = sprintf('Access denied: your organisation tier does not permit calling tool "%s".', $toolName);
          $this->activityLogger->log($organisation, $uid, $username, $clientId, 'http', $toolName, $call['arguments'], 'denied', 0, 0);
          return $this->jsonRpcErrorResponse($messages, $isBatch, 403, -32002, $reason);
        }
      }

      $limitResult = $this->rateLimiter->check($clientId, $toolName, $tier);
      if (!$limitResult['allowed']) {
        $status = ($limitResult['reason'] ?? '') === 'quota_exceeded' ? 'quota_exceeded' : 'rate_limited';
        $this->activityLogger->log($organisation, $uid, $username, $clientId, 'http', $toolName, $call['arguments'], $status, 0, 0);
        $retryAfter = is_numeric($limitResult['retry_after'] ?? NULL) ? (string) $limitResult['retry_after'] : NULL;
        return $this->jsonRpcErrorResponse($messages, $isBatch, 429, -32029, $limitResult['message'], $retryAfter);
      }
    }

    $start = microtime(TRUE);
    $response = $handler->handle($request);
    $durationMs = (int) round((microtime(TRUE) - $start) * 1000);
    $httpStatus = $response->getStatusCode();
    $callStatus = $httpStatus >= 400 ? 'error' : 'success';

    foreach ($toolCalls as $call) {
      $this->activityLogger->log(
        $organisation,
        $uid,
        $username,
        $clientId,
        'http',
        $call['name'],
        $call['arguments'],
        $callStatus,
        $callStatus === 'success' ? 1 : 0,
        $durationMs,
      );
    }

    return $response;
  }

  /**
   * Resolves a stable client key for rate limiting and activity logging.
   */
  private function resolveClientId(ServerRequestInterface $request, ?array $tier): string {
    if ($tier !== NULL && !empty($tier['role'])) {
      return 'org:' . $tier['role'];
    }
    if ($this->currentUser->isAuthenticated()) {
      return 'user:' . $this->currentUser->id();
    }
    $serverParams = $request->getServerParams();
    $ip = (string) ($serverParams['REMOTE_ADDR'] ?? 'anonymous');
    return 'ip:' . $ip;
  }

  /**
   * Reads and decodes the JSON request body while preserving the stream.
   */
  private function readPayload(ServerRequestInterface $request): array {
    $body = $request->getBody();
    if ($body->isSeekable()) {
      $body->rewind();
    }
    $contents = $this->readBoundedBody($body, StreamableHttpTransport::DEFAULT_MAX_BODY_BYTES);
    if ($body->isSeekable()) {
      $body->rewind();
    }
    $payload = $contents === NULL ? NULL : json_decode($contents, TRUE);
    return is_array($payload) ? $payload : [];
  }

  /**
   * Checks whether the request declares a JSON content type.
   */
  private function hasJsonContentType(ServerRequestInterface $request): bool {
    $mediaType = explode(';', $request->getHeaderLine('Content-Type'), 2)[0];
    return strtolower(trim($mediaType)) === 'application/json';
  }

  /**
   * Builds a JSON-RPC 2.0 error response matching mcp_server conventions.
   */
  private function jsonRpcErrorResponse(
    array $messages,
    bool $isBatch,
    int $httpStatus,
    int $rpcCode,
    string $message,
    ?string $retryAfter = NULL,
  ): ResponseInterface {
    $factory = $this->responseFactory ?? new \Http\Discovery\Psr17Factory();
    $response = $factory->createResponse($httpStatus);
    if ($retryAfter !== NULL) {
      $response = $response->withHeader('Retry-After', $retryAfter);
    }

    $requests = array_filter($messages, static fn (array $m): bool => array_key_exists('id', $m));
    if ($requests === []) {
      return $response;
    }

    $errors = array_map(static fn (array $m): array => [
      'jsonrpc' => '2.0',
      'error' => ['code' => $rpcCode, 'message' => $message],
      'id' => $m['id'],
    ], array_values($requests));

    $body = json_encode($isBatch ? $errors : $errors[0], JSON_THROW_ON_ERROR);
    $streamFactory = $this->streamFactory ?? ($factory instanceof StreamFactoryInterface ? $factory : new \Http\Discovery\Psr17Factory());
    return $response
      ->withHeader('Content-Type', 'application/json')
      ->withBody($streamFactory->createStream($body));
  }

}
