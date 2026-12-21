<?php

/**
 * @file
 * Views integration for Policy Evidence Interface activity log table.
 */

declare(strict_types=1);

/**
 * Implements hook_views_data().
 */
function policy_evidence_interface_views_data(): array {
  $data = [];

  $data['policy_evidence_interface_activity_log']['table']['group'] = t('PEI Activity Log');
  $data['policy_evidence_interface_activity_log']['table']['base'] = [
    'field' => 'id',
    'title' => t('PEI MCP Activity Log'),
    'help' => t('MCP tool call usage records per organisation and user.'),
  ];

  $stringColumns = [
    'organisation' => 'Organisation',
    'username' => 'Username',
    'client_id' => 'Client ID',
    'transport' => 'Transport',
    'tool_name' => 'Tool Name',
    'request_summary' => 'Request Summary',
    'status' => 'Status',
  ];

  foreach ($stringColumns as $col => $label) {
    $data['policy_evidence_interface_activity_log'][$col] = [
      'title' => t($label),
      'field' => ['id' => 'standard'],
      'sort' => ['id' => 'standard'],
      'filter' => ['id' => 'string'],
      'argument' => ['id' => 'string'],
    ];
  }

  $numericColumns = [
    'id' => 'Log ID',
    'uid' => 'User ID',
    'items_returned' => 'Items Returned',
    'duration_ms' => 'Duration (ms)',
  ];

  foreach ($numericColumns as $col => $label) {
    $data['policy_evidence_interface_activity_log'][$col] = [
      'title' => t($label),
      'field' => ['id' => 'numeric'],
      'sort' => ['id' => 'standard'],
      'filter' => ['id' => 'numeric'],
      'argument' => ['id' => 'numeric'],
    ];
  }

  $data['policy_evidence_interface_activity_log']['timestamp'] = [
    'title' => t('Timestamp'),
    'field' => ['id' => 'date'],
    'sort' => ['id' => 'date'],
    'filter' => ['id' => 'date'],
  ];

  return $data;
}
