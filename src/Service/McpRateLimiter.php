<?php

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Limits MCP tool calls per caller/organisation using dynamic configuration.
 *
 * Supports both short-window rate limits (global and per-tool) and
 * organisation-level period quotas (daily/monthly caps) driven by role tiers.
 */
final class McpRateLimiter {

  public function __construct(
    private readonly CacheBackendInterface $cache,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Checks whether this caller/organisation can invoke this tool.
   *
   * @param string $clientId
   *   Caller or organisation identifier (e.g. "org:research", "user:5", "stdio").
   * @param string $toolName
   *   MCP tool name.
   * @param array<string, mixed>|null $tierOverride
   *   Optional organisation tier overrides:
   *   - rate_limit (int): overrides global window limit
   *   - window_seconds (int): overrides rate window duration
   *   - tool_limits (array<string, int>): per-tool overrides
   *   - quota_limit (int): max calls per quota period (0 = unlimited)
   *   - quota_period_seconds (int): quota reset window in seconds (default 86400)
   *
   * @return array{allowed: bool, message: string, retry_after: int|string, reason?: string}
   */
  public function check(string $clientId, string $toolName, ?array $tierOverride = NULL): array {
    $config = $this->configFactory->get('policy_evidence_interface.settings');
    $rateLimitConfig = $config->get('rate_limit') ?? [];

    // 1. Check if rate limiting is enabled globally.
    if (!($rateLimitConfig['enabled'] ?? FALSE)) {
      return [
        'allowed' => FALSE,
        'message' => 'All tools are disabled',
        'retry_after' => 'INFINITE',
      ];
    }

    $windowSeconds = (int) ($tierOverride['window_seconds'] ?? $rateLimitConfig['global']['window_seconds'] ?? 9999);
    $globalLimit = isset($tierOverride['rate_limit'])
      ? (int) $tierOverride['rate_limit']
      : (int) ($rateLimitConfig['global']['limit'] ?? 0);

    $clientHash = hash('sha256', $clientId);
    $globalKey = 'mcp_rate:global:' . $clientHash;
    $toolKey = 'mcp_rate:tool:' . $toolName . ':' . $clientHash;

    // 2. Check global / organisation rate limit.
    $globalCounter = $this->getCounter($globalKey, $windowSeconds);
    if ($globalLimit == 0) {
      return [
        'allowed' => FALSE,
        'message' => 'All tools are disabled via global rate limiter = 0',
        'retry_after' => 'INFINITE',
      ];
    }
    if ($globalCounter['count'] >= $globalLimit) {
      return [
        'allowed' => FALSE,
        'message' => 'Global MCP rate limit exceeded.',
        'retry_after' => max(0, $globalCounter['expires'] - $this->time->getCurrentTime()),
      ];
    }

    // 3. Resolve tool-specific limit (supports both bare and tool_api__* names).
    $shortToolName = str_starts_with($toolName, 'tool_api__')
      ? substr($toolName, strlen('tool_api__'))
      : $toolName;

    if (isset($tierOverride['tool_limits'][$toolName])) {
      $toolLimit = (int) $tierOverride['tool_limits'][$toolName];
    }
    elseif (isset($tierOverride['tool_limits'][$shortToolName])) {
      $toolLimit = (int) $tierOverride['tool_limits'][$shortToolName];
    }
    elseif (isset($rateLimitConfig['tools'][$toolName]['limit'])) {
      $toolLimit = (int) $rateLimitConfig['tools'][$toolName]['limit'];
    }
    else {
      $toolLimit = (int) ($rateLimitConfig['tools'][$shortToolName]['limit'] ?? 0);
    }

    $toolCounter = $this->getCounter($toolKey, $windowSeconds);
    if ($toolLimit == 0) {
      return [
        'allowed' => FALSE,
        'message' => sprintf(
          'Tool "%s" is disabled via via tool rate limiter = 0.',
          $toolName,
        ),
        'retry_after' => 'INFINITE',
      ];
    }
    if ($toolCounter['count'] >= $toolLimit) {
      return [
        'allowed' => FALSE,
        'message' => sprintf(
          'Rate limit exceeded for tool "%s".',
          $toolName,
        ),
        'retry_after' => max(0, $toolCounter['expires'] - $this->time->getCurrentTime()),
      ];
    }

    // 4. Enforce organisation period quota when configured (quota_limit > 0).
    $quotaLimit = (int) ($tierOverride['quota_limit'] ?? 0);
    $quotaPeriod = (int) ($tierOverride['quota_period_seconds'] ?? 86400);
    $quotaKey = NULL;
    $quotaCounter = NULL;

    if ($quotaLimit > 0 && $quotaPeriod > 0) {
      $quotaKey = 'mcp_quota:period:' . $clientHash;
      $quotaCounter = $this->getCounter($quotaKey, $quotaPeriod);
      if ($quotaCounter['count'] >= $quotaLimit) {
        return [
          'allowed' => FALSE,
          'message' => sprintf(
            'Organisation quota exceeded (%d/%d calls in current period).',
            $quotaCounter['count'],
            $quotaLimit,
          ),
          'retry_after' => max(0, $quotaCounter['expires'] - $this->time->getCurrentTime()),
          'reason' => 'quota_exceeded',
        ];
      }
    }

    // Increment and store updated counters.
    $globalCounter['count']++;
    $toolCounter['count']++;

    $this->saveCounter($globalKey, $globalCounter);
    $this->saveCounter($toolKey, $toolCounter);

    if ($quotaKey !== NULL && $quotaCounter !== NULL) {
      $quotaCounter['count']++;
      $this->saveCounter($quotaKey, $quotaCounter);
    }

    return [
      'allowed' => TRUE,
      'message' => '',
      'retry_after' => 0,
    ];
  }

  /**
   * Reads a counter or creates a new one using the configured window duration.
   */
  private function getCounter(string $key, int $windowSeconds): array {
    $now = $this->time->getCurrentTime();
    $cached = $this->cache->get($key);

    if (
      !$cached ||
      !is_array($cached->data) ||
      ($cached->data['expires'] ?? 0) <= $now
    ) {
      return [
        'count' => 0,
        'expires' => $now + $windowSeconds,
      ];
    }

    return $cached->data;
  }

  /**
   * Saves the counter in Drupal cache.
   */
  private function saveCounter(string $key, array $counter): void {
    $this->cache->set(
      $key,
      $counter,
      $counter['expires'],
    );
  }

}
