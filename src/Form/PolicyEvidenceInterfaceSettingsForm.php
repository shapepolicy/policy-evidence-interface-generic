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
 * Configure Policy Evidence Interface settings, Dublin Core mapping, and limits.
 */
final class PolicyEvidenceInterfaceSettingsForm extends ConfigFormBase {

  /**
   * Default bridged tools displayed when no mcp_tool_config entities exist yet.
   */
  private const DEFAULT_TOOLS = [
    'read_node_pdf' => 'Read publication PDF page',
    'get_dublin_core_metadata' => 'Get Dublin Core metadata',
    'write_dublin_core_metadata' => 'Update Dublin Core metadata',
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

    // Rate limiting settings.
    $form['rate_limit'] = [
      '#type' => 'details',
      '#title' => $this->t('Rate Limiting'),
      '#open' => TRUE,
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

    // Dublin Core Metadata Field Mapping.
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
