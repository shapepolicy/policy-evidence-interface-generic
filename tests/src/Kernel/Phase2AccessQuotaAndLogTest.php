<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\policy_evidence_interface\Controller\ActivityLogController;
use Drupal\policy_evidence_interface\Controller\McpServerController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests Phase 2: OAuth tool scopes, org-level quotas, dc.rights checks, and activity logging.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class Phase2AccessQuotaAndLogTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('policy_evidence_interface', ['policy_evidence_interface_activity_log']);
    $this->allowToolCalls();
    $this->grantMcpRole();
  }

  /**
   * Tests OAuth scopes restrict which MCP tools a client token may invoke.
   */
  public function testOAuthScopesRestrictToolCalls(): void {
    // Request carries only catalogue scope (allows get_site_info, denies read_node_pdf).
    $allowed = $this->httpRpcWithScopes('tools/call', [
      'name' => 'get_site_info',
      'arguments' => new \stdClass(),
    ], ['mcp:catalogue']);
    $this->assertFalse($allowed['result']['isError'] ?? FALSE);

    $denied = $this->httpRpcWithScopes('tools/call', [
      'name' => 'read_node_pdf',
      'arguments' => ['nid' => 1],
    ], ['mcp:catalogue']);
    $this->assertTrue($denied['result']['isError']);
    $this->assertStringContainsString('OAuth token scope does not permit', $denied['result']['content'][0]['text']);

    // Activity log must record both the success and the denied_scope attempt.
    /** @var \Drupal\policy_evidence_interface\Service\McpActivityLogger $logger */
    $logger = $this->container->get('policy_evidence_interface.activity_logger');
    $entries = $logger->query([], 10);
    $this->assertCount(2, $entries);
    $this->assertSame('denied_scope', $entries[0]['status']);
    $this->assertSame('read_node_pdf', $entries[0]['tool_name']);
    $this->assertSame('success', $entries[1]['status']);
    $this->assertSame('get_site_info', $entries[1]['tool_name']);
  }

  /**
   * Tests organisation role tiers enforce shared org quotas and tool allow-lists.
   */
  public function testOrganisationTierEnforcesSharedQuotaAndAllowedTools(): void {
    $this->createRole([], 'org_research', 'Research Org');
    $this->reader->addRole('org_research');
    $this->reader->save();

    $this->config('policy_evidence_interface.settings')
      ->set('org_tiers.org_research', [
        'label' => 'Research Org',
        'rate_limit' => 50,
        'window_seconds' => 60,
        'quota_limit' => 2,
        'quota_period_seconds' => 86400,
        'allowed_tools' => ['get_site_info', 'search_nodes'],
      ])
      ->save();

    // Disallowed tool under org tier is refused.
    $blocked = $this->httpRpc('tools/call', ['name' => 'list_content_types', 'arguments' => new \stdClass()])['result'];
    $this->assertTrue($blocked['isError']);
    $this->assertStringContainsString('organisation tier does not permit', $blocked['content'][0]['text']);

    // First 2 allowed calls succeed; 3rd hits organisation period quota.
    $r1 = $this->httpRpc('tools/call', ['name' => 'get_site_info', 'arguments' => new \stdClass()])['result'];
    $r2 = $this->httpRpc('tools/call', ['name' => 'get_site_info', 'arguments' => new \stdClass()])['result'];
    $r3 = $this->httpRpc('tools/call', ['name' => 'get_site_info', 'arguments' => new \stdClass()])['result'];

    $this->assertFalse($r1['isError'] ?? FALSE);
    $this->assertFalse($r2['isError'] ?? FALSE);
    $this->assertTrue($r3['isError']);
    $this->assertStringContainsString('Organisation quota exceeded (2/2', $r3['content'][0]['text']);

    // Verify organisation summary & CSV export.
    /** @var \Drupal\policy_evidence_interface\Service\McpActivityLogger $logger */
    $logger = $this->container->get('policy_evidence_interface.activity_logger');
    $summary = $logger->summarizeByOrganisation();
    $this->assertCount(1, $summary);
    $this->assertSame('Research Org', $summary[0]['organisation']);
    $this->assertSame(4, $summary[0]['total_calls']);
    $this->assertSame(2, $summary[0]['successful_calls']);

    $controller = ActivityLogController::create($this->container);
    $csvResponse = $controller->exportCsv(Request::create('/admin/reports/policy-evidence-interface/activity-log/export'));
    $this->assertSame(200, $csvResponse->getStatusCode());
    $this->assertStringContainsString('Research Org', $csvResponse->getContent());
    $this->assertStringContainsString('quota_exceeded', $csvResponse->getContent());
  }

  /**
   * Tests dc.rights licence restrictions and hidden field redaction across tools.
   */
  public function testDublinCoreRightsRestrictionAndFieldRedaction(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_licence',
      'entity_type' => 'node',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_licence',
      'entity_type' => 'node',
      'bundle' => 'article',
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_internal_notes',
      'entity_type' => 'node',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_internal_notes',
      'entity_type' => 'node',
      'bundle' => 'article',
    ])->save();

    $this->config('policy_evidence_interface.settings')
      ->set('content_policy', [
        'allowed_bundles' => [],
        'restricted_rights_patterns' => ['No AI Training', 'Internal Only'],
        'pdf_restricted_rights_patterns' => ['No PDF Extraction'],
        'hidden_fields' => ['field_internal_notes'],
      ])
      ->save();

    $open = $this->createArticle('Open Policy Report', [
      'field_licence' => 'CC-BY-4.0',
      'field_internal_notes' => 'Confidential staff note',
    ]);
    $restricted = $this->createArticle('Restricted Policy Report', [
      'field_licence' => 'All Rights Reserved - No AI Training',
    ]);
    $pdfRestricted = $this->createArticleWithPdf('three-pages.pdf', [
      'title' => 'Metadata Only Report',
      'field_licence' => 'CC-BY-NC (No PDF Extraction)',
    ]);

    // 1. Open report is accessible, but hidden field is stripped from fields.
    $openRes = $this->runTool('get_node', ['nid' => $open->id()]);
    $this->assertArrayNotHasKey('error', $openRes);
    $this->assertArrayNotHasKey('field_internal_notes', $openRes['fields']);

    // 2. Restricted rights report is blocked from get_node and search_nodes.
    $restrictedRes = $this->runTool('get_node', ['nid' => $restricted->id()]);
    $this->assertArrayHasKey('error', $restrictedRes);
    $this->assertStringContainsString('licence/rights restriction', $restrictedRes['error']);

    $searchRes = $this->runTool('search_nodes', ['keyword' => 'Policy Report']);
    $titles = array_column($searchRes['results'], 'title');
    $this->assertContains('Open Policy Report', $titles);
    $this->assertNotContains('Restricted Policy Report', $titles);

    // 3. PDF-restricted report allows metadata via get_node but blocks read_node_pdf.
    $metaOnly = $this->runTool('get_node', ['nid' => $pdfRestricted->id()]);
    $this->assertArrayNotHasKey('error', $metaOnly);
    $pdfBlocked = $this->runTool('read_node_pdf', ['nid' => $pdfRestricted->id()]);
    $this->assertArrayHasKey('error', $pdfBlocked);
    $this->assertStringContainsString('PDF extraction', $pdfBlocked['error']);
  }

  /**
   * Sends a JSON-RPC request over HTTP with simulated Simple OAuth scopes.
   */
  private function httpRpcWithScopes(string $method, array $params, array $scopes): array {
    $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    $request = Request::create(
      'http://localhost/_mcp',
      'POST',
      [],
      [],
      [],
      [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
      ],
      $body,
    );
    $request->attributes->set('oauth_scopes', $scopes);

    $requestStack = $this->container->get('request_stack');
    $requestStack->push($request);
    try {
      $response = McpServerController::create($this->container)->handle($request);
      return json_decode($response->getContent(), TRUE);
    }
    finally {
      $requestStack->pop();
    }
  }

}
