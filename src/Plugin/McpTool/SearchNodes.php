<?php

namespace Drupal\policy_evidence_interface\Plugin\McpTool;

use Drupal\policy_evidence_interface\Plugin\McpToolBase;

/**
 * Searches published policy publications and catalogue records by title keyword.
 *
 * @McpTool(
 *   id = "search_nodes",
 *   tool_name = "search_nodes",
 *   description = "Search published publications and catalogue records by title keyword, optionally filtered by record type (such as 'publication'). Returns matching record IDs (nid), titles, Dublin Core summary metadata (dc.creator, dc.publisher, dc.date, dc.subject, dc.type), formatted citations, canonical URLs, and timestamps."
 * )
 */
class SearchNodes extends McpToolBase {

  /**
   * {@inheritdoc}
   */
  protected function inputSchema(): array {
    return [
      'type'       => 'object',
      'properties' => [
        'keyword' => [
          'type'        => 'string',
          'description' => 'Keyword or phrase to search in publication titles.',
        ],
        'content_type' => [
          'type'        => 'string',
          'description' => 'Optional. Filter by record type machine name (e.g. "publication", "article").',
        ],
        'limit' => [
          'type'        => 'integer',
          'description' => 'Maximum number of matching records to return (default 10, max 50).',
          'default'     => 10,
        ],
      ],
      'required' => ['keyword'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments): mixed {
    $keyword      = $arguments['keyword'] ?? '';
    $content_type = $arguments['content_type'] ?? NULL;
    $limit        = max(1, min((int) ($arguments['limit'] ?? 10), 50));

    /** @var \Drupal\Core\Entity\EntityTypeManagerInterface $etm */
    $etm     = \Drupal::entityTypeManager();
    $storage = $etm->getStorage('node');

    $query = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('status', 1)
      ->condition('title', '%' . $keyword . '%', 'LIKE')
      ->sort('created', 'DESC')
      ->range(0, $limit);

    if ($content_type) {
      $query->condition('type', $content_type);
    }

    $config = \Drupal::config('policy_evidence_interface.settings');
    $disallow_tag_ids = $config->get('access_control_tags.disallow_tag_ids');
    $field_storages = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('node');

    if (is_array($disallow_tag_ids) && !empty($disallow_tag_ids) && isset($field_storages['field_tags'])) {
      $disallowed_nids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('field_tags.target_id', $disallow_tag_ids, 'IN')
        ->execute();

      if (!empty($disallowed_nids)) {
        $query->condition('nid', $disallowed_nids, 'NOT IN');
      }
    }

    $nids  = $query->execute();
    $nodes = $storage->loadMultiple($nids);

    /** @var \Drupal\policy_evidence_interface\Service\DublinCoreNormalizer $normalizer */
    $normalizer = \Drupal::service('policy_evidence_interface.dublin_core_normalizer');
    /** @var \Drupal\policy_evidence_interface\Service\ContentAccessPolicy $policy */
    $policy = \Drupal::service('policy_evidence_interface.content_access_policy');

    $results = [];
    foreach ($nodes as $node) {
      // Enforce full content/rights policy per item before returning.
      if ($policy->checkNodeAccess($node) !== NULL) {
        continue;
      }

      $canonicalUrl = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
      $dc = $normalizer->normalize($node);

      $results[] = [
        'nid'         => (int) $node->id(),
        'title'       => $node->label(),
        'type'        => $node->bundle(),
        'url'         => $canonicalUrl,
        'created'     => date('c', $node->getCreatedTime()),
        'changed'     => date('c', $node->getChangedTime()),
        'dublin_core' => [
          'dc.creator'   => $dc['dc.creator'],
          'dc.publisher' => $dc['dc.publisher'],
          'dc.date'      => $dc['dc.date'],
          'dc.subject'   => $dc['dc.subject'],
          'dc.type'      => $dc['dc.type'],
          'dc.rights'    => $dc['dc.rights'],
        ],
        'citation'    => $normalizer->formatCitation($dc, $canonicalUrl),
      ];
    }

    return [
      'total'   => count($results),
      'results' => $results,
    ];
  }

}
