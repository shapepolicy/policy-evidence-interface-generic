<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\policy_evidence_interface\Form\PolicyEvidenceInterfaceSettingsForm;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests standardized Dublin Core metadata output, field mapping, and citations.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class DublinCoreMetadataTest extends PolicyEvidenceKernelTestBase {

  /**
   * Sets up a Dublin Core-style "publication" bundle for kernel testing.
   */
  private function createPublicationBundle(): void {
    $this->createContentType(['type' => 'publication', 'name' => 'Publication']);
    Vocabulary::create(['vid' => 'subjects', 'name' => 'Subjects'])->save();

    $stringFields = [
      'field_authors' => FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
      'field_publisher' => 1,
      'field_publication_date' => 1,
      'field_licence' => 1,
      'field_identifiers' => FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
      'field_source_url' => 1,
      'field_language' => 1,
      'field_custom_org' => 1,
    ];
    foreach ($stringFields as $name => $cardinality) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => 'string',
        'cardinality' => $cardinality,
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'bundle' => 'publication',
      ])->save();
    }

    $this->createEntityReferenceField(
      'node',
      'publication',
      'field_subjects',
      'Subjects',
      'taxonomy_term',
      'default',
      ['target_bundles' => ['subjects' => 'subjects']],
      FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
    );

    FieldStorageConfig::create([
      'field_name' => 'field_pdf_file',
      'entity_type' => 'node',
      'type' => 'file',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_pdf_file',
      'entity_type' => 'node',
      'bundle' => 'publication',
    ])->save();
  }

  /**
   * Tests get_node returns normalized Dublin Core terms, attachments, and citation.
   */
  public function testGetNodeReturnsDublinCoreMetadataAndCitation(): void {
    $this->createPublicationBundle();
    $this->config('system.site')->set('name', 'ANU Policy Dev')->save();

    $subj1 = Term::create(['vid' => 'subjects', 'name' => 'Cybersecurity']);
    $subj1->save();
    $subj2 = Term::create(['vid' => 'subjects', 'name' => 'Critical Infrastructure']);
    $subj2->save();

    $source = __DIR__ . '/../../fixtures/three-pages.pdf';
    $file = \Drupal::service('file.repository')->writeData(file_get_contents($source), 'public://soci-rules.pdf');

    $node = Node::create([
      'type' => 'publication',
      'title' => 'Security of Critical Infrastructure Rules',
      'uid' => $this->reader->id(),
      'status' => 1,
      'body' => ['value' => '<p>Risk management program rules for critical infrastructure.</p>'],
      'field_authors' => ['Australian Parliament House'],
      'field_publisher' => 'Australian Parliament House',
      'field_publication_date' => '2022',
      'field_subjects' => [$subj1->id(), $subj2->id()],
      'field_licence' => 'CC-BY-4.0',
      'field_identifiers' => ['AusCyber_123', 'hdl:1885/280468'],
      'field_source_url' => 'https://openresearch-repository.anu.edu.au/items/test',
      'field_language' => 'en',
      'field_pdf_file' => ['target_id' => $file->id()],
    ]);
    $node->save();

    $result = $this->runTool('get_node', ['nid' => $node->id()]);

    $this->assertArrayHasKey('dublin_core', $result);
    $dc = $result['dublin_core'];

    $this->assertSame('Security of Critical Infrastructure Rules', $dc['dc.title']);
    $this->assertSame(['Australian Parliament House'], $dc['dc.creator']);
    $this->assertSame('Australian Parliament House', $dc['dc.publisher']);
    $this->assertSame('2022', $dc['dc.date']);
    $this->assertSame('Risk management program rules for critical infrastructure.', $dc['dc.description']);
    // Taxonomy references must be resolved to human-readable labels, not numeric IDs.
    $this->assertSame(['Cybersecurity', 'Critical Infrastructure'], $dc['dc.subject']);
    $this->assertSame(['Publication'], $dc['dc.type']);
    $this->assertContains('application/pdf', $dc['dc.format']);
    $this->assertContains('hdl:1885/280468', $dc['dc.identifier']);
    $this->assertSame('https://openresearch-repository.anu.edu.au/items/test', $dc['dc.source']);
    $this->assertSame('en', $dc['dc.language']);
    $this->assertSame('CC-BY-4.0', $dc['dc.rights']);

    // Structured attachment metadata with no server path leak.
    $this->assertCount(1, $result['attachments']);
    $this->assertSame('soci-rules.pdf', $result['attachments'][0]['filename']);
    $this->assertSame('application/pdf', $result['attachments'][0]['mime_type']);
    $this->assertArrayNotHasKey('full_path', $result['attachments'][0]);

    // Formatted citation credits creator, year, title, handle, and repository.
    $this->assertStringContainsString('Australian Parliament House (2022).', $result['citation']);
    $this->assertStringContainsString('hdl:1885/280468.', $result['citation']);
    $this->assertStringContainsString('Available via ANU Policy Dev:', $result['citation']);
  }

  /**
   * Tests that custom Drupal field mappings in config override defaults.
   */
  public function testCustomFieldMappingConfigIsRespected(): void {
    $this->createPublicationBundle();

    $this->config('policy_evidence_interface.settings')
      ->set('dublin_core.field_map.publisher', 'field_custom_org')
      ->set('dublin_core.repository_name', 'Custom Policy Repo')
      ->save();

    $node = Node::create([
      'type' => 'publication',
      'title' => 'Custom Mapped Publication',
      'uid' => $this->reader->id(),
      'status' => 1,
      'field_custom_org' => 'Tech Policy Institute',
    ]);
    $node->save();

    $result = $this->runTool('get_node', ['nid' => $node->id()]);

    $this->assertSame('Tech Policy Institute', $result['dublin_core']['dc.publisher']);
    $this->assertStringContainsString('Available via Custom Policy Repo:', $result['citation']);
  }

  /**
   * Tests search_nodes includes Dublin Core summary metadata and citation.
   */
  public function testSearchNodesIncludesDublinCoreSummary(): void {
    $this->createPublicationBundle();

    $node = Node::create([
      'type' => 'publication',
      'title' => 'AI Governance Framework',
      'uid' => $this->reader->id(),
      'status' => 1,
      'field_authors' => ['Policy Commission'],
      'field_publisher' => 'Policy Commission',
      'field_publication_date' => '2024',
    ]);
    $node->save();

    $result = $this->runTool('search_nodes', ['keyword' => 'Governance', 'content_type' => 'publication']);

    $this->assertSame(1, $result['total']);
    $hit = $result['results'][0];
    $this->assertSame(['Policy Commission'], $hit['dublin_core']['dc.creator']);
    $this->assertSame('2024', $hit['dublin_core']['dc.date']);
    $this->assertStringContainsString('Policy Commission (2024). AI Governance Framework.', $hit['citation']);
  }

  /**
   * Tests that Dublin Core mapping settings round-trip through the admin form.
   */
  public function testSettingsFormSavesDublinCoreMapping(): void {
    $form_state = (new FormState())->setValues([
      'disallow_tag_ids' => '',
      'rate_limit' => [
        'enabled' => 1,
        'global' => ['limit' => 20, 'window_seconds' => 60],
        'tools' => array_fill_keys(self::CORE_TOOLS, ['limit' => 5]),
      ],
      'dublin_core' => [
        'repository_name' => 'Shape Policy Library',
        'field_map' => [
          'creator' => 'field_dc_creator',
          'publisher' => 'field_dc_publisher',
        ],
      ],
    ]);

    \Drupal::formBuilder()->submitForm(PolicyEvidenceInterfaceSettingsForm::class, $form_state);

    $this->assertSame([], $form_state->getErrors());
    $config = $this->config('policy_evidence_interface.settings');
    $this->assertSame('Shape Policy Library', $config->get('dublin_core.repository_name'));
    $this->assertSame('field_dc_creator', $config->get('dublin_core.field_map.creator'));
    $this->assertSame('field_dc_publisher', $config->get('dublin_core.field_map.publisher'));
  }

}
