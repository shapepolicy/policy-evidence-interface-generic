<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves organisation tiers, OAuth tool scopes, and per-tool authorization.
 *
 * Enables multi-tier customer access:
 * - OAuth scopes can restrict a client token to a subset of MCP tools.
 * - Drupal roles mapped under org_tiers can assign per-organisation rate
 *   limits, period quotas, and allowed tool lists.
 * - Users can optionally carry an explicit organisation field on their account.
 */
class McpAccessManager {

  /**
   * Default OAuth scope-to-tool mapping.
   *
   * '*' grants access to all discovered tools.
   *
   * @var array<string, list<string>>
   */
  public const DEFAULT_SCOPE_MAP = [
    'mcp_connector_scope' => ['*'],
    'mcp:catalogue' => ['search_nodes', 'get_node', 'list_content_types', 'get_site_info'],
    'mcp:documents' => ['read_node_pdf'],
    'mcp:passages' => ['search_passages', 'read_passage_context'],
  ];

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Resolves a stable organisation identifier for billing and org-level limits.
   */
  public function resolveOrganisation(AccountInterface $account, string $transport = 'http'): string {
    if ($transport === 'stdio') {
      return 'stdio';
    }

    if (!$account->isAuthenticated()) {
      return 'anonymous';
    }

    // 1. Check an optional user entity field (default: field_organisation).
    $config = $this->configFactory->get('policy_evidence_interface.settings');
    $orgField = trim((string) ($config->get('access.organisation_user_field') ?? 'field_organisation'));
    if ($orgField !== '') {
      try {
        $userEntity = $this->entityTypeManager->getStorage('user')->load($account->id());
        if ($userEntity && $userEntity->hasField($orgField) && !$userEntity->get($orgField)->isEmpty()) {
          $field = $userEntity->get($orgField);
          if ($field->getFieldDefinition()->getType() === 'entity_reference') {
            $ref = $field->entity;
            if ($ref && trim((string) $ref->label()) !== '') {
              return trim((string) $ref->label());
            }
          }
          else {
            $val = trim($field->getString());
            if ($val !== '') {
              return $val;
            }
          }
        }
      }
      catch (\Throwable) {
        // Fall through cleanly if user storage/field is unavailable.
      }
    }

    // 2. Check configured organisation roles (org_tiers).
    $orgTiers = $config->get('org_tiers');
    if (is_array($orgTiers)) {
      foreach ($account->getRoles() as $role) {
        if (isset($orgTiers[$role]) && is_array($orgTiers[$role])) {
          $label = trim((string) ($orgTiers[$role]['label'] ?? ''));
          return $label !== '' ? $label : 'role:' . $role;
        }
      }
    }

    return 'user:' . $account->id();
  }

  /**
   * Resolves the effective organisation tier config for the given account.
   *
   * If a user belongs to multiple configured org tier roles, the tier with the
   * highest rate limit (or unlimited quota) wins.
   *
   * @return array<string, mixed>|null
   */
  public function resolveTier(AccountInterface $account): ?array {
    $orgTiers = $this->configFactory->get('policy_evidence_interface.settings')->get('org_tiers');
    if (!is_array($orgTiers) || $orgTiers === []) {
      return NULL;
    }

    $matched = [];
    foreach ($account->getRoles() as $role) {
      if (isset($orgTiers[$role]) && is_array($orgTiers[$role])) {
        $tier = $orgTiers[$role];
        $tier['role'] = $role;
        $matched[] = $tier;
      }
    }

    if ($matched === []) {
      return NULL;
    }

    // Prefer the highest rate_limit tier when multiple org roles apply.
    usort($matched, static fn (array $a, array $b): int => ((int) ($b['rate_limit'] ?? 0)) <=> ((int) ($a['rate_limit'] ?? 0)));
    return $matched[0];
  }

