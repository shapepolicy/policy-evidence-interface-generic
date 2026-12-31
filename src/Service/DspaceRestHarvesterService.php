<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Session\AccountInterface;
use GuzzleHttp\ClientInterface;

/**
 * Plain Drupal DSpace 7 REST collection harvester.
 *
 * Captures the complete collection (including items not yet indexed in OAI-PMH)
 * and routes every item through EvidenceIngestService so deduplication,
 * configurable PDF retention, and Content Moderation apply uniformly.
 * Contains no MCP or Tool API dependencies.
 */
class DspaceRestHarvesterService {

  public function __construct(
    protected readonly ClientInterface $httpClient,
    protected readonly EvidenceIngestService $ingestService,
  ) {}

  /**
   * Harvests up to $limit items from a DSpace 7 collection UUID.
   *
   * @return array{ok: bool, harvested: int, created: int, updated: int, duplicates: int, total_available: int, errors: list<string>, nids: list<int>}
   */
  public function harvestCollection(
    string $apiBaseUrl,
    string $collectionUuid,
    AccountInterface $account,
    int $limit = 25,
    int $startPage = 0,
    ?string $collectionName = NULL,
    bool $fetchBitstreams = TRUE,
  ): array {
    $apiBaseUrl = rtrim($apiBaseUrl, '/');
    $limit = max(1, min($limit, 500));
    $pageSize = min(50, $limit);
    $page = max(0, $startPage);

    $summary = [
      'ok' => TRUE,
      'harvested' => 0,
      'created' => 0,
      'updated' => 0,
      'duplicates' => 0,
      'total_available' => 0,
      'errors' => [],
      'nids' => [],
    ];

    while ($summary['harvested'] < $limit) {
      try {
        $resp = $this->httpClient->request('GET', $apiBaseUrl . '/discover/search/objects', [
          'query' => [
            'scope' => $collectionUuid,
            'size' => $pageSize,
            'page' => $page,
          ],
          'timeout' => 30,
          'headers' => ['User-Agent' => 'ShapePolicy-PEI-Harvester/0.4'],
        ]);
        $data = json_decode((string) $resp->getBody(), TRUE);
      }
      catch (\Throwable $e) {
        $summary['ok'] = FALSE;
        $summary['errors'][] = 'DSpace REST error: ' . $e->getMessage();
        break;
      }

      $searchResult = $data['_embedded']['searchResult'] ?? [];
      $summary['total_available'] = (int) ($searchResult['page']['totalElements'] ?? 0);
      $objects = $searchResult['_embedded']['objects'] ?? [];
      if ($objects === []) {
        break;
      }

      foreach ($objects as $obj) {
        if ($summary['harvested'] >= $limit) {
          break;
        }
        $item = $obj['_embedded']['indexableObject'] ?? [];
        if (empty($item['uuid'])) {
          continue;
        }

        $envelope = $this->buildEnvelopeFromItem($apiBaseUrl, $item, $collectionName ?: $collectionUuid, $fetchBitstreams);
        $res = $this->ingestService->ingest($envelope, $account);
        $summary['harvested']++;
        if (!$res['ok']) {
          $summary['errors'][] = $item['uuid'] . ': ' . ($res['error'] ?? 'Ingest failed');
        }
        else {
          $summary['nids'][] = (int) $res['nid'];
          if ($res['action'] === 'created') {
            $summary['created']++;
          }
          elseif ($res['action'] === 'updated') {
            $summary['updated']++;
          }
          elseif ($res['action'] === 'duplicate') {
            $summary['duplicates']++;
          }
        }
      }

      $totalPages = (int) ($searchResult['page']['totalPages'] ?? 1);
      $page++;
      if ($page >= $totalPages) {
        break;
      }
    }

    return $summary;
  }

