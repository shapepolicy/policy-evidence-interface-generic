<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Plain Drupal service for searching published policy evidence records.
 *
 * Matches keywords across titles, descriptions, subjects, publishers,
 * creators, and jurisdictions/coverage while strictly excluding internal/hidden
 * fields. Enforces Drupal entity access and ContentAccessPolicy on every
 * returned record, enriching each hit with Dublin Core metadata and a
 * formatted citation. Contains no MCP or Tool API dependencies.
 */
class EvidenceSearchService {

  /**
   * Dublin Core terms included in keyword search alongside the node title.
   *
   * @var list<string>
   */
  private const SEARCHABLE_DC_TERMS = [
    'description',
    'subject',
    'publisher',
    'creator',
    'coverage',
  ];

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ContentAccessPolicy $contentAccessPolicy,
    protected readonly DublinCoreNormalizer $dublinCoreNormalizer,
    protected readonly ?EntityFieldManagerInterface $entityFieldManager = NULL,
    protected readonly ?ConfigFactoryInterface $configFactory = NULL,
  ) {}

  /**
   * Searches published records across titles and mapped Dublin Core metadata.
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
      $searchFields = $this->resolveSearchableFieldConditions();
      $tokens = $this->tokenizeQuery($query);
      foreach ($tokens as $token) {
        $orGroup = $entityQuery->orConditionGroup()
          ->condition('title', $token, 'CONTAINS');
        foreach ($searchFields as $fieldCondition) {
          $orGroup->condition($fieldCondition, $token, 'CONTAINS');
        }
        $entityQuery->condition($orGroup);
      }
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
          'dc.description' => $dc['dc.description'],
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

  /**
   * Resolves existing, non-hidden Drupal field condition paths for metadata search.
   *
   * @return list<string>
   */
  protected function resolveSearchableFieldConditions(): array {
    $fieldManager = $this->entityFieldManager ?? \Drupal::service('entity_field.manager');
    $storages = $fieldManager->getFieldStorageDefinitions('node');
    $fieldMap = $this->dublinCoreNormalizer->getFieldMap();

    $hidden = [];
    if ($this->configFactory !== NULL) {
      $configuredHidden = $this->configFactory
        ->get('policy_evidence_interface.settings')
        ->get('content_policy.hidden_fields');
      if (is_array($configuredHidden)) {
        $hidden = array_map('strval', $configuredHidden);
      }
    }
    $hidden = array_values(array_unique(array_merge($hidden, PublicationSchemaInstaller::INTERNAL_FIELDS)));

    $conditions = [];
    foreach (self::SEARCHABLE_DC_TERMS as $term) {
      $csv = (string) ($fieldMap[$term] ?? '');
      $candidates = array_values(array_filter(array_map('trim', explode(',', $csv))));
      foreach ($candidates as $fieldName) {
        if (in_array($fieldName, $hidden, TRUE) || !isset($storages[$fieldName])) {
          continue;
        }
        $storage = $storages[$fieldName];
        $type = $storage->getType();
        if ($type === 'entity_reference' && $storage->getSetting('target_type') === 'taxonomy_term') {
          $path = $fieldName . '.entity:taxonomy_term.name';
        }
        elseif (in_array($type, ['string', 'string_long', 'text', 'text_long', 'text_with_summary'], TRUE)) {
          $path = $fieldName;
        }
        else {
          continue;
        }

        if (!in_array($path, $conditions, TRUE)) {
          $conditions[] = $path;
        }
      }
    }

    return $conditions;
  }

  /**
   * Splits a search query into up to 6 non-empty keyword tokens.
   *
   * @return list<string>
   */
  protected function tokenizeQuery(string $query): array {
    $parts = preg_split('/\s+/u', trim($query)) ?: [];
    $tokens = array_values(array_filter(array_map('trim', $parts), static fn (string $t): bool => $t !== ''));
    return array_slice($tokens, 0, 6);
  }

}
