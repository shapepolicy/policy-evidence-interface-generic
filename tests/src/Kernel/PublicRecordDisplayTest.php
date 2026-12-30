<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\Core\Entity\Entity\EntityViewMode;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests persona-ordered public record rendering and search_index exposure.
 *
 * Ensures that published records always render reader-facing Dublin Core
 * metadata in priority order, suppress the misleading "By admin" byline,
 * never leak internal ingest notes or unverified PDFs, and expose descriptions,
 * subjects, and publishers to Drupal's search_index view mode.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class PublicRecordDisplayTest extends PolicyEvidenceKernelTestBase {

  /**
   * Tests public record page output, field ordering, and internal/PDF isolation.
   */
  public function testPublicRecordRendersPersonaOrderedDetailsAndHidesInternalFields(): void {
    /** @var \Drupal\policy_evidence_interface\Service\PublicationSchemaInstaller $installer */
    $installer = $this->container->get('policy_evidence_interface.schema_installer');
    $installer->ensureSchema();

    // 1. "By admin" submitted byline must be disabled on publications.
    $nodeType = NodeType::load('publication');
    $this->assertNotNull($nodeType);
    $this->assertFalse($nodeType->displaySubmitted(), 'Publication content type must hide author/submitted byline.');

    $subjectCyber = Term::create(['vid' => 'subjects', 'name' => 'Online Harms']);
    $subjectCyber->save();
    $jurisdictionAu = Term::create(['vid' => 'jurisdictions', 'name' => 'Australia']);
    $jurisdictionAu->save();
    $typePolicy = Term::create(['vid' => 'resource_types', 'name' => 'Regulatory Instrument']);
    $typePolicy->save();

    $pdf = $this->createPdfFileFromFixture('three-pages.pdf');

    $node = $this->createPublicationNode([
      'type' => 'publication',
      'title' => 'National Digital Safety Framework',
      'field_dc_publisher' => 'Department of Infrastructure',
      'field_dc_creator' => ['Dr. Elena Vance'],
      'field_dc_date' => '2025-11',
      'field_dc_description' => 'Comprehensive review of algorithmic transparency and platform risk assessments.',
      'field_dc_subject' => [['target_id' => $subjectCyber->id()]],
      'field_dc_coverage' => [['target_id' => $jurisdictionAu->id()]],
      'field_dc_type' => [['target_id' => $typePolicy->id()]],
      'field_dc_language' => 'en',
      'field_dc_source' => 'https://example.gov.au/reports/digital-safety-2025',
      'field_dc_identifier' => ['http://hdl.handle.net/1885/999001', 'AusSafe_42'],
      'field_dc_provenance' => ['Harvested from partner repository on 2026-12-30.'],
      'field_pdf_file' => ['target_id' => $pdf->id()],
      'field_ingest_notes' => 'INTERNAL_EDITORIAL_NOTE_MUST_NOT_LEAK',
      'field_ingest_extracted_text' => 'INTERNAL_EXTRACTED_TEXT_MUST_NOT_LEAK',
      'field_ingest_source_id' => 'internal-source-id-999',
    ]);

    $viewBuilder = $this->container->get('entity_type.manager')->getViewBuilder('node');
    /** @var \Drupal\Core\Render\RendererInterface $renderer */
    $renderer = $this->container->get('renderer');

    // Render full public view with blank dc.rights (metadata-only).
    $build = $viewBuilder->view($node, 'full');
    $html = (string) $renderer->renderInIsolation($build);

    // Essential reader details must be visible.
    $this->assertStringContainsString('Publisher', $html);
    $this->assertStringContainsString('Department of Infrastructure', $html);
    $this->assertStringContainsString('Author / Creator', $html);
    $this->assertStringContainsString('Dr. Elena Vance', $html);
    $this->assertStringContainsString('Publication Date', $html);
    $this->assertStringContainsString('2025-11', $html);
    $this->assertStringContainsString('Licence / Rights', $html);
    $this->assertStringContainsString('Metadata only — reuse licence not yet verified', $html);
    $this->assertStringContainsString('Summary', $html);
    $this->assertStringContainsString('algorithmic transparency and platform risk assessments', $html);
    $this->assertStringContainsString('Subjects', $html);
    $this->assertStringContainsString('Online Harms', $html);
    $this->assertStringContainsString('Jurisdiction', $html);
    $this->assertStringContainsString('Australia', $html);
    $this->assertStringContainsString('English (en)', $html);
    $this->assertStringContainsString('Primary Source', $html);
    $this->assertStringContainsString('href="https://example.gov.au/reports/digital-safety-2025"', $html);
    $this->assertStringContainsString('href="http://hdl.handle.net/1885/999001"', $html);
    $this->assertStringContainsString('Suggested Citation', $html);

    // Persona-driven order: Authority/Rights -> Summary -> Topics -> Citation.
    $posPublisher = strpos($html, 'Department of Infrastructure');
    $posSummary = strpos($html, 'algorithmic transparency');
    $posSubjects = strpos($html, 'Online Harms');
    $posCitation = strpos($html, 'Suggested Citation');
    $this->assertNotFalse($posPublisher);
    $this->assertNotFalse($posSummary);
    $this->assertNotFalse($posSubjects);
    $this->assertNotFalse($posCitation);
    $this->assertLessThan($posSummary, $posPublisher, 'Publisher/authority strip must appear before Summary.');
    $this->assertLessThan($posSubjects, $posSummary, 'Summary must appear before Topics/Subjects.');
    $this->assertLessThan($posCitation, $posSubjects, 'Topics/Subjects must appear before Suggested Citation.');

    // Internal ingest fields and unverified PDFs must NEVER leak publicly.
    $this->assertStringNotContainsString('INTERNAL_EDITORIAL_NOTE_MUST_NOT_LEAK', $html);
    $this->assertStringNotContainsString('INTERNAL_EXTRACTED_TEXT_MUST_NOT_LEAK', $html);
    $this->assertStringNotContainsString('internal-source-id-999', $html);
    $this->assertStringNotContainsString('Download PDF', $html, 'PDF must stay hidden while dc.rights is blank.');
    $this->assertStringContainsString('No PDF is hosted on this page', $html);

    // Once dc.rights is verified and retention is store_and_attach, PDF link appears.
    $this->config('policy_evidence_interface.settings')
      ->set('ingest.pdf_retention', 'store_and_attach')
      ->save();
    $node->set('field_dc_rights', 'CC-BY-4.0');
    $node->save();

    $verifiedHtml = (string) $renderer->renderInIsolation($viewBuilder->view($node, 'full'));
    $this->assertStringContainsString('CC-BY-4.0', $verifiedHtml);
    $this->assertStringNotContainsString('Metadata only — reuse licence not yet verified', $verifiedHtml);
    $this->assertStringContainsString('Download PDF (three-pages.pdf)', $verifiedHtml);
  }

  /**
   * Tests search_index view display exposes descriptions, subjects & publishers.
   */
  public function testSearchIndexViewModeExposesSearchableMetadataOnly(): void {
    // Create the node.search_index view mode (normally provided by search_node).
    if (!EntityViewMode::load('node.search_index')) {
      EntityViewMode::create([
        'id' => 'node.search_index',
        'label' => 'Search index',
        'targetEntityType' => 'node',
      ])->save();
    }

    /** @var \Drupal\policy_evidence_interface\Service\PublicationSchemaInstaller $installer */
    $installer = $this->container->get('policy_evidence_interface.schema_installer');
    $installer->ensureSchema();

    $subject = Term::create(['vid' => 'subjects', 'name' => 'Biometric Governance']);
    $subject->save();

    $node = $this->createPublicationNode([
      'type' => 'publication',
      'title' => 'Statutory Review 2026',
      'field_dc_description' => 'Evaluates facial recognition safeguards across public transport.',
      'field_dc_publisher' => 'Office of the Australian Information Commissioner',
      'field_dc_creator' => ['Policy Review Panel'],
      'field_dc_subject' => [['target_id' => $subject->id()]],
      'field_ingest_notes' => 'SECRET_INGEST_NOTE_NOT_INDEXED',
      'field_ingest_extracted_text' => 'SECRET_RAW_TEXT_NOT_INDEXED',
    ]);

    $viewBuilder = $this->container->get('entity_type.manager')->getViewBuilder('node');
    /** @var \Drupal\Core\Render\RendererInterface $renderer */
    $renderer = $this->container->get('renderer');

    $indexedHtml = (string) $renderer->renderInIsolation($viewBuilder->view($node, 'search_index'));

    // Descriptions, subjects, publishers, and creators must be indexed.
    $this->assertStringContainsString('facial recognition safeguards', $indexedHtml);
    $this->assertStringContainsString('Biometric Governance', $indexedHtml);
    $this->assertStringContainsString('Office of the Australian Information Commissioner', $indexedHtml);
    $this->assertStringContainsString('Policy Review Panel', $indexedHtml);

    // Internal notes and UI boilerplate must NOT pollute search_index.
    $this->assertStringNotContainsString('SECRET_INGEST_NOTE_NOT_INDEXED', $indexedHtml);
    $this->assertStringNotContainsString('SECRET_RAW_TEXT_NOT_INDEXED', $indexedHtml);
    $this->assertStringNotContainsString('Suggested Citation', $indexedHtml);
  }

}