  /**
   * Builds a normalized Ingest Envelope from a DSpace 7 indexableObject.
   *
   * @return array<string, mixed>
   */
  protected function buildEnvelopeFromItem(string $apiBaseUrl, array $item, string $collectionName, bool $fetchBitstreams): array {
    $md = $item['metadata'] ?? [];
    $vals = static fn (string $key): array => array_values(array_filter(array_map(
      static fn (array $e): string => trim((string) ($e['value'] ?? '')),
      is_array($md[$key] ?? NULL) ? $md[$key] : [],
    )));

    $first = static function (array $keys) use ($vals): ?string {
      foreach ($keys as $k) {
        $v = $vals($k);
        if ($v !== []) {
          return $v[0];
        }
      }
      return NULL;
    };

    $dc = [
      'dc.title' => $first(['dc.title']) ?? ($item['name'] ?? 'Untitled'),
      'dc.creator' => array_values(array_unique(array_merge($vals('dc.contributor.author'), $vals('dc.creator')))),
      'dc.subject' => $vals('dc.subject'),
      'dc.description' => $first(['dc.description.abstract', 'dc.description']),
      'dc.publisher' => $first(['dc.publisher']),
      'dc.date' => $first(['dc.date.issued', 'dc.date.available', 'dc.date']),
      'dc.type' => $vals('dc.type'),
      'dc.identifier' => array_values(array_unique(array_merge($vals('dc.identifier'), $vals('dc.identifier.uri'), $vals('dc.identifier.other')))),
      'dc.source' => $first(['dc.source.uri', 'dc.source', 'dc.identifier.uri']),
      'dc.language' => $first(['dc.language.iso', 'dc.language']),
      'dc.rights' => $first(['dc.rights', 'dc.rights.uri', 'dcterms.license']),
    ];

    $handle = (string) ($item['handle'] ?? '');
    $sourceId = $handle !== '' ? 'oai:openresearch-repository.anu.edu.au:' . $handle : 'dspace:' . $item['uuid'];
    $sourceUrl = (string) ($dc['dc.source'] ?? ($handle !== '' ? 'https://hdl.handle.net/' . $handle : ''));

    $pdfUrl = '';
    $textUrl = '';
    $checksum = '';
    if ($fetchBitstreams) {
      [$pdfUrl, $textUrl, $checksum] = $this->resolveBitstreamUrls($apiBaseUrl, (string) $item['uuid']);
    }

    return [
      'source_id' => $sourceId,
      'source_url' => $sourceUrl,
      'fetch_remote' => $fetchBitstreams,
      'pdf_url' => $pdfUrl,
      'text_url' => $textUrl,
      'checksum' => $checksum,
      'collection' => $collectionName,
      'metadata' => $dc,
      'moderation_state' => 'needs_review',
      'provenance' => sprintf(
        'Harvested via DSpace 7 REST (uuid=%s, handle=%s) on %s.',
        $item['uuid'],
        $handle ?: 'none',
        date('Y-m-d'),
      ),
    ];
  }

  /**
   * Resolves ORIGINAL PDF and TEXT bitstream URLs for a DSpace item UUID.
   *
   * @return array{0: string, 1: string, 2: string}
   */
  protected function resolveBitstreamUrls(string $apiBaseUrl, string $uuid): array {
    $pdfUrl = '';
    $textUrl = '';
    $checksum = '';
    try {
      $bResp = $this->httpClient->request('GET', $apiBaseUrl . '/core/items/' . $uuid . '/bundles', ['timeout' => 15]);
      $bundles = json_decode((string) $bResp->getBody(), TRUE)['_embedded']['bundles'] ?? [];
      foreach ($bundles as $bundle) {
        $name = $bundle['name'] ?? '';
        $href = $bundle['_links']['bitstreams']['href'] ?? '';
        if (!in_array($name, ['ORIGINAL', 'TEXT'], TRUE) || $href === '') {
          continue;
        }
        $sResp = $this->httpClient->request('GET', $href, ['timeout' => 15]);
        $bitstreams = json_decode((string) $sResp->getBody(), TRUE)['_embedded']['bitstreams'] ?? [];
        foreach ($bitstreams as $bs) {
          $dl = $bs['_links']['content']['href'] ?? '';
          $bsName = strtolower((string) ($bs['name'] ?? ''));
          if ($name === 'ORIGINAL' && $pdfUrl === '' && str_ends_with($bsName, '.pdf')) {
            $pdfUrl = $dl;
            $checksum = (string) ($bs['checkSum']['value'] ?? '');
          }
          elseif ($name === 'TEXT' && $textUrl === '' && $dl !== '') {
            $textUrl = $dl;
          }
        }
      }
    }
    catch (\Throwable) {
      // Non-fatal: metadata still ingests cleanly even if bitstream lookup fails.
    }

    return [$pdfUrl, $textUrl, $checksum];
  }

}
