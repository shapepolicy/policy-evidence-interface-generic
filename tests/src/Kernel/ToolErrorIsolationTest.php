<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\policy_evidence_interface\Mcp\DrupalToolHandler;
use Drupal\policy_evidence_interface\Plugin\McpToolBase;
use Mcp\Server\ClientGateway;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests Phase 1.2 error isolation and schema-agnostic tool safety.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class ToolErrorIsolationTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->allowToolCalls();
    $this->grantMcpRole();
  }

  /**
   * Tests that an uncaught \RuntimeException inside a tool returns isError.
   */
  public function testRuntimeExceptionInToolIsIsolated(): void {
    $this->config('policy_evidence_interface.settings')
      ->set('rate_limit.tools.exploding_tool.limit', 100)
      ->save();

    $brokenPlugin = new class([], 'exploding_tool', ['tool_name' => 'exploding_tool', 'description' => 'Throws']) extends McpToolBase {
      public function execute(array $arguments): mixed {
        throw new \RuntimeException('Database driver exploded');
      }
    };

    $handler = new DrupalToolHandler(
      plugin: $brokenPlugin,
      toolName: 'exploding_tool',
      rateLimiter: $this->container->get('policy_evidence_interface.rate_limiter'),
      logger: $this->container->get('logger.channel.policy_evidence_interface'),
      currentUser: $this->container->get('current_user'),
      requestStack: $this->container->get('request_stack'),
    );

    $gateway = $this->createMock(ClientGateway::class);
    $result = $handler->execute([], $gateway);

    $this->assertTrue($result->isError);
    $decoded = json_decode($result->content[0]->text, TRUE);
    $this->assertStringContainsString('exploding_tool', $decoded['error']);
    // Internal exception details must not leak to the client.
    $this->assertStringNotContainsString('Database driver exploded', $decoded['error']);
  }

  /**
   * Tests that a PHP \Error (e.g., TypeError) inside a tool is also isolated.
   */
  public function testFatalPhpErrorInToolIsIsolated(): void {
    $this->config('policy_evidence_interface.settings')
      ->set('rate_limit.tools.type_error_tool.limit', 100)
      ->save();

    $brokenPlugin = new class([], 'type_error_tool', ['tool_name' => 'type_error_tool', 'description' => 'TypeError']) extends McpToolBase {
      public function execute(array $arguments): mixed {
        throw new \TypeError('in_array(): Argument #2 must be of type array, null given');
      }
    };

    $handler = new DrupalToolHandler(
      plugin: $brokenPlugin,
      toolName: 'type_error_tool',
      rateLimiter: $this->container->get('policy_evidence_interface.rate_limiter'),
      logger: $this->container->get('logger.channel.policy_evidence_interface'),
      currentUser: $this->container->get('current_user'),
      requestStack: $this->container->get('request_stack'),
    );

    $gateway = $this->createMock(ClientGateway::class);
    $result = $handler->execute([], $gateway);

    $this->assertTrue($result->isError);

    // Subsequent healthy tool calls on the endpoint must continue working.
    $healthy = $this->httpRpc('tools/call', ['name' => 'get_site_info', 'arguments' => new \stdClass()])['result'];
    $this->assertFalse($healthy['isError'] ?? FALSE);
  }

  /**
   * Tests get_node works cleanly on content types without field_tags (e.g. page).
   */
  public function testGetNodeWorksWithoutFieldTags(): void {
    $page = Node::create([
      'type' => 'page',
      'title' => 'Policy Overview Without Tags',
      'uid' => $this->reader->id(),
      'status' => 1,
    ]);
    $page->save();

    $result = $this->runTool('get_node', ['nid' => $page->id()]);

    $this->assertSame('Policy Overview Without Tags', $result['title']);
    $this->assertArrayNotHasKey('error', $result);
  }

  /**
   * Tests read_node_pdf works on nodes without field_tags and discovers field_pdf_file.
   */
  public function testReadNodePdfWorksWithoutFieldTagsAndDiscoversPdfField(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_pdf_file',
      'entity_type' => 'node',
      'type' => 'file',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_pdf_file',
      'entity_type' => 'node',
      'bundle' => 'page',
    ])->save();

    $source = __DIR__ . '/../../fixtures/three-pages.pdf';
    $file = \Drupal::service('file.repository')->writeData(file_get_contents($source), 'public://page-three-pages.pdf');

    $page = Node::create([
      'type' => 'page',
      'title' => 'Publication Without Tags',
      'uid' => $this->reader->id(),
      'status' => 1,
      'field_pdf_file' => ['target_id' => $file->id()],
    ]);
    $page->save();

    $result = $this->runTool('read_node_pdf', ['nid' => $page->id(), 'page_start' => 1]);

    $this->assertArrayNotHasKey('error', $result);
    $this->assertArrayNotHasKey('full_path', $result);
    $this->assertSame(3, $result['total_pages']);
    $this->assertStringContainsString('housing affordability policy', $result['text']);
  }

}
