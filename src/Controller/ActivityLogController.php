<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\policy_evidence_interface\Service\McpActivityLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin report and CSV export for the PEI MCP activity log.
 */
class ActivityLogController extends ControllerBase {

  public function __construct(
    protected readonly McpActivityLogger $activityLogger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('policy_evidence_interface.activity_logger'),
    );
  }

  /**
   * Renders the filterable MCP activity log and organisation usage summary.
   */
  public function overview(Request $request): array {
    $filters = [
      'organisation' => trim((string) $request->query->get('organisation', '')),
      'tool_name' => trim((string) $request->query->get('tool_name', '')),
      'status' => trim((string) $request->query->get('status', '')),
    ];

    $entries = $this->activityLogger->query($filters, 100);
    $summary = $this->activityLogger->summarizeByOrganisation();

    $exportUrl = Url::fromRoute('policy_evidence_interface.activity_log_export', [], [
      'query' => array_filter($filters),
    ])->toString();

    $build = [];

    $build['export_link'] = [
      '#type' => 'markup',
      '#markup' => sprintf('<p><a class="button button--primary" href="%s">Export CSV</a></p>', htmlspecialchars($exportUrl, ENT_QUOTES, 'UTF-8')),
    ];

    // Organisation summary table for billing and reporting.
    $summaryRows = [];
    foreach ($summary as $row) {
      $summaryRows[] = [
        $row['organisation'],
        $row['total_calls'],
        $row['successful_calls'],
        $row['total_items_returned'],
      ];
    }

    $build['org_summary'] = [
      '#type' => 'table',
      '#caption' => $this->t('Usage Summary by Organisation'),
      '#header' => [
        $this->t('Organisation'),
        $this->t('Total Calls'),
        $this->t('Successful Calls'),
        $this->t('Items Returned'),
      ],
      '#rows' => $summaryRows,
      '#empty' => $this->t('No MCP activity recorded yet.'),
    ];

    // Recent activity table.
    $rows = [];
    foreach ($entries as $entry) {
      $rows[] = [
        date('Y-m-d H:i:s', (int) $entry['timestamp']),
        $entry['organisation'],
        $entry['username'] ?: ('uid:' . $entry['uid']),
        $entry['transport'],
        $entry['tool_name'],
        $entry['status'],
        $entry['items_returned'],
        $entry['duration_ms'] . ' ms',
        mb_strimwidth((string) ($entry['request_summary'] ?? ''), 0, 120, '...'),
      ];
    }

    $build['activity_table'] = [
      '#type' => 'table',
      '#caption' => $this->t('Recent MCP Tool Calls'),
      '#header' => [
        $this->t('Time'),
        $this->t('Organisation'),
        $this->t('User'),
        $this->t('Transport'),
        $this->t('Tool'),
        $this->t('Status'),
        $this->t('Items'),
        $this->t('Duration'),
        $this->t('Request'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No matching activity log entries.'),
    ];

    return $build;
  }

  /**
   * Streams matching activity log rows as CSV for billing and customer reports.
   */
  public function exportCsv(Request $request): Response {
    $filters = [
      'organisation' => trim((string) $request->query->get('organisation', '')),
      'tool_name' => trim((string) $request->query->get('tool_name', '')),
      'status' => trim((string) $request->query->get('status', '')),
    ];

    $entries = $this->activityLogger->query($filters, 5000);

    $handle = fopen('php://temp', 'r+');
    fputcsv($handle, [
      'id',
      'timestamp',
      'iso_time',
      'organisation',
      'uid',
      'username',
      'client_id',
      'transport',
      'tool_name',
      'status',
      'items_returned',
      'duration_ms',
      'request_summary',
    ]);

    foreach ($entries as $entry) {
      fputcsv($handle, [
        $entry['id'],
        $entry['timestamp'],
        date('c', (int) $entry['timestamp']),
        $entry['organisation'],
        $entry['uid'],
        $entry['username'],
        $entry['client_id'],
        $entry['transport'],
        $entry['tool_name'],
        $entry['status'],
        $entry['items_returned'],
        $entry['duration_ms'],
        $entry['request_summary'] ?? '',
      ]);
    }

    rewind($handle);
    $csv = (string) stream_get_contents($handle);
    fclose($handle);

    return new Response($csv, 200, [
      'Content-Type' => 'text/csv; charset=UTF-8',
      'Content-Disposition' => 'attachment; filename="pei-activity-log.csv"',
    ]);
  }

}
