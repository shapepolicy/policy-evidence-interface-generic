<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;
use Smalot\PdfParser\Parser;

/**
 * Plain Drupal service that extracts readable text from PDF attachments.
 *
 * Enforces ContentAccessPolicy (published state, Drupal view/download
 * permissions, tag restrictions, and dc.rights licence rules) and caches
 * parsed page text in Drupal's cache backend so repeated reads do not re-parse
 * the same file. Contains no MCP or Tool API dependencies.
 */
class PdfReaderService {

  /**
   * Minimum fraction of Unicode letter characters required for extractable text.
   */
  private const MIN_LETTER_RATIO = 0.2;

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly FileSystemInterface $fileSystem,
    protected readonly CacheBackendInterface $cache,
    protected readonly ContentAccessPolicy $contentAccessPolicy,
  ) {}

  /**
   * Extracts a single 1-based page from a publication node's attached PDF.
   *
   * @return array{
   *   ok: bool,
   *   error?: string,
   *   nid?: int,
   *   title?: string,
   *   file_name?: string,
   *   file_uri?: string,
   *   page?: int,
   *   total_pages?: int,
   *   text?: string,
   *   cached?: bool
   * }
   */
  public function readPage(int $nid, int $pageNumber = 1, ?AccountInterface $account = NULL): array {
    if ($nid <= 0) {
      return ['ok' => FALSE, 'error' => 'A valid nid is required.'];
    }

    /** @var \Drupal\node\NodeInterface|null $node */
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface) {
      return ['ok' => FALSE, 'error' => "Node {$nid} not found."];
    }

    if ($deniedReason = $this->contentAccessPolicy->checkNodeAccess($node, $account)) {
      return ['ok' => FALSE, 'error' => $deniedReason];
    }

    $file = $this->findAttachedPdf($node);
    if (!$file instanceof FileInterface) {
      return ['ok' => FALSE, 'error' => "Node {$nid} has no PDF file attached."];
    }

    if ($fileDenied = $this->contentAccessPolicy->checkFileAccess($file, $node, $account)) {
      return ['ok' => FALSE, 'error' => $fileDenied];
    }

    $extracted = $this->extractPages($file, $node);
    if (!$extracted['ok']) {
      return $extracted;
    }

    $pages = $extracted['pages'];
    $totalPages = count($pages);
    $pageIndex = $pageNumber - 1;

    if ($pageIndex < 0 || $pageIndex >= $totalPages) {
      return [
        'ok' => FALSE,
        'error' => "Page {$pageNumber} is out of range. This PDF has {$totalPages} page(s).",
      ];
    }

    $text = $pages[$pageIndex];
    $letterCount = preg_match_all('/\p{L}/u', $text);
    $charCount = max(mb_strlen($text, 'UTF-8'), 1);
    if (($letterCount / $charCount) < self::MIN_LETTER_RATIO) {
      return [
        'ok' => FALSE,
        'error' => 'This PDF page contains non-extractable text (likely font-encoded or scanned).',
      ];
    }

    return [
      'ok' => TRUE,
      'nid' => $nid,
      'title' => (string) $node->label(),
      'file_name' => (string) $file->getFilename(),
      'file_uri' => (string) $file->getFileUri(),
      'page' => $pageNumber,
      'total_pages' => $totalPages,
      'text' => $text,
      'cached' => $extracted['cached'],
    ];
  }

  /**
   * Finds the first PDF File entity attached to a node.
   */
  public function findAttachedPdf(NodeInterface $node): ?FileInterface {
    $preferred = ['field_pdf_article', 'field_pdf_file', 'field_pdf', 'field_file'];
    foreach ($preferred as $candidate) {
      if ($node->hasField($candidate) && !$node->get($candidate)->isEmpty()) {
        $entity = $node->get($candidate)->entity;
        if ($entity instanceof FileInterface) {
          return $entity;
        }
      }
    }

    foreach ($node->getFieldDefinitions() as $fieldName => $definition) {
      if ($definition->getType() !== 'file' || !$node->hasField($fieldName) || $node->get($fieldName)->isEmpty()) {
        continue;
      }

      foreach ($node->get($fieldName)->referencedEntities() as $entity) {
        if (!$entity instanceof FileInterface) {
          continue;
        }

        $mime = strtolower((string) $entity->getMimeType());
        $filename = strtolower((string) $entity->getFilename());
        if ($mime === 'application/pdf' || str_ends_with($filename, '.pdf')) {
          return $entity;
        }
      }
    }

    return NULL;
  }

  /**
   * Returns normalized text per page, backed by Drupal's cache.
   *
   * @return array{ok: bool, pages?: list<string>, cached?: bool, error?: string}
   */
  protected function extractPages(FileInterface $file, NodeInterface $node): array {
    $nid = $node->id();
    $cid = sprintf(
      'pei:pdf_extract:%s:%s',
      (string) $file->id(),
      (string) $file->getChangedTime(),
    );

    $cached = $this->cache->get($cid);
    if ($cached && is_array($cached->data)) {
      return [
        'ok' => TRUE,
        'pages' => $cached->data,
        'cached' => TRUE,
      ];
    }

    $fullPath = $this->fileSystem->realpath($file->getFileUri());
    if (!$fullPath || !file_exists($fullPath)) {
      return ['ok' => FALSE, 'error' => "PDF file not found on disk for node {$nid}."];
    }
    if (!is_readable($fullPath)) {
      return ['ok' => FALSE, 'error' => "PDF file is not readable for node {$nid}."];
    }

    try {
      $parser = new Parser();
      $pdf = $parser->parseFile($fullPath);
      $pages = [];
      foreach ($pdf->getPages() as $page) {
        $pages[] = $this->normalizeExtractedText($page->getText());
      }
    }
    catch (\Throwable $e) {
      return ['ok' => FALSE, 'error' => 'Failed to parse PDF: ' . $e->getMessage()];
    }

    $tags = Cache::mergeTags($file->getCacheTags(), $node->getCacheTags());
    $this->cache->set($cid, $pages, Cache::PERMANENT, $tags);

    return [
      'ok' => TRUE,
      'pages' => $pages,
      'cached' => FALSE,
    ];
  }

  /**
   * Normalizes raw PDF text while preserving Unicode letters and paragraphs.
   */
  protected function normalizeExtractedText(string $text): string {
    $text = str_replace("\0", '', $text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = (string) preg_replace('/[^\P{C}\n\t]+/u', '', $text);
    $text = (string) preg_replace('/[ \t]+/', ' ', $text);
    $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);
    return mb_convert_encoding($text, 'UTF-8', 'auto');
  }

}
