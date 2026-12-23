<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;

/**
 * Enforces Drupal permissions, tag blocks, field redaction, and dc.rights rules.
 *
 * Shared across all record, PDF, and passage MCP tools so every returned item
 * obeys the same access and reuse policy.
 */
class ContentAccessPolicy {

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly DublinCoreNormalizer $dublinCoreNormalizer,
  ) {}

  /**
   * Checks whether a node may be returned to the caller via MCP.
   *
   * @return string|null
   *   NULL if access is allowed, or a user-facing refusal message if denied.
   */
  public function checkNodeAccess(NodeInterface $node, ?AccountInterface $account = NULL): ?string {
    $nid = $node->id();

    if (!$node->isPublished()) {
      return "Node {$nid} is not published.";
    }

    if (!$node->access('view', $account)) {
      return "Node {$nid} is not accessible.";
    }

    $config = $this->configFactory->get('policy_evidence_interface.settings');

    // 1. Optional bundle allow-list.
    $allowedBundles = $config->get('content_policy.allowed_bundles');
    if (is_array($allowedBundles) && $allowedBundles !== [] && !in_array($node->bundle(), $allowedBundles, TRUE)) {
      return "Node {$nid} is not available via the Policy Evidence Interface.";
    }

    // 2. Disallowed taxonomy term IDs (checked across taxonomy reference fields).
    $disallowTagIds = $config->get('access_control_tags.disallow_tag_ids');
    if (is_array($disallowTagIds) && !empty($disallowTagIds)) {
      foreach ($node->getFieldDefinitions() as $fieldName => $definition) {
        if (
          $definition->getType() !== 'entity_reference' ||
          $definition->getSetting('target_type') !== 'taxonomy_term' ||
          !$node->hasField($fieldName) ||
          $node->get($fieldName)->isEmpty()
        ) {
          continue;
        }
        foreach ($node->get($fieldName)->referencedEntities() as $term) {
          if (in_array($term->id(), $disallowTagIds)) {
            return "Node {$nid} is not allowed to be read due to containing tag: {$term->label()}.";
          }
        }
      }
    }

    // 3. Dublin Core rights / licence reuse restrictions.
    $restrictedPatterns = $config->get('content_policy.restricted_rights_patterns');
    if (is_array($restrictedPatterns) && $restrictedPatterns !== []) {
      $dc = $this->dublinCoreNormalizer->normalize($node);
      $rights = trim((string) ($dc['dc.rights'] ?? ''));
      if ($rights !== '' && $this->matchesAnyPattern($rights, $restrictedPatterns)) {
        return "Node {$nid} cannot be returned due to its licence/rights restriction ({$rights}).";
      }
    }

    return NULL;
  }

  /**
   * Checks whether an attached file/PDF may be read or extracted via MCP.
   *
   * @return string|null
   *   NULL if allowed, or a refusal message if denied.
   */
  public function checkFileAccess(FileInterface $file, NodeInterface $node, ?AccountInterface $account = NULL): ?string {
    $nid = $node->id();

    if (!$file->access('download', $account)) {
      return "PDF attachment on node {$nid} is not accessible.";
    }

    $config = $this->configFactory->get('policy_evidence_interface.settings');

    // Enforce PDF retention mode "store_hidden" (internal review only).
    if ($config->get('ingest.pdf_retention') === 'store_hidden') {
      return "PDF attachment on node {$nid} is stored for internal review only (metadata-only exposure).";
    }

    $dc = $this->dublinCoreNormalizer->normalize($node);
    $rights = trim((string) ($dc['dc.rights'] ?? ''));

    // Fail-safe: require explicit dc.rights before allowing PDF extraction.
    if ((bool) $config->get('content_policy.require_explicit_rights_for_pdf') && $rights === '') {
      return "PDF extraction for node {$nid} is disabled because no explicit dc.rights licence is recorded (metadata-only mode).";
    }

    $pdfRestrictedPatterns = $config->get('content_policy.pdf_restricted_rights_patterns');
    if (is_array($pdfRestrictedPatterns) && $pdfRestrictedPatterns !== [] && $rights !== '') {
      if ($this->matchesAnyPattern($rights, $pdfRestrictedPatterns)) {
        return "PDF extraction for node {$nid} is restricted by its licence/rights terms ({$rights}).";
      }
    }

    return NULL;
  }

  /**
   * Strips configured hidden/restricted fields from raw field maps.
   *
   * @param array<string, mixed> $fields
   *
   * @return array<string, mixed>
   */
  public function filterExposedFields(array $fields): array {
    $hidden = $this->configFactory
      ->get('policy_evidence_interface.settings')
      ->get('content_policy.hidden_fields');

    if (!is_array($hidden) || $hidden === []) {
      return $fields;
    }

    foreach ($hidden as $fieldName) {
      unset($fields[(string) $fieldName]);
    }

    return $fields;
  }

  /**
   * Checks case-insensitively whether a rights string matches any pattern.
   *
   * @param list<string> $patterns
   */
  private function matchesAnyPattern(string $value, array $patterns): bool {
    $lower = mb_strtolower($value);
    foreach ($patterns as $pattern) {
      $needle = mb_strtolower(trim((string) $pattern));
      if ($needle !== '' && str_contains($lower, $needle)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
