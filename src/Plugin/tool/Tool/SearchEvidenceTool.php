<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\policy_evidence_interface\Service\EvidenceSearchService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Thin Tool API adapter exposing EvidenceSearchService through Tool Bridge.
 */
#[Tool(
  id: 'policy_evidence_interface:search_evidence',
  label: new TranslatableMarkup('Search policy evidence'),
  description: new TranslatableMarkup('Search published policy evidence records across titles, descriptions, subjects, publishers, creators, and jurisdictions, with optional content type filtering. Returns Dublin Core metadata summaries and formatted citations while enforcing licence and access policies.'),
  operation: ToolOperation::Read,
  permission: 'access content',
  input_definitions: [
    'query' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Search query'),
      description: new TranslatableMarkup('Optional keyword(s) matched across record titles, descriptions, subjects, publishers, creators, and jurisdictions. Leave empty to list recent matching records.'),
      required: FALSE,
      default_value: '',
    ),
    'type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Content type'),
      description: new TranslatableMarkup('Optional Drupal content type machine name (for example publication or article).'),
      required: FALSE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Result limit'),
      description: new TranslatableMarkup('Maximum number of records to return (1 to 50). Defaults to 10.'),
      required: FALSE,
      default_value: 10,
      constraints: [
        'Range' => ['min' => 1, 'max' => 50],
      ],
    ),
  ],
  output_definitions: [
    'total' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Total results'),
      description: new TranslatableMarkup('Number of matching records returned.'),
    ),
    'results' => new ListOutputDefinition(
      label: new TranslatableMarkup('Matching records'),
      description: new TranslatableMarkup('List of matching records with Dublin Core summaries and citations.'),
      required: FALSE,
      item_definition: new OutputDefinition(
        data_type: 'map',
        label: '',
        description: '',
      ),
    ),
  ],
)]
final class SearchEvidenceTool extends ToolBase {

  protected EvidenceSearchService $evidenceSearch;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->evidenceSearch = $container->get('policy_evidence_interface.evidence_search');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $query = (string) ($values['query'] ?? '');
    $type = isset($values['type']) && is_string($values['type']) ? $values['type'] : NULL;
    $limit = (int) ($values['limit'] ?? 10);

    $search = $this->evidenceSearch->search($query, $type, $limit, $this->currentUser);

    return ExecutableResult::success(
      $this->t('Found @count matching evidence record(s).', ['@count' => $search['total']]),
      [
        'total' => $search['total'],
        'results' => $search['results'],
      ],
    );
  }

}
