<?php

namespace Drupal\policy_evidence_interface\Plugin\McpTool;

use Drupal\policy_evidence_interface\Plugin\McpToolBase;

/**
 * Lists all publication and content types defined in the repository.
 *
 * @McpTool(
 *   id = "list_content_types",
 *   tool_name = "list_content_types",
 *   description = "List all publication and record types available in this policy evidence repository, including their machine name, label, and description. Use this to discover valid content_type filters for search_nodes."
 * )
 */
class ListContentTypes extends McpToolBase {

  /**
   * {@inheritdoc}
   */
  protected function inputSchema(): array {
    return [
      'type'       => 'object',
      'properties' => new \stdClass(),
      'required'   => [],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments): mixed {
    $node_types = \Drupal::entityTypeManager()
      ->getStorage('node_type')
      ->loadMultiple();

    $types = [];
    foreach ($node_types as $type) {
      $types[] = [
        'machine_name' => $type->id(),
        'label'        => $type->label(),
        'description'  => $type->getDescription(),
      ];
    }

    return ['content_types' => $types];
  }

}
