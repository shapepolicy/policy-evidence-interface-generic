<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\policy_evidence_interface\Service\DocumentMetadataExtractor;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests DocumentMetadataExtractor auto-fill, queue missing-field flags, sorting, and inline review edits.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class DocumentAutoFillAndQueueTest extends PolicyEvidenceKernelTestBase {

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
   * Activates an authorized editor account with schema installed.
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
    ], 'autofill_editor');
    $this->container->get('current_user')->setAccount($editor);
    return $editor;
  }

  /**
   * Tests deterministic metadata extraction across English & Japanese text without guessing rights.
   */
  public function testDocumentMetadataExtractorInfersFieldsWithoutGuessingRights(): void {
    /** @var \Drupal\policy_evidence_interface\Service\DocumentMetadataExtractor $extractor */
    $extractor = $this->container->get('policy_evidence_interface.metadata_extractor');

    $englishFrontMatter = <<<TEXT
[Page 1 of 24]
National Artificial Intelligence Safety Guidelines
Department of Industry, Science and Resources
Published June 2024

Executive Summary
This policy framework sets out voluntary guardrails for high-risk artificial intelligence and cybersecurity systems deployed across Australian government agencies and critical infrastructure providers.

This report covers privacy safeguards, algorithmic auditing, and incident reporting.
TEXT;

    $result = $extractor->extract(
      $englishFrontMatter,
      ['dc.title' => 'Microsoft Word - draft_final.docx'],
      'https://industry.gov.au/ai-safety-2024.pdf',
      ['Cybersecurity', 'Artificial Intelligence', 'Digital Economy'],
    );

    $s = $result['suggested'];
    $this->assertSame('National Artificial Intelligence Safety Guidelines', $s['dc.title']);
    $this->assertSame('Department of Industry, Science and Resources', $s['dc.publisher']);
    $this->assertSame('2024', $s['dc.date']);
    $this->assertSame('en', $s['dc.language']);
    $this->assertStringContainsString('voluntary guardrails for high-risk artificial intelligence', $s['dc.description']);
    $this->assertContains('Cybersecurity', $s['dc.subject']);
    $this->assertContains('Artificial Intelligence', $s['dc.subject']);
    $this->assertArrayNotHasKey('dc.rights', $s, 'Extractor must NEVER guess dc.rights when no explicit licence appears.');

    // Japanese script detection + explicit CC-BY-4.0 licence detection.
    $jpText = "人工知能ガバナンスガイドライン\n経済産業省 2023年発行\n本ガイドラインは、安全なAI開発のための原則を定めています。Licensed under CC-BY-4.0.";
    $jpResult = $extractor->extract($jpText, [], NULL, []);
    $this->assertSame('ja', $jpResult['suggested']['dc.language']);
    $this->assertSame('2023', $jpResult['suggested']['dc.date']);
    $this->assertSame('CC-BY-4.0', $jpResult['suggested']['dc.rights']);
  }

  /**
   * Tests ingest auto-fill, missing-field queue pills/filtering/sorting, and inline editorial overrides.
   */
  public function testAutoFillQueueMissingFieldsSortingAndInlineReviewEdit(): void {
    $account = $this->activateEditor();
    /** @var \Drupal\policy_evidence_interface\Service\EvidenceIngestService $ingest */
    $ingest = $this->container->get('policy_evidence_interface.ingest');
    /** @var \Drupal\policy_evidence_interface\Service\EvidenceReviewService $review */
    $review = $this->container->get('policy_evidence_interface.review');

    $subj = Term::create(['vid' => 'subjects', 'name' => 'Cybersecurity']);
    $subj->save();

    // 1. Ingest a real fixture PDF with NO manual title/language/summary — verify auto-fill populates draft.
    $fixturePdf = dirname(__DIR__, 2) . '/fixtures/three-pages.pdf';
    $autoRes = $ingest->ingest([
      'source_id' => 'autofill-pdf-1',
      'source_url' => 'https://example.gov.au/docs/2025_cyber_guide.pdf',
      'local_pdf_path' => $fixturePdf,
      'pdf_retention' => 'extract_and_delete',
    ], $account);
    $this->assertTrue($autoRes['ok']);
    $autoNid = (int) $autoRes['nid'];
    $this->assertNotEmpty($autoRes['auto_filled_fields']);
    $this->assertSame('2025', $autoRes['dublin_core']['dc.date']);

    // 2. Create a more complete draft so queue sorting & missing-field filtering have contrast.
    $fullRes = $ingest->ingest([
      'source_id' => 'complete-draft-2',
      'source_url' => 'https://example.gov.au/docs/complete-report',
      'fetch_remote' => FALSE,
      'metadata' => [
        'dc.title' => 'Complete Policy Brief',
        'dc.publisher' => 'Shape Policy',
        'dc.date' => '2026',
        'dc.description' => 'Full verified summary of the brief.',
        'dc.subject' => ['Cybersecurity'],
        'dc.rights' => 'CC-BY-4.0',
      ],
    ], $account);
    $fullNid = (int) $fullRes['nid'];

    // Queue filter by missing=rights returns only the draft missing rights.
    $missingRightsQueue = $review->listQueue('pending', 50, 'rights');
    $nidsMissingRights = array_column($missingRightsQueue, 'nid');
    $this->assertContains($autoNid, $nidsMissingRights);
    $this->assertNotContains($fullNid, $nidsMissingRights);

    // Queue sorted by qa_score ASC puts lower-scoring draft first.
    $sortedAsc = $review->listQueue('pending', 50, NULL, 'qa_score', 'asc');
    $this->assertSame($autoNid, $sortedAsc[0]['nid']);

    // 3. Editor overrides auto-filled title, publisher, summary & rights inline.
    $editRes = $review->applyInlineEdits($autoNid, [
      'dc.title' => 'Editor Verified Cyber Guide',
      'dc.publisher' => 'Australian Cyber Security Centre',
      'dc.description' => 'Human-edited summary verified against the original PDF.',
      'dc.rights' => 'CC-BY-4.0',
    ], $account, 'Verified auto-filled values.');
    $this->assertTrue($editRes['ok']);
    $this->assertNotContains('summary', $editRes['scorecard']['missing_fields']);
    $this->assertNotContains('rights', $editRes['scorecard']['missing_fields']);
    $this->assertNotContains('publisher', $editRes['scorecard']['missing_fields']);
  }

}
