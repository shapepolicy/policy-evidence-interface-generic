<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Plugin\tool\Tool;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Drupal\policy_evidence_interface\Service\ContentAccessPolicy;
use Drupal\policy_evidence_interface\Service\DublinCoreNormalizer;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Thin Tool API adapter returning normalized Dublin Core metadata & citations.
 */
#[Tool(
  id: 'policy_evidence_interface:get_dublin_core_metadata',
  label: new TranslatableMarkup('Get Dublin Core metadata'),
  description: new TranslatableMarkup('Retrieve standardized Dublin Core (DCMI) metadata, accessible file attachments, and a formatted citation for a published catalogue record by numeric node ID (nid).'),
  operation: ToolOperation::Read,
  permission: 'access content',
  input_definitions: [
    'nid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The numeric record ID (nid) of the published catalogue record.'),
      constraints: [
        'Range' => ['min' => 1],
      ],
    ),
  ],
  output_definitions: [
    'record' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Dublin Core record'),
      description: new TranslatableMarkup('Normalized Dublin Core metadata, accessible attachments, and citation.'),
    ),
  ],
)]
final class GetDublinCoreMetadataTool extends ToolBase {

  protected EntityTypeManagerInterface $entityTypeManager;

  protected ContentAccessPolicy $contentAccessPolicy;

  protected DublinCoreNormalizer $dublinCoreNormalizer;


  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->contentAccessPolicy = $container->get('policy_evidence_interface.content_access_policy');
    $instance->dublinCoreNormalizer = $container->get('policy_evidence_interface.dublin_core_normalizer');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $nid = (int) ($values['nid'] ?? 0);
    if ($nid <= 0) {
      return ExecutableResult::failure($this->t('A valid nid is required.'));
    }

    /** @var \Drupal\node\NodeInterface|null $node */
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface) {
      return ExecutableResult::failure($this->t('Node @nid not found.', ['@nid' => $nid]));
    }

    if ($deniedReason = $this->contentAccessPolicy->checkNodeAccess($node, $this->currentUser)) {
      return ExecutableResult::failure($this->t('@reason', ['@reason' => $deniedReason]));
    }

    $canonicalUrl = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
    $dc = $this->dublinCoreNormalizer->normalize($node);
    $attachments = $this->dublinCoreNormalizer->extractAttachments($node, $this->currentUser);
    $citation = $this->dublinCoreNormalizer->formatCitation($dc, $canonicalUrl);

    $record = [
      'nid' => (int) $node->id(),
      'title' => (string) $node->label(),
      'type' => $node->bundle(),
      'url' => $canonicalUrl,
      'created' => date('c', (int) $node->getCreatedTime()),
      'changed' => date('c', (int) $node->getChangedTime()),
      'dublin_core' => $dc,
      'attachments' => $attachments,
      'citation' => $citation,
    ];

    return ExecutableResult::success(
      $this->t('Retrieved Dublin Core metadata for node @nid.', ['@nid' => $nid]),
      ['record' => $record],
    );
  }

}
