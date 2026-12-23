<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Plain Drupal service for updating Dublin Core metadata fields on a node.
 *
 * Uses DublinCoreNormalizer's configured field mapping, enforces Drupal entity
 * update access, validates field constraints before saving, and returns the
 * updated Dublin Core payload. Contains no MCP or Tool API dependencies.
 */
class DublinCoreMetadataWriter {

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly DublinCoreNormalizer $dublinCoreNormalizer,
  ) {}

  /**
   * Updates one or more Dublin Core metadata terms on a node.
   *
   * Supported keys include `dc.title` plus any term in
   * DublinCoreNormalizer::DEFAULT_FIELD_MAP (either `dc.<term>` or `<term>`).
   *
   * @param int $nid
   *   The node ID to update.
   * @param array<string, mixed> $metadata
   *   Map of Dublin Core term => value (string or list of strings).
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting Drupal account (checked via $node->access('update', $account)).
   * @param string|null $revisionLog
   *   Optional revision log message recorded when the bundle uses revisions.
   *
   * @return array{
   *   ok: bool,
   *   error?: string,
   *   nid?: int,
   *   updated_terms?: list<string>,
   *   skipped_terms?: array<string, string>,
   *   dublin_core?: array<string, mixed>,
   *   citation?: string
   * }
   */
  public function updateMetadata(
    int $nid,
    array $metadata,
    AccountInterface $account,
    ?string $revisionLog = NULL,
  ): array {
    if ($nid <= 0) {
      return ['ok' => FALSE, 'error' => 'A valid nid is required.'];
    }
    if ($metadata === []) {
      return ['ok' => FALSE, 'error' => 'At least one Dublin Core metadata term must be provided.'];
    }

    $storage = $this->entityTypeManager->getStorage('node');
    $latestVid = $storage->getLatestRevisionId($nid);
    /** @var \Drupal\node\NodeInterface|null $node */
    $node = $latestVid ? $storage->loadRevision($latestVid) : $storage->load($nid);
    if (!$node instanceof NodeInterface) {
      return ['ok' => FALSE, 'error' => "Node {$nid} not found."];
    }

    if (!$node->access('update', $account)) {
      return ['ok' => FALSE, 'error' => "Account does not have permission to update node {$nid}."];
    }

    $updatedTerms = [];
    $skippedTerms = [];

    foreach ($metadata as $rawKey => $value) {
      $key = strtolower(trim((string) $rawKey));
      $term = str_starts_with($key, 'dc.') ? substr($key, 3) : $key;
      $dcKey = 'dc.' . $term;

      if ($term === 'title') {
        $title = is_array($value) ? trim((string) reset($value)) : trim((string) $value);
        if ($title === '') {
          $skippedTerms[$dcKey] = 'Title cannot be empty.';
          continue;
        }
        $node->setTitle($title);
        $updatedTerms[] = 'dc.title';
        continue;
      }

      if (!array_key_exists($term, DublinCoreNormalizer::DEFAULT_FIELD_MAP)) {
        $skippedTerms[$dcKey] = 'Unknown Dublin Core term.';
        continue;
      }

      $fieldName = $this->dublinCoreNormalizer->resolveFieldName($node, $term);
      if ($fieldName === NULL) {
        $skippedTerms[$dcKey] = 'No mapped Drupal field exists on this content type.';
        continue;
      }

      if (!$node->get($fieldName)->access('edit', $account)) {
        $skippedTerms[$dcKey] = "Account does not have edit access to field {$fieldName}.";
        continue;
      }

      $applyResult = $this->applyFieldValue($node, $fieldName, $value);
      if ($applyResult !== NULL) {
        $skippedTerms[$dcKey] = $applyResult;
        continue;
      }

      $updatedTerms[] = $dcKey;
    }

    if ($updatedTerms === []) {
      return [
        'ok' => FALSE,
        'error' => 'No metadata fields were updated.',
        'skipped_terms' => $skippedTerms,
      ];
    }

    $violations = $node->validate();
    if ($violations->count() > 0) {
      $messages = [];
      foreach ($violations as $violation) {
        $messages[] = sprintf('%s: %s', $violation->getPropertyPath(), (string) $violation->getMessage());
      }
      return [
        'ok' => FALSE,
        'error' => 'Validation failed: ' . implode('; ', $messages),
      ];
    }

    if ($revisionLog !== NULL && trim($revisionLog) !== '') {
      $node->setNewRevision(TRUE);
      $node->setRevisionLogMessage(trim($revisionLog));
      $node->setRevisionUserId((int) $account->id());
    }

    $node->save();

    $canonicalUrl = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
    $dc = $this->dublinCoreNormalizer->normalize($node);

    return [
      'ok' => TRUE,
      'nid' => (int) $node->id(),
      'updated_terms' => $updatedTerms,
      'skipped_terms' => $skippedTerms,
      'dublin_core' => $dc,
      'citation' => $this->dublinCoreNormalizer->formatCitation($dc, $canonicalUrl),
    ];
  }

  /**
   * Assigns a scalar or list value to a Drupal node field by field type.
   *
   * @return string|null
   *   NULL on success, or a reason string if the field type cannot be set.
   */
  protected function applyFieldValue(NodeInterface $node, string $fieldName, mixed $value): ?string {
    $definition = $node->getFieldDefinition($fieldName);
    if ($definition === NULL) {
      return "Field {$fieldName} is not defined.";
    }

    $fieldType = $definition->getType();
    $values = is_array($value) ? array_values($value) : [$value];
    $strings = array_values(array_filter(
      array_map(static fn (mixed $v): string => trim((string) $v), $values),
      static fn (string $v): bool => $v !== '',
    ));

    if ($fieldType === 'entity_reference') {
      $targetType = (string) $definition->getSetting('target_type');
      if ($targetType !== 'taxonomy_term') {
        return "Unsupported entity_reference target type '{$targetType}' on field {$fieldName}.";
      }

      $handlerSettings = $definition->getSetting('handler_settings') ?? [];
      $targetBundles = array_values($handlerSettings['target_bundles'] ?? []);
      $termStorage = $this->entityTypeManager->getStorage('taxonomy_term');
      $termIds = [];

      foreach ($strings as $label) {
        $props = ['name' => $label];
        if (count($targetBundles) === 1) {
          $props['vid'] = $targetBundles[0];
        }
        $existing = $termStorage->loadByProperties($props);
        if ($existing !== []) {
          $term = reset($existing);
          $termIds[] = ['target_id' => $term->id()];
        }
        elseif ($targetBundles !== []) {
          $term = $termStorage->create([
            'vid' => $targetBundles[0],
            'name' => $label,
          ]);
          $term->save();
          $termIds[] = ['target_id' => $term->id()];
        }
        else {
          return "Could not resolve taxonomy term '{$label}' on field {$fieldName}.";
        }
      }

      $node->set($fieldName, $termIds);
      return NULL;
    }

    if ($fieldType === 'link') {
      $items = array_map(static fn (string $uri): array => ['uri' => $uri], $strings);
      $node->set($fieldName, $items);
      return NULL;
    }

    if (in_array($fieldType, ['text', 'text_long', 'text_with_summary'], TRUE)) {
      $items = array_map(static fn (string $text): array => ['value' => $text], $strings);
      $node->set($fieldName, $items);
      return NULL;
    }

    // String, string_long, list_string, datetime, email, integer, etc.
    $cardinality = $definition->getFieldStorageDefinition()->getCardinality();
    if ($cardinality === 1) {
      $node->set($fieldName, $strings[0] ?? NULL);
    }
    else {
      $node->set($fieldName, $strings);
    }

    return NULL;
  }

}
