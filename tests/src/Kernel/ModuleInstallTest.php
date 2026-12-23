<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies module installation, service wiring, permissions, and optional config.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class ModuleInstallTest extends PolicyEvidenceKernelTestBase {

  /**
   * Verifies core services, database schema, and permissions install cleanly.
   */
  public function testServicesSchemaAndPermissions(): void {
    foreach ([
      'policy_evidence_interface.pdf_reader',
      'policy_evidence_interface.evidence_search',
      'policy_evidence_interface.dublin_core_normalizer',
      'policy_evidence_interface.dublin_core_writer',
      'policy_evidence_interface.content_access_policy',
      'policy_evidence_interface.rate_limiter',
      'policy_evidence_interface.access_manager',
      'policy_evidence_interface.activity_logger',
      'policy_evidence_interface.rate_limit_middleware',
      'policy_evidence_interface.schema_installer',
      'policy_evidence_interface.source_fetcher',
      'policy_evidence_interface.ingest',
      'policy_evidence_interface.oai_harvester',
      'policy_evidence_interface.dspace_harvester',
      'policy_evidence_interface.review',
    ] as $serviceId) {
      $this->assertTrue($this->container->has($serviceId), "Service {$serviceId} must be registered.");
    }

    $schema = $this->container->get('database')->schema();
    $this->assertTrue($schema->tableExists('policy_evidence_interface_activity_log'));

    // Verify no duplicate "access mcp server" permission in our module.
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertSame('mcp_server', $permissions['access mcp server']['provider']);
    $this->assertSame('policy_evidence_interface', $permissions['administer mcp server']['provider']);
    $this->assertSame('policy_evidence_interface', $permissions['write policy evidence metadata']['provider']);
    $this->assertSame('policy_evidence_interface', $permissions['submit policy evidence']['provider']);
    $this->assertSame('policy_evidence_interface', $permissions['bulk ingest policy evidence']['provider']);
    $this->assertSame('policy_evidence_interface', $permissions['review policy evidence']['provider']);
  }

  /**
   * Verifies Tool API plugins and ResourceProvider plugins are discovered.
   */
  public function testToolAndResourcePluginsDiscovered(): void {
    $toolDefs = $this->container->get('plugin.manager.tool')->getDefinitions();
    foreach ([
      'policy_evidence_interface:read_node_pdf',
      'policy_evidence_interface:get_dublin_core_metadata',
      'policy_evidence_interface:write_dublin_core_metadata',
      'policy_evidence_interface:search_evidence',
      'policy_evidence_interface:submit_evidence_source',
      'policy_evidence_interface:review_evidence_draft',
    ] as $toolId) {
      $this->assertArrayHasKey($toolId, $toolDefs);
    }

    $resourceDefs = $this->container->get('plugin.manager.mcp_server.resource_provider')->getDefinitions();
    foreach ([
      'policy_evidence_site_info',
      'policy_evidence_recent_nodes',
      'policy_evidence_content_types',
    ] as $providerId) {
      $this->assertArrayHasKey($providerId, $resourceDefs);
    }
  }

  /**
   * Verifies optional OAuth scopes and bridged tool configs import cleanly.
   */
  public function testOptionalBridgedToolAndScopeConfig(): void {
    $this->container->get('config.installer')->installOptionalConfig(NULL, [
      'module' => 'policy_evidence_interface',
    ]);

    $scopeStorage = $this->container->get('entity_type.manager')->getStorage('oauth2_scope');
    foreach ([
      'policy_evidence_read',
      'policy_evidence_pdf_read',
      'policy_evidence_metadata_read',
      'policy_evidence_metadata_write',
      'policy_evidence_ingest',
      'policy_evidence_review',
    ] as $scopeId) {
      $this->assertNotNull($scopeStorage->load($scopeId), "Expected OAuth2 scope {$scopeId} to be installed.");
    }

    $toolStorage = $this->container->get('entity_type.manager')->getStorage('mcp_tool_config');
    $readPdf = $toolStorage->load('read_node_pdf');
    $getDc = $toolStorage->load('get_dublin_core_metadata');
    $search = $toolStorage->load('search_evidence');
    $writeDc = $toolStorage->load('write_dublin_core_metadata');

    $this->assertNotNull($readPdf);
    $this->assertTrue($readPdf->status());
    $this->assertSame(['drupal:mcp:connect', 'policy_evidence:pdf:read'], $readPdf->getThirdPartySetting('mcp_server_oauth', 'scopes'));

    $this->assertNotNull($getDc);
    $this->assertTrue($getDc->status());
    $this->assertSame(['drupal:mcp:connect', 'policy_evidence:metadata:read'], $getDc->getThirdPartySetting('mcp_server_oauth', 'scopes'));

    $this->assertNotNull($search);
    $this->assertTrue($search->status());
    $this->assertSame(['drupal:mcp:connect', 'policy_evidence:read'], $search->getThirdPartySetting('mcp_server_oauth', 'scopes'));

    // Write, ingest, and review tools ship disabled by default (read-only first).
    $this->assertNotNull($writeDc);
    $this->assertFalse($writeDc->status());
    $this->assertSame(['drupal:mcp:connect', 'policy_evidence:metadata:write'], $writeDc->getThirdPartySetting('mcp_server_oauth', 'scopes'));

    $submitTool = $toolStorage->load('submit_evidence_source');
    $reviewTool = $toolStorage->load('review_evidence_draft');
    $this->assertNotNull($submitTool);
    $this->assertFalse($submitTool->status());
    $this->assertSame(['drupal:mcp:connect', 'policy_evidence:ingest'], $submitTool->getThirdPartySetting('mcp_server_oauth', 'scopes'));
    $this->assertNotNull($reviewTool);
    $this->assertFalse($reviewTool->status());
    $this->assertSame(['drupal:mcp:connect', 'policy_evidence:review'], $reviewTool->getThirdPartySetting('mcp_server_oauth', 'scopes'));
  }

}
