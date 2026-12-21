<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Mcp;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\policy_evidence_interface\Plugin\McpToolInterface;
use Drupal\policy_evidence_interface\Service\McpAccessManager;
use Drupal\policy_evidence_interface\Service\McpActivityLogger;
use Drupal\policy_evidence_interface\Service\McpRateLimiter;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Adapts a Drupal @McpTool plugin to the official PHP MCP SDK.
 *
 * Enforces OAuth tool scopes, organisation tier rate limits & period quotas,
 * records every invocation in the activity log, isolates Drupal 11 cooperative
 * fibers from the MCP SDK's handler fiber, and catches all \Throwable errors.
 */
final class DrupalToolHandler implements ToolHandlerInterface {

  public function __construct(
    private readonly McpToolInterface $plugin,
    private readonly string $toolName,
    private readonly McpRateLimiter $rateLimiter,
    private readonly LoggerInterface $logger,
    private readonly AccountProxyInterface $currentUser,
    private readonly RequestStack $requestStack,
    private readonly string $transport = 'http',
    private readonly ?McpAccessManager $accessManager = NULL,
    private readonly ?McpActivityLogger $activityLogger = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): CallToolResult {
    return $this->runInIsolatedFiber(fn (): CallToolResult => $this->doExecute($arguments));
  }

  /**
   * Runs the tool lifecycle inside an isolated child PHP Fiber.
   *
   * Drupal 11's entity storage and cache backends cooperatively call
   * \Fiber::suspend() when executing inside a Fiber. Driving Drupal work inside
   * a child Fiber prevents those suspensions from escaping into mcp/sdk's
   * request-handler Fiber.
   *
   * @template T
   *
   * @param callable(): T $callback
   *
   * @return T
   */
  private function runInIsolatedFiber(callable $callback): mixed {
    $fiber = new \Fiber($callback);
    $fiber->start();
    while (!$fiber->isTerminated()) {
      if ($fiber->isSuspended()) {
        $fiber->resume();
      }
    }
    return $fiber->getReturn();
  }

  /**
   * Executes authorization, rate/quota checks, tool logic, and activity logging.
   *
   * @param array<string, mixed> $arguments
   */
  private function doExecute(array $arguments): CallToolResult {
    $startTime = microtime(TRUE);
    $request = $this->requestStack->getCurrentRequest();
    $organisation = $this->accessManager
      ? $this->accessManager->resolveOrganisation($this->currentUser, $this->transport)
      : $this->resolveFallbackClientId();
    $tier = ($this->accessManager && $this->transport !== 'stdio')
      ? $this->accessManager->resolveTier($this->currentUser)
      : NULL;
    $clientId = $this->resolveRateLimitKey($organisation, $tier);

    // 1. Check OAuth tool scopes and organisation tier allowed tools.
    if ($this->accessManager !== NULL) {
      $access = $this->accessManager->checkToolAccess($this->toolName, $this->currentUser, $request, $this->transport);
      if (!$access['allowed']) {
        $this->recordActivity($organisation, $clientId, $arguments, 'denied_scope', 0, $startTime);
        return CallToolResult::error([new TextContent($access['message'])]);
      }
    }

    // 2. Enforce rate limits and organisation period quotas.
    try {
      $rateLimitResult = $this->rateLimiter->check($clientId, $this->toolName, $tier);
      if (!$rateLimitResult['allowed']) {
        $reason = (string) ($rateLimitResult['reason'] ?? 'rate_limited');
        $this->recordActivity($organisation, $clientId, $arguments, $reason, 0, $startTime);
        $text = $rateLimitResult['message']
          . ' Try again in '
          . $rateLimitResult['retry_after']
          . ' seconds.';
        return CallToolResult::error([new TextContent($text)]);
      }

      // 3. Execute the tool with full \Throwable isolation.
      $result = $this->plugin->execute($arguments);
    }
    catch (\Throwable $e) {
      $this->logger->error('MCP tool "@tool" failed with @class: @message', [
        '@tool' => $this->toolName,
        '@class' => $e::class,
        '@message' => $e->getMessage(),
      ]);
      $this->recordActivity($organisation, $clientId, $arguments, 'error', 0, $startTime);

      $payload = json_encode(
        ['error' => sprintf('Tool "%s" failed due to an internal error.', $this->toolName)],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
      );
      return CallToolResult::error([new TextContent($payload ?: '{"error":"Tool execution failed."}')]);
    }

    if ($result instanceof CallToolResult) {
      $status = $result->isError ? 'error' : 'success';
      $this->recordActivity($organisation, $clientId, $arguments, $status, $result->isError ? 0 : 1, $startTime);
      return $result;
    }

    $text = is_string($result)
      ? $result
      : json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if ($text === FALSE) {
      $this->logger->error('MCP tool "@tool" returned a non-JSON-encodable value.', [
        '@tool' => $this->toolName,
      ]);
      $this->recordActivity($organisation, $clientId, $arguments, 'error', 0, $startTime);
      return CallToolResult::error([
        new TextContent(sprintf('{"error":"Tool \"%s\" returned an invalid response."}', $this->toolName)),
      ]);
    }

    $isError = is_array($result) && isset($result['error']);
    $itemsReturned = $isError ? 0 : McpActivityLogger::countReturnedItems($result);
    $this->recordActivity($organisation, $clientId, $arguments, $isError ? 'error' : 'success', $itemsReturned, $startTime);

    return $isError
      ? CallToolResult::error([new TextContent($text)])
      : CallToolResult::success([new TextContent($text)]);
  }

  /**
   * Resolves the rate-limit / quota bucket key (organisation-level when tiered).
   *
   * @param array<string, mixed>|null $tier
   */
  private function resolveRateLimitKey(string $organisation, ?array $tier): string {
    if ($this->transport === 'stdio') {
      return 'stdio';
    }
    if ($tier !== NULL) {
      return 'org:' . $organisation;
    }
    return $this->resolveFallbackClientId();
  }

  /**
   * Resolves a caller ID when no organisation tier is configured.
   */
  private function resolveFallbackClientId(): string {
    if ($this->transport === 'stdio') {
      return 'stdio';
    }
    if ($this->currentUser->isAuthenticated()) {
      return 'user:' . $this->currentUser->id();
    }
    $clientIp = $this->requestStack->getCurrentRequest()?->getClientIp() ?? 'unknown';
    return 'ip:' . $clientIp;
  }

  /**
   * Writes an activity log entry if the logger service is wired.
   *
   * @param array<string, mixed> $arguments
   */
  private function recordActivity(
    string $organisation,
    string $clientId,
    array $arguments,
    string $status,
    int $itemsReturned,
    float $startTime,
  ): void {
    if ($this->activityLogger === NULL) {
      return;
    }

    $durationMs = (int) round((microtime(TRUE) - $startTime) * 1000);
    $uid = $this->transport === 'stdio' ? 0 : (int) $this->currentUser->id();
    $username = $this->transport === 'stdio' ? 'stdio' : (string) $this->currentUser->getAccountName();

    $this->activityLogger->log(
      organisation: $organisation,
      uid: $uid,
      username: $username,
      clientId: $clientId,
      transport: $this->transport,
      toolName: $this->toolName,
      arguments: $arguments,
      status: $status,
      itemsReturned: $itemsReturned,
      durationMs: $durationMs,
    );
  }

}
