<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Mcp;

use Drupal\policy_evidence_interface\Plugin\McpResourceInterface;
use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\Result\ReadResourceResult;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ResourceReadException;
use Mcp\Server\Handler\ResourceHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Adapts a Drupal @McpResource plugin to the official PHP MCP SDK.
 *
 * Isolates both \Throwable plugin errors and Drupal 11 cooperative Fiber
 * suspensions so resource reads never interrupt the MCP server connection.
 */
final class DrupalResourceHandler implements ResourceHandlerInterface {

  public function __construct(
    private readonly McpResourceInterface $plugin,
    private readonly string $defaultUri,
    private readonly string $defaultMimeType,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function read(string $uri, ClientGateway $gateway): ReadResourceResult {
    try {
      $fiber = new \Fiber(fn (): mixed => $this->plugin->read());
      $fiber->start();
      while (!$fiber->isTerminated()) {
        if ($fiber->isSuspended()) {
          $fiber->resume();
        }
      }
      $content = $fiber->getReturn();
    }
    catch (\Throwable $e) {
      $this->logger->error('MCP resource "@uri" failed with @class: @message', [
        '@uri' => $uri,
        '@class' => $e::class,
        '@message' => $e->getMessage(),
      ]);
      throw new ResourceReadException(sprintf('Resource "%s" could not be read.', $uri), previous: $e);
    }

    if ($content instanceof ReadResourceResult) {
      return $content;
    }

    $resolvedUri = is_string($content['uri'] ?? NULL) && $content['uri'] !== ''
      ? $content['uri']
      : $this->defaultUri;
    $mimeType = is_string($content['mimeType'] ?? NULL) && $content['mimeType'] !== ''
      ? $content['mimeType']
      : $this->defaultMimeType;
    $text = $content['text'] ?? '';
    if (!is_string($text)) {
      $encoded = json_encode($text, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      $text = $encoded !== FALSE ? $encoded : '';
    }

    return new ReadResourceResult([
      new TextResourceContents($resolvedUri, $mimeType, $text),
    ]);
  }

}
