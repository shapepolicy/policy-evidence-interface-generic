<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests plain EvidenceSearchService and SearchEvidenceTool adapter.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class SearchEvidenceTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createPublicationSchema('publication');
    $this->createPublicationSchema('brief');
  }

  /**
   * Tests keyword, bundle, limit, and Dublin Core enrichment in search results.
   */
  public function testSearchFiltersAndEnrichesWithDublinCore(): void {
    $this->createPublicationNode([
      'type' => 'publication',
      'title' => 'Cybersecurity Critical Infrastructure Review',
      'field_dc_creator' => ['Policy Analyst'],
      'field_dc_date' => '2025',
    ]);
    $this->createPublicationNode([
      'type' => 'brief',
      'title' => 'Cybersecurity Quick Brief',
    ]);
    $this->createPublicationNode([
      'type' => 'publication',
      'title' => 'Cybersecurity Unpublished Draft',
      'status' => 0,
    ]);

    $allCyber = $this->runTool('policy_evidence_interface:search_evidence', [
      'query' => 'Cybersecurity',
      'limit' => 10,
    ]);
    $this->assertTrue($allCyber->isSuccess());
    $vals = $allCyber->getContextValues();
    $this->assertSame(2, $vals['total']);

    $pubsOnly = $this->runTool('policy_evidence_interface:search_evidence', [
      'query' => 'Cybersecurity',
      'type' => 'publication',
      'limit' => 10,
    ]);
    $pubVals = $pubsOnly->getContextValues();
    $this->assertSame(1, $pubVals['total']);
    $this->assertSame('Cybersecurity Critical Infrastructure Review', $pubVals['results'][0]['title']);
    $this->assertSame(['Policy Analyst'], $pubVals['results'][0]['dublin_core']['dc.creator']);
    $this->assertStringContainsString('Policy Analyst (2025).', $pubVals['results'][0]['citation']);
  }

  /**
   * Tests searching across descriptions, subjects, publishers & creators while excluding hidden fields.
   */
  public function testSearchMatchesMetadataFieldsAndExcludesInternalNotes(): void {
    $this->config('policy_evidence_interface.settings')
      ->set('content_policy.hidden_fields', ['field_internal_notes'])
      ->save();

    $privacySubject = Term::create(['vid' => 'subjects', 'name' => 'Biometric Privacy']);
    $privacySubject->save();

    $node = $this->createPublicationNode([
      'type' => 'publication',
      'title' => 'Act on Personal Data Protection',
      'field_dc_description' => 'Establishes algorithmic accountability and consent safeguards for digital platforms.',
      'field_dc_publisher' => 'Monetary Authority of Singapore',
      'field_dc_creator' => ['Dr. Priya Subramanian'],
      'field_subjects' => [['target_id' => $privacySubject->id()]],
      'field_internal_notes' => 'confidentialrevieweronlytoken999',
    ]);

    // 1. Match term appearing ONLY in description.
    $byDesc = $this->runTool('policy_evidence_interface:search_evidence', ['query' => 'algorithmic accountability']);
    $this->assertTrue($byDesc->isSuccess());
    $this->assertSame(1, $byDesc->getContextValues()['total']);
    $this->assertSame((int) $node->id(), $byDesc->getContextValues()['results'][0]['nid']);

    // 2. Match term appearing ONLY in subject taxonomy term.
    $bySubject = $this->runTool('policy_evidence_interface:search_evidence', ['query' => 'Biometric Privacy']);
    $this->assertTrue($bySubject->isSuccess());
    $this->assertSame(1, $bySubject->getContextValues()['total']);
    $this->assertSame((int) $node->id(), $bySubject->getContextValues()['results'][0]['nid']);

    // 3. Match term appearing ONLY in publisher.
    $byPublisher = $this->runTool('policy_evidence_interface:search_evidence', ['query' => 'Monetary Authority of Singapore']);
    $this->assertTrue($byPublisher->isSuccess());
    $this->assertSame(1, $byPublisher->getContextValues()['total']);
    $this->assertSame((int) $node->id(), $byPublisher->getContextValues()['results'][0]['nid']);

    // 4. Match term appearing ONLY in creator.
    $byCreator = $this->runTool('policy_evidence_interface:search_evidence', ['query' => 'Subramanian']);
    $this->assertTrue($byCreator->isSuccess());
    $this->assertSame(1, $byCreator->getContextValues()['total']);

    // 5. Match multi-token query spanning subject + publisher.
    $crossField = $this->runTool('policy_evidence_interface:search_evidence', ['query' => 'Biometric Singapore']);
    $this->assertTrue($crossField->isSuccess());
    $this->assertSame(1, $crossField->getContextValues()['total']);

    // 6. Hidden/internal fields must NEVER match public search.
    $byHidden = $this->runTool('policy_evidence_interface:search_evidence', ['query' => 'confidentialrevieweronlytoken999']);
    $this->assertTrue($byHidden->isSuccess());
    $this->assertSame(0, $byHidden->getContextValues()['total']);
  }

}
