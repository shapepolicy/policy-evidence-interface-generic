<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests plain PdfReaderService and its thin ReadNodePdfTool adapter.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class PdfReaderServiceTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createPublicationSchema();
  }

  /**
   * Tests page extraction, page selection, and Drupal cache hits.
   */
  public function testReadPagesAndCaching(): void {
    $file = $this->createPdfFileFromFixture('three-pages.pdf');
    $node = $this->createPublicationNode([
      'title' => 'Three Page Policy Brief',
      'field_dc_rights' => 'CC-BY-4.0',
      'field_pdf_file' => ['target_id' => $file->id()],
    ]);

    /** @var \Drupal\policy_evidence_interface\Service\PdfReaderService $service */
    $service = $this->container->get('policy_evidence_interface.pdf_reader');

    $first = $service->readPage((int) $node->id(), 1);
    $this->assertTrue($first['ok']);
    $this->assertFalse($first['cached']);
    $this->assertSame(3, $first['total_pages']);
    $this->assertSame(1, $first['page']);
    $this->assertNotEmpty($first['text']);
    $this->assertArrayNotHasKey('full_path', $first);

    // Second read should come from Drupal's cache without re-parsing.
    $second = $service->readPage((int) $node->id(), 2);
    $this->assertTrue($second['ok']);
    $this->assertTrue($second['cached']);
    $this->assertSame(2, $second['page']);

    // Thin Tool API adapter returns matching output values.
    $toolResult = $this->runTool('policy_evidence_interface:read_node_pdf', [
      'nid' => (int) $node->id(),
      'page_start' => 3,
    ]);
    $this->assertTrue($toolResult->isSuccess());
    $values = $toolResult->getContextValues();
    $this->assertSame(3, $values['page']);
    $this->assertSame(3, $values['total_pages']);
    $this->assertTrue($values['cached']);
  }

  /**
   * Tests error handling for out-of-range page, missing PDF, broken & non-text PDFs.
   */
  public function testErrorCases(): void {
    /** @var \Drupal\policy_evidence_interface\Service\PdfReaderService $service */
    $service = $this->container->get('policy_evidence_interface.pdf_reader');

    $noPdfNode = $this->createPublicationNode([
      'title' => 'No Attachment',
      'field_dc_rights' => 'CC-BY-4.0',
    ]);
    $resNoPdf = $service->readPage((int) $noPdfNode->id(), 1);
    $this->assertFalse($resNoPdf['ok']);
    $this->assertSame("Node {$noPdfNode->id()} has no PDF file attached.", $resNoPdf['error']);

    $threePageFile = $this->createPdfFileFromFixture('three-pages.pdf');
    $threePageNode = $this->createPublicationNode([
      'title' => 'Range Test',
      'field_dc_rights' => 'CC-BY-4.0',
      'field_pdf_file' => ['target_id' => $threePageFile->id()],
    ]);
    $outOfRange = $service->readPage((int) $threePageNode->id(), 99);
    $this->assertFalse($outOfRange['ok']);
    $this->assertStringContainsString('out of range', $outOfRange['error']);

    $brokenFile = $this->createPdfFileFromFixture('broken.pdf');
    $brokenNode = $this->createPublicationNode([
      'title' => 'Broken PDF',
      'field_dc_rights' => 'CC-BY-4.0',
      'field_pdf_file' => ['target_id' => $brokenFile->id()],
    ]);
    $brokenRes = $service->readPage((int) $brokenNode->id(), 1);
    $this->assertFalse($brokenRes['ok']);
    $this->assertStringContainsString('Failed to parse PDF', $brokenRes['error']);

    $numbersFile = $this->createPdfFileFromFixture('numbers-only.pdf');
    $numbersNode = $this->createPublicationNode([
      'title' => 'Numbers Only PDF',
      'field_dc_rights' => 'CC-BY-4.0',
      'field_pdf_file' => ['target_id' => $numbersFile->id()],
    ]);
    $numbersRes = $service->readPage((int) $numbersNode->id(), 1);
    $this->assertFalse($numbersRes['ok']);
    $this->assertStringContainsString('non-extractable text', $numbersRes['error']);
  }

}
