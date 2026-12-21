<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\policy_evidence_interface\Plugin\McpToolPluginManager;
use Drupal\policy_evidence_interface\Service\DublinCoreNormalizer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configure Policy evidence interface settings for this site.
 */
final class PolicyEvidenceInterfaceSettingsForm extends ConfigFormBase {

  public function __construct(
    private readonly McpToolPluginManager $toolManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('plugin.manager.policy_evidence_interface.tool')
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

    $config_tags = $config->get('access_control_tags');
    $disallow_tag_ids = isset($config_tags['disallow_tag_ids']) ? $config_tags['disallow_tag_ids'] : [];

    $form['disallow_tag_ids'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Disallowed Taxonomy Tag IDs'),
      '#description' => $this->t('Enter Taxonomy IDs separated by commas (e.g., 1, 2, 3).'),
      '#default_value' => is_array($disallow_tag_ids) ? implode(', ', $disallow_tag_ids) : '',
    ];

    // Rate Limiting Details Fieldset.
    $form['rate_limit'] = [
      '#type' => 'details',
      '#title' => $this->t('MCP Rate Limiting Settings'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];

    $form['rate_limit']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable rate limiting'),
      '#default_value' => $config->get('rate_limit.enabled') ?? TRUE,
    ];

    $form['rate_limit']['global'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Global Limits'),
      '#states' => [
        'visible' => [
          ':input[name="rate_limit[enabled]"]' => ['checked' => TRUE],
        ],
      ],
    ];

    $globalLimit = $config->get('rate_limit.global.limit') ?? 5;

    $form['rate_limit']['global']['limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Global limit'),
      '#default_value' => $globalLimit,
      '#min' => 0,
      '#required' => TRUE,
    ];

    $form['rate_limit']['global']['window_seconds'] = [
      '#type' => 'number',
      '#title' => $this->t('Window duration (seconds)'),
      '#default_value' => $config->get('rate_limit.global.window_seconds') ?? 60,
      '#min' => 0,
      '#required' => TRUE,
    ];

    // Tool-specific settings populated from Plugin Manager definitions.
    $form['rate_limit']['tools'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Tool-Specific Limits'),
      '#description' => $this->t('Override rate limits for discovered plugin tools.'),
      '#states' => [
        'visible' => [
          ':input[name="rate_limit[enabled]"]' => ['checked' => TRUE],
        ],
      ],
    ];

    foreach ($this->toolManager->getDefinitions() as $id => $definition) {
      /** @var \Drupal\policy_evidence_interface\Plugin\McpToolInterface $plugin */
      $plugin = $this->toolManager->createInstance($id);
      $toolDef = $plugin->getToolDefinition();

      $label = $toolDef['label'] ?? $definition['label'] ?? $id;
      $defaultLimit = 0;

      $form['rate_limit']['tools'][$id]['limit'] = [
        '#type' => 'number',
        '#title' => $this->t('@label limit', ['@label' => $label]),
        '#default_value' => $config->get("rate_limit.tools.{$id}.limit") ?? $defaultLimit,
        '#min' => 0,
        '#required' => TRUE,
      ];
    }

    // Dublin Core Metadata Field Mapping.
    $form['dublin_core'] = [
      '#type' => 'details',
      '#title' => $this->t('Dublin Core Metadata Mapping'),
      '#description' => $this->t('Map your Drupal content fields to standard Dublin Core (DCMI) terms. Enter one or more comma-separated Drupal field machine names per term; the first populated field on each record is used.'),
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
    $input = $form_state->getValue('disallow_tag_ids');
    if (!empty($input)) {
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
    $input = $form_state->getValue('disallow_tag_ids');

    $tag_ids_array = [];
    if (!empty($input)) {
      $tag_ids_array = array_map('intval', array_filter(explode(',', str_replace(' ', '', $input))));
      $tag_ids_array = array_values(array_unique($tag_ids_array));
    }

    $config = $this->configFactory()->getEditable('policy_evidence_interface.settings');
    $access_control_tags = $config->get('access_control_tags') ?: [];
    $access_control_tags['disallow_tag_ids'] = $tag_ids_array;

    $editable = $this->config('policy_evidence_interface.settings')
      ->set('rate_limit', $form_state->getValue('rate_limit'))
      ->set('access_control_tags', $access_control_tags)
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

}
