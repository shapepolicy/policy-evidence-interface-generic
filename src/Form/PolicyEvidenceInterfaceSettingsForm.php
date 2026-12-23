<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\policy_evidence_interface\Service\DublinCoreNormalizer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configure Policy Evidence Interface settings, workflow controls, and limits.
 */
final class PolicyEvidenceInterfaceSettingsForm extends ConfigFormBase {

  /**
   * Default bridged tools displayed when no mcp_tool_config entities exist yet.
   */
  private const DEFAULT_TOOLS = [
    'read_node_pdf' => 'Read publication PDF page',
    'get_dublin_core_metadata' => 'Get Dublin Core metadata',
    'write_dublin_core_metadata' => 'Update Dublin Core metadata',
    'submit_evidence_source' => 'Submit policy evidence source (Step 1)',
    'review_evidence_draft' => 'Review policy evidence draft (Step 3)',
    'search_evidence' => 'Search policy evidence',
    'entity_list' => 'List entities (Tool Belt)',
    'entity_metadata' => 'Get entity metadata (Tool Belt)',
  ];

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'policy_evidence_interface_policy_evidence_interface_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['policy_evidence_interface.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('policy_evidence_interface.settings');

    // 1. Workflow Automation & Safety Control Panel.
    $form['workflow'] = [
      '#type' => 'details',
      '#title' => $this->t('Ingest Workflow Automation &amp; Safety Controls'),
      '#description' => $this->t('Control how Human, AI-Assisted (MCP), and Automated modes operate across Steps 1–3. Every step defaults to safe unpublished Draft/Review.'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];

    $form['workflow']['manual_override'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Emergency Manual Override (Kill-Switch — pause all MCP workflow writes &amp; transitions)'),
      '#description' => $this->t('When checked, MCP submit/metadata-write/review tools immediately refuse changes while human Drupal editors continue working normally.'),
      '#default_value' => (bool) ($config->get('workflow.manual_override') ?? FALSE),
    ];

    $modeOptions = [
      'manual' => $this->t('Manual (Drupal web UI / Drush only — MCP disabled for this step)'),
      'ai_assisted_mcp' => $this->t('AI Assisted via MCP (Claude / ChatGPT works with human approval)'),
      'automated' => $this->t('Automated (scheduled/autonomous within safety guardrails)'),
    ];

    $form['workflow']['step1_mode'] = [
      '#type' => 'select',
      '#title' => $this->t('Step 1 — Adding a source'),
      '#options' => $modeOptions,
      '#default_value' => (string) ($config->get('workflow.step1_mode') ?? 'ai_assisted_mcp'),
    ];

    $form['workflow']['step2_mode'] = [
      '#type' => 'select',
      '#title' => $this->t('Step 2 — Processing &amp; cataloguing into a draft'),
      '#options' => $modeOptions,
      '#default_value' => (string) ($config->get('workflow.step2_mode') ?? 'ai_assisted_mcp'),
    ];

    $form['workflow']['step3_mode'] = [
      '#type' => 'select',
      '#title' => $this->t('Step 3 — Reviewing &amp; publishing'),
      '#description' => $this->t('In AI Assisted mode, MCP can inspect drafts, score QA, and move to Needs Review; a human editor must click Publish.'),
      '#options' => $modeOptions,
      '#default_value' => (string) ($config->get('workflow.step3_mode') ?? 'ai_assisted_mcp'),
    ];

    $form['workflow']['guardrail_block_blank_rights_autopublish'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Guardrail: never allow automated/MCP publishing when dc.rights is blank or restricted'),
      '#default_value' => (bool) ($config->get('workflow.guardrail_block_blank_rights_autopublish') ?? TRUE),
    ];

    // 2. PDF Retention Policy & Ingest Defaults.
    $form['ingest'] = [
      '#type' => 'details',
      '#title' => $this->t('PDF Retention Policy &amp; Harvester Defaults'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];

    $form['ingest']['pdf_retention'] = [
      '#type' => 'radios',
      '#title' => $this->t('PDF retention policy for ingested/harvested sources'),
      '#options' => [
        'extract_and_delete' => $this->t('Extract metadata &amp; text, then delete PDF (Recommended default — avoids storing third-party PDFs)'),
        'store_hidden' => $this->t('Store PDF internally for human review only (hidden from public users &amp; MCP tools)'),
        'store_and_attach' => $this->t('Store &amp; attach PDF to record (still subject to dc.rights licence gate for MCP)'),
      ],
      '#default_value' => (string) ($config->get('ingest.pdf_retention') ?? 'extract_and_delete'),
    ];

    $form['ingest']['require_explicit_rights_for_pdf'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Require explicit dc.rights licence before allowing MCP PDF text extraction'),
      '#description' => $this->t('When enabled, records with blank dc.rights remain searchable and return Dublin Core metadata, but MCP PDF reading is blocked until a licence is verified.'),
      '#default_value' => (bool) ($config->get('content_policy.require_explicit_rights_for_pdf') ?? TRUE),
    ];

    $form['ingest']['default_collection'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Default collection label'),
      '#default_value' => (string) ($config->get('ingest.default_collection') ?? 'ANU Global Tech Policy Atlas'),
    ];
    $form['ingest']['oai_base_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Default OAI-PMH endpoint'),
      '#default_value' => (string) ($config->get('ingest.oai_base_url') ?? 'https://openresearch-repository.anu.edu.au/server/oai/request'),
    ];
    $form['ingest']['oai_set_spec'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Default OAI-PMH set spec'),
      '#default_value' => (string) ($config->get('ingest.oai_set_spec') ?? 'col_1885_275548'),
    ];
    $form['ingest']['dspace_api_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Default DSpace 7 REST API base URL'),
      '#default_value' => (string) ($config->get('ingest.dspace_api_url') ?? 'https://openresearch-repository.anu.edu.au/server/api'),
    ];
    $form['ingest']['dspace_collection_uuid'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Default DSpace 7 collection UUID'),
      '#default_value' => (string) ($config->get('ingest.dspace_collection_uuid') ?? '19efa5f3-4767-492b-8da4-d755e79be4a0'),
    ];

