<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Commands;

use Drupal\policy_evidence_interface\Mcp\McpServerFactory;
use Drush\Commands\DrushCommands;
use Mcp\Server\Transport\StdioTransport;

/**
 * Drush commands for the MCP server over stdio.
 *
 * Runs the official PHP MCP SDK StdioTransport so local MCP clients
 * (Claude Desktop, Cursor, CLI scripts) can connect via:
 *
 *   ddev drush mcp:server
 */
class McpServerCommands extends DrushCommands {

  public function __construct(
    protected readonly McpServerFactory $serverFactory,
  ) {
    parent::__construct();
  }

  /**
   * Runs the MCP server over stdio (newline-delimited JSON-RPC).
   *
   * @command mcp:server
   * @aliases mcp-server
   * @description Start the MCP server and listen for JSON-RPC messages on stdin.
   */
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
