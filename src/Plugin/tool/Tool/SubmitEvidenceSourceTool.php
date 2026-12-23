<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\policy_evidence_interface\Service\EvidenceIngestService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\MapInputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Thin Tool API adapter for Step 1 AI-assisted source submission into Draft.
 */
#[Tool(
  id: 'policy_evidence_interface:submit_evidence_source',
  label: new TranslatableMarkup('Submit policy evidence source'),
  description: new TranslatableMarkup('Step 1 ingest tool: submit a URL, handle, PDF link, or metadata stub to create an unpublished publication draft. Enforces PDF retention policy (extract_and_delete by default), duplicate checks, and workflow autonomy controls.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'submit policy evidence',
  input_definitions: [
    'source_url' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Source URL or Handle'),
      description: new TranslatableMarkup('Canonical web page, repository handle, or PDF URL.'),
      required: FALSE,
    ),
    'title' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title hint'),
      description: new TranslatableMarkup('Optional title override (auto-detected if omitted).'),
      required: FALSE,
    ),
    'collection' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Collection name'),
      description: new TranslatableMarkup('Optional collection label recorded in dc.relation.'),
      required: FALSE,
    ),
    'rights' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Licence / dc.rights'),
      description: new TranslatableMarkup('Optional explicit licence string (leave blank if unknown).'),
      required: FALSE,
    ),
    'target_state' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Target moderation state'),
      description: new TranslatableMarkup('Initial unpublished state: "draft" (default) or "needs_review". Cannot publish directly.'),
      required: FALSE,
    ),
    'metadata' => new MapInputDefinition(
      label: new TranslatableMarkup('Initial Dublin Core metadata'),
      description: new TranslatableMarkup('Optional map of dc.* terms (e.g. dc.creator, dc.date, dc.publisher, dc.subject, dc.description).'),
      required: FALSE,
    ),
    'notes' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Internal ingest note'),
      description: new TranslatableMarkup('Optional internal note for editorial reviewers.'),
      required: FALSE,
    ),
    'fetch_remote' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Fetch remote source URL'),
      description: new TranslatableMarkup('Whether Drupal should fetch the remote URL/PDF to extract front-matter text (default true).'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'result' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Submission result'),
      description: new TranslatableMarkup('Created/matched draft node ID, moderation state, PDF retention applied, extracted text preview, and Dublin Core metadata.'),
    ),
  ],
)]
final class SubmitEvidenceSourceTool extends ToolBase {

  protected EvidenceIngestService $ingestService;

  protected ConfigFactoryInterface $configFactory;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->ingestService = $container->get('policy_evidence_interface.ingest');
    $instance->configFactory = $container->get('config.factory');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    $access = AccessResult::allowedIfHasPermission($account, 'submit policy evidence');
    return $return_as_object ? $access : $access->isAllowed();
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $settings = $this->configFactory->get('policy_evidence_interface.settings');
    if ((bool) $settings->get('workflow.manual_override')) {
      return ExecutableResult::failure($this->t('Emergency Manual Override is active; MCP source submission is paused.'));
    }
    if ((string) ($settings->get('workflow.step1_mode') ?? 'ai_assisted_mcp') === 'manual') {
      return ExecutableResult::failure($this->t('Step 1 is configured as Manual only; MCP source submission is disabled.'));
    }

    $metadata = is_array($values['metadata'] ?? NULL) ? $values['metadata'] : [];
    $rights = trim((string) ($values['rights'] ?? ''));
    if ($rights !== '') {
      $metadata['dc.rights'] = $rights;
    }

    $targetState = (string) ($values['target_state'] ?? 'draft');
    if (!in_array($targetState, ['draft', 'needs_review'], TRUE)) {
      return ExecutableResult::failure($this->t('Step 1 submissions may only target "draft" or "needs_review" (never published).'));
    }

    $envelope = [
      'source_url' => trim((string) ($values['source_url'] ?? '')),
      'title' => trim((string) ($values['title'] ?? '')),
      'collection' => trim((string) ($values['collection'] ?? '')),
      'moderation_state' => $targetState,
      'metadata' => $metadata,
      'notes' => trim((string) ($values['notes'] ?? '')),
      'fetch_remote' => array_key_exists('fetch_remote', $values) && $values['fetch_remote'] !== NULL ? (bool) $values['fetch_remote'] : TRUE,
      'provenance' => 'Submitted via MCP submit_evidence_source by ' . $this->currentUser->getAccountName(),
    ];

    if ($envelope['source_url'] === '' && $envelope['title'] === '' && empty($metadata['dc.title'])) {
      return ExecutableResult::failure($this->t('Provide at least source_url or title to submit an evidence draft.'));
    }

    $result = $this->ingestService->ingest($envelope, $this->currentUser);
    if (!$result['ok']) {
      return ExecutableResult::failure($this->t('@error', ['@error' => $result['error'] ?? 'Ingest failed.']));
    }

    unset($result['ok']);
    return ExecutableResult::success(
      $this->t('Evidence source processed into node @nid (@action, state: @state).', [
        '@nid' => $result['nid'],
        '@action' => $result['action'],
        '@state' => $result['moderation_state'] ?? 'draft',
      ]),
      ['result' => $result],
    );
  }

}