    // 3. Bridged MCP Tool On/Off Controls (syncs directly to mcp_tool_config entities).
    if ($this->entityTypeManager->hasDefinition('mcp_tool_config')) {
      $toolConfigs = $this->entityTypeManager->getStorage('mcp_tool_config')->loadMultiple();
      if ($toolConfigs !== []) {
        $form['mcp_tools_enabled'] = [
          '#type' => 'details',
          '#title' => $this->t('MCP Tool Enable / Disable Controls'),
          '#description' => $this->t('Toggle individual bridged MCP tools on or off. Write/ingest/review tools default to OFF until enabled here.'),
          '#open' => FALSE,
          '#tree' => TRUE,
        ];
        foreach ($toolConfigs as $id => $entity) {
          $form['mcp_tools_enabled'][(string) $id] = [
            '#type' => 'checkbox',
            '#title' => $this->t('@label (<code>@id</code>)', [
              '@label' => (string) ($entity->label() ?: $id),
              '@id' => (string) $id,
            ]),
            '#default_value' => (bool) $entity->status(),
          ];
        }
      }
    }

    // 4. General PDF paths & Disallowed Tags.
    $form['pdf_root_path'] = [
      '#type' => 'textfield',
      '#title' => $this->t('PDF Root Path'),
      '#default_value' => $config->get('pdf_root_path') ?? 'public://pdfs',
      '#required' => TRUE,
    ];

    $form['pdf_file'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Default PDF Filename'),
      '#default_value' => $config->get('pdf_file') ?? 'sample.pdf',
      '#required' => TRUE,
    ];

    $disallow_tag_ids = $config->get('access_control_tags.disallow_tag_ids') ?? [];
    $form['disallow_tag_ids'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Disallowed Taxonomy Tag IDs'),
      '#description' => $this->t('Comma-separated numeric taxonomy term IDs whose tagged records are blocked across all evidence tools.'),
      '#default_value' => is_array($disallow_tag_ids) ? implode(', ', $disallow_tag_ids) : '',
    ];

