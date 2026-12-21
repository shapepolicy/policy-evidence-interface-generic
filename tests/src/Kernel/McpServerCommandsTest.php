<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\policy_evidence_interface\Controller\McpServerController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the stdio MCP server (drush mcp:server) backed by mcp/sdk.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class McpServerCommandsTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->allowToolCalls();
  }

  /**
   * Tests the initialize handshake over stdio.
   */
  public function testInitialize(): void {
    $response = $this->stdioRpc('initialize', [
      'protocolVersion' => '2025-11-25',
      'capabilities' => new \stdClass(),
      'clientInfo' => ['name' => 'phpunit', 'version' => '1.0'],
    ]);

    $this->assertSame(1, $response['id']);
    $this->assertSame(McpServerController::MCP_VERSION, $response['result']['protocolVersion']);
  }

  /**
   * Tests that a notification gets no response.
   */
  public function testNotificationHasNoResponse(): void {
    $this->assertNull($this->stdioRpc('notifications/initialized', [], NULL));
  }

  /**
   * Tests that a message without "method" is an invalid request.
   */
  public function testMissingMethod(): void {
    $this->assertSame(-32600, $this->stdioRpc(NULL)['error']['code']);
  }

  /**
   * Tests that an unknown method returns "method not found".
   */
  public function testUnknownMethod(): void {
    $this->assertContains(
      $this->stdioRpc('unknown/method')['error']['code'],
      [-32601, -32600],
    );
  }

  /**
   * Tests that stdio lists the same five tools as HTTP.
   */
  public function testToolsList(): void {
    $names = array_column($this->stdioRpc('tools/list')['result']['tools'], 'name');
    sort($names);

    $this->assertSame(self::CORE_TOOLS, $names);
  }

  /**
   * Tests a successful tools/call over stdio.
   */
  public function testToolsCall(): void {
    $result = $this->stdioRpc('tools/call', ['name' => 'get_site_info', 'arguments' => new \stdClass()])['result'];

    $this->assertFalse($result['isError'] ?? FALSE);
    $this->assertSame(\Drupal::VERSION, json_decode($result['content'][0]['text'], TRUE)['drupal_version']);
  }

  /**
   * Tests that stdio applies the rate limit too.
   */
  public function testToolsCallOverRateLimit(): void {
    $this->config('policy_evidence_interface.settings')
      ->set('rate_limit.tools.get_site_info.limit', 0)
      ->save();

    $result = $this->stdioRpc('tools/call', ['name' => 'get_site_info', 'arguments' => new \stdClass()])['result'];

    $this->assertTrue($result['isError']);
  }

  /**
   * Tests that resources/read works over stdio.
   */
  public function testResourcesRead(): void {
    $response = $this->stdioRpc('resources/read', ['uri' => 'drupal://content-types']);

    $this->assertSame('drupal://content-types', $response['result']['contents'][0]['uri']);
  }

  /**
   * Tests that a tool error is returned with isError set over stdio.
   */
  public function testToolsCallErrorIsFlagged(): void {
    $result = $this->stdioRpc('tools/call', ['name' => 'get_node', 'arguments' => ['nid' => 999]])['result'];

    $this->assertTrue($result['isError']);
  }

}
