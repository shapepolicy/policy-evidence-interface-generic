<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Mcp;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\policy_evidence_interface\Plugin\McpResourcePluginManager;
use Drupal\policy_evidence_interface\Plugin\McpToolPluginManager;
use Drupal\policy_evidence_interface\Service\McpAccessManager;
use Drupal\policy_evidence_interface\Service\McpActivityLogger;
use Drupal\policy_evidence_interface\Service\McpRateLimiter;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\Tool;
use Mcp\Server\Server;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Builds an official PHP MCP SDK Server wired to Drupal's PEI plugins.
 */
class McpServerFactory {

  public const SERVER_NAME = 'Policy Evidence Interface';
  public const SERVER_VERSION = '2.0.0';

  public const SERVER_INSTRUCTIONS = 'This Policy Evidence Interface (PEI) MCP server provides read-only access to a Drupal policy and research publication repository. Use search_nodes to locate publications by title, get_node to inspect a publication record and its Dublin Core metadata, read_node_pdf to extract page text from attached PDF reports, list_content_types to discover available record types, and get_site_info or resources to inspect repository metadata.';

  public function __construct(
    protected readonly McpToolPluginManager $toolManager,
    protected readonly McpResourcePluginManager $resourceManager,
    protected readonly McpRateLimiter $rateLimiter,
    protected readonly LoggerInterface $logger,
    protected readonly AccountProxyInterface $currentUser,
    protected readonly RequestStack $requestStack,
    protected readonly ?McpAccessManager $accessManager = NULL,
    protected readonly ?McpActivityLogger $activityLogger = NULL,
  ) {}

  /**
   * Builds a sessionless HTTP MCP server supporting both handshake and modern eras.
   */
  public function createHttpServer(): Server {
    return $this->buildServer('http');
  }

  /**
   * Builds a stdio MCP server for CLI connections (drush mcp:server).
   */
  public function createStdioServer(): Server {
    return $this->buildServer('stdio');
  }

  /**
   * Assembles an MCP Server instance with all healthy Drupal tools and resources.
   */
  protected function buildServer(string $transport): Server {
    $builder = Server::builder()
      ->setServerInfo(self::SERVER_NAME, self::SERVER_VERSION)
      ->setInstructions(self::SERVER_INSTRUCTIONS)
      ->setLogger($this->logger);

    // Register all @McpTool plugins with per-plugin error isolation.
    foreach ($this->toolManager->getDefinitions() as $id => $definition) {
      try {
        /** @var \Drupal\policy_evidence_interface\Plugin\McpToolInterface $plugin */
        $plugin = $this->toolManager->createInstance($id);
        $toolDef = $plugin->getToolDefinition();

        $toolName = (string) ($toolDef['name'] ?? $id);
        $description = isset($toolDef['description']) ? (string) $toolDef['description'] : NULL;
        $inputSchema = $this->normalizeInputSchema($toolDef['inputSchema'] ?? []);

        $sdkTool = new Tool(
          name: $toolName,
          title: NULL,
          inputSchema: $inputSchema,
          description: $description,
          annotations: NULL,
        );

        $handler = new DrupalToolHandler(
          plugin: $plugin,
          toolName: $toolName,
          rateLimiter: $this->rateLimiter,
          logger: $this->logger,
          currentUser: $this->currentUser,
          requestStack: $this->requestStack,
          transport: $transport,
          accessManager: $this->accessManager,
          activityLogger: $this->activityLogger,
        );

        $builder->add($sdkTool, $handler);
      }
      catch (\Throwable $e) {
        $this->logger->error('Skipping broken MCP tool plugin "@id" (@class): @message', [
          '@id' => $id,
          '@class' => $e::class,
          '@message' => $e->getMessage(),
        ]);
      }
    }

    // Register all @McpResource plugins with per-plugin error isolation.
    foreach ($this->resourceManager->getDefinitions() as $id => $definition) {
      try {
        /** @var \Drupal\policy_evidence_interface\Plugin\McpResourceInterface $plugin */
        $plugin = $this->resourceManager->createInstance($id);
        $resDef = $plugin->getResourceDefinition();

        $uri = (string) ($resDef['uri'] ?? '');
        $name = (string) ($resDef['name'] ?? $id);
        $description = isset($resDef['description']) ? (string) $resDef['description'] : NULL;
        $mimeType = isset($resDef['mimeType']) ? (string) $resDef['mimeType'] : 'application/json';

        $sdkResource = new ResourceDefinition(
          uri: $uri,
          name: $name,
          title: NULL,
          description: $description,
          mimeType: $mimeType,
        );

        $handler = new DrupalResourceHandler(
          plugin: $plugin,
          defaultUri: $uri,
          defaultMimeType: $mimeType,
          logger: $this->logger,
        );

        $builder->add($sdkResource, $handler);
      }
      catch (\Throwable $e) {
        $this->logger->error('Skipping broken MCP resource plugin "@id" (@class): @message', [
          '@id' => $id,
          '@class' => $e::class,
          '@message' => $e->getMessage(),
        ]);
      }
    }

    return $builder->build();
  }

  /**
   * Normalizes Drupal plugin inputSchema arrays for mcp/sdk Tool construction.
   *
   * @param array<string, mixed> $schema
   *
   * @return array<string, mixed>
   */
  private function normalizeInputSchema(array $schema): array {
    if (!isset($schema['type'])) {
      $schema['type'] = 'object';
    }
    if (!isset($schema['properties'])) {
      $schema['properties'] = new \stdClass();
    }
    elseif (is_array($schema['properties']) && $schema['properties'] === []) {
      $schema['properties'] = new \stdClass();
    }
    return $schema;
  }

}
