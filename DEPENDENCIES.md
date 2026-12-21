# Dependency & Security Advisory Inventory

This document tracks every direct and key transitive Composer dependency of `shapepolicy/policy-evidence-interface`, its pinned version, and whether it currently has **Drupal Security Advisory coverage**.

> **Policy (per `AGENTS.md`):**
> - Pin exact versions in site `composer.lock` (and tight pins for pre-release alpha/beta packages in `composer.json`).
> - Run `composer audit --no-interaction --abandoned=report` in CI and before every deployment.
> - Review and log every dependency addition or upgrade here with the date and reason.
> - Pay extra scrutiny to modules **without** Drupal security advisory coverage (all alpha/beta/RC releases).

## Direct & Stack Dependencies (Reviewed 2026-12-21)

| Package | Pinned Version | Layer | Drupal Security Advisory Coverage | Notes |
| --- | --- | --- | --- | --- |
| `drupal/core-recommended` | `11.5.1` (`^11.4`) | Core platform | **Covered** | Required `>=11.3` by `mcp_server`, `>=11.4.14` by `agent_access`. |
| `drush/drush` | `13.8.1` (`^13.7`) | CLI / stdio host | N/A (Packagist / GitHub advisories via `composer audit`) | Required `>=13.7` for `mcp_server` stdio command. |
| `mcp/sdk` | `0.10.0` (exact) | MCP protocol SDK | N/A (Packagist / GitHub advisories via `composer audit`) | Official PHP MCP SDK used by `drupal/mcp_server`. |
| `drupal/simple_oauth` | `6.1.5` (`^6.1.5`) | OAuth 2.0 server | **Covered** | Stable 6.1.x release. |
| `e0ipso/simple_oauth_21` | `1.13.11` (`^1.13`) | OAuth 2.1 / RFC 8414 / 9728 / DCR / PKCE | **Not covered** (Packagist library, not Drupal.org stable release) | Required by `drupal/mcp_server_oauth` and `drupal/agent_access`. |
| `drupal/mcp_server` | `2.0.0-beta9` | MCP transport & runtime (`/mcp` + stdio) | **Not covered** (beta) | Provides HTTP `/mcp`, stdio `drush mcp:server`, `ResourceProvider`, and `mcp_server.transport_middleware`. |
| `drupal/mcp_server_oauth` | `1.0.0-alpha4` | Per-tool OAuth scopes | **Not covered** (alpha) | Enforces per-tool scopes on bridged Tool API tools via `ToolScopeMiddleware`. |
| `drupal/mcp_server_tool_bridge` | `1.0.0-beta7` | Tool API → MCP bridge | **Not covered** (beta) | Exposes Drupal Tool API tools as `McpToolConfig` entities (`tool_api__<name>`). |
| `drupal/mcp_server_ui` | `1.0.0-beta3` | MCP Admin UI | **Not covered** (beta) | Admin UI for MCP server settings and prompts. |
| `drupal/tool` | `1.0.0-rc1` | Drupal Tool API | **Not covered** (RC) | Provides `#[Tool]` plugin system shared across MCP, ECA, Drush, and Drupal AI. |
| `drupal/tool_belt` | `1.0.0-alpha7` | Generic Drupal entity tools | **Not covered** (alpha) | Read-only starter tools enabled first (`entity_list`, `entity_metadata`); write tools gated separately. |
| `drupal/agent_access` | `1.0.0-alpha9` | Starting recipe (site-level) | **Not covered** (alpha recipe) | Reference starting config for OAuth scopes + conservative read-only Tool Belt catalog. |
| `smalot/pdfparser` | `^2.12` | PDF text extraction | N/A (Packagist / GitHub advisories via `composer audit`) | Used inside plain `PdfReaderService` with Drupal cache layer. |

## Change Log

- **2026-12-21:** Initial inventory created for Step 3 (`mcp_server` modular stack migration). All packages verified clean via `composer audit --no-interaction --abandoned=report` (`0` advisories). `guzzlehttp/guzzle` patched to `7.19.1` / `8.8.1` (`GHSA-jxpx-53gf-mvvw`).
