<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Session\AccountInterface;
use GuzzleHttp\ClientInterface;

/**
 * Plain Drupal OAI-PMH harvester (supports xoai & oai_dc with resumptionToken).
 *
 * Parses OAI-PMH records into standard Ingest Envelopes and feeds them into
 * EvidenceIngestService so every harvested record obeys deduplication, PDF
 * retention policy, and Drupal Content Moderation. Contains no MCP or Tool API
 * dependencies.
 */
class OaiPmhHarvesterService {

  public function __construct(
    protected readonly ClientInterface $httpClient,
    protected readonly EvidenceIngestService $ingestService,
  ) {}

  /**
   * Harvests up to $limit records from an OAI-PMH endpoint into Draft/Needs Review.
   *
   * @return array{ok: bool, harvested: int, created: int, updated: int, duplicates: int, errors: list<string>, nids: list<int>}
   */
  public function harvest(
    string $baseUrl,
    string $setSpec,
    AccountInterface $account,
    string $metadataPrefix = 'xoai',
    int $limit = 25,
    ?string $collectionName = NULL,
    ?string $fromDatestamp = NULL,
    bool $fetchTextOrPdf = TRUE,
  ): array {
    $limit = max(1, min($limit, 500));
    $summary = [
      'ok' => TRUE,
      'harvested' => 0,
      'created' => 0,
      'updated' => 0,
      'duplicates' => 0,
      'errors' => [],
      'nids' => [],
    ];

    $resumptionToken = NULL;

    while ($summary['harvested'] < $limit) {
      $query = ['verb' => 'ListRecords'];
      if ($resumptionToken !== NULL) {
        $query['resumptionToken'] = $resumptionToken;
      }
      else {
        $query['metadataPrefix'] = $metadataPrefix;
        if ($setSpec !== '') {
          $query['set'] = $setSpec;
        }
        if ($fromDatestamp !== NULL && trim($fromDatestamp) !== '') {
          $query['from'] = trim($fromDatestamp);
        }
      }

      try {
        $resp = $this->httpClient->request('GET', $baseUrl, [
          'query' => $query,
          'timeout' => 30,
          'headers' => ['User-Agent' => 'ShapePolicy-PEI-Harvester/0.4'],
        ]);
        $xmlString = (string) $resp->getBody();
      }
      catch (\Throwable $e) {
        $summary['ok'] = FALSE;
        $summary['errors'][] = 'OAI-PMH HTTP error: ' . $e->getMessage();
        break;
      }

      $parsed = $this->parseListRecordsXml($xmlString, $metadataPrefix);
      if (!empty($parsed['error'])) {
        $summary['ok'] = FALSE;
        $summary['errors'][] = $parsed['error'];
        break;
      }

      foreach ($parsed['records'] as $rec) {
        if ($summary['harvested'] >= $limit) {
          break;
        }

        $envelope = [
          'source_id' => $rec['source_id'],
          'source_url' => $rec['source_url'],
          'fetch_remote' => $fetchTextOrPdf,
          'pdf_url' => $fetchTextOrPdf ? ($rec['pdf_url'] ?? '') : '',
          'text_url' => $fetchTextOrPdf ? ($rec['text_url'] ?? '') : '',
          'checksum' => $rec['checksum'] ?? '',
          'collection' => $collectionName ?: $setSpec,
          'metadata' => $rec['metadata'],
          'moderation_state' => 'needs_review',
          'provenance' => sprintf(
            'Harvested via OAI-PMH (%s, set=%s, id=%s) on %s.',
            $metadataPrefix,
            $setSpec ?: 'all',
            $rec['source_id'],
            date('Y-m-d'),
          ),
        ];

        $res = $this->ingestService->ingest($envelope, $account);
        $summary['harvested']++;
        if (!$res['ok']) {
          $summary['errors'][] = $rec['source_id'] . ': ' . ($res['error'] ?? 'Ingest failed');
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

      $resumptionToken = $parsed['resumptionToken'];
      if ($resumptionToken === NULL || $resumptionToken === '') {
        break;
      }
    }

    return $summary;
  }

  /**
   * Parses an OAI-PMH ListRecords XML document (xoai or oai_dc).
   *
   * @return array{records: list<array<string, mixed>>, resumptionToken: string|null, error?: string}
   */
  public function parseListRecordsXml(string $xmlString, string $metadataPrefix = 'xoai'): array {
    $prev = libxml_use_internal_errors(TRUE);
    $xml = simplexml_load_string($xmlString);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    if ($xml === FALSE) {
      return ['records' => [], 'resumptionToken' => NULL, 'error' => 'Invalid OAI-PMH XML response.'];
    }

    $xml->registerXPathNamespace('oai', 'http://www.openarchives.org/OAI/2.0/');
    $errors = $xml->xpath('//oai:error');
    if (!empty($errors)) {
      return ['records' => [], 'resumptionToken' => NULL, 'error' => 'OAI-PMH error: ' . (string) $errors[0]];
    }

    $records = [];
    $recordNodes = $xml->xpath('//oai:ListRecords/oai:record') ?: [];
    foreach ($recordNodes as $node) {
      $node->registerXPathNamespace('oai', 'http://www.openarchives.org/OAI/2.0/');
      $header = $node->xpath('oai:header')[0] ?? NULL;
      if ($header && strtolower((string) ($header['status'] ?? '')) === 'deleted') {
        continue;
      }
      $oaiId = trim((string) (($node->xpath('oai:header/oai:identifier')[0] ?? '')));

      if ($metadataPrefix === 'xoai') {
        $parsed = $this->extractXoaiRecord($node, $oaiId);
      }
      else {
        $parsed = $this->extractOaiDcRecord($node, $oaiId);
      }

      if ($parsed !== NULL) {
        $records[] = $parsed;
      }
    }

    $tokenNodes = $xml->xpath('//oai:ListRecords/oai:resumptionToken');
    $token = !empty($tokenNodes) ? trim((string) $tokenNodes[0]) : NULL;

    return [
      'records' => $records,
      'resumptionToken' => $token !== '' ? $token : NULL,
    ];
  }

  /**
   * Extracts Dublin Core fields and ORIGINAL/TEXT bitstream URLs from xoai XML.
   */
  protected function extractXoaiRecord(\SimpleXMLElement $recordNode, string $oaiId): ?array {
    $recordNode->registerXPathNamespace('xoai', 'http://www.lyncode.com/xoai');
    $dcRoot = $recordNode->xpath('.//xoai:element[@name="dc"]')[0] ?? NULL;
    if (!$dcRoot) {
      return $this->extractOaiDcRecord($recordNode, $oaiId);
    }

    $dc = [];
    $single = ['dc.title', 'dc.publisher', 'dc.date', 'dc.description', 'dc.source', 'dc.language', 'dc.rights'];

    $attrName = static function (\SimpleXMLElement $node): string {
      $attrs = $node->attributes();
      if ($attrs !== NULL && isset($attrs['name'])) {
        return (string) $attrs['name'];
      }
      return (string) ($node['name'] ?? '');
    };

    $collectFields = static function (\SimpleXMLElement $el) use (&$collectFields, $attrName): array {
      $vals = [];
      foreach ($el->children('http://www.lyncode.com/xoai') as $child) {
        if ($child->getName() === 'field' && $attrName($child) === 'value') {
          $v = trim((string) $child);
          if ($v !== '') {
            $vals[] = $v;
          }
        }
        elseif ($child->getName() === 'element') {
          $vals = array_merge($vals, $collectFields($child));
        }
      }
      return $vals;
    };

    $map = [
      'title' => 'dc.title',
      'contributor' => 'dc.creator',
      'creator' => 'dc.creator',
      'subject' => 'dc.subject',
      'description' => 'dc.description',
      'publisher' => 'dc.publisher',
      'date' => 'dc.date',
      'type' => 'dc.type',
      'format' => 'dc.format',
      'identifier' => 'dc.identifier',
      'source' => 'dc.source',
      'language' => 'dc.language',
      'relation' => 'dc.relation',
      'coverage' => 'dc.coverage',
      'rights' => 'dc.rights',
    ];

    foreach ($dcRoot->children('http://www.lyncode.com/xoai') as $el) {
      $name = $attrName($el);
      if (!isset($map[$name])) {
        continue;
      }
      // For `date`, prefer `issued` sub-element if present.
      if ($name === 'date') {
        $el->registerXPathNamespace('xoai', 'http://www.lyncode.com/xoai');
        $issued = $el->xpath('xoai:element[@name="issued"]')[0] ?? NULL;
        $vals = $issued ? $collectFields($issued) : $collectFields($el);
      }
      else {
        $vals = $collectFields($el);
      }
      if ($vals === []) {
        continue;
      }
      $dcKey = $map[$name];
      if (in_array($dcKey, $single, TRUE)) {
        $dc[$dcKey] ??= $vals[0];
      }
      else {
        $dc[$dcKey] = array_values(array_unique(array_merge($dc[$dcKey] ?? [], $vals)));
      }
    }

    // Extract ORIGINAL PDF and TEXT bitstream URLs & checksum.
    $pdfUrl = '';
    $textUrl = '';
    $checksum = '';
    $bundles = $recordNode->xpath('.//xoai:element[@name="bundles"]/xoai:element[@name="bundle"]') ?: [];
    foreach ($bundles as $bundle) {
      $bName = '';
      foreach ($bundle->children('http://www.lyncode.com/xoai') as $bc) {
        if ($bc->getName() === 'field' && $attrName($bc) === 'name') {
          $bName = (string) $bc;
        }
      }
      $bundle->registerXPathNamespace('xoai', 'http://www.lyncode.com/xoai');
      $bitstreams = $bundle->xpath('.//xoai:element[@name="bitstream"]') ?: [];
      foreach ($bitstreams as $bs) {
        $fields = [];
        foreach ($bs->children('http://www.lyncode.com/xoai') as $f) {
          if ($f->getName() === 'field') {
            $fields[$attrName($f)] = trim((string) $f);
          }
        }
        $bsUrl = $fields['url'] ?? '';
        $bsFormat = strtolower($fields['format'] ?? '');
        $bsName = strtolower($fields['name'] ?? '');
        if ($bName === 'ORIGINAL' && $pdfUrl === '' && ($bsFormat === 'application/pdf' || str_ends_with($bsName, '.pdf'))) {
          $pdfUrl = $bsUrl;
          $checksum = $fields['checksum'] ?? '';
        }
        elseif ($bName === 'TEXT' && $textUrl === '' && $bsUrl !== '') {
          $textUrl = $bsUrl;
        }
      }
    }

    $sourceUrl = (string) ($dc['dc.source'] ?? '');
    if ($sourceUrl === '' && !empty($dc['dc.identifier'])) {
      foreach ((array) $dc['dc.identifier'] as $id) {
        if (str_starts_with($id, 'http://') || str_starts_with($id, 'https://')) {
          $sourceUrl = $id;
          break;
        }
      }
    }

    return [
      'source_id' => $oaiId,
      'title' => (string) ($dc['dc.title'] ?? ''),
      'source_url' => $sourceUrl,
      'pdf_url' => $pdfUrl,
      'text_url' => $textUrl,
      'checksum' => $checksum,
      'metadata' => $dc,
    ];
  }

  /**
   * Extracts Dublin Core fields from standard oai_dc XML.
   */
  protected function extractOaiDcRecord(\SimpleXMLElement $recordNode, string $oaiId): ?array {
    $dcNodes = $recordNode->xpath('.//*[namespace-uri()="http://purl.org/dc/elements/1.1/"]') ?: [];
    if ($dcNodes === []) {
      return NULL;
    }

    $dc = [];
    $single = ['dc.title', 'dc.publisher', 'dc.date', 'dc.description', 'dc.source', 'dc.language', 'dc.rights'];
    foreach ($dcNodes as $el) {
      $val = trim((string) $el);
      if ($val === '') {
        continue;
      }
      $dcKey = 'dc.' . $el->getName();
      if (in_array($dcKey, $single, TRUE)) {
        $dc[$dcKey] ??= $val;
      }
      else {
        $dc[$dcKey] ??= [];
        if (!in_array($val, $dc[$dcKey], TRUE)) {
          $dc[$dcKey][] = $val;
        }
      }
    }

    $sourceUrl = (string) ($dc['dc.source'] ?? '');
    if ($sourceUrl === '' && !empty($dc['dc.identifier'])) {
      foreach ((array) $dc['dc.identifier'] as $id) {
        if (str_starts_with($id, 'http://') || str_starts_with($id, 'https://')) {
          $sourceUrl = $id;
          break;
        }
      }
    }

    return [
      'source_id' => $oaiId,
      'title' => (string) ($dc['dc.title'] ?? ''),
      'source_url' => $sourceUrl,
      'pdf_url' => '',
      'text_url' => '',
      'checksum' => '',
      'metadata' => $dc,
    ];
  }

}
