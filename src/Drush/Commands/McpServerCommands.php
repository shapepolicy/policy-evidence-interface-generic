<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Drush\Commands;

use Drupal\policy_evidence_interface\Mcp\McpServerFactory;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Mcp\Server\Transport\StdioTransport;
use Psr\Container\ContainerInterface;

/**
 * Drush commands for the MCP server over stdio.
 *
 * Placed in src/Drush/Commands/ for automatic PSR-4 discovery in Drush 12 and
 * Drush 13+ (replacing drush.services.yml).
 */
final class McpServerCommands extends DrushCommands {

  public function __construct(
    protected readonly McpServerFactory $serverFactory,
  ) {
    parent::__construct();
  }

  /**
   * Factory method for Drush 12 and Drush 13 container injection.
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('policy_evidence_interface.mcp_server_factory'),
    );
  }

  /**
   * Runs the MCP server over stdio (newline-delimited JSON-RPC).
   */
  #[CLI\Command(name: 'mcp:server', aliases: ['mcp-server'])]
  #[CLI\Usage(name: 'drush mcp:server', description: 'Start the MCP server and listen for JSON-RPC messages on stdin.')]
  public function server(): void {
    // Silence any buffered Drupal/Drush output so only valid JSON-RPC frames
    // are written to stdout.
    while (ob_get_level()) {
      ob_end_clean();
    }

    $this->runWithStreams(STDIN, STDOUT);
  }

  /**
   * Runs the MCP stdio server against arbitrary input/output streams.
   *
   * @param resource $input
   *   Readable stream providing newline-delimited JSON-RPC messages.
   * @param resource $output
   *   Writable stream receiving newline-delimited JSON-RPC responses.
   */
  public function runWithStreams($input, $output): int {
    $server = $this->serverFactory->createStdioServer();
    $transport = new StdioTransport(input: $input, output: $output);
    return $server->run($transport);
  }

}
