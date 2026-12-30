<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Plain Drupal service for Step 3: reviewing, scoring, and publishing drafts.
 *
 * Evaluates a deterministic 5-point QA & licence scorecard, enforces autonomy
 * modes (manual / ai_assisted_mcp / automated), Emergency Manual Override, and
 * hard dc.rights guardrails, and transitions Content Moderation states cleanly.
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
   * Lists publication drafts/items in the editorial review queue.
   *
   * @return list<array<string, mixed>>
   */
  public function listQueue(?string $stateFilter = NULL, int $limit = 50): array {
    $limit = max(1, min($limit, 200));
    $storage = $this->entityTypeManager->getStorage('node');

    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', PublicationSchemaInstaller::BUNDLE)
      ->sort('changed', 'DESC')
      ->range(0, $limit);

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
      $dc = $this->dublinCoreNormalizer->normalize($node);

      $rows[] = [
        'nid' => (int) $node->id(),
        'title' => (string) $node->label(),
        'moderation_state' => $state,
        'published' => $node->isPublished(),
        'changed' => date('Y-m-d H:i', (int) $node->getChangedTime()),
        'dc.publisher' => $dc['dc.publisher'],
        'dc.date' => $dc['dc.date'],
        'dc.language' => $dc['dc.language'],
        'dc.rights' => $dc['dc.rights'],
        'scorecard' => $scorecard,
      ];
    }

    return $rows;
  }

  /**
   * Evaluates the deterministic 5-point editorial QA & licence scorecard.
   *
   * @return array{passed: int, total: int, ready_for_publish: bool, rights_verified: bool, checks: array<string, array{pass: bool, status: string, detail: string}>}
   */
  public function evaluateScorecard(NodeInterface $node): array {
    $dc = $this->dublinCoreNormalizer->normalize($node);

    // 1. Metadata completeness.
    $missing = [];
    if (trim((string) ($dc['dc.title'] ?? '')) === '' || str_starts_with((string) $dc['dc.title'], 'Untitled ')) {
      $missing[] = 'dc.title';
    }
    if (empty($dc['dc.creator']) && empty($dc['dc.publisher'])) {
      $missing[] = 'dc.creator/dc.publisher';
    }
    if (empty($dc['dc.date'])) {
      $missing[] = 'dc.date';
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
    $sourceDetail = $sourcePass
      ? 'Canonical source URL, extracted text, or file present.'
      : ($hasSource && $fetchFailed
        ? 'Source URL recorded, but remote fetch failed and no extracted text or file is available.'
        : 'Missing source URL and file.');

    // 3. Provenance recorded.
    $provPass = !empty($dc['dc.provenance']);

    // 4. Rights / licence check.
    $rights = trim((string) ($dc['dc.rights'] ?? ''));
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
    $notes = $rawNotes;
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
        'detail' => $notesPass ? 'No parse/scan errors logged.' : $notes,
      ],
    ];

    $passed = count(array_filter($checks, static fn (array $c): bool => $c['pass']));

    return [
      'passed' => $passed,
      'total' => count($checks),
      'ready_for_publish' => $metaPass && $sourcePass && !$rightsBlocked,
      'rights_verified' => $rightsPass,
      'checks' => $checks,
    ];
  }

  /**
   * Transitions a publication draft to draft, needs_review, published, or archived.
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

}
