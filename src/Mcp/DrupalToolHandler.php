<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Mcp;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\policy_evidence_interface\Plugin\McpToolInterface;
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
 * Enforces rate limits and isolates all tool failures (including fatal PHP
 * Errors) to a single MCP tool error result so one broken tool can never
 * interrupt the connection or affect other tools.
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
  ) {}

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, ClientGateway $gateway): CallToolResult {
    $clientId = $this->resolveClientId();

    try {
      $rateLimitResult = $this->rateLimiter->check($clientId, $this->toolName);
      if (!$rateLimitResult['allowed']) {
        $text = $rateLimitResult['message']
          . ' Try again in '
          . $rateLimitResult['retry_after']
          . ' seconds.';
        return CallToolResult::error([new TextContent($text)]);
      }

      $result = $this->plugin->execute($arguments);
    }
    catch (\Throwable $e) {
      $this->logger->error('MCP tool "@tool" failed with @class: @message', [
        '@tool' => $this->toolName,
        '@class' => $e::class,
        '@message' => $e->getMessage(),
      ]);

      $payload = json_encode(
        ['error' => sprintf('Tool "%s" failed due to an internal error.', $this->toolName)],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
      );
      return CallToolResult::error([new TextContent($payload ?: '{"error":"Tool execution failed."}')]);
    }

    if ($result instanceof CallToolResult) {
      return $result;
    }

    $text = is_string($result)
      ? $result
      : json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if ($text === FALSE) {
      $this->logger->error('MCP tool "@tool" returned a non-JSON-encodable value.', [
        '@tool' => $this->toolName,
      ]);
      return CallToolResult::error([
        new TextContent(sprintf('{"error":"Tool \"%s\" returned an invalid response."}', $this->toolName)),
      ]);
    }

    $isError = is_array($result) && isset($result['error']);

    return $isError
      ? CallToolResult::error([new TextContent($text)])
      : CallToolResult::success([new TextContent($text)]);
  }

  /**
   * Resolves a stable caller identifier for rate limiting.
   */
  private function resolveClientId(): string {
    if ($this->transport === 'stdio') {
      return 'stdio';
    }

    if ($this->currentUser->isAuthenticated()) {
      return 'user:' . $this->currentUser->id();
    }

    $clientIp = $this->requestStack->getCurrentRequest()?->getClientIp() ?? 'unknown';
    return 'ip:' . $clientIp;
  }

}
