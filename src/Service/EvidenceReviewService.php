<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Plain Drupal service for Step 3: reviewing, scoring, sorting, and publishing drafts.
 *
 * Evaluates a deterministic 5-point QA & licence scorecard plus exact per-row
 * missing-field indicators, supports queue filtering and column sorting,
 * allows inline editorial corrections, enforces autonomy modes and Emergency
 * Manual Override, and transitions Content Moderation states cleanly.
 * Contains no MCP or Tool API dependencies.
 */
class EvidenceReviewService {

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly DublinCoreNormalizer $dublinCoreNormalizer,
    protected readonly ContentAccessPolicy $contentAccessPolicy,
  ) {}

  /**
   * Lists publication drafts/items in the editorial review queue with optional filtering & sorting.
   *
   * @return list<array<string, mixed>>
   */
  public function listQueue(
    ?string $stateFilter = NULL,
    int $limit = 50,
    ?string $missingFieldFilter = NULL,
    string $sortBy = 'changed',
    string $sortDir = 'desc',
  ): array {
    $limit = max(1, min($limit, 500));
    $missingFieldFilter = $missingFieldFilter !== NULL ? strtolower(trim($missingFieldFilter)) : NULL;
    if ($missingFieldFilter === '' || $missingFieldFilter === 'all') {
      $missingFieldFilter = NULL;
    }

    $storage = $this->entityTypeManager->getStorage('node');

    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', PublicationSchemaInstaller::BUNDLE)
      ->sort('changed', 'DESC')
      ->range(0, max($limit, 300));

    if ($stateFilter === 'published') {
      $query->condition('status', 1);
    }
    elseif ($stateFilter === 'unpublished' || $stateFilter === 'pending') {
      $query->condition('status', 0);
    }

    $nids = $query->execute();
    if ($nids === []) {
      return [];
    }

    /** @var \Drupal\node\NodeInterface[] $nodes */
    $nodes = [];
    foreach ($nids as $nid) {
      $latestVid = $storage->getLatestRevisionId($nid);
      $loaded = $latestVid ? $storage->loadRevision($latestVid) : $storage->load($nid);
      if ($loaded instanceof NodeInterface) {
        $nodes[] = $loaded;
      }
    }

    $rows = [];
    foreach ($nodes as $node) {
      $state = $this->getModerationState($node);
      if (
        $stateFilter !== NULL &&
        !in_array($stateFilter, ['', 'all', 'pending', 'unpublished', 'published'], TRUE) &&
        $state !== $stateFilter
      ) {
        continue;
      }
      if ($stateFilter === 'pending' && !in_array($state, ['draft', 'needs_review'], TRUE)) {
        continue;
      }

      $scorecard = $this->evaluateScorecard($node);
      if ($missingFieldFilter !== NULL && !in_array($missingFieldFilter, $scorecard['missing_fields'], TRUE)) {
        continue;
      }

      $dc = $this->dublinCoreNormalizer->normalize($node);

      $rows[] = [
        'nid' => (int) $node->id(),
        'title' => (string) $node->label(),
        'moderation_state' => $state,
        'published' => $node->isPublished(),
        'changed_ts' => (int) $node->getChangedTime(),
        'changed' => date('Y-m-d H:i', (int) $node->getChangedTime()),
        'dc.publisher' => $dc['dc.publisher'],
        'dc.date' => $dc['dc.date'],
        'dc.language' => $dc['dc.language'],
        'dc.rights' => $dc['dc.rights'],
        'missing_fields' => $scorecard['missing_fields'],
        'scorecard' => $scorecard,
      ];
    }

    $dir = strtolower($sortDir) === 'asc' ? 1 : -1;
    usort($rows, static function (array $a, array $b) use ($sortBy, $dir): int {
      $cmp = match ($sortBy) {
        'qa_score' => ($a['scorecard']['passed'] <=> $b['scorecard']['passed'])
          ?: (count($b['missing_fields']) <=> count($a['missing_fields'])),
        'missing' => count($a['missing_fields']) <=> count($b['missing_fields']),
        'title' => strcasecmp((string) $a['title'], (string) $b['title']),
        'publisher' => strcasecmp((string) ($a['dc.publisher'] ?? ''), (string) ($b['dc.publisher'] ?? '')),
        'date' => strcmp((string) ($a['dc.date'] ?? ''), (string) ($b['dc.date'] ?? '')),
        'state' => strcmp((string) $a['moderation_state'], (string) $b['moderation_state']),
        default => $a['changed_ts'] <=> $b['changed_ts'],
      };
      return $cmp !== 0 ? ($cmp * $dir) : ($b['nid'] <=> $a['nid']);
    });

    return array_slice($rows, 0, $limit);
  }

  /**
   * Evaluates the deterministic 5-point editorial QA scorecard & exact missing fields.
   *
   * @return array{
   *   passed: int,
   *   total: int,
   *   ready_for_publish: bool,
   *   rights_verified: bool,
   *   missing_fields: list<string>,
   *   checks: array<string, array{pass: bool, status: string, detail: string}>
   * }
   */
  public function evaluateScorecard(NodeInterface $node): array {
    $dc = $this->dublinCoreNormalizer->normalize($node);

    // 1. Metadata completeness & exact missing-field inventory.
    $missing = [];
    $missingFields = [];
    if (trim((string) ($dc['dc.title'] ?? '')) === '' || str_starts_with((string) $dc['dc.title'], 'Untitled ')) {
      $missing[] = 'dc.title';
      $missingFields[] = 'title';
    }
    if (empty($dc['dc.creator']) && empty($dc['dc.publisher'])) {
      $missing[] = 'dc.creator/dc.publisher';
      $missingFields[] = 'publisher';
    }
    elseif (empty($dc['dc.publisher'])) {
      $missingFields[] = 'publisher';
    }
    if (empty($dc['dc.date'])) {
      $missing[] = 'dc.date';
      $missingFields[] = 'date';
    }
    if (trim((string) ($dc['dc.description'] ?? '')) === '') {
      $missingFields[] = 'summary';
    }
    if (empty($dc['dc.subject'])) {
      $missingFields[] = 'subjects';
    }
    $metaPass = $missing === [];

    // 2. Source link or extracted text present (warn if fetch failed with no text/file).
    $hasSource = !empty($dc['dc.source']) || !empty($dc['dc.identifier']);
    $hasExtracted = $node->hasField('field_ingest_extracted_text') && !$node->get('field_ingest_extracted_text')->isEmpty();
    $hasPdf = $node->hasField('field_pdf_file') && !$node->get('field_pdf_file')->isEmpty();
    $rawNotes = $node->hasField('field_ingest_notes') ? trim((string) $node->get('field_ingest_notes')->value) : '';
    $lowerNotes = strtolower($rawNotes);
    $fetchFailed = str_contains($lowerNotes, 'http 4')
      || str_contains($lowerNotes, 'http 5')
      || str_contains($lowerNotes, '404')
      || str_contains($lowerNotes, 'fetch failed')
      || str_contains($lowerNotes, 'could not fetch')
      || str_contains($lowerNotes, 'could not download')
      || str_contains($lowerNotes, 'could not reach')
      || str_contains($lowerNotes, 'firewall');
    $sourcePass = ($hasExtracted || $hasPdf) || ($hasSource && !$fetchFailed);
    if (!$sourcePass) {
      $missingFields[] = 'source';
    }
    $sourceDetail = $sourcePass
      ? 'Canonical source URL, extracted text, or file present.'
      : ($hasSource && $fetchFailed
        ? 'Source URL recorded, but remote fetch failed and no extracted text or file is available.'
        : 'Missing source URL and file.');

    // 3. Provenance recorded.
    $provPass = !empty($dc['dc.provenance']);

    // 4. Rights / licence check.
    $rights = trim((string) ($dc['dc.rights'] ?? ''));
    if ($rights === '') {
      $missingFields[] = 'rights';
    }
    $restrictedPatterns = $this->configFactory->get('policy_evidence_interface.settings')->get('content_policy.restricted_rights_patterns') ?? [];
    $rightsBlocked = FALSE;
    if ($rights !== '' && is_array($restrictedPatterns)) {
      foreach ($restrictedPatterns as $p) {
        $needle = mb_strtolower(trim((string) $p));
        if ($needle !== '' && str_contains(mb_strtolower($rights), $needle)) {
          $rightsBlocked = TRUE;
          break;
        }
      }
    }
    $rightsPass = $rights !== '' && !$rightsBlocked;
    $rightsStatus = $rightsBlocked ? 'blocked' : ($rights === '' ? 'missing' : 'pass');
    $rightsDetail = $rightsBlocked
      ? "Blocked by restricted rights pattern ({$rights})."
      : ($rights === ''
        ? 'No explicit dc.rights licence recorded (will default to metadata-only under strict policy).'
        : "Explicit licence recorded: {$rights}.");

    // 5. No unresolved ingest error notes.
    $notesPass = !str_contains($lowerNotes, 'failed')
      && !str_contains($lowerNotes, 'scanned')
      && (!$fetchFailed || $hasExtracted || $hasPdf);

    $checks = [
      'metadata_completeness' => [
        'pass' => $metaPass,
        'status' => $metaPass ? 'pass' : 'warn',
        'detail' => $metaPass ? 'Core Dublin Core fields present.' : 'Missing: ' . implode(', ', $missing),
      ],
      'source_backing' => [
        'pass' => $sourcePass,
        'status' => $sourcePass ? 'pass' : 'warn',
        'detail' => $sourceDetail,
      ],
      'provenance' => [
        'pass' => $provPass,
        'status' => $provPass ? 'pass' : 'warn',
        'detail' => $provPass ? 'Ingest provenance recorded.' : 'No dc.provenance entry.',
      ],
      'rights_gate' => [
        'pass' => $rightsPass,
        'status' => $rightsStatus,
        'detail' => $rightsDetail,
      ],
      'ingest_health' => [
        'pass' => $notesPass,
        'status' => $notesPass ? 'pass' : 'warn',
        'detail' => $notesPass ? 'No parse/scan errors logged.' : $rawNotes,
      ],
    ];

    $passed = count(array_filter($checks, static fn (array $c): bool => $c['pass']));

    return [
      'passed' => $passed,
      'total' => count($checks),
      'ready_for_publish' => $metaPass && $sourcePass && !$rightsBlocked,
      'rights_verified' => $rightsPass,
      'missing_fields' => array_values(array_unique($missingFields)),
      'checks' => $checks,
    ];
  }

  /**
   * Saves inline editorial field corrections onto a record without changing state.
   *
   * @param array<string, mixed> $fieldEdits
   *
   * @return array<string, mixed>
   */
  public function applyInlineEdits(
    int $nid,
    array $fieldEdits,
    AccountInterface $account,
    ?string $reviewNote = NULL,
  ): array {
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

    $updated = $this->writeEditableFields($node, $fieldEdits);
    if ($reviewNote !== NULL && trim($reviewNote) !== '' && $node->hasField('field_ingest_notes')) {
      $existingNotes = trim((string) $node->get('field_ingest_notes')->value);
      $line = sprintf('[%s %s] %s', date('Y-m-d'), $account->getAccountName() ?: 'uid:' . $account->id(), trim($reviewNote));
      $node->set('field_ingest_notes', $existingNotes !== '' ? $existingNotes . "\n" . $line : $line);
    }

    $node->setNewRevision(TRUE);
    $node->setRevisionLogMessage($reviewNote ?: ('Inline review edit: ' . implode(', ', $updated)));
    $node->setRevisionUserId((int) $account->id());
    $node->save();

    return [
      'ok' => TRUE,
      'nid' => (int) $node->id(),
      'updated_fields' => $updated,
      'scorecard' => $this->evaluateScorecard($node),
    ];
  }

  /**
   * Transitions a publication draft to draft, needs_review, published, or archived.
   *
   * @param array<string, mixed> $fieldEdits
   *
   * @return array<string, mixed>
   */
  public function transitionDraft(
    int $nid,
    string $targetState,
    AccountInterface $account,
    ?string $reviewNote = NULL,
    ?string $rightsOverride = NULL,
    bool $viaMcp = FALSE,
    array $fieldEdits = [],
  ): array {
    $allowedStates = ['draft', 'needs_review', 'published', 'archived'];
    if (!in_array($targetState, $allowedStates, TRUE)) {
      return ['ok' => FALSE, 'error' => "Invalid moderation state '{$targetState}'."];
    }

    $storage = $this->entityTypeManager->getStorage('node');
    $latestVid = $storage->getLatestRevisionId($nid);
    /** @var \Drupal\node\NodeInterface|null $node */
    $node = $latestVid ? $storage->loadRevision($latestVid) : $storage->load($nid);
    if (!$node instanceof NodeInterface) {
      return ['ok' => FALSE, 'error' => "Node {$nid} not found."];
    }

    if (!$node->access('update', $account)) {
      return ['ok' => FALSE, 'error' => "Account does not have permission to review/update node {$nid}."];
    }

    $settings = $this->configFactory->get('policy_evidence_interface.settings');
    $killSwitch = (bool) $settings->get('workflow.manual_override');
    $step3Mode = (string) ($settings->get('workflow.step3_mode') ?? 'ai_assisted_mcp');

    if ($viaMcp) {
      if ($killSwitch) {
        return ['ok' => FALSE, 'error' => 'Emergency Manual Override is active; MCP workflow transitions are paused.'];
      }
      if ($step3Mode === 'manual') {
        return ['ok' => FALSE, 'error' => 'Step 3 is configured as Manual only; MCP transitions are disabled.'];
      }
      if ($targetState === 'published' && $step3Mode !== 'automated') {
        return ['ok' => FALSE, 'error' => 'Step 3 is in AI Assisted mode: MCP can submit notes or move drafts to needs_review, while a human editor must approve Publish.'];
      }
    }

    if ($fieldEdits !== []) {
      $this->writeEditableFields($node, $fieldEdits);
    }

    if ($rightsOverride !== NULL && trim($rightsOverride) !== '') {
      $rightsField = $this->dublinCoreNormalizer->resolveFieldName($node, 'rights');
      if ($rightsField !== NULL) {
        $node->set($rightsField, trim($rightsOverride));
      }
    }

    $scorecard = $this->evaluateScorecard($node);
    if ($viaMcp && $targetState === 'published') {
      $blockBlankRights = (bool) ($settings->get('workflow.guardrail_block_blank_rights_autopublish') ?? TRUE);
      if ($blockBlankRights && !$scorecard['rights_verified']) {
        return ['ok' => FALSE, 'error' => 'Guardrail blocked auto-publish: explicit dc.rights licence is required before automated publishing.'];
      }
      if (!$scorecard['ready_for_publish']) {
        return ['ok' => FALSE, 'error' => 'Guardrail blocked auto-publish: draft failed completeness or rights checks.'];
      }
    }

    if ($node->hasField('moderation_state')) {
      $node->set('moderation_state', $targetState);
    }
    if ($targetState === 'published') {
      $node->setPublished();
    }
    else {
      $node->setUnpublished();
    }

    if ($reviewNote !== NULL && trim($reviewNote) !== '' && $node->hasField('field_ingest_notes')) {
      $existingNotes = trim((string) $node->get('field_ingest_notes')->value);
      $line = sprintf('[%s %s] %s', date('Y-m-d'), $account->getAccountName() ?: 'uid:' . $account->id(), trim($reviewNote));
      $node->set('field_ingest_notes', $existingNotes !== '' ? $existingNotes . "\n" . $line : $line);
    }

    $node->setNewRevision(TRUE);
    $node->setRevisionLogMessage($reviewNote ?: "Transitioned to {$targetState}.");
    $node->setRevisionUserId((int) $account->id());
    $node->save();

    return [
      'ok' => TRUE,
      'nid' => (int) $node->id(),
      'title' => (string) $node->label(),
      'moderation_state' => $targetState,
      'published' => $node->isPublished(),
      'scorecard' => $scorecard,
    ];
  }

  /**
   * Resolves current moderation state (falls back to published/draft).
   */
  public function getModerationState(NodeInterface $node): string {
    if ($node->hasField('moderation_state') && !$node->get('moderation_state')->isEmpty()) {
      return (string) $node->get('moderation_state')->value;
    }
    return $node->isPublished() ? 'published' : 'draft';
  }

  /**
   * Applies inline-editable Dublin Core fields directly to a node revision.
   *
   * @param array<string, mixed> $fieldEdits
   *
   * @return list<string>
   */
  protected function writeEditableFields(NodeInterface $node, array $fieldEdits): array {
    $updated = [];
    if (array_key_exists('dc.title', $fieldEdits)) {
      $title = trim((string) $fieldEdits['dc.title']);
      if ($title !== '' && $title !== (string) $node->label()) {
        $node->setTitle(mb_substr($title, 0, 255, 'UTF-8'));
        $updated[] = 'dc.title';
      }
    }

    foreach (['publisher', 'date', 'language', 'description', 'rights'] as $term) {
      $key = 'dc.' . $term;
      if (!array_key_exists($key, $fieldEdits)) {
        continue;
      }
      $val = trim((string) $fieldEdits[$key]);
      $fieldName = $this->dublinCoreNormalizer->resolveFieldName($node, $term);
      if ($fieldName === NULL) {
        continue;
      }
      $def = $node->getFieldDefinition($fieldName);
      if ($def === NULL) {
        continue;
      }
      if ($val === '') {
        // Allow explicit clearing for optional fields like summary or rights.
        if (in_array($term, ['description', 'rights'], TRUE)) {
          $node->set($fieldName, NULL);
          $updated[] = $key;
        }
        continue;
      }
      $type = $def->getType();
      if (in_array($type, ['text', 'text_long', 'text_with_summary'], TRUE)) {
        $node->set($fieldName, ['value' => $val]);
      }
      else {
        $node->set($fieldName, $type === 'string' ? mb_substr($val, 0, 255, 'UTF-8') : $val);
      }
      $updated[] = $key;
    }

    return $updated;
  }

}
