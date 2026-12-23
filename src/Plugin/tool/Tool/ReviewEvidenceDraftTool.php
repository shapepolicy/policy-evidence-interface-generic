<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Drupal\policy_evidence_interface\Service\DublinCoreNormalizer;
use Drupal\policy_evidence_interface\Service\EvidenceReviewService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Thin Tool API adapter for Step 3 editorial queue inspection & transitions.
 */
#[Tool(
  id: 'policy_evidence_interface:review_evidence_draft',
  label: new TranslatableMarkup('Review policy evidence draft'),
  description: new TranslatableMarkup('Step 3 editorial review tool: list pending drafts, inspect a draft with its 5-point QA & licence scorecard, or transition a draft (enforces Step 3 autonomy mode, Emergency Manual Override, and dc.rights guardrails).'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'review policy evidence',
  input_definitions: [
    'action' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Review action'),
      description: new TranslatableMarkup('One of: "list" (list review queue), "inspect" (scorecard + metadata + extracted text preview), or "transition" (change moderation state).'),
    ),
    'nid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('Required for "inspect" and "transition".'),
      required: FALSE,
    ),
    'state_filter' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Queue filter'),
      description: new TranslatableMarkup('For "list": pending (default), draft, needs_review, published, archived, or all.'),
      required: FALSE,
    ),
    'target_state' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Target moderation state'),
      description: new TranslatableMarkup('For "transition": draft, needs_review, published (blocked unless Step 3 is Automated & dc.rights verified), or archived.'),
      required: FALSE,
    ),
    'rights_override' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Verified dc.rights override'),
      description: new TranslatableMarkup('Optional explicit licence string to record during transition.'),
      required: FALSE,
    ),
    'review_note' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Editorial review note'),
      description: new TranslatableMarkup('Optional audit note saved on the revision and internal review log.'),
      required: FALSE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Queue limit'),
      description: new TranslatableMarkup('Maximum queue items returned for "list" (default 20, max 100).'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'result' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Review result'),
      description: new TranslatableMarkup('Review queue items, draft scorecard/metadata, or moderation transition outcome.'),
    ),
  ],
)]
final class ReviewEvidenceDraftTool extends ToolBase {

  protected EvidenceReviewService $reviewService;

  protected EntityTypeManagerInterface $entityTypeManager;

  protected DublinCoreNormalizer $dublinCoreNormalizer;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->reviewService = $container->get('policy_evidence_interface.review');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->dublinCoreNormalizer = $container->get('policy_evidence_interface.dublin_core_normalizer');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    $access = AccessResult::allowedIfHasPermission($account, 'review policy evidence');
    return $return_as_object ? $access : $access->isAllowed();
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $action = strtolower(trim((string) ($values['action'] ?? 'list')));

    if ($action === 'list') {
      $filter = trim((string) ($values['state_filter'] ?? 'pending')) ?: 'pending';
      $limit = max(1, min((int) ($values['limit'] ?? 20), 100));
      $items = $this->reviewService->listQueue($filter, $limit);
      return ExecutableResult::success(
        $this->t('Found @count record(s) in review queue (@filter).', ['@count' => count($items), '@filter' => $filter]),
        ['result' => ['action' => 'list', 'filter' => $filter, 'count' => count($items), 'items' => $items]],
      );
    }

    $nid = (int) ($values['nid'] ?? 0);
    if ($nid <= 0) {
      return ExecutableResult::failure($this->t('A valid numeric nid is required for action "@action".', ['@action' => $action]));
    }

    if ($action === 'inspect') {
      $storage = $this->entityTypeManager->getStorage('node');
      $latestVid = $storage->getLatestRevisionId($nid);
      /** @var \Drupal\node\NodeInterface|null $node */
      $node = $latestVid ? $storage->loadRevision($latestVid) : $storage->load($nid);
      if (!$node instanceof NodeInterface) {
        return ExecutableResult::failure($this->t('Node @nid not found.', ['@nid' => $nid]));
      }
      $dc = $this->dublinCoreNormalizer->normalize($node);
      $scorecard = $this->reviewService->evaluateScorecard($node);
      $extracted = $node->hasField('field_ingest_extracted_text') ? (string) $node->get('field_ingest_extracted_text')->value : '';
      $notes = $node->hasField('field_ingest_notes') ? (string) $node->get('field_ingest_notes')->value : '';
      return ExecutableResult::success(
        $this->t('Inspected draft @nid (@passed/@total checks passed).', [
          '@nid' => $nid,
          '@passed' => $scorecard['passed'],
          '@total' => $scorecard['total'],
        ]),
        ['result' => [
          'action' => 'inspect',
          'nid' => $nid,
          'moderation_state' => $this->reviewService->getModerationState($node),
          'published' => $node->isPublished(),
          'dublin_core' => $dc,
          'citation' => $this->dublinCoreNormalizer->formatCitation($dc, $node->toUrl('canonical', ['absolute' => TRUE])->toString()),
          'scorecard' => $scorecard,
          'extracted_text_preview' => mb_substr($extracted, 0, 2500),
          'ingest_notes' => $notes,
        ]],
      );
    }

    if ($action === 'transition') {
      $targetState = strtolower(trim((string) ($values['target_state'] ?? '')));
      if ($targetState === '') {
        return ExecutableResult::failure($this->t('target_state is required for action "transition".'));
      }
      $note = isset($values['review_note']) ? (string) $values['review_note'] : NULL;
      $rights = isset($values['rights_override']) ? (string) $values['rights_override'] : NULL;
      $res = $this->reviewService->transitionDraft($nid, $targetState, $this->currentUser, $note, $rights, TRUE);
      if (!$res['ok']) {
        return ExecutableResult::failure($this->t('@error', ['@error' => $res['error'] ?? 'Transition blocked.']));
      }
      unset($res['ok']);
      return ExecutableResult::success(
        $this->t('Node @nid transitioned to "@state".', ['@nid' => $nid, '@state' => $res['moderation_state']]),
        ['result' => $res],
      );
    }

    return ExecutableResult::failure($this->t('Unsupported action "@action". Use list, inspect, or transition.', ['@action' => $action]));
  }

}
