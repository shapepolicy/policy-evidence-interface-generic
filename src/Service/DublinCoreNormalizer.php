<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;

/**
 * Normalizes Drupal nodes into standardized Dublin Core (DCMI) metadata.
 *
 * Maps configurable Drupal field names (with sensible fallback candidates) to
 * the 15 Dublin Core Metadata Element Set terms plus dc.provenance, resolves
 * referenced taxonomy term labels, extracts accessible attachments, and builds
 * formatted citations crediting both the original creator/publisher and the
 * hosting repository.
 */
class DublinCoreNormalizer {

  /**
   * Default Drupal field candidate lists per Dublin Core term.
   *
   * Each entry is a comma-separated list of candidate Drupal field machine
   * names checked in order, allowing both explicit dc_* naming and common
   * publication schemas to work out of the box without hardcoding to one site.
   *
   * @var array<string, string>
   */
  public const DEFAULT_FIELD_MAP = [
    'creator' => 'field_dc_creator, field_authors, field_author',
    'subject' => 'field_dc_subject, field_subjects, field_tags',
    'description' => 'field_dc_description, field_summary, body',
    'publisher' => 'field_dc_publisher, field_publisher',
    'contributor' => 'field_dc_contributor, field_contributors',
    'date' => 'field_dc_date, field_publication_date, field_date',
    'type' => 'field_dc_type, field_resource_type',
    'format' => 'field_dc_format, field_format',
    'identifier' => 'field_dc_identifier, field_identifiers, field_doi',
    'source' => 'field_dc_source, field_source_url',
    'language' => 'field_dc_language, field_language',
    'relation' => 'field_dc_relation, field_relation',
    'coverage' => 'field_dc_coverage, field_jurisdiction',
    'rights' => 'field_dc_rights, field_licence, field_license',
    'provenance' => 'field_dc_provenance, field_provenance',
  ];

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * Normalizes a Drupal node into a Dublin Core metadata array.
   *
   * @return array<string, mixed>
   */
  public function normalize(NodeInterface $node): array {
    $fieldMap = $this->getFieldMap();
    $canonicalUrl = $node->toUrl('canonical', ['absolute' => TRUE])->toString();

    $title = trim((string) $node->label());
    $creators = $this->extractMultiValue($node, $fieldMap['creator']);
    $subjects = $this->extractMultiValue($node, $fieldMap['subject']);
    $description = $this->extractTextSummary($node, $fieldMap['description']);
    $publisher = $this->extractSingleValue($node, $fieldMap['publisher']);
    $contributors = $this->extractMultiValue($node, $fieldMap['contributor']);
    $date = $this->extractSingleValue($node, $fieldMap['date']);
    if ($date === NULL && $node->getCreatedTime()) {
      $date = date('Y-m-d', (int) $node->getCreatedTime());
    }

    $types = $this->extractMultiValue($node, $fieldMap['type']);
    if ($types === []) {
      $bundleEntity = $node->type->entity;
      $types = [$bundleEntity ? (string) $bundleEntity->label() : $node->bundle()];
    }

    $attachments = $this->extractAttachments($node);
    $formats = $this->extractMultiValue($node, $fieldMap['format']);
    foreach ($attachments as $att) {
      if (!empty($att['mime_type']) && !in_array($att['mime_type'], $formats, TRUE)) {
        $formats[] = $att['mime_type'];
      }
    }

    $identifiers = $this->extractMultiValue($node, $fieldMap['identifier']);
    if (!in_array($canonicalUrl, $identifiers, TRUE)) {
      $identifiers[] = $canonicalUrl;
    }

    $source = $this->extractSingleValue($node, $fieldMap['source']);
    $language = $this->extractSingleValue($node, $fieldMap['language'])
      ?? $node->language()->getId();
    $relations = $this->extractMultiValue($node, $fieldMap['relation']);
    $coverage = $this->extractMultiValue($node, $fieldMap['coverage']);
    $rights = $this->extractSingleValue($node, $fieldMap['rights']);
    $provenance = $this->extractMultiValue($node, $fieldMap['provenance']);

    return [
      'dc.title' => $title,
      'dc.creator' => $creators,
      'dc.subject' => $subjects,
      'dc.description' => $description,
      'dc.publisher' => $publisher,
      'dc.contributor' => $contributors,
      'dc.date' => $date,
      'dc.type' => $types,
      'dc.format' => $formats,
      'dc.identifier' => $identifiers,
      'dc.source' => $source,
      'dc.language' => $language,
      'dc.relation' => $relations,
      'dc.coverage' => $coverage,
      'dc.rights' => $rights,
      'dc.provenance' => $provenance,
    ];
  }

