<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Plugin\mcp_server\ResourceProvider;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\ResourceProvider;
use Drupal\mcp_server\Plugin\ResourceProviderBase;
use Drupal\mcp_server\Resource\CacheableResourceContent;
use Drupal\policy_evidence_interface\Service\EvidenceSearchService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Exposes the 20 most recently updated published records as an MCP resource.
 */
#[ResourceProvider(
  id: 'policy_evidence_recent_nodes',
  label: new TranslatableMarkup('Recent Publications'),
  description: new TranslatableMarkup('The 20 most recently updated published publications and records in this repository, obeying access and licence policies.'),
  module_dependencies: ['node'],
)]
final class RecentPublicationsResourceProvider extends ResourceProviderBase {

  private const URI = 'drupal://recent-nodes';

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    EntityTypeManagerInterface $entityTypeManager,
    AccountProxyInterface $currentUser,
    private readonly EvidenceSearchService $evidenceSearch,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entityTypeManager, $currentUser);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('current_user'),
      $container->get('policy_evidence_interface.evidence_search'),
    );
  }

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
        'name' => 'Recent Publications',
        'description' => 'The 20 most recently updated published publications and records in this repository, including Dublin Core summaries and citations.',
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

    $search = $this->evidenceSearch->search('', NULL, 20, $this->currentUser);
    $payload = [
      'nodes' => $search['results'],
      'count' => $search['total'],
    ];

    $metadata = (new CacheableMetadata())
      ->addCacheTags(['node_list', 'config:policy_evidence_interface.settings'])
      ->addCacheContexts(['user.permissions']);

    return CacheableResourceContent::fromArray([
      'uri' => self::URI,
      'mimeType' => 'application/json',
      'text' => json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ], $metadata);
  }

}
