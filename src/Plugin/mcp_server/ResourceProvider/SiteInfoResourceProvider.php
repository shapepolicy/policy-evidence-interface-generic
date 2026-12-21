<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Plugin\mcp_server\ResourceProvider;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_server\Attribute\ResourceProvider;
use Drupal\mcp_server\Plugin\ResourceProviderBase;
use Drupal\mcp_server\Resource\CacheableResourceContent;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Exposes repository overview metadata as a concrete MCP resource.
 */
#[ResourceProvider(
  id: 'policy_evidence_site_info',
  label: new TranslatableMarkup('Repository Information'),
  description: new TranslatableMarkup('Overview metadata for this policy evidence repository: site name, slogan, base URL, and Drupal version.'),
)]
final class SiteInfoResourceProvider extends ResourceProviderBase {

  private const URI = 'drupal://site-info';

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    EntityTypeManagerInterface $entityTypeManager,
    AccountProxyInterface $currentUser,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly RequestStack $requestStack,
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
      $container->get('config.factory'),
      $container->get('request_stack'),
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
        'name' => 'Repository Information',
        'description' => 'Overview metadata for this policy evidence repository: site name, slogan, base URL, and platform version.',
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

    $siteConfig = $this->configFactory->get('system.site');
    $request = $this->requestStack->getCurrentRequest();
    $baseUrl = $request ? $request->getSchemeAndHttpHost() : '';

    $data = [
      'site_name' => (string) ($siteConfig->get('name') ?? ''),
      'slogan' => (string) ($siteConfig->get('slogan') ?? ''),
      'base_url' => $baseUrl,
      'drupal_version' => \Drupal::VERSION,
      'default_langcode' => (string) ($siteConfig->get('default_langcode') ?? 'en'),
      'front_page' => (string) ($siteConfig->get('page.front') ?? '/node'),
    ];

    $metadata = (new CacheableMetadata())
      ->addCacheableDependency($siteConfig)
      ->addCacheContexts(['url.site']);

    return CacheableResourceContent::fromArray([
      'uri' => self::URI,
      'mimeType' => 'application/json',
      'text' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ], $metadata);
  }

}
