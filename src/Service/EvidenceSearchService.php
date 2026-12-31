<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Plain Drupal service for searching and filtering published policy evidence.
 *
 * Matches keywords across titles, descriptions, subjects, publishers,
 * creators, and jurisdictions/coverage (in strict all-words or permissive
 * any-word mode), supports structured facet filters (subject, publisher, year,
 * language, jurisdiction, licence status), and caches live facet counts.
 * Enforces Drupal entity access and ContentAccessPolicy on every returned
 * record. Contains no MCP or Tool API dependencies.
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
    protected readonly ?CacheBackendInterface $cache = NULL,
  ) {}

  /**
   * Searches published records across titles, mapped Dublin Core fields, and filters.
   *
   * Supported keys in $filters:
   * - subject (string): exact subject term/label
   * - publisher (string): publisher name (contains/exact)
   * - year (string): 4-digit publication year (prefix match on dc.date)
   * - language (string): ISO language code (e.g. en, de, zh)
   * - jurisdiction (string): coverage/jurisdiction label
   * - rights_status (string): 'all' | 'verified' | 'metadata_only'
   * - match_mode (string): 'strict' (all words, default) | 'permissive' (any word)
   *
   * @param array<string, mixed> $filters
   *
   * @return array{
   *   total: int,
   *   total_matched: int,
   *   offset: int,
   *   limit: int,
   *   results: list<array<string, mixed>>
   * }
   */
  public function search(
    string $query = '',
    ?string $bundle = NULL,
    int $limit = 10,
    ?AccountInterface $account = NULL,
    array $filters = [],
    int $offset = 0,
  ): array {
    $query = trim($query);
    $bundle = $bundle !== NULL && trim($bundle) !== '' ? trim($bundle) : NULL;
    $limit = max(1, min($limit, 500));
    $offset = max(0, $offset);

    $subject = trim((string) ($filters['subject'] ?? ''));
    $publisher = trim((string) ($filters['publisher'] ?? ''));
    $year = trim((string) ($filters['year'] ?? ''));
    $language = strtolower(trim((string) ($filters['language'] ?? '')));
    $jurisdiction = trim((string) ($filters['jurisdiction'] ?? ''));
    $rightsStatus = strtolower(trim((string) ($filters['rights_status'] ?? 'all')));
    if (!in_array($rightsStatus, ['all', 'verified', 'metadata_only'], TRUE)) {
      $rightsStatus = 'all';
    }
    $matchMode = strtolower(trim((string) ($filters['match_mode'] ?? 'strict'))) === 'permissive'
      ? 'permissive'
      : 'strict';

    $storage = $this->entityTypeManager->getStorage('node');
    $entityQuery = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('status', 1)
      ->sort('changed', 'DESC');

    if ($bundle !== NULL) {
      $entityQuery->condition('type', $bundle);
    }

    if ($query !== '') {
      $searchFields = $this->resolveSearchableFieldConditions(self::SEARCHABLE_DC_TERMS);
      $tokens = $this->tokenizeQuery($query);
      if ($matchMode === 'permissive') {
        $anyGroup = $entityQuery->orConditionGroup();
        foreach ($tokens as $token) {
          $anyGroup->condition('title', $token, 'CONTAINS');
          foreach ($searchFields as $fieldCondition) {
            $anyGroup->condition($fieldCondition, $token, 'CONTAINS');
          }
        }
        $entityQuery->condition($anyGroup);
      }
      else {
        foreach ($tokens as $token) {
          $orGroup = $entityQuery->orConditionGroup()
            ->condition('title', $token, 'CONTAINS');
          foreach ($searchFields as $fieldCondition) {
            $orGroup->condition($fieldCondition, $token, 'CONTAINS');
          }
          $entityQuery->condition($orGroup);
        }
      }
    }

    // Apply SQL-level facet filters where mapped fields exist on node.
    if ($subject !== '') {
      $this->applyTermOrStringFilter($entityQuery, 'subject', $subject, '=');
    }
    if ($publisher !== '') {
      $this->applyTermOrStringFilter($entityQuery, 'publisher', $publisher, 'CONTAINS');
    }
    if ($year !== '') {
      $this->applyTermOrStringFilter($entityQuery, 'date', $year, 'STARTS_WITH');
    }
    if ($jurisdiction !== '') {
      $this->applyTermOrStringFilter($entityQuery, 'coverage', $jurisdiction, '=');
    }

    $nids = array_values($entityQuery->execute());
    if ($nids === []) {
      return [
        'total' => 0,
        'total_matched' => 0,
        'offset' => $offset,
        'limit' => $limit,
        'results' => [],
      ];
    }

    /** @var \Drupal\node\NodeInterface[] $nodes */
    $nodes = $storage->loadMultiple($nids);
    $matchedRecords = [];

    foreach ($nids as $nid) {
      $node = $nodes[$nid] ?? NULL;
      if (!$node instanceof NodeInterface) {
        continue;
      }
      if ($this->contentAccessPolicy->checkNodeAccess($node, $account) !== NULL) {
        continue;
      }

      $dc = $this->dublinCoreNormalizer->normalize($node);

      // Post-filter language (handles fallback to node langcode cleanly) and
      // rights_status (handles empty vs non-empty across candidate fields).
      if ($language !== '') {
        $nodeLang = strtolower(trim((string) ($dc['dc.language'] ?? '')));
        if ($nodeLang !== $language && !str_starts_with($nodeLang, $language . '-')) {
          continue;
        }
      }
      $rightsVal = trim((string) ($dc['dc.rights'] ?? ''));
      if ($rightsStatus === 'verified' && $rightsVal === '') {
        continue;
      }
      if ($rightsStatus === 'metadata_only' && $rightsVal !== '') {
        continue;
      }

      // Defensive confirmation for year filter when dc.date fell back to created date.
      if ($year !== '') {
        $dateVal = trim((string) ($dc['dc.date'] ?? ''));
        if (!str_starts_with($dateVal, $year)) {
          continue;
        }
      }

      $matchedRecords[] = ['node' => $node, 'dc' => $dc];
    }

    $totalMatched = count($matchedRecords);
    $pageSlice = array_slice($matchedRecords, $offset, $limit);
    $results = [];

    foreach ($pageSlice as $entry) {
      /** @var \Drupal\node\NodeInterface $node */
      $node = $entry['node'];
      $dc = $entry['dc'];
      $canonicalUrl = $node->toUrl('canonical', ['absolute' => TRUE])->toString();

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
          'dc.coverage' => $dc['dc.coverage'],
          'dc.language' => $dc['dc.language'],
          'dc.type' => $dc['dc.type'],
          'dc.source' => $dc['dc.source'],
          'dc.identifier' => $dc['dc.identifier'],
          'dc.rights' => $dc['dc.rights'],
        ],
        'citation' => $this->dublinCoreNormalizer->formatCitation($dc, $canonicalUrl),
      ];
    }

    return [
      'total' => count($results),
      'total_matched' => $totalMatched,
      'offset' => $offset,
      'limit' => $limit,
      'results' => $results,
    ];
  }

  /**
   * Returns live facet option counts across published, access-allowed records.
   *
   * Cached with `node_list` and settings tags so large catalogues stay fast.
   *
   * @return array{
   *   total_records: int,
   *   subjects: array<string, int>,
   *   publishers: array<string, int>,
   *   years: array<string, int>,
   *   languages: array<string, int>,
   *   jurisdictions: array<string, int>,
   *   rights_status: array{verified: int, metadata_only: int}
   * }
   */
  public function getAvailableFacets(?string $bundle = PublicationSchemaInstaller::BUNDLE, ?AccountInterface $account = NULL): array {
    $bundleKey = $bundle ?: 'all';
    $roleKey = $account ? implode(',', $account->getRoles()) : 'current';
    $cid = 'pei:facets:' . $bundleKey . ':' . hash('sha256', $roleKey);

    if ($this->cache !== NULL) {
      $cached = $this->cache->get($cid);
      if ($cached && is_array($cached->data)) {
        return $cached->data;
      }
    }

    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('status', 1);
    if ($bundle !== NULL && trim($bundle) !== '') {
      $query->condition('type', $bundle);
    }

    $nids = array_values($query->execute());
    $subjects = [];
    $publishers = [];
    $years = [];
    $languages = [];
    $jurisdictions = [];
    $rightsStatus = ['verified' => 0, 'metadata_only' => 0];
    $totalRecords = 0;

    // Load in chunks of 100 to keep peak memory low at 500–2,000+ records.
    foreach (array_chunk($nids, 100) as $chunk) {
      /** @var \Drupal\node\NodeInterface[] $nodes */
      $nodes = $storage->loadMultiple($chunk);
      foreach ($nodes as $node) {
        if (!$node instanceof NodeInterface) {
          continue;
        }
        if ($this->contentAccessPolicy->checkNodeAccess($node, $account) !== NULL) {
          continue;
        }
        $totalRecords++;
        $dc = $this->dublinCoreNormalizer->normalize($node);

        foreach ((array) ($dc['dc.subject'] ?? []) as $subj) {
          $s = trim((string) $subj);
          if ($s !== '') {
            $subjects[$s] = ($subjects[$s] ?? 0) + 1;
          }
        }
        $pub = trim((string) ($dc['dc.publisher'] ?? ''));
        if ($pub !== '') {
          $publishers[$pub] = ($publishers[$pub] ?? 0) + 1;
        }
        $date = trim((string) ($dc['dc.date'] ?? ''));
        if (preg_match('/^(19|20)\d{2}/', $date, $m)) {
          $yr = $m[0];
          $years[$yr] = ($years[$yr] ?? 0) + 1;
        }
        $lang = strtolower(trim((string) ($dc['dc.language'] ?? '')));
        if ($lang !== '') {
          $languages[$lang] = ($languages[$lang] ?? 0) + 1;
        }
        foreach ((array) ($dc['dc.coverage'] ?? []) as $cov) {
          $c = trim((string) $cov);
          if ($c !== '') {
            $jurisdictions[$c] = ($jurisdictions[$c] ?? 0) + 1;
          }
        }
        if (trim((string) ($dc['dc.rights'] ?? '')) !== '') {
          $rightsStatus['verified']++;
        }
        else {
          $rightsStatus['metadata_only']++;
        }
      }
    }

    $sortByCountDesc = static function (array &$map): void {
      uksort($map, static function (string $a, string $b) use ($map): int {
        return ($map[$b] <=> $map[$a]) ?: strcasecmp($a, $b);
      });
    };
    $sortByCountDesc($subjects);
    $sortByCountDesc($publishers);
    $sortByCountDesc($languages);
    $sortByCountDesc($jurisdictions);
    krsort($years, SORT_STRING);

    $result = [
      'total_records' => $totalRecords,
      'subjects' => $subjects,
      'publishers' => $publishers,
      'years' => $years,
      'languages' => $languages,
      'jurisdictions' => $jurisdictions,
      'rights_status' => $rightsStatus,
    ];

    if ($this->cache !== NULL) {
      $this->cache->set($cid, $result, CacheBackendInterface::CACHE_PERMANENT, [
        'node_list',
        'config:policy_evidence_interface.settings',
      ]);
    }

    return $result;
  }

  /**
   * Adds an OR condition group matching a filter value across candidate fields for a DC term.
   *
   * @param \Drupal\Core\Entity\Query\QueryInterface $entityQuery
   */
  protected function applyTermOrStringFilter($entityQuery, string $dcTerm, string $value, string $operator): void {
    $conditions = $this->resolveSearchableFieldConditions([$dcTerm]);
    if ($conditions === []) {
      return;
    }
    $orGroup = $entityQuery->orConditionGroup();
    foreach ($conditions as $fieldPath) {
      $orGroup->condition($fieldPath, $value, $operator);
    }
    $entityQuery->condition($orGroup);
  }

  /**
   * Resolves existing, non-hidden Drupal field condition paths for metadata search.
   *
   * @param list<string> $terms
   *
   * @return list<string>
   */
  protected function resolveSearchableFieldConditions(array $terms): array {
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
    foreach ($terms as $term) {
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
