<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Drupal\policy_evidence_interface\Service\DublinCoreMetadataWriter;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\MapInputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Thin Tool API adapter for writing Dublin Core metadata fields on a record.
 */
#[Tool(
  id: 'policy_evidence_interface:write_dublin_core_metadata',
  label: new TranslatableMarkup('Update Dublin Core metadata'),
  description: new TranslatableMarkup('Update one or more mapped Dublin Core (dc.*) metadata fields on a catalogue record. Enforces Drupal update permissions and entity validation.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'write policy evidence metadata',
  input_definitions: [
    'nid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The numeric record ID (nid) to update.'),
      constraints: [
        'Range' => ['min' => 1],
      ],
    ),
    'metadata' => new MapInputDefinition(
      label: new TranslatableMarkup('Dublin Core metadata'),
      description: new TranslatableMarkup('Map of Dublin Core keys (for example dc.title, dc.creator, dc.subject, dc.publisher, dc.date, dc.rights) to string or string-list values.'),
    ),
    'revision_log' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Revision log message'),
      description: new TranslatableMarkup('Optional audit note saved on the new content revision.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'result' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Update result'),
      description: new TranslatableMarkup('Summary of updated/skipped terms plus the resulting Dublin Core metadata and citation.'),
    ),
  ],
)]
final class WriteDublinCoreMetadataTool extends ToolBase {

  protected EntityTypeManagerInterface $entityTypeManager;

  protected DublinCoreMetadataWriter $dublinCoreWriter;


  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->dublinCoreWriter = $container->get('policy_evidence_interface.dublin_core_writer');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    $baseAccess = AccessResult::allowedIfHasPermission($account, 'write policy evidence metadata');
    if (!$baseAccess->isAllowed()) {
      return $return_as_object ? $baseAccess : FALSE;
    }

    $nid = (int) ($values['nid'] ?? 0);
    if ($nid > 0) {
      $node = $this->entityTypeManager->getStorage('node')->load($nid);
      if ($node instanceof NodeInterface) {
        $entityAccess = $node->access('update', $account, TRUE);
        $combined = $baseAccess->andIf($entityAccess);
        return $return_as_object ? $combined : $combined->isAllowed();
      }
    }

    return $return_as_object ? $baseAccess : $baseAccess->isAllowed();
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $nid = (int) ($values['nid'] ?? 0);
    $metadata = is_array($values['metadata'] ?? NULL) ? $values['metadata'] : [];
    $revisionLog = isset($values['revision_log']) ? (string) $values['revision_log'] : NULL;

    $result = $this->dublinCoreWriter->updateMetadata($nid, $metadata, $this->currentUser, $revisionLog);
    if (!$result['ok']) {
      return ExecutableResult::failure($this->t('@error', ['@error' => $result['error'] ?? 'Failed to update metadata.']));
    }

    unset($result['ok']);
    return ExecutableResult::success(
      $this->t('Updated Dublin Core metadata on node @nid (@terms).', [
        '@nid' => $nid,
        '@terms' => implode(', ', $result['updated_terms'] ?? []),
      ]),
      ['result' => $result],
    );
  }

}
