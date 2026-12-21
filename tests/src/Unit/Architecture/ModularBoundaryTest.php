<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Unit\Architecture;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Verifies plain Drupal evidence services have no MCP or Tool API coupling.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
final class ModularBoundaryTest extends UnitTestCase {

  /**
   * Ensures no file under src/Service/ imports MCP SDK, mcp_server, or tool.
   */
  public function testServicesHaveNoMcpOrToolApiImports(): void {
    $serviceDir = dirname(__DIR__, 4) . '/src/Service';
    $files = glob($serviceDir . '/*.php');
    $this->assertNotEmpty($files, 'Expected plain Drupal services under src/Service/.');

    $disallowedPattern = '/^\s*use\s+(?:Mcp|Drupal\\\\mcp_server|Drupal\\\\tool)\\\\/m';
    foreach ($files as $file) {
      $contents = file_get_contents($file);
      $this->assertNotFalse($contents);
      $this->assertDoesNotMatchRegularExpression(
        $disallowedPattern,
        $contents,
        sprintf('Plain Drupal service %s must not import MCP SDK, mcp_server, or Tool API classes.', basename($file)),
      );
    }
  }

}
