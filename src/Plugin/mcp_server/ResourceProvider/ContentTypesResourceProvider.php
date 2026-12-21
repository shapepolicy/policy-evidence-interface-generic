<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Plugin\mcp_server\ResourceProvider;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\ResourceProvider;
use Drupal\mcp_server\Plugin\ResourceProviderBase;
use Drupal\mcp_server\Resource\CacheableResourceContent;

/**
 * Exposes configured publication and record content types as an MCP resource.
 */
#[ResourceProvider(
  id: 'policy_evidence_content_types',
  label: new TranslatableMarkup('Publication & Record Types'),
  description: new TranslatableMarkup('List of all publication and catalogue record content types configured in this repository.'),
  module_dependencies: ['node'],
)]
final class ContentTypesResourceProvider extends ResourceProviderBase {

  private const URI = 'drupal://content-types';

  /**
   * {@inheritdoc}
   */
  protected function defaultConfiguration(): array {
    return ['enabled' => TRUE];
  }

  /**
   * {@inheritdoc}
   */
  public function getResources(): array {
    return [
      [
        'uri' => self::URI,
        'name' => 'Publication & Record Types',
        'description' => 'List of all publication and catalogue record types configured in this policy evidence repository.',
        'mimeType' => 'application/json',
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function checkAccess(string $uri, AccountInterface $account): AccessResultInterface {
    if ($uri !== self::URI) {
      return AccessResult::forbidden();
    }
    return AccessResult::allowedIfHasPermission($account, 'access content');
  }

  /**
   * {@inheritdoc}
   */
  public function getResourceContent(string $uri): ?CacheableResourceContent {
    if ($uri !== self::URI) {
      return NULL;
    }

    $nodeTypes = $this->entityTypeManager->getStorage('node_type')->loadMultiple();
    $types = [];
    foreach ($nodeTypes as $type) {
      $types[] = [
        'machine_name' => $type->id(),
        'label' => (string) $type->label(),
        'description' => (string) $type->getDescription(),
      ];
    }

    $metadata = (new CacheableMetadata())
      ->addCacheTags(['config:node_type_list'])
      ->addCacheContexts(['user.permissions']);

    return CacheableResourceContent::fromArray([
      'uri' => self::URI,
      'mimeType' => 'application/json',
      'text' => json_encode(['content_types' => $types], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ], $metadata);
  }

}
