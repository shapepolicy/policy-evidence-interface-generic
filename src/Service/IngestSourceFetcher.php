<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use GuzzleHttp\ClientInterface;
use Smalot\PdfParser\Parser;

/**
 * Fetches source URLs/PDFs and extracts front-matter text & embedded metadata.
 *
 * Supports ephemeral extraction (extract_and_delete) so metadata can be parsed
 * from a PDF without retaining third-party files on disk, as well as storing
 * files for internal review (store_hidden) or attachment (store_and_attach).
 * Contains no MCP or Tool API dependencies.
 */
class IngestSourceFetcher {

  /**
   * Maximum characters of extracted front-matter text retained for cataloguing.
   */
  public const MAX_EXTRACTED_CHARS = 12000;

  /**
   * Maximum PDF bytes allowed during remote fetch (25 MB).
   */
  private const MAX_PDF_BYTES = 26214400;

  public function __construct(
    protected readonly ClientInterface $httpClient,
    protected readonly FileSystemInterface $fileSystem,
  ) {}

  /**
   * Extracts metadata and front-matter text from a local PDF path.
   *
   * @return array{
   *   ok: bool,
   *   error?: string,
   *   checksum?: string,
   *   size_bytes?: int,
   *   total_pages?: int,
   *   extracted_text?: string,
   *   extractable?: bool,
   *   embedded_metadata?: array<string, mixed>,
   *   detected_rights?: string|null
   * }
   */
  public function inspectLocalPdf(string $localPath, int $maxFrontPages = 3): array {
    if (!file_exists($localPath) || !is_readable($localPath)) {
      return ['ok' => FALSE, 'error' => 'PDF file is missing or not readable.'];
    }

    $size = (int) filesize($localPath);
    $checksum = hash_file('sha256', $localPath) ?: '';

    try {
      $parser = new Parser();
      $pdf = $parser->parseFile($localPath);
      $pages = $pdf->getPages();
      $totalPages = count($pages);
      $details = $pdf->getDetails();

      // Sample front pages + final page (often holds colophon / licence info).
      $indices = [];
      for ($i = 0; $i < min($maxFrontPages, $totalPages); $i++) {
        $indices[] = $i;
      }
      if ($totalPages > $maxFrontPages) {
        $indices[] = $totalPages - 1;
      }

      $chunks = [];
      foreach (array_unique($indices) as $idx) {
        $pageText = $this->cleanText($pages[$idx]->getText());
        if ($pageText !== '') {
          $chunks[] = sprintf("[Page %d of %d]\n%s", $idx + 1, $totalPages, $pageText);
        }
      }

      $combined = mb_substr(implode("\n\n", $chunks), 0, self::MAX_EXTRACTED_CHARS, 'UTF-8');
      $letters = preg_match_all('/\p{L}/u', $combined);
      $chars = max(mb_strlen($combined, 'UTF-8'), 1);
      $extractable = $combined !== '' && (($letters / $chars) >= 0.2);

      $embedded = [];
      if (!empty($details['Title']) && is_string($details['Title'])) {
        $embedded['dc.title'] = trim($details['Title']);
      }
      if (!empty($details['Author']) && is_string($details['Author'])) {
        $embedded['dc.creator'] = [trim($details['Author'])];
      }
      if (!empty($details['CreationDate']) && is_string($details['CreationDate'])) {
        if (preg_match('/(19|20)\d{2}/', $details['CreationDate'], $m)) {
          $embedded['dc.date'] = $m[0];
        }
      }

      return [
        'ok' => TRUE,
        'checksum' => $checksum,
        'size_bytes' => $size,
        'total_pages' => $totalPages,
        'extracted_text' => $combined,
        'extractable' => $extractable,
        'embedded_metadata' => $embedded,
        'detected_rights' => $this->detectExplicitRights($combined),
      ];
    }
    catch (\Throwable $e) {
      return [
        'ok' => FALSE,
        'error' => 'PDF parse failed: ' . $e->getMessage(),
        'checksum' => $checksum,
        'size_bytes' => $size,
      ];
    }
  }

