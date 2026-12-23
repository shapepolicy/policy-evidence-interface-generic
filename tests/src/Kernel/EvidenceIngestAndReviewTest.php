<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\node\Entity\Node;
use Drupal\policy_evidence_interface\Service\DspaceRestHarvesterService;
use Drupal\policy_evidence_interface\Service\PublicationSchemaInstaller;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests Step 5 ingest, PDF retention, offline harvesters, QA scorecard & MCP loop.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class EvidenceIngestAndReviewTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'file',
    'text',
    'filter',
    'options',
    'taxonomy',
    'workflows',
    'content_moderation',
    'serialization',
    'consumers',
    'simple_oauth',
    'tool',
    'mcp_server',
    'mcp_server_tool_bridge',
    'mcp_server_oauth',
    'policy_evidence_interface',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('content_moderation_state');
    $this->installConfig(['workflows', 'content_moderation']);

  }

  /**
   * Ensures the publication schema exists and activates an authorized editor account.
   */
  private function activateEditor(): User {
    $this->container->get('policy_evidence_interface.schema_installer')->ensureSchema();
    $editor = $this->createUserWithPermissions([
      'access content',
      'create publication content',
      'edit any publication content',
      'view any unpublished content',
      'view latest version',
      'use policy_evidence_editorial transition create_new_draft',
      'use policy_evidence_editorial transition submit_for_review',
      'use policy_evidence_editorial transition publish',
      'use policy_evidence_editorial transition archive',
      'submit policy evidence',
      'write policy evidence metadata',
      'review policy evidence',
      'bulk ingest policy evidence',
    ], 'evidence_editor');
    $this->container->get('current_user')->setAccount($editor);
    return $editor;
  }

  /**
   * Tests idempotent PublicationSchemaInstaller and editorial workflow creation.
   */
  public function testPublicationSchemaInstallerIsIdempotent(): void {
    /** @var \Drupal\policy_evidence_interface\Service\PublicationSchemaInstaller $installer */
    $installer = $this->container->get('policy_evidence_interface.schema_installer');

    $first = $installer->ensureSchema();
    $this->assertNotEmpty($first['created']);
    $this->assertContains('node_type:publication', $first['created']);
    $this->assertContains('workflow:policy_evidence_editorial', $first['created']);

    // Second run must be a complete no-op with zero errors.
    $second = $installer->ensureSchema();
    $this->assertSame([], $second['created']);
    $this->assertContains('node_type:publication', $second['existing']);
    $this->assertContains('workflow:policy_evidence_editorial', $second['existing']);
  }

  /**
   * Tests PDF retention policies: extract_and_delete, store_hidden, store_and_attach.
   */
  public function testPdfRetentionPoliciesAndDeduplication(): void {
    /** @var \Drupal\policy_evidence_interface\Service\EvidenceIngestService $ingest */
    $ingest = $this->container->get('policy_evidence_interface.ingest');
    /** @var \Drupal\policy_evidence_interface\Service\EvidenceReviewService $review */
    $review = $this->container->get('policy_evidence_interface.review');
    /** @var \Drupal\policy_evidence_interface\Service\PdfReaderService $pdfReader */
    $pdfReader = $this->container->get('policy_evidence_interface.pdf_reader');
    $account = $this->activateEditor();

    $fixturePdf = dirname(__DIR__, 2) . '/fixtures/three-pages.pdf';
    $this->assertFileExists($fixturePdf);

    // 1. Default extract_and_delete extracts text & checksum without keeping PDF.
    $resDelete = $ingest->ingest([
      'title' => 'Housing Brief (Extract & Delete)',
      'source_id' => 'test-source-delete-1',
      'source_url' => 'https://example.org/housing-delete',
      'local_pdf_path' => $fixturePdf,
      'pdf_retention' => 'extract_and_delete',
      'metadata' => ['dc.rights' => 'CC-BY-4.0', 'dc.date' => '2026-01-01', 'dc.publisher' => 'Shape Policy'],
    ], $account);
    $this->assertTrue($resDelete['ok']);
    $this->assertSame('created', $resDelete['action']);
    $this->assertSame('extract_and_delete', $resDelete['pdf_retention_applied']);
    $this->assertFalse($resDelete['pdf_stored']);
    $this->assertNotEmpty($resDelete['extracted_text_preview']);

    $nodeDelete = Node::load($resDelete['nid']);
    $this->assertFalse($nodeDelete->isPublished());
    $this->assertTrue($nodeDelete->get('field_pdf_file')->isEmpty());

    // Duplicate submission by source_id is detected and does not create a second node.
    $dup = $ingest->ingest([
      'title' => 'Duplicate Attempt',
      'source_id' => 'test-source-delete-1',
      'source_url' => 'https://example.org/housing-delete',
      'fetch_remote' => FALSE,
    ], $account);
    $this->assertTrue($dup['ok']);
    $this->assertSame('duplicate', $dup['action']);
    $this->assertSame($resDelete['nid'], $dup['nid']);

    // Duplicate submission by identical PDF checksum (different source_id) is also caught.
    $dupChecksum = $ingest->ingest([
      'title' => 'Same PDF Different Source ID',
      'source_id' => 'different-source-id',
      'local_pdf_path' => $fixturePdf,
      'pdf_retention' => 'extract_and_delete',
    ], $account);
    $this->assertTrue($dupChecksum['ok']);
    $this->assertSame('duplicate', $dupChecksum['action']);
    $this->assertSame($resDelete['nid'], $dupChecksum['nid']);

    // 2. store_hidden keeps PDF on the node but blocks MCP PdfReaderService even after publish.
    $this->config('policy_evidence_interface.settings')
      ->set('ingest.pdf_retention', 'store_hidden')
      ->save();
    $resHidden = $ingest->ingest([
      'title' => 'Internal Review PDF Brief',
      'source_id' => 'test-source-hidden-1',
      'checksum' => 'distinct-hidden-checksum-1',
      'local_pdf_path' => $fixturePdf,
      'pdf_retention' => 'store_hidden',
      'metadata' => ['dc.rights' => 'CC-BY-4.0', 'dc.date' => '2026-02-01', 'dc.publisher' => 'Shape Policy'],
    ], $account);
    $this->assertTrue($resHidden['ok']);
    $this->assertTrue($resHidden['pdf_stored']);

    $pubHidden = $review->transitionDraft((int) $resHidden['nid'], 'published', $account, 'Approved metadata-only', NULL, FALSE);
    $this->assertTrue($pubHidden['ok']);
    $readHidden = $pdfReader->readPage((int) $resHidden['nid'], 1, $account);
    $this->assertFalse($readHidden['ok']);
    $this->assertStringContainsString('internal review only', $readHidden['error']);

    // 3. store_and_attach keeps PDF and allows MCP reading once published with CC-BY-4.0.
    $this->config('policy_evidence_interface.settings')
      ->set('ingest.pdf_retention', 'store_and_attach')
      ->save();
    $resAttach = $ingest->ingest([
      'title' => 'Open Attached PDF Brief',
      'source_id' => 'test-source-attach-1',
      'checksum' => 'distinct-attach-checksum-1',
      'local_pdf_path' => $fixturePdf,
      'pdf_retention' => 'store_and_attach',
      'metadata' => ['dc.rights' => 'CC-BY-4.0', 'dc.date' => '2026-03-01', 'dc.publisher' => 'Shape Policy'],
    ], $account);
    $this->assertTrue($resAttach['ok']);
    $this->assertTrue($resAttach['pdf_stored']);
    $review->transitionDraft((int) $resAttach['nid'], 'published', $account, 'Approved full PDF', NULL, FALSE);
    $readAttach = $pdfReader->readPage((int) $resAttach['nid'], 1, $account);
    $this->assertTrue($readAttach['ok']);
    $this->assertSame(3, $readAttach['total_pages']);
  }

  /**
   * Tests CSV bulk ingest, offline OAI-PMH (xoai + oai_dc), and mocked DSpace 7 REST harvester.
   */
  public function testOfflineHarvestersAndCsvIngest(): void {
    /** @var \Drupal\policy_evidence_interface\Service\EvidenceIngestService $ingest */
    $ingest = $this->container->get('policy_evidence_interface.ingest');
    /** @var \Drupal\policy_evidence_interface\Service\OaiPmhHarvesterService $oai */
    $oai = $this->container->get('policy_evidence_interface.oai_harvester');
    $account = $this->activateEditor();

    // 1. CSV bulk ingest (no remote URL fetch needed — uses metadata columns).
    $csv = "title,creator,date,publisher,rights,description\n"
      . "Climate Adaptation Brief,Jordan Lee,2026,Shape Policy,CC-BY-4.0,Adaptation policy options\n"
      . "Energy Transition Report,Samira Khan,2025,Energy Lab,,Blank rights draft";
    $csvSummary = $ingest->ingestCsv($csv, $account, 'CSV Test Batch', 10);
    $this->assertSame(2, $csvSummary['total']);
    $this->assertSame(2, $csvSummary['created']);
    $this->assertCount(2, $csvSummary['nids']);

    // 2. Offline XOAI parsing extracts DC terms + ORIGINAL PDF + TEXT URL + MD5.
    $xoaiXml = file_get_contents(dirname(__DIR__, 2) . '/fixtures/oai-xoai-sample.xml');
    $parsedXoai = $oai->parseListRecordsXml((string) $xoaiXml, 'xoai');
    $this->assertCount(1, $parsedXoai['records']);
    $rec = $parsedXoai['records'][0];
    $this->assertSame('oai:openresearch-repository.anu.edu.au:1885/310001', $rec['source_id']);
    $this->assertSame('National AI Governance Strategy 2026', $rec['title']);
    $this->assertSame('https://openresearch-repository.anu.edu.au/bitstreams/1111-2222/download', $rec['pdf_url']);
    $this->assertSame('https://openresearch-repository.anu.edu.au/bitstreams/3333-4444/download', $rec['text_url']);
    $this->assertSame('d41d8cd98f00b204e9800998ecf8427e', $rec['checksum']);
    $this->assertSame(['AI Governance', 'Tech Policy'], $rec['metadata']['dc.subject']);

    // 3. Offline oai_dc parsing.
    $dcXml = file_get_contents(dirname(__DIR__, 2) . '/fixtures/oai-dc-sample.xml');
    $parsedDc = $oai->parseListRecordsXml((string) $dcXml, 'oai_dc');
    $this->assertCount(1, $parsedDc['records']);
    $this->assertSame('Digital Identity Policy Review', $parsedDc['records'][0]['title']);
    $this->assertSame('CC-BY-4.0', $parsedDc['records'][0]['metadata']['dc.rights']);

    // 4. Offline DSpace 7 REST harvester using Guzzle MockHandler.
    $dspaceJson = (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/dspace7-search-sample.json');
    $mock = new MockHandler([
      new Response(200, ['Content-Type' => 'application/json'], $dspaceJson),
    ]);
    $mockClient = new Client(['handler' => HandlerStack::create($mock)]);
    $harvester = new DspaceRestHarvesterService($mockClient, $ingest);
    $dspaceSummary = $harvester->harvestCollection(
      'https://openresearch-repository.anu.edu.au/server/api',
      '19efa5f3-4767-492b-8da4-d755e79be4a0',
      $account,
      1,
      0,
      'ANU Global Tech Policy Atlas',
      FALSE,
    );
    $this->assertTrue($dspaceSummary['ok']);
    $this->assertSame(2126, $dspaceSummary['total_available']);
    $this->assertSame(1, $dspaceSummary['created']);
    $dspaceNode = Node::load($dspaceSummary['nids'][0]);
    $this->assertSame('Semiconductor Supply Chain Resilience Brief', $dspaceNode->label());
    $this->assertFalse($dspaceNode->isPublished());
  }

  /**
   * Tests the full MCP AI-assisted 3-step loop, autonomy modes, guardrails & kill-switch.
   */
  public function testMcpAiAssistedWorkflowGuardrailsAndKillSwitch(): void {
    /** @var \Drupal\policy_evidence_interface\Service\EvidenceReviewService $review */
    $review = $this->container->get('policy_evidence_interface.review');
    $account = $this->activateEditor();

    // Step 1 via MCP: submit_evidence_source creates an unpublished draft (no remote fetch).
    $submitRes = $this->runTool('policy_evidence_interface:submit_evidence_source', [
      'source_url' => 'https://example.org/tech-policy-brief',
      'title' => 'AI Compute Governance Brief',
      'collection' => 'ANU Global Tech Policy Atlas',
      'fetch_remote' => FALSE,
      'notes' => 'Submitted during MCP workflow test.',
    ]);
    $this->assertTrue($submitRes->isSuccess(), (string) $submitRes->getMessage());
    $nid = (int) $submitRes->getContextValues()['result']['nid'];
    $this->assertGreaterThan(0, $nid);

    // Unpublished draft MUST NOT appear in search_evidence.
    $searchBefore = $this->runTool('policy_evidence_interface:search_evidence', ['query' => 'Compute Governance']);
    $this->assertTrue($searchBefore->isSuccess());
    $this->assertSame(0, $searchBefore->getContextValues()['total']);

    // Step 2 via MCP: write_dublin_core_metadata enriches metadata & moves to needs_review.
    $writeRes = $this->runTool('policy_evidence_interface:write_dublin_core_metadata', [
      'nid' => $nid,
      'metadata' => [
        'dc.creator' => ['Dr. Maya Lin'],
        'dc.publisher' => 'ANU Tech Policy Design Institute',
        'dc.date' => '2026-10-15',
        'dc.subject' => ['AI Governance', 'Compute'],
        'dc.description' => 'Policy analysis of compute governance mechanisms.',
      ],
      'moderation_state' => 'needs_review',
      'revision_log' => 'Catalogued by AI assistant in Step 2.',
    ]);
    $this->assertTrue($writeRes->isSuccess(), (string) $writeRes->getMessage());
    $this->assertSame('needs_review', $writeRes->getContextValues()['result']['moderation_state']);

    // Step 2 MUST refuse publishing directly.
    $badWrite = $this->runTool('policy_evidence_interface:write_dublin_core_metadata', [
      'nid' => $nid,
      'metadata' => ['dc.title' => 'Attempted Direct Publish'],
      'moderation_state' => 'published',
    ]);
    $this->assertFalse($badWrite->isSuccess());

    // Step 3 via MCP: inspect shows 4/5 (missing dc.rights) and list includes the draft.
    $inspectRes = $this->runTool('policy_evidence_interface:review_evidence_draft', [
      'action' => 'inspect',
      'nid' => $nid,
    ]);
    $this->assertTrue($inspectRes->isSuccess(), (string) $inspectRes->getMessage());
    $scorecard = $inspectRes->getContextValues()['result']['scorecard'];
    $this->assertFalse($scorecard['rights_verified']);
    $this->assertSame('missing', $scorecard['checks']['rights_gate']['status']);

    // In default ai_assisted_mcp mode, MCP cannot publish.
    $mcpPublishBlocked = $this->runTool('policy_evidence_interface:review_evidence_draft', [
      'action' => 'transition',
      'nid' => $nid,
      'target_state' => 'published',
    ]);
    $this->assertFalse($mcpPublishBlocked->isSuccess());
    $this->assertStringContainsString('human editor must approve Publish', (string) $mcpPublishBlocked->getMessage());

    // Even in automated mode, blank dc.rights guardrail blocks auto-publishing!
    $this->config('policy_evidence_interface.settings')
      ->set('workflow.step3_mode', 'automated')
      ->set('workflow.guardrail_block_blank_rights_autopublish', TRUE)
      ->save();
    $guardrailBlocked = $this->runTool('policy_evidence_interface:review_evidence_draft', [
      'action' => 'transition',
      'nid' => $nid,
      'target_state' => 'published',
    ]);
    $this->assertFalse($guardrailBlocked->isSuccess());
    $this->assertStringContainsString('dc.rights', (string) $guardrailBlocked->getMessage());

    // Emergency Manual Override pauses ALL MCP workflow writes/submissions/transitions.
    $this->config('policy_evidence_interface.settings')
      ->set('workflow.manual_override', TRUE)
      ->save();
    $this->assertFalse($this->runTool('policy_evidence_interface:submit_evidence_source', ['title' => 'Blocked', 'fetch_remote' => FALSE])->isSuccess());
    $this->assertFalse($this->runTool('policy_evidence_interface:write_dublin_core_metadata', ['nid' => $nid, 'metadata' => ['dc.language' => 'en']])->isSuccess());
    $this->assertFalse($this->runTool('policy_evidence_interface:review_evidence_draft', ['action' => 'transition', 'nid' => $nid, 'target_state' => 'draft'])->isSuccess());

    // Human editorial approval STILL succeeds even while Emergency Manual Override is active!
    $humanApprove = $review->transitionDraft($nid, 'published', $account, 'Verified by human editor', 'CC-BY-4.0', FALSE);
    $this->assertTrue($humanApprove['ok']);
    $this->assertTrue($humanApprove['published']);

    // Failed remote fetch with no extracted text/file must warn on source_backing.
    $this->config('policy_evidence_interface.settings')->set('workflow.manual_override', FALSE)->save();
    $failedDraft = $this->runTool('policy_evidence_interface:submit_evidence_source', [
      'source_url' => 'https://example.org/broken-404-link',
      'title' => 'Unreachable Source Draft',
      'fetch_remote' => FALSE,
      'notes' => 'Remote URL returned HTTP 404 Not Found.',
    ]);
    $this->assertTrue($failedDraft->isSuccess());
    $failedInspect = $this->runTool('policy_evidence_interface:review_evidence_draft', [
      'action' => 'inspect',
      'nid' => (int) $failedDraft->getContextValues()['result']['nid'],
    ]);
    $this->assertTrue($failedInspect->isSuccess());
    $failedScore = $failedInspect->getContextValues()['result']['scorecard'];
    $this->assertFalse($failedScore['checks']['source_backing']['pass']);
    $this->assertStringContainsString('remote fetch failed', $failedScore['checks']['source_backing']['detail']);

    // Once published, search_evidence immediately discovers the record!
    $searchAfter = $this->runTool('policy_evidence_interface:search_evidence', ['query' => 'Compute Governance']);
    $this->assertTrue($searchAfter->isSuccess());
    $this->assertSame(1, $searchAfter->getContextValues()['total']);
    $this->assertSame($nid, $searchAfter->getContextValues()['results'][0]['nid']);
  }

}
