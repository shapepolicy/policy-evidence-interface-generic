<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\policy_evidence_interface\Service\EvidenceIngestService;
use Drupal\policy_evidence_interface\Service\IngestSourceFetcher;
use Drupal\user\Entity\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests plain-English WAF/HTTP-403 error handling and manual PDF draft enrichment.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class WafBlockedFetchTest extends PolicyEvidenceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'file',
    'text',
    'filter',
    'options',
    'taxonomy',
    'workflows',
    'content_moderation',
    'serialization',
    'consumers',
    'simple_oauth',
    'tool',
    'mcp_server',
    'mcp_server_tool_bridge',
    'mcp_server_oauth',
    'policy_evidence_interface',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('content_moderation_state');
    $this->installConfig(['workflows', 'content_moderation']);
  }

  /**
   * Activates an authorized editor account with publication schema installed.
   */
  private function activateEditor(): User {
    $this->container->get('policy_evidence_interface.schema_installer')->ensureSchema();
    $editor = $this->createUserWithPermissions([
      'access content',
      'create publication content',
      'edit any publication content',
      'view any unpublished content',
      'view latest version',
      'use policy_evidence_editorial transition create_new_draft',
      'use policy_evidence_editorial transition submit_for_review',
      'use policy_evidence_editorial transition publish',
      'use policy_evidence_editorial transition archive',
      'submit policy evidence',
      'write policy evidence metadata',
      'review policy evidence',
    ], 'waf_test_editor');
    $this->container->get('current_user')->setAccount($editor);
    return $editor;
  }

  /**
   * Builds an EvidenceIngestService wired to a mocked Guzzle HTTP handler.
   */
  private function buildMockedIngestService(MockHandler $mock): EvidenceIngestService {
    $client = new Client(['handler' => HandlerStack::create($mock)]);
    $fetcher = new IngestSourceFetcher($client, $this->container->get('file_system'));

    return new EvidenceIngestService(
      $this->container->get('entity_type.manager'),
      $this->container->get('config.factory'),
      $this->container->get('file_system'),
      $this->container->get('policy_evidence_interface.dublin_core_normalizer'),
      $this->container->get('policy_evidence_interface.dublin_core_writer'),
      $fetcher,
      $this->container->get('policy_evidence_interface.schema_installer'),
    );
  }

  /**
   * Tests WAF 403 block page produces plain-English guidance and supports manual PDF enrichment.
   */
  public function testWaf403BlockedPdfShowsPlainEnglishMessageAndEnrichesDraft(): void {
    $account = $this->activateEditor();
    $aphUrl = 'https://www.aph.gov.au/-/media/05_About_Parliament/52_Sen/523_PPP/2023_Australian_Constitution.pdf';

    $mock = new MockHandler([
      new Response(
        403,
        ['Content-Type' => 'text/html; charset=utf-8'],
        '<html><head><title>WAF Block Page </title></head><body><h1>Access Denied</h1><p>Request blocked by WAF.</p></body></html>',
      ),
    ]);

    $ingest = $this->buildMockedIngestService($mock);
    $res = $ingest->ingest([
      'source_url' => $aphUrl,
      'title' => 'Australian Constitution (2023)',
      'pdf_retention' => 'extract_and_delete',
    ], $account);

    $this->assertTrue($res['ok']);
    $this->assertSame('created', $res['action']);
    $nid = (int) $res['nid'];
    $warningsText = implode("\n", $res['warnings'] ?? []);

    // Plain-English explanation + next steps, with zero raw HTML leaked.
    $this->assertStringContainsString('www.aph.gov.au', $warningsText);
    $this->assertStringContainsString('HTTP 403', $warningsText);
    $this->assertStringContainsString('firewall', $warningsText);
    $this->assertStringContainsString('download the PDF', $warningsText);
    $this->assertStringContainsString('without creating a duplicate', $warningsText);
    $this->assertStringNotContainsString('<html', strtolower($warningsText));
    $this->assertStringNotContainsString('waf block page', strtolower($warningsText));

    $node = $this->container->get('entity_type.manager')->getStorage('node')->load($nid);
    $this->assertNotNull($node);
    $notes = (string) $node->get('field_ingest_notes')->value;
    $this->assertStringNotContainsString('<html', strtolower($notes));
    $this->assertStringContainsString('firewall', $notes);

    /** @var \Drupal\policy_evidence_interface\Service\EvidenceReviewService $review */
    $review = $this->container->get('policy_evidence_interface.review');
    $scoreBefore = $review->evaluateScorecard($node);
    $this->assertFalse($scoreBefore['checks']['source_backing']['pass']);

    // Now Maya downloads the PDF in her browser and uploads it with the same Source URL.
    $fixturePdf = dirname(__DIR__, 2) . '/fixtures/three-pages.pdf';
    $enrich = $ingest->ingest([
      'source_url' => $aphUrl,
      'local_pdf_path' => $fixturePdf,
      'pdf_retention' => 'extract_and_delete',
    ], $account);

    $this->assertTrue($enrich['ok']);
    $this->assertSame('updated', $enrich['action'], 'Uploading PDF for an empty draft must enrich it instead of failing as a duplicate.');
    $this->assertSame($nid, (int) $enrich['nid']);
    $this->assertGreaterThan(0, (int) $enrich['extracted_text_length']);

    $reloaded = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($nid);
    $this->assertNotEmpty((string) $reloaded->get('field_ingest_extracted_text')->value);
    $scoreAfter = $review->evaluateScorecard($reloaded);
    $this->assertTrue($scoreAfter['checks']['source_backing']['pass']);
    $this->assertTrue($scoreAfter['checks']['ingest_health']['pass']);
  }

  /**
   * Tests HTTP 200 HTML WAF interstitial on a .pdf URL and network timeout errors.
   */
  public function testHtmlInterstitialOnPdfUrlAndConnectionErrorsStayPlainEnglish(): void {
    $mock = new MockHandler([
      new Response(
        200,
        ['Content-Type' => 'text/html'],
        '<html><head><title>Security Check</title></head><body>Please enable JavaScript</body></html>',
      ),
      new ConnectException('cURL error 28: Connection timed out', new Request('GET', 'https://slow.gov.au/report.pdf')),
    ]);

    $client = new Client(['handler' => HandlerStack::create($mock)]);
    $fetcher = new IngestSourceFetcher($client, $this->container->get('file_system'));

    $interstitial = $fetcher->fetchUrl('https://portal.gov.au/docs/policy.pdf');
    $this->assertFalse($interstitial['ok']);
    $this->assertSame('waf_blocked', $interstitial['error_code']);
    $this->assertStringContainsString('returned a web page instead of a PDF', $interstitial['error']);
    $this->assertStringNotContainsString('<html', strtolower($interstitial['error']));

    $timeout = $fetcher->fetchUrl('https://slow.gov.au/report.pdf');
    $this->assertFalse($timeout['ok']);
    $this->assertSame('network_error', $timeout['error_code']);
    $this->assertStringContainsString('Could not reach slow.gov.au', $timeout['error']);
    $this->assertStringContainsString('upload it manually', $timeout['error']);
  }

}
