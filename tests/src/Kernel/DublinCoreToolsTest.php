<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests Dublin Core normalization, explicit field mapping, and metadata writing.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class DublinCoreToolsTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createPublicationSchema();
  }

  /**
   * Tests GetDublinCoreMetadataTool returns DCMI metadata, attachments & citation.
   */
  public function testGetDublinCoreMetadataTool(): void {
    $subject = $this->createTerm('subjects', 'AI Governance');
    $pdf = $this->createPdfFileFromFixture('three-pages.pdf');

    $node = $this->createPublicationNode([
      'title' => 'National AI Safety Framework',
      'field_dc_creator' => ['Dr Jane Smith', 'Prof Alex Lee'],
      'field_dc_publisher' => 'Shape Policy Institute',
      'field_dc_date' => '2026-05-10',
      'field_dc_rights' => 'CC-BY-4.0',
      'field_dc_identifier' => ['https://doi.org/10.1234/ai-safety-2026'],
      'field_subjects' => [['target_id' => $subject->id()]],
      'field_pdf_file' => ['target_id' => $pdf->id()],
    ]);

    $this->config('policy_evidence_interface.settings')
      ->set('dublin_core.repository_name', 'Shape Policy Evidence Hub')
      ->save();

    $result = $this->runTool('policy_evidence_interface:get_dublin_core_metadata', [
      'nid' => (int) $node->id(),
    ]);

    $this->assertTrue($result->isSuccess());
    $record = $result->getContextValues()['record'];
    $dc = $record['dublin_core'];

    $this->assertSame('National AI Safety Framework', $dc['dc.title']);
    $this->assertSame(['Dr Jane Smith', 'Prof Alex Lee'], $dc['dc.creator']);
    $this->assertSame('Shape Policy Institute', $dc['dc.publisher']);
    $this->assertSame('2026-05-10', $dc['dc.date']);
    $this->assertSame('CC-BY-4.0', $dc['dc.rights']);
    $this->assertContains('AI Governance', $dc['dc.subject']);
    $this->assertCount(1, $record['attachments']);
    $this->assertStringContainsString('Dr Jane Smith & Prof Alex Lee (2026).', $record['citation']);
    $this->assertStringContainsString('https://doi.org/10.1234/ai-safety-2026', $record['citation']);
    $this->assertStringContainsString('Shape Policy Evidence Hub', $record['citation']);
  }

  /**
   * Tests explicit admin field mapping is strictly followed without guessing.
   */
  public function testExplicitFieldMappingIsStrictlyFollowed(): void {
    $this->ensureField('publication', 'field_custom_org', 'string', 'Custom Org', 1);
    $node = $this->createPublicationNode([
      'title' => 'Explicit Mapping Record',
      'field_dc_publisher' => 'Fallback Publisher Should Be Ignored',
      'field_custom_org' => 'Configured Publisher',
    ]);

    $this->config('policy_evidence_interface.settings')
      ->set('dublin_core.field_map.publisher', 'field_custom_org')
      ->save();

    /** @var \Drupal\policy_evidence_interface\Service\DublinCoreNormalizer $normalizer */
    $normalizer = $this->container->get('policy_evidence_interface.dublin_core_normalizer');
    $dc = $normalizer->normalize($node);
    $this->assertSame('Configured Publisher', $dc['dc.publisher']);
    $this->assertSame('field_custom_org', $normalizer->resolveFieldName($node, 'publisher'));

    // When the explicitly mapped field is empty, do NOT silently fall back.
    $node2 = $this->createPublicationNode([
      'title' => 'Empty Configured Field',
      'field_dc_publisher' => 'Fallback Publisher Should Be Ignored',
    ]);
    $dc2 = $normalizer->normalize($node2);
    $this->assertNull($dc2['dc.publisher']);
  }

  /**
   * Tests DublinCoreMetadataWriter and WriteDublinCoreMetadataTool access & updates.
   */
  public function testWriteDublinCoreMetadataEnforcesUpdateAccess(): void {
    $node = $this->createPublicationNode([
      'title' => 'Initial Draft Title',
      'field_dc_publisher' => 'Old Publisher',
    ]);

    // Standard viewer cannot update metadata.
    $viewer = $this->createUserWithPermissions(['access content']);
    /** @var \Drupal\policy_evidence_interface\Service\DublinCoreMetadataWriter $writer */
    $writer = $this->container->get('policy_evidence_interface.dublin_core_writer');
    $denied = $writer->updateMetadata((int) $node->id(), ['dc.publisher' => 'Hijacked'], $viewer);
    $this->assertFalse($denied['ok']);
    $this->assertStringContainsString('permission', $denied['error']);

    // Authorized editor with write policy evidence metadata + edit any publication.
    $editor = $this->createUserWithPermissions([
      'access content',
      'write policy evidence metadata',
      'edit any publication content',
    ]);
    $this->container->get('current_user')->setAccount($editor);

    $toolResult = $this->runTool('policy_evidence_interface:write_dublin_core_metadata', [
      'nid' => (int) $node->id(),
      'metadata' => [
        'dc.title' => 'Updated Policy Report',
        'dc.publisher' => 'ANU Tech Policy Design Institute',
        'dc.creator' => ['Author One', 'Author Two'],
        'dc.rights' => 'CC-BY-4.0',
      ],
      'revision_log' => 'Catalogued via MCP metadata tool',
    ]);

    $this->assertTrue($toolResult->isSuccess());
    $payload = $toolResult->getContextValues()['result'];
    $this->assertContains('dc.title', $payload['updated_terms']);
    $this->assertContains('dc.publisher', $payload['updated_terms']);
    $this->assertSame('Updated Policy Report', $payload['dublin_core']['dc.title']);
    $this->assertSame('ANU Tech Policy Design Institute', $payload['dublin_core']['dc.publisher']);
    $this->assertSame(['Author One', 'Author Two'], $payload['dublin_core']['dc.creator']);
  }

}