  /**
   * Returns accessible file attachments on a node without leaking server paths.
   *
   * @return list<array<string, mixed>>
   */
  public function extractAttachments(NodeInterface $node, ?AccountInterface $account = NULL): array {
    $peiConfig = $this->configFactory->get('policy_evidence_interface.settings');
    if ($peiConfig->get('ingest.pdf_retention') === 'store_hidden') {
      return [];
    }
    $attachments = [];

    foreach ($node->getFieldDefinitions() as $fieldName => $definition) {
      if ($definition->getType() !== 'file' || !$node->hasField($fieldName) || $node->get($fieldName)->isEmpty()) {
        continue;
      }

      foreach ($node->get($fieldName)->referencedEntities() as $entity) {
        if (!$entity instanceof FileInterface) {
          continue;
        }
        if (!$entity->access('download', $account)) {
          continue;
        }

        $uri = $entity->getFileUri();
        $attachments[] = [
          'field' => $fieldName,
          'filename' => $entity->getFilename(),
          'mime_type' => $entity->getMimeType() ?? 'application/octet-stream',
          'size_bytes' => (int) $entity->getSize(),
          'url' => $this->fileUrlGenerator->generateAbsoluteString($uri),
        ];
      }
    }

    return $attachments;
  }

  /**
   * Formats a human-readable citation from Dublin Core metadata.
   *
   * Credits the original creator(s)/publisher, publication year, title,
   * persistent identifier (DOI or Handle if present), and the hosting
   * repository with a canonical link.
   *
   * @param array<string, mixed> $dc
   *   Normalized Dublin Core metadata array from normalize().
   */
  public function formatCitation(array $dc, string $canonicalUrl, ?string $repositoryName = NULL): string {
    $repo = trim((string) ($repositoryName ?? $this->getRepositoryName()));
    $title = trim((string) ($dc['dc.title'] ?? 'Untitled'));
    $creators = array_values(array_filter(array_map('trim', (array) ($dc['dc.creator'] ?? []))));
    $publisher = trim((string) ($dc['dc.publisher'] ?? ''));
    $dateRaw = trim((string) ($dc['dc.date'] ?? ''));

    // Extract a 4-digit year if present, otherwise use raw date or "n.d.".
    $dateLabel = 'n.d.';
    if ($dateRaw !== '') {
      if (preg_match('/\b(1\d{3}|2\d{3})\b/', $dateRaw, $matches)) {
        $dateLabel = $matches[1];
      }
      else {
        $dateLabel = $dateRaw;
      }
    }

    $authorStr = $this->formatCreatorList($creators);
    $lead = $authorStr !== '' ? $authorStr : $publisher;

    $parts = [];
    if ($lead !== '') {
      $parts[] = sprintf('%s (%s).', $lead, $dateLabel);
      $parts[] = rtrim($title, '.') . '.';
    }
    else {
      $parts[] = sprintf('%s (%s).', rtrim($title, '.'), $dateLabel);
    }

    // Add publisher if distinct from the lead creator.
    if ($publisher !== '' && strcasecmp($publisher, $lead) !== 0) {
      $parts[] = rtrim($publisher, '.') . '.';
    }

    // Prefer a persistent identifier (DOI or Handle) if present.
    $persistentId = $this->pickPersistentIdentifier((array) ($dc['dc.identifier'] ?? []));
    if ($persistentId !== NULL) {
      $parts[] = rtrim($persistentId, '.') . '.';
    }

    if ($repo !== '') {
      $parts[] = sprintf('Available via %s: %s', $repo, $canonicalUrl);
    }
    else {
      $parts[] = $canonicalUrl;
    }

    return implode(' ', $parts);
  }

  /**
   * Returns the configured repository display name (falls back to site name).
   */
  public function getRepositoryName(): string {
    $peiConfig = $this->configFactory->get('policy_evidence_interface.settings');
    $configured = trim((string) ($peiConfig->get('dublin_core.repository_name') ?? ''));
    if ($configured !== '') {
      return $configured;
    }

    return trim((string) ($this->configFactory->get('system.site')->get('name') ?? ''));
  }

  /**
   * Resolves the first existing Drupal field machine name for a Dublin Core term.
   *
   * Follows the administrator's explicit field mapping when configured; only
   * uses DEFAULT_FIELD_MAP candidates when no explicit mapping is set.
   */
  public function resolveFieldName(NodeInterface $node, string $dcTerm): ?string {
    $fieldMap = $this->getFieldMap();
    if (!isset($fieldMap[$dcTerm])) {
      return NULL;
    }

    foreach ($this->parseCandidates($fieldMap[$dcTerm]) as $fieldName) {
      if ($node->hasField($fieldName)) {
        return $fieldName;
      }
    }

    return NULL;
  }

