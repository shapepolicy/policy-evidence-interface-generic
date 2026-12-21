<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\policy_evidence_interface\Mcp\McpServerFactory;
use GuzzleHttp\Psr7\HttpFactory;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Server\Transport\Http\Middleware\PassthroughMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controller for the MCP Streamable HTTP endpoint (/_mcp) and OAuth discovery.
 *
 * Uses the official PHP MCP SDK (mcp/sdk) StreamableHttpTransport, supporting
 * both handshake-era revisions (2024-11-05 through 2025-11-25) and modern
 * stateless MCP (2026-07-28).
 */
class McpServerController extends ControllerBase {

  /**
   * Default handshake MCP Protocol version.
   */
  public const MCP_VERSION = ProtocolVersion::V2025_11_25->value;

  /**
   * Server info.
   */
  public const SERVER_NAME = McpServerFactory::SERVER_NAME;
  public const SERVER_VERSION = McpServerFactory::SERVER_VERSION;

  public function __construct(
    protected readonly McpServerFactory $serverFactory,
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('policy_evidence_interface.mcp_server_factory'),
      $container->get('logger.channel.policy_evidence_interface'),
    );
  }

  /**
   * Main handler for all MCP Streamable HTTP requests on /_mcp.
   */
  public function handle(Request $request): Response {
    // Handle CORS preflight before authentication.
    if ($request->getMethod() === 'OPTIONS') {
      return $this->corsResponse(new Response('', 204));
    }

    // Simple OAuth populates the authenticated Drupal account.
    $account = $this->currentUser();

    if ($account->isAnonymous()) {
      return $this->buildUnauthorizedResponse($request);
    }

    if (!in_array('mcp_connector', $account->getRoles(), TRUE)) {
      return $this->buildUnauthorizedResponse($request);
    }

    // Bridge Symfony Request -> PSR-7 ServerRequest -> mcp/sdk -> Symfony Response.
    $httpFactory = new HttpFactory();
    $psrHttpFactory = new PsrHttpFactory($httpFactory, $httpFactory, $httpFactory, $httpFactory);
    $httpFoundationFactory = new HttpFoundationFactory();

    $psrRequest = $psrHttpFactory->createRequest($request)
      ->withAttribute(StreamableHttpTransport::PRINCIPAL_ATTRIBUTE, 'user:' . $account->id());

    // Drupal handles host validation via trusted_host_patterns and this
    // controller applies explicit CORS headers, so pass PassthroughMiddleware
    // to opt out of the SDK's localhost-only DNS rebinding default.
    $transport = new StreamableHttpTransport(
      request: $psrRequest,
      responseFactory: $httpFactory,
      streamFactory: $httpFactory,
      logger: $this->logger,
      middleware: [new PassthroughMiddleware()],
    );

    $server = $this->serverFactory->createHttpServer();
    $psrResponse = $server->run($transport);

    $symfonyResponse = $httpFoundationFactory->createResponse($psrResponse);

    return $this->corsResponse($symfonyResponse);
  }

  // ---------------------------------------------------------------------------
  // OAuth 2.1 Discovery & Client Registration Endpoints
  // ---------------------------------------------------------------------------

  /**
   * Resource Metadata Endpoint (/.well-known/oauth-protected-resource).
   */
  public function getResourceMetadata(Request $request): JsonResponse {
    $baseUrl = $request->getSchemeAndHttpHost();

    return new JsonResponse([
      'resource' => $baseUrl . '/_mcp',
      'authorization_servers' => [
        $baseUrl,
      ],
      'scopes_supported' => ['mcp_connector_scope'],
      'bearer_methods_supported' => ['header'],
    ]);
  }

  /**
   * Authorization Server Metadata Endpoint (/.well-known/oauth-authorization-server).
   */
  public function getAuthMetadata(Request $request): JsonResponse {
    $baseUrl = $request->getSchemeAndHttpHost();

    $metadata = [
      'issuer' => $baseUrl,
      'authorization_endpoint' => $baseUrl . '/oauth/authorize',
      'token_endpoint' => $baseUrl . '/oauth/token',
      'response_types_supported' => ['code'],
      'grant_types_supported' => ['authorization_code', 'refresh_token'],
      'code_challenge_methods_supported' => ['S256'],
      'token_endpoint_auth_methods_supported' => ['none'],
      'registration_endpoint' => $baseUrl . '/oauth/getclientid',
    ];
    return new JsonResponse($metadata);
  }

  /**
   * Returns pre-configured PKCE consumer metadata for OAuth clients.
   */
  public function mockedRegister(Request $request): JsonResponse {
    $entity_type_manager = $this->entityTypeManager();
    $storage = $entity_type_manager->getStorage('consumer');

    $consumer_ids = $storage->getQuery()
      ->condition('label', 'mcp connector')
      ->accessCheck(FALSE)
      ->range(0, 1)
      ->execute();

    if (empty($consumer_ids)) {
      return new JsonResponse([
        'error' => 'invalid_client_metadata',
        'error_description' => 'Pre-established PKCE consumer not configured.',
      ], Response::HTTP_BAD_REQUEST);
    }

    $consumer = $storage->load(reset($consumer_ids));
    $client_id = $consumer->get('client_id')->value;

    $registered_redirects = [];
    if ($consumer->hasField('redirect') && !$consumer->get('redirect')->isEmpty()) {
      foreach ($consumer->get('redirect') as $item) {
        $registered_redirects[] = $item->value;
      }
    }

    $metadata = [
      'client_id' => $client_id,
      'redirect_uris' => $registered_redirects,
      'grant_types' => [
        'authorization_code',
        'refresh_token',
      ],
      'response_types' => [
        'code',
      ],
      'token_endpoint_auth_method' => 'none',
      'code_challenge_method' => 'S256',
    ];

    return new JsonResponse($metadata, Response::HTTP_CREATED, [
      'Cache-Control' => 'no-store',
      'Pragma' => 'no-cache',
    ]);
  }

  /**
   * Dispatches an OAuth 2.1 Bearer challenge with RFC 9728 resource_metadata.
   */
  private function buildUnauthorizedResponse(Request $request): JsonResponse {
    $baseUrl = $request->getSchemeAndHttpHost();

    $response = new JsonResponse(
      ['error' => 'unauthorized', 'error_description' => 'Bearer token required'],
      401
    );

    $response->headers->set(
      'WWW-Authenticate',
      sprintf(
        'Bearer resource_metadata="%s/.well-known/oauth-protected-resource"',
        $baseUrl
      )
    );

    return $response;
  }

  /**
   * Adds CORS headers required for browser-based and remote MCP clients.
   */
  protected function corsResponse(Response $response): Response {
    $response->headers->set('Access-Control-Allow-Origin', '*');
    $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, DELETE, OPTIONS');
    $response->headers->set(
      'Access-Control-Allow-Headers',
      'Content-Type, Authorization, Mcp-Session-Id, MCP-Protocol-Version, Mcp-Method, Mcp-Name, Last-Event-ID'
    );
    $response->headers->set('Access-Control-Expose-Headers', 'Mcp-Session-Id, MCP-Protocol-Version');
    return $response;
  }

}
