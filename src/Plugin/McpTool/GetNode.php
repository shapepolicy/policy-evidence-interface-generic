<?php

namespace Drupal\policy_evidence_interface\Plugin\McpTool;

use Drupal\policy_evidence_interface\Plugin\McpToolBase;

/**
 * Fetches a single published publication or content record by its ID.
 *
 * @McpTool(
 *   id = "get_node",
 *   tool_name = "get_node",
 *   description = "Retrieve a single published publication or catalogue record by its numeric ID (nid), including standardized Dublin Core metadata (dc.title, dc.creator, dc.publisher, dc.date, dc.subject, dc.type, dc.rights, dc.identifier, etc.), a formatted citation, accessible attachments, summary/body, and canonical URL."
 * )
 */
class GetNode extends McpToolBase {

  /**
   * {@inheritdoc}
   */
  protected function inputSchema(): array {
    return [
      'type'       => 'object',
      'properties' => [
        'nid' => [
          'type'        => 'integer',
          'description' => 'The numeric record ID (nid) of the publication to retrieve.',
        ],
      ],
      'required' => ['nid'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments): mixed {
    $nid = (int) ($arguments['nid'] ?? 0);

    if (!$nid) {
      return ['error' => 'A valid nid is required.'];
    }

    /** @var \Drupal\node\NodeInterface|null $node */
    $node = \Drupal::entityTypeManager()->getStorage('node')->load($nid);

    if (!$node) {
      return ['error' => "Node {$nid} not found."];
    }

    /** @var \Drupal\policy_evidence_interface\Service\ContentAccessPolicy $policy */
    $policy = \Drupal::service('policy_evidence_interface.content_access_policy');
    if ($deniedReason = $policy->checkNodeAccess($node)) {
      return ['error' => $deniedReason];
    }

    // Build a field value map for all non-computed fields, applying hidden-field redaction.
    $fields = [];
    foreach ($node->getFieldDefinitions() as $field_name => $definition) {
      if (in_array($field_name, ['nid', 'vid', 'type', 'uuid', 'langcode', 'status', 'title', 'uid', 'created', 'changed', 'promote', 'sticky', 'default_langcode', 'revision_translation_affected'])) {
        continue;
      }
      if ($node->hasField($field_name) && !$node->get($field_name)->isEmpty()) {
        $fields[$field_name] = $node->get($field_name)->getString();
      }
    }
    $fields = $policy->filterExposedFields($fields);

    $canonicalUrl = $node->toUrl('canonical', ['absolute' => TRUE])->toString();

    /** @var \Drupal\policy_evidence_interface\Service\DublinCoreNormalizer $normalizer */
    $normalizer = \Drupal::service('policy_evidence_interface.dublin_core_normalizer');
    $dublinCore = $normalizer->normalize($node);
    $attachments = $normalizer->extractAttachments($node);
    $citation = $normalizer->formatCitation($dublinCore, $canonicalUrl);

    return [
      'nid'         => (int) $node->id(),
      'title'       => $node->label(),
      'type'        => $node->bundle(),
      'status'      => $node->isPublished(),
      'author'      => $node->getOwner()->getAccountName(),
      'url'         => $canonicalUrl,
      'created'     => date('c', $node->getCreatedTime()),
      'changed'     => date('c', $node->getChangedTime()),
      'body'        => $node->hasField('body') && !$node->get('body')->isEmpty()
                        ? strip_tags($node->get('body')->value)
                        : NULL,
      'dublin_core' => $dublinCore,
      'citation'    => $citation,
      'attachments' => $attachments,
      'fields'      => $fields,
    ];
  }

}
