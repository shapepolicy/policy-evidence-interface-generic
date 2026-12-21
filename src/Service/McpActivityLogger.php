<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Psr\Log\LoggerInterface;

/**
 * Records and queries MCP tool usage for billing, reporting, and security.
 */
class McpActivityLogger {

  public const TABLE = 'policy_evidence_interface_activity_log';

  /**
   * Argument keys whose values must never be persisted verbatim in logs.
   */
  private const REDACTED_KEYS = ['token', 'access_token', 'secret', 'password', 'authorization', 'api_key'];

  public function __construct(
    protected readonly Connection $database,
    protected readonly TimeInterface $time,
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * Writes one activity log entry. Never throws to avoid interrupting MCP calls.
   *
   * @param array<string, mixed> $arguments
   */
  public function log(
    string $organisation,
    int $uid,
    string $username,
    string $clientId,
    string $transport,
    string $toolName,
    array $arguments,
    string $status,
    int $itemsReturned = 0,
    int $durationMs = 0,
  ): void {
    try {
      if (!$this->database->schema()->tableExists(self::TABLE)) {
        return;
      }

      $sanitized = $this->sanitizeArguments($arguments);
      $summary = json_encode($sanitized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      if ($summary === FALSE) {
        $summary = '{}';
      }
      if (strlen($summary) > 4000) {
        $summary = substr($summary, 0, 3997) . '...';
      }

      $this->database->insert(self::TABLE)
        ->fields([
          'timestamp' => $this->time->getCurrentTime(),
          'organisation' => mb_substr($organisation, 0, 128),
          'uid' => max(0, $uid),
          'username' => mb_substr($username, 0, 128),
          'client_id' => mb_substr($clientId, 0, 128),
          'transport' => mb_substr($transport, 0, 16),
          'tool_name' => mb_substr($toolName, 0, 128),
          'request_summary' => $summary,
          'status' => mb_substr($status, 0, 32),
          'items_returned' => max(0, $itemsReturned),
          'duration_ms' => max(0, $durationMs),
        ])
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Failed to write PEI activity log entry: @message', [
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Queries activity log entries with optional filters, newest first.
   *
   * @param array<string, mixed> $filters
   *   Supported keys: organisation, tool_name, status, uid, from, to.
   *
   * @return list<array<string, mixed>>
   */
  public function query(array $filters = [], int $limit = 50, int $offset = 0): array {
    if (!$this->database->schema()->tableExists(self::TABLE)) {
      return [];
    }

    $select = $this->database->select(self::TABLE, 'l')->fields('l');
    $this->applyFilters($select, $filters);
    $select->orderBy('l.timestamp', 'DESC')->orderBy('l.id', 'DESC');
    if ($limit > 0) {
      $select->range(max(0, $offset), $limit);
    }

    $rows = [];
    foreach ($select->execute() as $row) {
      $rows[] = (array) $row;
    }
    return $rows;
  }

  /**
   * Aggregates usage counts per organisation for billing and reporting.
   *
   * @return list<array<string, mixed>>
   */
  public function summarizeByOrganisation(?int $sinceTimestamp = NULL): array {
    if (!$this->database->schema()->tableExists(self::TABLE)) {
      return [];
    }

    $select = $this->database->select(self::TABLE, 'l');
    $select->fields('l', ['organisation']);
    $select->addExpression('COUNT(l.id)', 'total_calls');
    $select->addExpression("SUM(CASE WHEN l.status = 'success' THEN 1 ELSE 0 END)", 'successful_calls');
    $select->addExpression('SUM(l.items_returned)', 'total_items_returned');
    $select->groupBy('l.organisation');
    $select->orderBy('total_calls', 'DESC');

    if ($sinceTimestamp !== NULL) {
      $select->condition('l.timestamp', $sinceTimestamp, '>=');
    }

    $rows = [];
    foreach ($select->execute() as $row) {
      $rows[] = [
        'organisation' => (string) $row->organisation,
        'total_calls' => (int) $row->total_calls,
        'successful_calls' => (int) $row->successful_calls,
        'total_items_returned' => (int) $row->total_items_returned,
      ];
    }
    return $rows;
  }

  /**
   * Computes how many items a tool response returned for logging.
   */
  public static function countReturnedItems(mixed $result): int {
    if (!is_array($result) || isset($result['error'])) {
      return 0;
    }
    if (isset($result['results']) && is_array($result['results'])) {
      return count($result['results']);
    }
    if (isset($result['passages']) && is_array($result['passages'])) {
      return count($result['passages']);
    }
    if (isset($result['content_types']) && is_array($result['content_types'])) {
      return count($result['content_types']);
    }
    if (isset($result['nid']) || isset($result['site_name'])) {
      return 1;
    }
    return 0;
  }

  /**
   * Applies optional filter clauses to a Select query.
   */
  private function applyFilters($select, array $filters): void {
    if (!empty($filters['organisation'])) {
      $select->condition('l.organisation', (string) $filters['organisation']);
    }
    if (!empty($filters['tool_name'])) {
      $select->condition('l.tool_name', (string) $filters['tool_name']);
    }
    if (!empty($filters['status'])) {
      $select->condition('l.status', (string) $filters['status']);
    }
    if (isset($filters['uid']) && $filters['uid'] !== '' && $filters['uid'] !== NULL) {
      $select->condition('l.uid', (int) $filters['uid']);
    }
    if (!empty($filters['from'])) {
      $select->condition('l.timestamp', (int) $filters['from'], '>=');
    }
    if (!empty($filters['to'])) {
      $select->condition('l.timestamp', (int) $filters['to'], '<=');
    }
  }

  /**
   * Recursively redacts sensitive keys from logged arguments.
   *
   * @param array<string, mixed> $data
   *
   * @return array<string, mixed>
   */
  private function sanitizeArguments(array $data): array {
    $clean = [];
    foreach ($data as $key => $value) {
      if (is_string($key) && in_array(strtolower($key), self::REDACTED_KEYS, TRUE)) {
        $clean[$key] = '[REDACTED]';
      }
      elseif (is_array($value)) {
        $clean[$key] = $this->sanitizeArguments($value);
      }
      else {
        $clean[$key] = $value;
      }
    }
    return $clean;
  }

}