  /**
   * Extracts OAuth scopes attached to the current HTTP request, if any.
   *
   * Simple OAuth attaches `oauth_scopes` on authenticated PSR-7/Symfony
   * requests. When absent (e.g., cookie/stdio/unit tests), returns NULL.
   *
   * @return list<string>|null
   */
  public function extractOAuthScopes(?Request $request): ?array {
    if ($request === NULL) {
      return NULL;
    }

    foreach (['oauth_scopes', '_oauth_scopes', 'mcp_oauth_scopes'] as $attr) {
      if ($request->attributes->has($attr)) {
        $raw = $request->attributes->get($attr);
        if (is_array($raw)) {
          return array_values(array_filter(array_map('strval', $raw)));
        }
        if (is_string($raw) && trim($raw) !== '') {
          return preg_split('/\s+/', trim($raw)) ?: [];
        }
      }
    }

    return NULL;
  }

  /**
   * Checks whether the caller is authorized to invoke a specific MCP tool.
   *
   * @return array{allowed: bool, message: string}
   */
  public function checkToolAccess(
    string $toolName,
    AccountInterface $account,
    ?Request $request = NULL,
    string $transport = 'http',
  ): array {
    // 1. Enforce OAuth token scopes when present on the request.
    $scopes = $this->extractOAuthScopes($request);
    if ($scopes !== NULL) {
      $allowedByScope = $this->isToolAllowedByScopes($toolName, $scopes);
      if (!$allowedByScope) {
        return [
          'allowed' => FALSE,
          'message' => sprintf(
            'Access denied: OAuth token scope does not permit calling tool "%s".',
            $toolName,
          ),
        ];
      }
    }

    // 2. Enforce organisation tier allowed_tools list when configured.
    if ($transport !== 'stdio') {
      $tier = $this->resolveTier($account);
      if ($tier !== NULL && !empty($tier['allowed_tools']) && is_array($tier['allowed_tools'])) {
        $allowedTools = array_values(array_filter(array_map('strval', $tier['allowed_tools'])));
        if ($allowedTools !== [] && !in_array('*', $allowedTools, TRUE) && !in_array($toolName, $allowedTools, TRUE)) {
          return [
            'allowed' => FALSE,
            'message' => sprintf(
              'Access denied: your organisation tier does not permit calling tool "%s".',
              $toolName,
            ),
          ];
        }
      }
    }

    return ['allowed' => TRUE, 'message' => ''];
  }

  /**
   * Returns all configured OAuth scope names for RFC 9728 metadata discovery.
   *
   * @return list<string>
   */
  public function getSupportedScopes(): array {
    $configured = $this->configFactory
      ->get('policy_evidence_interface.settings')
      ->get('oauth_scopes');

    if (is_array($configured) && $configured !== []) {
      return array_values(array_map('strval', array_keys($configured)));
    }

    return ['mcp_connector_scope'];
  }

  /**
   * Checks if any of the granted OAuth scopes permits the given tool name.
   *
   * @param list<string> $grantedScopes
   */
  protected function isToolAllowedByScopes(string $toolName, array $grantedScopes): bool {
    if ($grantedScopes === []) {
      return FALSE;
    }

    $scopeMap = $this->getEffectiveScopeMap();

    foreach ($grantedScopes as $scope) {
      // Direct per-tool scope convention: "mcp:tool:<tool_name>".
      if ($scope === 'mcp:tool:' . $toolName || $scope === 'mcp:all') {
        return TRUE;
      }

      if (isset($scopeMap[$scope]) && is_array($scopeMap[$scope])) {
        if (in_array('*', $scopeMap[$scope], TRUE) || in_array($toolName, $scopeMap[$scope], TRUE)) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

  /**
   * Returns configured OAuth scope-to-tool map merged with defaults.
   *
   * @return array<string, list<string>>
   */
  protected function getEffectiveScopeMap(): array {
    $configured = $this->configFactory
      ->get('policy_evidence_interface.settings')
      ->get('oauth_scopes');

    $map = self::DEFAULT_SCOPE_MAP;
    if (is_array($configured)) {
      foreach ($configured as $scope => $tools) {
        if (is_array($tools)) {
          $map[(string) $scope] = array_values(array_map('strval', $tools));
        }
      }
    }

    return $map;
  }

}
