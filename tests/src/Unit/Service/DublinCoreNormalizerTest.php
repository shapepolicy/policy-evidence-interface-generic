<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Unit\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\policy_evidence_interface\Service\DublinCoreNormalizer;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for DublinCoreNormalizer citation formatting and config defaults.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
final class DublinCoreNormalizerTest extends UnitTestCase {

  /**
   * Builds a normalizer backed by stubbed config and file URL generator.
   */
  private function buildNormalizer(array $peiConfig = [], string $siteName = 'Policy Evidence Repo'): DublinCoreNormalizer {
    $peiImmutable = $this->createMock(ImmutableConfig::class);
    $peiImmutable->method('get')->willReturnCallback(function (string $key) use ($peiConfig) {
      return $peiConfig[$key] ?? NULL;
    });

    $siteImmutable = $this->createMock(ImmutableConfig::class);
    $siteImmutable->method('get')->willReturnCallback(fn (string $key) => $key === 'name' ? $siteName : NULL);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturnMap([
      ['policy_evidence_interface.settings', $peiImmutable],
      ['system.site', $siteImmutable],
    ]);

    $fileUrlGenerator = $this->createMock(FileUrlGeneratorInterface::class);

    return new DublinCoreNormalizer($configFactory, $fileUrlGenerator);
  }

  /**
   * Tests citation formatting when creator, publisher, DOI, and repository exist.
   */
  public function testFormatsFullCitationWithDoi(): void {
    $normalizer = $this->buildNormalizer();

    $citation = $normalizer->formatCitation([
      'dc.title' => 'National AI Safety Strategy',
      'dc.creator' => ['Jane Smith', 'Alex Patel'],
      'dc.publisher' => 'Department of Industry',
      'dc.date' => '2025-06-15',
      'dc.identifier' => ['doi:10.1234/ai-2025', 'https://repo.example/node/7'],
    ], 'https://repo.example/node/7');

    $this->assertSame(
      'Jane Smith & Alex Patel (2025). National AI Safety Strategy. Department of Industry. doi:10.1234/ai-2025. Available via Policy Evidence Repo: https://repo.example/node/7',
      $citation,
    );
  }

  /**
   * Tests that duplicate creator and publisher is not repeated in citation.
   */
  public function testDeduplicatesIdenticalCreatorAndPublisher(): void {
    $normalizer = $this->buildNormalizer();

    $citation = $normalizer->formatCitation([
      'dc.title' => 'Security of Critical Infrastructure Rules',
      'dc.creator' => ['Australian Parliament House'],
      'dc.publisher' => 'Australian Parliament House',
      'dc.date' => '2022',
      'dc.identifier' => ['hdl:1885/280468'],
    ], 'https://repo.example/node/5');

    $this->assertSame(
      'Australian Parliament House (2022). Security of Critical Infrastructure Rules. hdl:1885/280468. Available via Policy Evidence Repo: https://repo.example/node/5',
      $citation,
    );
  }

  /**
   * Tests citation formatting with 4+ creators uses "et al.".
   */
  public function testFourOrMoreCreatorsUseEtAl(): void {
    $normalizer = $this->buildNormalizer();

    $citation = $normalizer->formatCitation([
      'dc.title' => 'Joint Climate Review',
      'dc.creator' => ['A. One', 'B. Two', 'C. Three', 'D. Four'],
      'dc.date' => '',
      'dc.identifier' => [],
    ], 'https://repo.example/node/9');

    $this->assertSame(
      'A. One et al. (n.d.). Joint Climate Review. Available via Policy Evidence Repo: https://repo.example/node/9',
      $citation,
    );
  }

  /**
   * Tests citation formatting when neither creator nor publisher is present.
   */
  public function testFormatsCitationWithoutCreatorOrPublisher(): void {
    $normalizer = $this->buildNormalizer(['dublin_core.repository_name' => 'Shape Policy Archive']);

    $citation = $normalizer->formatCitation([
      'dc.title' => 'Unsigned Briefing Note.',
      'dc.creator' => [],
      'dc.publisher' => NULL,
      'dc.date' => '2024',
      'dc.identifier' => [],
    ], 'https://repo.example/node/12');

    $this->assertSame(
      'Unsigned Briefing Note (2024). Available via Shape Policy Archive: https://repo.example/node/12',
      $citation,
    );
  }

}