  /**
   * Fetches a remote URL (PDF, text, or HTML page) and extracts signals.
   *
   * If the URL serves a PDF, writes to a temporary file, runs inspectLocalPdf(),
   * and either deletes the temp file (extract_and_delete) or persists it as a
   * Drupal File entity (store_hidden / store_and_attach).
   *
   * @return array<string, mixed>
   */
  public function fetchUrl(string $url, string $pdfRetention = 'extract_and_delete', ?string $preferredFilename = NULL): array {
    $url = trim($url);
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
      return ['ok' => FALSE, 'error' => 'Invalid source URL.'];
    }
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], TRUE)) {
      return ['ok' => FALSE, 'error' => 'Only http:// and https:// URLs are permitted.'];
    }

    try {
      $response = $this->httpClient->request('GET', $url, [
        'timeout' => 25,
        'connect_timeout' => 10,
        'headers' => [
          'User-Agent' => 'ShapePolicy-PEI-Ingest/0.4 (+https://shapepolicy.au)',
        ],
      ]);
      $contentType = strtolower($response->getHeaderLine('Content-Type'));
      $body = (string) $response->getBody();
    }
    catch (\Throwable $e) {
      return ['ok' => FALSE, 'error' => 'Failed to fetch URL: ' . $e->getMessage()];
    }

    if (strlen($body) > self::MAX_PDF_BYTES) {
      return ['ok' => FALSE, 'error' => 'Remote file exceeds 25 MB safety limit.'];
    }

    $isPdf = str_contains($contentType, 'application/pdf')
      || str_starts_with($body, '%PDF-')
      || str_ends_with(strtolower((string) parse_url($url, PHP_URL_PATH)), '.pdf');

    if ($isPdf) {
      $tmpFile = tempnam(sys_get_temp_dir(), 'pei_pdf_');
      if ($tmpFile === FALSE) {
        return ['ok' => FALSE, 'error' => 'Unable to allocate temporary staging file.'];
      }
      file_put_contents($tmpFile, $body);
      $result = $this->inspectLocalPdf($tmpFile);
      $result['source_kind'] = 'pdf';
      $result['source_url'] = $url;

      $storedFile = NULL;
      if ($result['ok'] && in_array($pdfRetention, ['store_hidden', 'store_and_attach'], TRUE)) {
        $filename = $preferredFilename ?: basename((string) parse_url($url, PHP_URL_PATH));
        if ($filename === '' || !str_ends_with(strtolower($filename), '.pdf')) {
          $filename = 'document_' . substr((string) ($result['checksum'] ?? uniqid()), 0, 10) . '.pdf';
        }
        $storedFile = $this->persistPdfBytes($body, $filename);
      }

      // Always clean up temporary staging file.
      @unlink($tmpFile);

      $result['file_entity'] = $storedFile;
      $result['pdf_stored'] = $storedFile instanceof FileInterface;
      $result['pdf_retention_applied'] = $pdfRetention;
      return $result;
    }

    if (str_contains($contentType, 'text/plain')) {
      $clean = mb_substr($this->cleanText($body), 0, self::MAX_EXTRACTED_CHARS, 'UTF-8');
      return [
        'ok' => TRUE,
        'source_kind' => 'text',
        'source_url' => $url,
        'checksum' => hash('sha256', $body),
        'extracted_text' => $clean,
        'extractable' => $clean !== '',
        'embedded_metadata' => [],
        'detected_rights' => $this->detectExplicitRights($clean),
        'pdf_stored' => FALSE,
        'pdf_retention_applied' => $pdfRetention,
      ];
    }

    // HTML landing page: parse <title> and Dublin Core / citation / OG meta tags.
    $htmlMeta = $this->extractHtmlMetadata($body);
    $plainBody = mb_substr($this->cleanText(strip_tags(preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $body) ?? $body)), 0, self::MAX_EXTRACTED_CHARS, 'UTF-8');

    return [
      'ok' => TRUE,
      'source_kind' => 'html',
      'source_url' => $url,
      'checksum' => hash('sha256', $body),
      'extracted_text' => $plainBody,
      'extractable' => $plainBody !== '',
      'embedded_metadata' => $htmlMeta,
      'detected_rights' => $htmlMeta['dc.rights'] ?? $this->detectExplicitRights($plainBody),
      'pdf_stored' => FALSE,
      'pdf_retention_applied' => $pdfRetention,
    ];
  }

  /**
   * Persists PDF bytes as a permanent Drupal File entity in public://publications.
   */
  public function persistPdfBytes(string $bytes, string $filename): ?FileInterface {
    $safeName = preg_replace('/[^a-zA-Z0-9._-]+/', '_', basename($filename)) ?: 'document.pdf';
    if (!str_ends_with(strtolower($safeName), '.pdf')) {
      $safeName .= '.pdf';
    }
    $dir = 'public://publications';
    $this->fileSystem->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $destUri = $dir . '/' . substr(hash('sha256', $bytes), 0, 8) . '_' . $safeName;
    $realDir = $this->fileSystem->realpath($dir);
    if (!$realDir) {
      return NULL;
    }
    file_put_contents($realDir . '/' . basename($destUri), $bytes);

    $file = File::create([
      'uri' => $destUri,
      'filename' => $safeName,
      'filemime' => 'application/pdf',
      'status' => 1,
    ]);
    $file->save();
    return $file;
  }

  /**
   * Detects explicit Creative Commons or Crown Copyright statements without guessing.
   */
  public function detectExplicitRights(string $text): ?string {
    if (preg_match('/\bCC[\s-]?BY(?:-(?:NC|ND|SA))*\s*[0-9.]*/i', $text, $m)) {
      return strtoupper(preg_replace('/\s+/', '-', trim($m[0])) ?? trim($m[0]));
    }
    if (preg_match('/Creative Commons Attribution[^.\n]{0,80}/i', $text, $m)) {
      return trim($m[0]);
    }
    return NULL;
  }

  /**
   * Parses HTML <title> and Dublin Core / citation / OpenGraph meta tags.
   *
   * @return array<string, mixed>
   */
  protected function extractHtmlMetadata(string $html): array {
    $meta = [];
    $dom = new \DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);

    $titles = $dom->getElementsByTagName('title');
    if ($titles->length > 0) {
      $t = trim($titles->item(0)->textContent);
      if ($t !== '') {
        $meta['dc.title'] = $t;
      }
    }

    $map = [
      'dc.title' => 'dc.title',
      'dcterms.title' => 'dc.title',
      'citation_title' => 'dc.title',
      'og:title' => 'dc.title',
      'dc.creator' => 'dc.creator',
      'citation_author' => 'dc.creator',
      'dc.publisher' => 'dc.publisher',
      'citation_publisher' => 'dc.publisher',
      'dc.date' => 'dc.date',
      'citation_publication_date' => 'dc.date',
      'dc.description' => 'dc.description',
      'description' => 'dc.description',
      'og:description' => 'dc.description',
      'dc.rights' => 'dc.rights',
      'dcterms.license' => 'dc.rights',
      'dc.language' => 'dc.language',
      'citation_doi' => 'dc.identifier',
      'dc.identifier' => 'dc.identifier',
    ];
    $multi = ['dc.creator', 'dc.identifier', 'dc.subject'];

    foreach ($dom->getElementsByTagName('meta') as $tag) {
      $name = strtolower(trim($tag->getAttribute('name') ?: $tag->getAttribute('property')));
      $content = trim($tag->getAttribute('content'));
      if ($name === '' || $content === '' || !isset($map[$name])) {
        continue;
      }
      $dcKey = $map[$name];
      if (in_array($dcKey, $multi, TRUE)) {
        $meta[$dcKey] ??= [];
        if (!in_array($content, $meta[$dcKey], TRUE)) {
          $meta[$dcKey][] = $content;
        }
      }
      elseif (empty($meta[$dcKey])) {
        $meta[$dcKey] = $content;
      }
    }

    return $meta;
  }

  /**
   * Cleans extracted text while preserving Unicode letters and paragraph breaks.
   */
  protected function cleanText(string $text): string {
    $text = str_replace("\0", '', $text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = (string) preg_replace('/[^\P{C}\n\t]+/u', '', $text);
    $text = (string) preg_replace('/[ \t]+/', ' ', $text);
    $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);
    return trim(mb_convert_encoding($text, 'UTF-8', 'auto'));
  }

}
