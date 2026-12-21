<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\policy_evidence_interface\Controller\McpServerController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the HTTP MCP endpoint (/_mcp) backed by the official PHP MCP SDK.
 *
 * Routing and Simple OAuth are not involved: each test sets the current user
 * itself, as Simple OAuth would after checking a bearer token.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class McpServerControllerTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->allowToolCalls();
    $this->grantMcpRole();
  }

  /**
   * Tests that a CORS preflight is answered before any login check.
   */
  public function testPreflightIsAnsweredWithoutLogin(): void {
    $this->setCurrentUser(new AnonymousUserSession());

    $response = $this->sendHttp('OPTIONS');

    $this->assertSame(204, $response->getStatusCode());
    $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    $this->assertStringContainsString('MCP-Protocol-Version', (string) $response->headers->get('Access-Control-Allow-Headers'));
  }

  /**
   * Tests that an anonymous request gets 401 with the OAuth metadata link.
   */
  public function testAnonymousRequestIsUnauthorized(): void {
    $this->setCurrentUser(new AnonymousUserSession());

    $response = $this->sendHttp('POST', '{}', 'https://policy.example.org/_mcp');

    $this->assertSame(401, $response->getStatusCode());
    $this->assertSame(
      'Bearer resource_metadata="https://policy.example.org/.well-known/oauth-protected-resource"',
      $response->headers->get('WWW-Authenticate'),
    );
  }

  /**
   * Tests that a logged-in user without the mcp_connector role gets 401.
   */
  public function testUserWithoutRoleIsUnauthorized(): void {
    $this->setUpCurrentUser([], ['access content']);

    $response = $this->sendHttp('POST', '{}');

    $this->assertSame(401, $response->getStatusCode());
  }

  /**
   * Tests that a body that is not JSON gets a parse error.
   */
  public function testInvalidJsonIsParseError(): void {
    $response = $this->sendHttp('POST', '{not json');

    $this->assertSame(400, $response->getStatusCode());
    $this->assertSame(-32700, json_decode($response->getContent(), TRUE)['error']['code']);
  }

  /**
   * Tests that valid JSON which is not an object also gets an error.
   */
  public function testJsonScalarIsParseError(): void {
    $response = $this->sendHttp('POST', '42');

    $this->assertContains(
      json_decode($response->getContent(), TRUE)['error']['code'],
      [-32700, -32600],
    );
  }

  /**
   * Tests that a message without "method" is an invalid request.
   */
  public function testMissingMethodIsInvalidRequest(): void {
    $response = $this->sendHttp('POST', '{"jsonrpc":"2.0","id":1}');

    $this->assertSame(-32600, json_decode($response->getContent(), TRUE)['error']['code']);
  }

  /**
   * Tests that an unknown method returns "method not found".
   */
  public function testUnknownMethod(): void {
    $this->assertContains(
      $this->httpRpc('unknown/method')['error']['code'],
      [-32601, -32600],
    );
  }

  /**
   * Tests the initialize handshake negotiates the current MCP protocol version.
   */
  public function testInitializeNegotiatesCurrentSpec(): void {
    $result = $this->httpRpc('initialize', [
      'protocolVersion' => '2025-11-25',
      'capabilities' => new \stdClass(),
      'clientInfo' => ['name' => 'test-client', 'version' => '1.0'],
    ])['result'];

    $this->assertSame(McpServerController::MCP_VERSION, $result['protocolVersion']);
    $this->assertSame(
      ['name' => McpServerController::SERVER_NAME, 'version' => McpServerController::SERVER_VERSION],
      $result['serverInfo'],
    );
    $this->assertArrayHasKey('tools', $result['capabilities']);
    $this->assertArrayHasKey('resources', $result['capabilities']);
  }

  /**
   * Tests backwards-compatible negotiation with legacy 2024-11-05 clients.
   */
  public function testInitializeSupportsLegacyVersion(): void {
    $result = $this->httpRpc('initialize', [
      'protocolVersion' => '2024-11-05',
      'capabilities' => new \stdClass(),
      'clientInfo' => ['name' => 'legacy-client', 'version' => '1.0'],
    ])['result'];

    $this->assertSame('2024-11-05', $result['protocolVersion']);
  }

  /**
   * Tests modern stateless MCP (2026-07-28) server/discover works on /_mcp.
   */
  public function testModernStatelessDiscover(): void {
    $response = $this->httpRpc('server/discover', [
      '_meta' => [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
      ],
    ], [
      'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
      'HTTP_MCP_METHOD' => 'server/discover',
    ]);

    $this->assertArrayHasKey('result', $response, json_encode($response));
    $result = $response['result'];
    $this->assertContains('2026-07-28', $result['supportedVersions']);
    $this->assertArrayHasKey('capabilities', $result);
  }

  /**
   * Tests that the "initialized" notification gets an empty 202 response.
   */
  public function testNotificationHasNoBody(): void {
    $response = $this->sendHttp('POST', '{"jsonrpc":"2.0","method":"notifications/initialized"}');

    $this->assertSame(202, $response->getStatusCode());
    $this->assertSame('', $response->getContent());
  }

  /**
   * Tests that tools/list returns the five core tools.
   */
  public function testToolsList(): void {
    $names = array_column($this->httpRpc('tools/list')['result']['tools'], 'name');
    sort($names);

    $this->assertSame(self::CORE_TOOLS, $names);
  }

  /**
   * Tests a successful tools/call: the tool result is returned as JSON text.
   */
  public function testToolsCallReturnsText(): void {
    $this->config('system.site')->set('name', 'Policy Library')->save();

    $result = $this->httpRpc('tools/call', ['name' => 'get_site_info', 'arguments' => new \stdClass()])['result'];

    $this->assertFalse($result['isError'] ?? FALSE);
    $this->assertSame('text', $result['content'][0]['type']);
    $this->assertSame('Policy Library', json_decode($result['content'][0]['text'], TRUE)['site_name']);
  }

  /**
   * Tests tools/call without a tool name.
   */
  public function testToolsCallWithoutName(): void {
    $this->assertSame(-32602, $this->httpRpc('tools/call', [])['error']['code']);
  }

  /**
   * Tests tools/call with a tool that does not exist, such as a write tool.
   */
  public function testToolsCallUnknownTool(): void {
    $error = $this->httpRpc('tools/call', ['name' => 'delete_node'])['error'];

    $this->assertSame(-32602, $error['code']);
    $this->assertStringContainsString('delete_node', $error['message']);
  }

  /**
   * Tests that a call over the tool's limit is refused with a retry time.
   */
  public function testToolsCallOverRateLimit(): void {
    $this->config('policy_evidence_interface.settings')
      ->set('rate_limit.tools.get_site_info.limit', 1)
      ->save();
    $this->httpRpc('tools/call', ['name' => 'get_site_info', 'arguments' => new \stdClass()]);

    $result = $this->httpRpc('tools/call', ['name' => 'get_site_info', 'arguments' => new \stdClass()])['result'];

    $this->assertTrue($result['isError']);
    $this->assertStringStartsWith(
      'Rate limit exceeded for tool "get_site_info". Try again in ',
      $result['content'][0]['text'],
    );
  }

  /**
   * Tests that resources/list returns the three resources.
   */
  public function testResourcesList(): void {
    $uris = array_column($this->httpRpc('resources/list')['result']['resources'], 'uri');
    sort($uris);

    $this->assertSame(['drupal://content-types', 'drupal://recent-nodes', 'drupal://site-info'], $uris);
  }

  /**
   * Tests that resources/read returns the requested resource.
   */
  public function testResourcesRead(): void {
    $contents = $this->httpRpc('resources/read', ['uri' => 'drupal://site-info'])['result']['contents'];

    $this->assertSame('drupal://site-info', $contents[0]['uri']);
  }

  /**
   * Tests resources/read without a uri.
   */
  public function testResourcesReadWithoutUri(): void {
    $this->assertSame(-32602, $this->httpRpc('resources/read', [])['error']['code']);
  }

  /**
   * Tests resources/read with a uri that does not exist.
   */
  public function testResourcesReadUnknownUri(): void {
    $error = $this->httpRpc('resources/read', ['uri' => 'drupal://missing'])['error'];

    $this->assertContains($error['code'], [-32002, -32602]);
  }

  /**
   * Tests that a tool error is returned with isError set.
   */
  public function testToolsCallErrorIsFlagged(): void {
    $result = $this->httpRpc('tools/call', ['name' => 'get_node', 'arguments' => ['nid' => 999]])['result'];

    $this->assertTrue($result['isError']);
    $this->assertSame('Node 999 not found.', json_decode($result['content'][0]['text'], TRUE)['error']);
  }

}
