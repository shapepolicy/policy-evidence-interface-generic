<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\policy_evidence_interface\Controller\ActivityLogController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests McpRateLimitMiddleware (mcp_server.transport_middleware) & activity log.
 *
 * @group policy_evidence_interface
 */
#[Group('policy_evidence_interface')]
#[RunTestsInSeparateProcesses]
final class McpRateLimitMiddlewareTest extends PolicyEvidenceKernelTestBase {

  /**
   * Builds a PSR-7 POST JSON-RPC request for /mcp.
   */
  private function buildRpcRequest(array $payload): ServerRequestInterface {
    $factory = $this->container->get('mcp_server.psr17_factory');
    return $factory->createServerRequest('POST', 'https://example.org/mcp', ['REMOTE_ADDR' => '127.0.0.1'])
      ->withHeader('Content-Type', 'application/json')
      ->withBody($factory->createStream(json_encode($payload, JSON_THROW_ON_ERROR)));
  }

  /**
   * Builds a stub downstream PSR-15 RequestHandler returning HTTP 200 JSON-RPC.
   */
  private function okHandler(): RequestHandlerInterface {
    $factory = $this->container->get('mcp_server.psr17_factory');
    return new class($factory) implements RequestHandlerInterface {

      public function __construct(private readonly object $factory) {}

      public function handle(ServerRequestInterface $request): ResponseInterface {
        return $this->factory->createResponse(200)
          ->withHeader('Content-Type', 'application/json')
          ->withBody($this->factory->createStream('{"jsonrpc":"2.0","id":1,"result":{"ok":true}}'));
      }

    };
  }

  /**
   * Tests rate limiting, org tier quotas, org tool allow-list, and logging.
   */
  public function testRateLimitOrgTierAndActivityLogging(): void {
    $orgUser = $this->createUserWithPermissions(['access content'], 'partner_tier');
    $this->container->get('current_user')->setAccount($orgUser);

    $this->config('policy_evidence_interface.settings')
      ->set('rate_limit.enabled', TRUE)
      ->set('rate_limit.global', ['limit' => 10, 'window_seconds' => 60])
      ->set('rate_limit.tools.read_node_pdf.limit', 10)
      ->set('org_tiers.partner_tier', [
        'rate_limit' => 10,
        'window_seconds' => 60,
        'quota_limit' => 2,
        'quota_period_seconds' => 86400,
        'allowed_tools' => ['read_node_pdf'],
      ])
      ->save();

    /** @var \Drupal\policy_evidence_interface\Middleware\McpRateLimitMiddleware $middleware */
    $middleware = $this->container->get('policy_evidence_interface.rate_limit_middleware');
    $handler = $this->okHandler();

    // Non-tool call passes through without touching quota.
    $initResp = $middleware->process(
      $this->buildRpcRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []]),
      $handler,
    );
    $this->assertSame(200, $initResp->getStatusCode());

    // Disallowed tool for this org tier is rejected with HTTP 403.
    $deniedResp = $middleware->process(
      $this->buildRpcRequest([
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => ['name' => 'tool_api__search_evidence', 'arguments' => []],
      ]),
      $handler,
    );
    $this->assertSame(403, $deniedResp->getStatusCode());

    // Two allowed calls succeed; third hits org period quota (HTTP 429).
    $callReq = fn (int $id) => $this->buildRpcRequest([
      'jsonrpc' => '2.0',
      'id' => $id,
      'method' => 'tools/call',
      'params' => ['name' => 'tool_api__read_node_pdf', 'arguments' => ['nid' => 1]],
    ]);
    $this->assertSame(200, $middleware->process($callReq(3), $handler)->getStatusCode());
    $this->assertSame(200, $middleware->process($callReq(4), $handler)->getStatusCode());

    $quotaResp = $middleware->process($callReq(5), $handler);
    $this->assertSame(429, $quotaResp->getStatusCode());
    $this->assertTrue($quotaResp->hasHeader('Retry-After'));
    $quotaBody = json_decode((string) $quotaResp->getBody(), TRUE);
    $this->assertSame(-32029, $quotaBody['error']['code']);
    $this->assertStringContainsString('quota exceeded', $quotaBody['error']['message']);

    // Activity logger recorded denied, 2x success, and quota_exceeded.
    /** @var \Drupal\policy_evidence_interface\Service\McpActivityLogger $logger */
    $logger = $this->container->get('policy_evidence_interface.activity_logger');
    $entries = $logger->query([], 10);
    $statuses = array_column($entries, 'status');
    $this->assertContains('denied', $statuses);
    $this->assertContains('success', $statuses);
    $this->assertContains('quota_exceeded', $statuses);

    // CSV export controller streams valid CSV rows.
    $controller = ActivityLogController::create($this->container);
    $csv = $controller->exportCsv(Request::create('/admin/reports/policy-evidence-interface/activity-log/export'));
    $this->assertSame(200, $csv->getStatusCode());
    $this->assertStringContainsString('tool_api__read_node_pdf', (string) $csv->getContent());
  }

}
