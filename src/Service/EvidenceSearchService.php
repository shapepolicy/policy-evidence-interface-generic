<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Plain Drupal service for searching published policy evidence records.
 *
 * Enforces Drupal entity access and ContentAccessPolicy (published state,
 * allowed bundles, disallowed tags, and dc.rights licence restrictions) on
 * every returned record, and enriches each hit with Dublin Core metadata and a
 * formatted citation. Contains no MCP or Tool API dependencies.
 */
class EvidenceSearchService {

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ContentAccessPolicy $contentAccessPolicy,
    protected readonly DublinCoreNormalizer $dublinCoreNormalizer,
  ) {}

  /**
   * Searches published records by title keyword and optional content type.
   *
   * @return array{total: int, results: list<array<string, mixed>>}
   */
  public function search(
    string $query = '',
    ?string $bundle = NULL,
    int $limit = 10,
    ?AccountInterface $account = NULL,
  ): array {
    $query = trim($query);
    $bundle = $bundle !== NULL && trim($bundle) !== '' ? trim($bundle) : NULL;
    $limit = max(1, min($limit, 50));

    $storage = $this->entityTypeManager->getStorage('node');
    $entityQuery = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('status', 1)
      ->sort('changed', 'DESC')
      // Over-fetch slightly so policy-filtered records do not starve $limit.
      ->range(0, min($limit * 3, 150));

    if ($query !== '') {
      $entityQuery->condition('title', $query, 'CONTAINS');
    }
    if ($bundle !== NULL) {
      $entityQuery->condition('type', $bundle);
    }

    $nids = $entityQuery->execute();
    if ($nids === []) {
      return ['total' => 0, 'results' => []];
    }

    /** @var \Drupal\node\NodeInterface[] $nodes */
    $nodes = $storage->loadMultiple($nids);
    $results = [];

    foreach ($nodes as $node) {
      if (!$node instanceof NodeInterface) {
        continue;
      }
      if ($this->contentAccessPolicy->checkNodeAccess($node, $account) !== NULL) {
        continue;
      }

      $canonicalUrl = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
      $dc = $this->dublinCoreNormalizer->normalize($node);

      $results[] = [
        'nid' => (int) $node->id(),
        'title' => (string) $node->label(),
        'type' => $node->bundle(),
        'url' => $canonicalUrl,
        'created' => date('c', (int) $node->getCreatedTime()),
        'changed' => date('c', (int) $node->getChangedTime()),
        'dublin_core' => [
          'dc.creator' => $dc['dc.creator'],
          'dc.publisher' => $dc['dc.publisher'],
          'dc.date' => $dc['dc.date'],
          'dc.subject' => $dc['dc.subject'],
          'dc.type' => $dc['dc.type'],
          'dc.rights' => $dc['dc.rights'],
        ],
        'citation' => $this->dublinCoreNormalizer->formatCitation($dc, $canonicalUrl),
      ];

      if (count($results) >= $limit) {
        break;
      }
    }

    return [
      'total' => count($results),
      'results' => $results,
    ];
  }

}
