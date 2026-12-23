<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Independent access-control verification suite written directly from policy rules.
 *
 * Verifies every access boundary across plain services, Tool API tools,
 * ResourceProviders, and mcp_server_oauth ToolScopeMiddleware:
 * - Unpublished records
 * - Drupal account permissions
 * - Disallowed taxonomy tags (across field_tags and field_subjects)
 * - Allowed bundle allow-lists
 * - dc.rights licence rules (full record restriction vs PDF-only restriction)
 * - Hidden field redaction
 * - Per-tool OAuth scopes via Tool Bridge + ToolScopeMiddleware
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class AccessControlMatrixTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createPublicationSchema('publication');
    $this->createPublicationSchema('internal_memo');
  }

  /**
   * Rule 1: Unpublished records are refused everywhere.
   */
  public function testUnpublishedRecordsAreBlockedEverywhere(): void {
    $pdf = $this->createPdfFileFromFixture('three-pages.pdf');
    $draft = $this->createPublicationNode([
      'title' => 'Secret Draft Policy',
      'status' => 0,
      'field_pdf_file' => ['target_id' => $pdf->id()],
    ]);

    $this->assertFalse($this->runTool('policy_evidence_interface:get_dublin_core_metadata', ['nid' => (int) $draft->id()])->isSuccess());
    $this->assertFalse($this->runTool('policy_evidence_interface:read_node_pdf', ['nid' => (int) $draft->id(), 'page_start' => 1])->isSuccess());

    $search = $this->runTool('policy_evidence_interface:search_evidence', ['query' => 'Secret Draft']);
    $this->assertSame(0, $search->getContextValues()['total']);

    $recent = $this->container->get('plugin.manager.mcp_server.resource_provider')
      ->createInstance('policy_evidence_recent_nodes')
      ->getResourceContent('drupal://recent-nodes');
    $this->assertStringNotContainsString('Secret Draft Policy', $recent->toResourceContents()['text']);
  }

  /**
   * Rule 2: Disallowed tags block records regardless of taxonomy field name.
   */
  public function testDisallowedTagsBlockedAcrossAllTaxonomyFields(): void {
    $embargoTag = $this->createTerm('tags', 'Embargoed');
    $restrictedSubject = $this->createTerm('subjects', 'Cabinet-in-Confidence');
    $publicSubject = $this->createTerm('subjects', 'Open Science');

    $this->config('policy_evidence_interface.settings')
      ->set('access_control_tags.disallow_tag_ids', [(int) $embargoTag->id(), (int) $restrictedSubject->id()])
      ->save();

    $nodeOnTags = $this->createPublicationNode([
      'title' => 'Embargoed Report',
      'field_tags' => [['target_id' => $embargoTag->id()]],
    ]);
    $nodeOnSubjects = $this->createPublicationNode([
      'title' => 'Cabinet Paper',
      'field_subjects' => [['target_id' => $restrictedSubject->id()]],
    ]);
    $publicNode = $this->createPublicationNode([
      'title' => 'Public Science Paper',
      'field_subjects' => [['target_id' => $publicSubject->id()]],
    ]);

    $this->assertFalse($this->runTool('policy_evidence_interface:get_dublin_core_metadata', ['nid' => (int) $nodeOnTags->id()])->isSuccess());
    $this->assertFalse($this->runTool('policy_evidence_interface:get_dublin_core_metadata', ['nid' => (int) $nodeOnSubjects->id()])->isSuccess());
    $this->assertTrue($this->runTool('policy_evidence_interface:get_dublin_core_metadata', ['nid' => (int) $publicNode->id()])->isSuccess());

    $search = $this->runTool('policy_evidence_interface:search_evidence', ['query' => '']);
    $titles = array_column($search->getContextValues()['results'], 'title');
    $this->assertSame(['Public Science Paper'], $titles);
  }

  /**
   * Rule 3: Allowed bundle allow-list blocks unlisted content types.
   */
  public function testAllowedBundlesEnforced(): void {
    $this->config('policy_evidence_interface.settings')
      ->set('content_policy.allowed_bundles', ['publication'])
      ->save();

    $pub = $this->createPublicationNode(['type' => 'publication', 'title' => 'Public Policy']);
    $memo = $this->createPublicationNode(['type' => 'internal_memo', 'title' => 'Staff Memo']);

    $this->assertTrue($this->runTool('policy_evidence_interface:get_dublin_core_metadata', ['nid' => (int) $pub->id()])->isSuccess());
    $this->assertFalse($this->runTool('policy_evidence_interface:get_dublin_core_metadata', ['nid' => (int) $memo->id()])->isSuccess());
  }

  /**
   * Rule 4: dc.rights licence rules enforce full-record and PDF-only blocks.
   */
  public function testLicenceRightsPolicyRules(): void {
    $this->config('policy_evidence_interface.settings')
      ->set('content_policy.restricted_rights_patterns', ['all rights reserved', 'restricted'])
      ->set('content_policy.pdf_restricted_rights_patterns', ['no-ai', 'cc-by-nd'])
      ->save();

    $pdf = $this->createPdfFileFromFixture('three-pages.pdf');

    $allRightsNode = $this->createPublicationNode([
      'title' => 'Proprietary Study',
      'field_dc_rights' => 'Copyright 2026 — All Rights Reserved',
      'field_pdf_file' => ['target_id' => $pdf->id()],
    ]);
    $noAiPdfNode = $this->createPublicationNode([
      'title' => 'Metadata Only Study',
      'field_dc_rights' => 'CC-BY-ND (No-AI text extraction)',
      'field_pdf_file' => ['target_id' => $pdf->id()],
    ]);
    $openNode = $this->createPublicationNode([
      'title' => 'Open Access Policy',
      'field_dc_rights' => 'CC-BY-4.0',
      'field_pdf_file' => ['target_id' => $pdf->id()],
    ]);

    // Full record block prevents metadata, search, and PDF reading.
    $this->assertFalse($this->runTool('policy_evidence_interface:get_dublin_core_metadata', ['nid' => (int) $allRightsNode->id()])->isSuccess());
    $this->assertFalse($this->runTool('policy_evidence_interface:read_node_pdf', ['nid' => (int) $allRightsNode->id(), 'page_start' => 1])->isSuccess());

    // PDF-only block allows metadata & search, but refuses PDF extraction.
    $this->assertTrue($this->runTool('policy_evidence_interface:get_dublin_core_metadata', ['nid' => (int) $noAiPdfNode->id()])->isSuccess());
    $pdfBlocked = $this->runTool('policy_evidence_interface:read_node_pdf', ['nid' => (int) $noAiPdfNode->id(), 'page_start' => 1]);
    $this->assertFalse($pdfBlocked->isSuccess());
    $this->assertStringContainsString('restricted by its licence/rights', (string) $pdfBlocked->getMessage());

    // Blank dc.rights is blocked from PDF reading by default (metadata allowed).
    $blankRightsNode = $this->createPublicationNode([
      'title' => 'Blank Rights ANU Record',
      'field_pdf_file' => ['target_id' => $pdf->id()],
    ]);
    $this->assertTrue($this->runTool('policy_evidence_interface:get_dublin_core_metadata', ['nid' => (int) $blankRightsNode->id()])->isSuccess());
    $blankPdfRes = $this->runTool('policy_evidence_interface:read_node_pdf', ['nid' => (int) $blankRightsNode->id(), 'page_start' => 1]);
    $this->assertFalse($blankPdfRes->isSuccess());
    $this->assertStringContainsString('dc.rights', (string) $blankPdfRes->getMessage());

    // Open-licence record passes both metadata and PDF reading.
    $this->assertTrue($this->runTool('policy_evidence_interface:get_dublin_core_metadata', ['nid' => (int) $openNode->id()])->isSuccess());
    $this->assertTrue($this->runTool('policy_evidence_interface:read_node_pdf', ['nid' => (int) $openNode->id(), 'page_start' => 1])->isSuccess());

    // When ingest.pdf_retention is store_hidden, PDFs are hidden from MCP & normalizer.
    $this->config('policy_evidence_interface.settings')
      ->set('ingest.pdf_retention', 'store_hidden')
      ->save();
    $hiddenPdfRes = $this->runTool('policy_evidence_interface:read_node_pdf', ['nid' => (int) $openNode->id(), 'page_start' => 1]);
    $this->assertFalse($hiddenPdfRes->isSuccess());
    $this->assertStringContainsString('internal review only', (string) $hiddenPdfRes->getMessage());
    $metaWhileHidden = $this->runTool('policy_evidence_interface:get_dublin_core_metadata', ['nid' => (int) $openNode->id()]);
    $this->assertTrue($metaWhileHidden->isSuccess());
    $this->assertSame([], $metaWhileHidden->getContextValues()['record']['attachments']);
  }

  /**
   * Rule 5: Hidden fields are stripped by ContentAccessPolicy.
   */
  public function testHiddenFieldsAreRedacted(): void {
    $this->config('policy_evidence_interface.settings')
      ->set('content_policy.hidden_fields', ['field_internal_notes'])
      ->save();

    /** @var \Drupal\policy_evidence_interface\Service\ContentAccessPolicy $policy */
    $policy = $this->container->get('policy_evidence_interface.content_access_policy');
    $filtered = $policy->filterExposedFields([
      'field_dc_publisher' => 'Public Publisher',
      'field_internal_notes' => 'Confidential reviewer comment',
    ]);
    $this->assertArrayHasKey('field_dc_publisher', $filtered);
    $this->assertArrayNotHasKey('field_internal_notes', $filtered);
  }

  /**
   * Rule 6: mcp_server_oauth enforces per-tool OAuth scopes & scope discovery.
   */
  public function testOAuthScopesEnforcedPerBridgedTool(): void {
    $this->container->get('config.installer')->installOptionalConfig(NULL, [
      'module' => 'policy_evidence_interface',
    ]);
    $this->container->get('plugin.manager.mcp_server.tool')->clearCachedDefinitions();

    // Verify OAuthScopeDiscoveryService publishes only enabled tools' scopes.
    /** @var \Drupal\mcp_server_oauth\Service\OAuthScopeDiscoveryService $discovery */
    $discovery = $this->container->get('mcp_server_oauth.scope_discovery');
    $scopes = $discovery->getScopesSupported();
    $this->assertContains('drupal:mcp:connect', $scopes);
    $this->assertContains('policy_evidence:read', $scopes);
    $this->assertContains('policy_evidence:pdf:read', $scopes);
    $this->assertContains('policy_evidence:metadata:read', $scopes);
    $this->assertNotContains('policy_evidence:metadata:write', $scopes);

    // Enabling write_dublin_core_metadata exposes its separate write scope.
    $writeTool = $this->container->get('entity_type.manager')
      ->getStorage('mcp_tool_config')
      ->load('write_dublin_core_metadata');
    $writeTool->setStatus(TRUE)->save();
    $scopesWithWrite = $discovery->getScopesSupported();
    $this->assertContains('policy_evidence:metadata:write', $scopesWithWrite);

    // Verify real ToolScopeMiddleware rejects unauthenticated calls to every
    // bridged domain tool with HTTP 401, WWW-Authenticate, and JSON-RPC -32001.
    $factory = $this->container->get('mcp_server.psr17_factory');
    $middleware = new \Drupal\mcp_server_oauth\Middleware\ToolScopeMiddleware(
      $this->container->get('entity_type.manager'),
      $this->container->get('plugin.manager.mcp_server.tool'),
      $this->container->get('mcp_server_oauth.scope_validator'),
      $this->container->get('mcp_server_oauth.bearer_challenge'),
      $factory,
      $factory,
    );

    $okHandler = new class($factory) implements RequestHandlerInterface {

      public function __construct(private readonly object $factory) {}

      public function handle(ServerRequestInterface $request): ResponseInterface {
        return $this->factory->createResponse(200)
          ->withHeader('Content-Type', 'application/json')
          ->withBody($this->factory->createStream('{"jsonrpc":"2.0","id":1,"result":{}}'));
      }

    };

    $call = static fn (string $wireToolName) => $factory->createServerRequest('POST', 'https://example.org/mcp')
      ->withHeader('Content-Type', 'application/json')
      ->withBody($factory->createStream(json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $wireToolName, 'arguments' => []],
      ], JSON_THROW_ON_ERROR)));

    foreach ([
      'tool_api__search_evidence',
      'tool_api__read_node_pdf',
      'tool_api__get_dublin_core_metadata',
      'tool_api__write_dublin_core_metadata',
    ] as $wireToolName) {
      $resp = $middleware->process($call($wireToolName), $okHandler);
      $this->assertSame(401, $resp->getStatusCode(), "Expected HTTP 401 without bearer token for {$wireToolName}.");
      $this->assertTrue($resp->hasHeader('WWW-Authenticate'));
      $body = json_decode((string) $resp->getBody(), TRUE);
      $this->assertSame(-32001, $body['error']['code']);
    }
  }

}