  /**
   * Returns the effective Dublin Core field mapping merged over defaults.
   *
   * @return array<string, string>
   */
  public function getFieldMap(): array {
    $configured = $this->configFactory
      ->get('policy_evidence_interface.settings')
      ->get('dublin_core.field_map');

    $map = self::DEFAULT_FIELD_MAP;
    if (is_array($configured)) {
      foreach ($map as $dcKey => $defaultCandidates) {
        if (isset($configured[$dcKey]) && is_string($configured[$dcKey]) && trim($configured[$dcKey]) !== '') {
          $map[$dcKey] = trim($configured[$dcKey]);
        }
      }
    }

    return $map;
  }

  /**
   * Extracts a single string value from the first populated candidate field.
   */
  protected function extractSingleValue(NodeInterface $node, string $candidatesCsv): ?string {
    $values = $this->extractMultiValue($node, $candidatesCsv);
    return $values[0] ?? NULL;
  }

  /**
   * Extracts cleaned plain text from the first populated summary/body field.
   */
  protected function extractTextSummary(NodeInterface $node, string $candidatesCsv): ?string {
    foreach ($this->parseCandidates($candidatesCsv) as $fieldName) {
      if (!$node->hasField($fieldName) || $node->get($fieldName)->isEmpty()) {
        continue;
      }
      $item = $node->get($fieldName)->first();
      $raw = $item?->getValue()['value'] ?? $node->get($fieldName)->getString();
      $clean = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $raw)) ?? '');
      if ($clean !== '') {
        return $clean;
      }
    }
    return NULL;
  }

  /**
   * Extracts a list of human-readable strings from the first populated field.
   *
   * Resolves entity reference fields (such as taxonomy terms) to their labels.
   *
   * @return list<string>
   */
  protected function extractMultiValue(NodeInterface $node, string $candidatesCsv): array {
    foreach ($this->parseCandidates($candidatesCsv) as $fieldName) {
      if (!$node->hasField($fieldName) || $node->get($fieldName)->isEmpty()) {
        continue;
      }

      $field = $node->get($fieldName);
      $definition = $field->getFieldDefinition();
      $fieldType = $definition->getType();

      $values = [];
      if ($fieldType === 'entity_reference') {
        foreach ($field->referencedEntities() as $entity) {
          if ($entity instanceof EntityInterface && $entity->access('view')) {
            $label = trim((string) $entity->label());
            if ($label !== '') {
              $values[] = $label;
            }
          }
        }
      }
      else {
        foreach ($field as $item) {
          $itemValue = $item->getValue();
          $raw = $itemValue['uri'] ?? $itemValue['value'] ?? $item->getString();
          $clean = trim(strip_tags((string) $raw));
          if ($clean !== '') {
            $values[] = $clean;
          }
        }
      }

      if ($values !== []) {
        return array_values(array_unique($values));
      }
    }

    return [];
  }

  /**
   * Splits a comma-separated list of candidate Drupal field machine names.
   *
   * @return list<string>
   */
  private function parseCandidates(string $csv): array {
    return array_values(array_filter(array_map('trim', explode(',', $csv))));
  }

  /**
   * Formats 0..N creators cleanly for a citation.
   *
   * @param list<string> $creators
   */
  private function formatCreatorList(array $creators): string {
    $count = count($creators);
    if ($count === 0) {
      return '';
    }
    if ($count === 1) {
      return $creators[0];
    }
    if ($count === 2) {
      return $creators[0] . ' & ' . $creators[1];
    }
    if ($count === 3) {
      return $creators[0] . ', ' . $creators[1] . ' & ' . $creators[2];
    }
    return $creators[0] . ' et al.';
  }

  /**
   * Picks the most authoritative persistent identifier (DOI or Handle) if any.
   *
   * @param list<string> $identifiers
   */
  private function pickPersistentIdentifier(array $identifiers): ?string {
    foreach ($identifiers as $id) {
      $id = trim((string) $id);
      if (stripos($id, 'doi:') === 0 || stripos($id, 'https://doi.org/') === 0 || stripos($id, '10.') === 0) {
        return $id;
      }
    }
    foreach ($identifiers as $id) {
      $id = trim((string) $id);
      if (stripos($id, 'hdl:') === 0 || stripos($id, 'hdl.handle.net/') !== FALSE) {
        return $id;
      }
    }
    return NULL;
  }

}
