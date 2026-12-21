<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\policy_evidence_interface\Form\PolicyEvidenceInterfaceSettingsForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests mcp_server ResourceProvider plugins and the module settings form.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class McpResourcesAndSettingsTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createPublicationSchema();
  }

  /**
   * Tests SiteInfo, RecentPublications, and ContentTypes ResourceProviders.
   */
  public function testResourceProvidersReturnCacheableJson(): void {
    $this->config('system.site')->set('name', 'Shape Policy Test Repo')->save();
    $this->createPublicationNode(['title' => 'Published Evidence Item']);
    $this->createPublicationNode(['title' => 'Hidden Draft Item', 'status' => 0]);

    $manager = $this->container->get('plugin.manager.mcp_server.resource_provider');
    $viewer = $this->container->get('current_user');
    $noAccessUser = new AnonymousUserSession();

    // 1. Site info resource.
    $siteProvider = $manager->createInstance('policy_evidence_site_info');
    $this->assertTrue($siteProvider->isEnabled());
    $this->assertTrue($siteProvider->checkAccess('drupal://site-info', $viewer)->isAllowed());
    $this->assertFalse($siteProvider->checkAccess('drupal://site-info', $noAccessUser)->isAllowed());
    $siteContent = $siteProvider->getResourceContent('drupal://site-info');
    $this->assertNotNull($siteContent);
    $siteJson = json_decode($siteContent->toResourceContents()['text'], TRUE);
    $this->assertSame('Shape Policy Test Repo', $siteJson['site_name']);
    $this->assertSame(\Drupal::VERSION, $siteJson['drupal_version']);

    // 2. Recent publications resource excludes unpublished records.
    $recentProvider = $manager->createInstance('policy_evidence_recent_nodes');
    $this->assertTrue($recentProvider->isEnabled());
    $recentContent = $recentProvider->getResourceContent('drupal://recent-nodes');
    $this->assertNotNull($recentContent);
    $recentJson = json_decode($recentContent->toResourceContents()['text'], TRUE);
    $this->assertSame(1, $recentJson['count']);
    $this->assertSame('Published Evidence Item', $recentJson['nodes'][0]['title']);

    // 3. Content types resource.
    $typesProvider = $manager->createInstance('policy_evidence_content_types');
    $this->assertTrue($typesProvider->isEnabled());
    $typesContent = $typesProvider->getResourceContent('drupal://content-types');
    $this->assertNotNull($typesContent);
    $typesJson = json_decode($typesContent->toResourceContents()['text'], TRUE);
    $machineNames = array_column($typesJson['content_types'], 'machine_name');
    $this->assertContains('publication', $machineNames);
  }

  /**
   * Tests PolicyEvidenceInterfaceSettingsForm builds, validates, and saves.
   */
  public function testSettingsFormBuildsAndSaves(): void {
    $form = PolicyEvidenceInterfaceSettingsForm::create($this->container);
    $formState = new FormState();
    $built = $form->buildForm([], $formState);
    $this->assertArrayHasKey('dublin_core', $built);
    $this->assertArrayHasKey('rate_limit', $built);

    // Invalid non-numeric tag ID triggers validation error.
    $invalidState = (new FormState())->setValues(['disallow_tag_ids' => '1, abc']);
    $form->validateForm($built, $invalidState);
    $this->assertNotEmpty($invalidState->getErrors());

    // Valid submission saves Dublin Core mapping, tag IDs, and rate limits.
    $validState = (new FormState())->setValues([
      'pdf_root_path' => 'public://pdfs',
      'pdf_file' => 'sample.pdf',
      'disallow_tag_ids' => '4, 9',
      'rate_limit' => [
        'enabled' => TRUE,
        'global' => ['limit' => 50, 'window_seconds' => 60],
        'tools' => [
          'read_node_pdf' => ['limit' => 15],
        ],
      ],
      'dublin_core' => [
        'repository_name' => 'ANU Atlas Mirror',
        'field_map' => [
          'publisher' => 'field_dc_publisher',
        ],
      ],
    ]);
    $form->submitForm($built, $validState);

    $saved = $this->config('policy_evidence_interface.settings');
    $this->assertSame([4, 9], $saved->get('access_control_tags.disallow_tag_ids'));
    $this->assertSame(15, $saved->get('rate_limit.tools.read_node_pdf.limit'));
    $this->assertSame('ANU Atlas Mirror', $saved->get('dublin_core.repository_name'));
    $this->assertSame('field_dc_publisher', $saved->get('dublin_core.field_map.publisher'));
  }

}
