<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests plain EvidenceSearchService (keyword, facets, strict/permissive) and SearchEvidenceTool.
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

  /**
   * Tests faceted filters (subject, publisher, year, rights_status), strict vs permissive, and facet counts.
   */
  public function testFacetedFiltersStrictPermissiveAndAvailableFacets(): void {
    /** @var \Drupal\policy_evidence_interface\Service\EvidenceSearchService $search */
    $search = $this->container->get('policy_evidence_interface.evidence_search');

    $cyber = Term::create(['vid' => 'subjects', 'name' => 'Cybersecurity']);
    $cyber->save();
    $ai = Term::create(['vid' => 'subjects', 'name' => 'AI Governance']);
    $ai->save();

    $n1 = $this->createPublicationNode([
      'type' => 'publication',
      'title' => 'Australian Critical Infrastructure Rules',
      'field_dc_publisher' => 'Australian Parliament House',
      'field_dc_date' => '2022',
      'field_dc_rights' => 'CC-BY-4.0',
      'field_subjects' => [['target_id' => $cyber->id()]],
    ]);
    $n2 = $this->createPublicationNode([
      'type' => 'publication',
      'title' => 'Singapore AI Risk Guidelines',
      'field_dc_publisher' => 'Monetary Authority of Singapore',
      'field_dc_date' => '2024',
      'field_dc_rights' => '',
      'field_subjects' => [['target_id' => $ai->id()]],
    ]);
    // Unpublished draft must NEVER appear in filters or facet counts.
    $this->createPublicationNode([
      'type' => 'publication',
      'title' => 'Draft Unpublished AI Strategy',
      'field_dc_publisher' => 'Secret Draft Agency',
      'field_dc_date' => '2026',
      'field_subjects' => [['target_id' => $ai->id()]],
      'status' => 0,
    ]);

    // Filter by subject + year.
    $bySubjYear = $search->search('', 'publication', 10, NULL, [
      'subject' => 'Cybersecurity',
      'year' => '2022',
    ]);
    $this->assertSame(1, $bySubjYear['total_matched']);
    $this->assertSame((int) $n1->id(), $bySubjYear['results'][0]['nid']);

    // Filter by publisher via MCP tool adapter too.
    $byPubTool = $this->runTool('policy_evidence_interface:search_evidence', [
      'publisher' => 'Monetary Authority of Singapore',
      'rights_status' => 'metadata_only',
    ]);
    $this->assertTrue($byPubTool->isSuccess());
    $this->assertSame(1, $byPubTool->getContextValues()['total']);
    $this->assertSame((int) $n2->id(), $byPubTool->getContextValues()['results'][0]['nid']);

    // Filter by explicit verified rights.
    $verifiedOnly = $search->search('', 'publication', 10, NULL, ['rights_status' => 'verified']);
    $this->assertSame(1, $verifiedOnly['total_matched']);
    $this->assertSame((int) $n1->id(), $verifiedOnly['results'][0]['nid']);

    // Strict vs Permissive mode for multi-word query with one unmatched word.
    $strict = $search->search('Infrastructure NonExistentTokenXYZ', 'publication', 10, NULL, ['match_mode' => 'strict']);
    $this->assertSame(0, $strict['total_matched']);

    $permissive = $search->search('Infrastructure NonExistentTokenXYZ', 'publication', 10, NULL, ['match_mode' => 'permissive']);
    $this->assertSame(1, $permissive['total_matched']);
    $this->assertSame((int) $n1->id(), $permissive['results'][0]['nid']);

    // Live available facet counts exclude unpublished drafts.
    $facets = $search->getAvailableFacets('publication');
    $this->assertSame(2, $facets['total_records']);
    $this->assertSame(1, $facets['subjects']['Cybersecurity']);
    $this->assertSame(1, $facets['subjects']['AI Governance']);
    $this->assertArrayNotHasKey('Secret Draft Agency', $facets['publishers']);
    $this->assertSame(1, $facets['rights_status']['verified']);
    $this->assertSame(1, $facets['rights_status']['metadata_only']);
  }

}