    // 5. Rate limiting settings.
    $form['rate_limit'] = [
      '#type' => 'details',
      '#title' => $this->t('Rate Limiting'),
      '#open' => FALSE,
      '#tree' => TRUE,
    ];

    $form['rate_limit']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable MCP tool access (rate limiter active)'),
      '#default_value' => (bool) ($config->get('rate_limit.enabled') ?? TRUE),
    ];

    $form['rate_limit']['global'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Global Rate Limit'),
    ];

    $form['rate_limit']['global']['limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Global request limit per window'),
      '#default_value' => (int) ($config->get('rate_limit.global.limit') ?? 60),
      '#min' => 0,
      '#required' => TRUE,
    ];

    $form['rate_limit']['global']['window_seconds'] = [
      '#type' => 'number',
      '#title' => $this->t('Window duration (seconds)'),
      '#default_value' => (int) ($config->get('rate_limit.global.window_seconds') ?? 60),
      '#min' => 1,
      '#required' => TRUE,
    ];

    $form['rate_limit']['tools'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Per-Tool Rate Limits'),
      '#description' => $this->t('Configure per-window limits for bridged MCP tools (0 disables the tool).'),
    ];

    $tools = $this->discoverBridgedTools();
    foreach ($tools as $id => $label) {
      $form['rate_limit']['tools'][$id]['limit'] = [
        '#type' => 'number',
        '#title' => $this->t('@label (@id) limit', ['@label' => $label, '@id' => $id]),
        '#default_value' => (int) ($config->get("rate_limit.tools.{$id}.limit") ?? 0),
        '#min' => 0,
        '#required' => TRUE,
      ];
    }

    // 6. Dublin Core Metadata Field Mapping.
    $form['dublin_core'] = [
      '#type' => 'details',
      '#title' => $this->t('Dublin Core Metadata Mapping'),
      '#description' => $this->t('Map your Drupal content fields to standard Dublin Core (DCMI) terms. Configure one exact field machine name per term (or a comma-separated fallback list).'),
      '#open' => FALSE,
      '#tree' => TRUE,
    ];

    $form['dublin_core']['repository_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Repository display name for citations'),
      '#description' => $this->t('Leave blank to use the Drupal site name.'),
      '#default_value' => (string) ($config->get('dublin_core.repository_name') ?? ''),
    ];

    $form['dublin_core']['field_map'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Field Mappings (dc.*)'),
    ];

    foreach (DublinCoreNormalizer::DEFAULT_FIELD_MAP as $dcKey => $defaultCandidates) {
      $saved = $config->get("dublin_core.field_map.{$dcKey}");
      $form['dublin_core']['field_map'][$dcKey] = [
        '#type' => 'textfield',
        '#title' => $this->t('dc.@key', ['@key' => $dcKey]),
        '#default_value' => is_string($saved) && $saved !== '' ? $saved : $defaultCandidates,
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $input = (string) $form_state->getValue('disallow_tag_ids');
    if (trim($input) !== '') {
      $values = array_filter(explode(',', str_replace(' ', '', $input)));
      foreach ($values as $value) {
        if (!is_numeric($value)) {
          $form_state->setErrorByName('disallow_tag_ids', $this->t('The field must contain numeric Tag IDs only.'));
          break;
        }
      }
    }

    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $input = (string) $form_state->getValue('disallow_tag_ids');
    $tagIds = [];
    if (trim($input) !== '') {
      $tagIds = array_values(array_unique(array_map(
        'intval',
        array_filter(explode(',', str_replace(' ', '', $input))),
      )));
    }

    $config = $this->configFactory()->getEditable('policy_evidence_interface.settings');
    $accessControlTags = $config->get('access_control_tags') ?: [];
    $accessControlTags['disallow_tag_ids'] = $tagIds;

    $editable = $this->config('policy_evidence_interface.settings')
      ->set('rate_limit', $form_state->getValue('rate_limit'))
      ->set('access_control_tags', $accessControlTags)
      ->set('pdf_root_path', $form_state->getValue('pdf_root_path'))
      ->set('pdf_file', $form_state->getValue('pdf_file'));

    $workflow = $form_state->getValue('workflow');
    if (is_array($workflow)) {
      $editable->set('workflow', [
        'manual_override' => (bool) ($workflow['manual_override'] ?? FALSE),
        'step1_mode' => (string) ($workflow['step1_mode'] ?? 'ai_assisted_mcp'),
        'step2_mode' => (string) ($workflow['step2_mode'] ?? 'ai_assisted_mcp'),
        'step3_mode' => (string) ($workflow['step3_mode'] ?? 'ai_assisted_mcp'),
        'guardrail_block_blank_rights_autopublish' => (bool) ($workflow['guardrail_block_blank_rights_autopublish'] ?? TRUE),
      ]);
    }

    $ingest = $form_state->getValue('ingest');
    if (is_array($ingest)) {
      $requireRights = (bool) ($ingest['require_explicit_rights_for_pdf'] ?? TRUE);
      $editable->set('content_policy.require_explicit_rights_for_pdf', $requireRights);
      $editable->set('ingest', [
        'pdf_retention' => (string) ($ingest['pdf_retention'] ?? 'extract_and_delete'),
        'default_collection' => trim((string) ($ingest['default_collection'] ?? '')),
        'oai_base_url' => trim((string) ($ingest['oai_base_url'] ?? '')),
        'oai_set_spec' => trim((string) ($ingest['oai_set_spec'] ?? '')),
        'dspace_api_url' => trim((string) ($ingest['dspace_api_url'] ?? '')),
        'dspace_collection_uuid' => trim((string) ($ingest['dspace_collection_uuid'] ?? '')),
      ]);
    }

    $dublinCore = $form_state->getValue('dublin_core');
    if (is_array($dublinCore)) {
      $existingDc = $config->get('dublin_core') ?: [];
      $repositoryName = trim((string) ($dublinCore['repository_name'] ?? $existingDc['repository_name'] ?? ''));
      $fieldMap = $existingDc['field_map'] ?? DublinCoreNormalizer::DEFAULT_FIELD_MAP;
      if (isset($dublinCore['field_map']) && is_array($dublinCore['field_map'])) {
        foreach (DublinCoreNormalizer::DEFAULT_FIELD_MAP as $dcKey => $defaultCandidates) {
          if (isset($dublinCore['field_map'][$dcKey])) {
            $fieldMap[$dcKey] = trim((string) $dublinCore['field_map'][$dcKey]);
          }
        }
      }
      $editable->set('dublin_core', [
        'repository_name' => $repositoryName,
        'field_map' => $fieldMap,
      ]);
    }

    $editable->save();

    // Update bridged mcp_tool_config entity statuses when presented.
    $mcpToolsEnabled = $form_state->getValue('mcp_tools_enabled');
    if (is_array($mcpToolsEnabled) && $this->entityTypeManager->hasDefinition('mcp_tool_config')) {
      $storage = $this->entityTypeManager->getStorage('mcp_tool_config');
      foreach ($mcpToolsEnabled as $toolId => $enabled) {
        $entity = $storage->load((string) $toolId);
        if ($entity !== NULL) {
          $boolEnabled = (bool) $enabled;
          if ((bool) $entity->status() !== $boolEnabled) {
            $entity->setStatus($boolEnabled);
            $entity->save();
          }
        }
      }
    }

    parent::submitForm($form, $form_state);
  }

  /**
   * Returns bridged MCP tool IDs mapped to human-readable labels.
   *
   * @return array<string, string>
   */
  private function discoverBridgedTools(): array {
    $tools = self::DEFAULT_TOOLS;
    if ($this->entityTypeManager->hasDefinition('mcp_tool_config')) {
      $configs = $this->entityTypeManager->getStorage('mcp_tool_config')->loadMultiple();
      foreach ($configs as $id => $entity) {
        $tools[(string) $id] = (string) ($entity->label() ?: $id);
      }
    }
    return $tools;
  }

}
