<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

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

}
