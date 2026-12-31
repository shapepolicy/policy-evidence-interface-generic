<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests CSV (UTF-8 BOM / Excel-safe), BibTeX, and RIS bulk evidence exports.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class EvidenceExportTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createPublicationSchema('publication');
  }

  /**
   * Tests CSV, BibTeX, and RIS output quality, Unicode handling, formula safety, and draft exclusion.
   */
  public function testCsvBibtexAndRisExportsRespectAccessAndFormatting(): void {
    /** @var \Drupal\policy_evidence_interface\Service\EvidenceSearchService $search */
    $search = $this->container->get('policy_evidence_interface.evidence_search');
    /** @var \Drupal\policy_evidence_interface\Service\EvidenceExportService $exporter */
    $exporter = $this->container->get('policy_evidence_interface.export');

    $subjCyber = Term::create(['vid' => 'subjects', 'name' => 'Cybersecurity']);
    $subjCyber->save();

    $this->createPublicationNode([
      'type' => 'publication',
      'title' => 'Cybersecurity & AI Guidelines (日本語テスト)',
      'field_dc_creator' => ['Dr. Priya Subramanian', 'Liam Gallagher'],
      'field_dc_publisher' => 'Monetary Authority & Partners',
      'field_dc_date' => '2024-06',
      'field_dc_description' => 'Evaluates 100% of platform obligations & risk controls.',
      'field_dc_rights' => 'CC-BY-4.0',
      'field_dc_identifier' => ['https://doi.org/10.1234/pei.2024.01'],
      'field_subjects' => [['target_id' => $subjCyber->id()]],
      'field_internal_notes' => 'SECRET_INTERNAL_EXPORT_LEAK_CHECK',
    ]);
    // Record with blank rights and formula-injection-like title prefix.
    $this->createPublicationNode([
      'type' => 'publication',
      'title' => '=HYPERLINK("https://evil.example","Click")',
      'field_dc_publisher' => 'Test Agency',
      'field_dc_date' => '2023',
      'field_dc_rights' => '',
      'field_subjects' => [['target_id' => $subjCyber->id()]],
    ]);
    // Unpublished draft must NEVER appear in exported files.
    $this->createPublicationNode([
      'type' => 'publication',
      'title' => '[Draft] Must Never Export',
      'field_subjects' => [['target_id' => $subjCyber->id()]],
      'status' => 0,
    ]);

    $result = $search->search('', 'publication', 50, NULL, ['subject' => 'Cybersecurity']);
    $this->assertSame(2, $result['total_matched']);

    // 1. CSV export: UTF-8 BOM, Excel headers, Unicode intact, formula neutralized, no draft/internal notes.
    $csvExport = $exporter->export($result['results'], 'csv');
    $this->assertSame('csv', $csvExport['format']);
    $this->assertStringStartsWith("\xEF\xBB\xBF", $csvExport['content'], 'CSV must begin with UTF-8 BOM for Excel.');
    $this->assertStringContainsString('NID,Title,Creators,Publisher,"Publication Date"', $csvExport['content']);
    $this->assertStringContainsString('日本語テスト', $csvExport['content']);
    $this->assertStringContainsString('CC-BY-4.0', $csvExport['content']);
    $this->assertStringContainsString('Metadata only — licence unverified', $csvExport['content']);
    $this->assertStringContainsString("'=HYPERLINK", $csvExport['content'], 'CSV formula injection must be neutralized.');
    $this->assertStringNotContainsString('[Draft] Must Never Export', $csvExport['content']);
    $this->assertStringNotContainsString('SECRET_INTERNAL_EXPORT_LEAK_CHECK', $csvExport['content']);

    // 2. BibTeX export: valid @techreport blocks, escaped &, %, DOI, rights note.
    $bibExport = $exporter->export($result['results'], 'bibtex');
    $this->assertSame('bibtex', $bibExport['format']);
    $this->assertStringContainsString('@techreport{', $bibExport['content']);
    $this->assertStringContainsString('Cybersecurity \\& AI Guidelines (日本語テスト)', $bibExport['content']);
    $this->assertStringContainsString('100\\%', $bibExport['content']);
    $this->assertStringContainsString('doi = {10.1234/pei.2024.01}', $bibExport['content']);
    $this->assertStringContainsString('Licence / Rights: CC-BY-4.0', $bibExport['content']);
    $this->assertStringNotContainsString('[Draft] Must Never Export', $bibExport['content']);

    // 3. RIS export: standard TY/TI/AU/PB/PY/KW/DO/N1/ER tags with CRLF endings.
    $risExport = $exporter->export($result['results'], 'ris');
    $this->assertSame('ris', $risExport['format']);
    $this->assertStringContainsString("TY  - RPRT\r\n", $risExport['content']);
    $this->assertStringContainsString("AU  - Dr. Priya Subramanian\r\n", $risExport['content']);
    $this->assertStringContainsString("AU  - Liam Gallagher\r\n", $risExport['content']);
    $this->assertStringContainsString("KW  - Cybersecurity\r\n", $risExport['content']);
    $this->assertStringContainsString("DO  - 10.1234/pei.2024.01\r\n", $risExport['content']);
    $this->assertStringContainsString("ER  - \r\n", $risExport['content']);
    $this->assertStringNotContainsString('[Draft] Must Never Export', $risExport['content']);
  }

}
