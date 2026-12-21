<?php

namespace Drupal\policy_evidence_interface\Plugin\McpTool;

use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;
use Drupal\policy_evidence_interface\Plugin\McpToolBase;
use Smalot\PdfParser\Parser;

/**
 * Extracts text from a PDF document attached to a publication record.
 *
 * @McpTool(
 *   id = "read_node_pdf",
 *   tool_name = "read_node_pdf",
 *   description = "Extract readable text from a specific page of a PDF publication attached to a published catalogue record by its numeric ID (nid). Returns page text, page number, and total page count for citing source evidence."
 * )
 */
class ReadNodePdf extends McpToolBase {

  /**
   * {@inheritdoc}
   */
  protected function inputSchema(): array {
    return [
      'type'       => 'object',
      'properties' => [
        'nid' => [
          'type'        => 'integer',
          'description' => 'The numeric record ID (nid) of the publication whose PDF attachment should be read.',
        ],
        'page_start' => [
          'type'        => 'integer',
          'description' => 'Page number to extract (1-based index). Defaults to 1.',
          'default'     => 1,
        ],
      ],
      'required' => ['nid'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments): mixed {
    $nid = (int) ($arguments['nid'] ?? 0);
    $page_start = (int) ($arguments['page_start'] ?? 1);

    if (!$nid) {
      return ['error' => 'A valid nid is required.'];
    }

    /** @var \Drupal\node\NodeInterface|null $node */
    $node = \Drupal::entityTypeManager()->getStorage('node')->load($nid);

    if (!$node) {
      return ['error' => "Node {$nid} not found."];
    }

    /** @var \Drupal\policy_evidence_interface\Service\ContentAccessPolicy $policy */
    $policy = \Drupal::service('policy_evidence_interface.content_access_policy');
    if ($deniedReason = $policy->checkNodeAccess($node)) {
      return ['error' => $deniedReason];
    }

    $file = $this->findAttachedPdf($node);

    if (!$file) {
      return ['error' => "Node {$nid} has no PDF file attached."];
    }

    if ($fileDenied = $policy->checkFileAccess($file, $node)) {
      return ['error' => $fileDenied];
    }

    $full_path = \Drupal::service('file_system')->realpath($file->getFileUri());

    if (!$full_path || !file_exists($full_path)) {
      return ['error' => "PDF file not found on disk for node {$nid}."];
    }

    if (!is_readable($full_path)) {
      return ['error' => "PDF file is not readable for node {$nid}."];
    }

    // Parse the PDF.
    try {
      $parser = new Parser();
      $pdf    = $parser->parseFile($full_path);
      $pages  = $pdf->getPages();
      $total_pages = count($pages);

      $page_index = $page_start - 1;

      if ($page_index < 0 || $page_index >= $total_pages) {
        return ['error' => "Page {$page_start} is out of range. This PDF has {$total_pages} page(s)."];
      }

      $text = $pages[$page_index]->getText();
      $text = str_replace("\0", '', $text);
      $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
      $text = preg_replace('/[^\P{C}\n\t]+/u', '', $text);
      $text = preg_replace('/[ \t]+/', ' ', $text);
      $text = preg_replace('/\n{3,}/', "\n\n", $text);
      $text = mb_convert_encoding($text, 'UTF-8', 'auto');

      $letterCount = preg_match_all('/\p{L}/u', $text);
      $charCount = max(mb_strlen($text, 'UTF-8'), 1);
      if (($letterCount / $charCount) < 0.2) {
        return ['error' => 'This PDF page contains non-extractable text (likely font-encoded or scanned).'];
      }
    }
    catch (\Throwable $e) {
      return ['error' => 'Failed to parse PDF: ' . $e->getMessage()];
    }

    return [
      'nid'         => $nid,
      'title'       => $node->label(),
      'file_name'   => $file->getFilename(),
      'file_uri'    => $file->getFileUri(),
      'page'        => $page_start,
      'total_pages' => $total_pages,
      'text'        => $text,
    ];
  }

  /**
   * Finds the first PDF File entity attached to a node.
   */
  protected function findAttachedPdf(NodeInterface $node): ?FileInterface {
    $preferred = ['field_pdf_article', 'field_pdf_file', 'field_pdf', 'field_file'];
    foreach ($preferred as $candidate) {
      if ($node->hasField($candidate) && !$node->get($candidate)->isEmpty()) {
        $entity = $node->get($candidate)->entity;
        if ($entity instanceof FileInterface) {
          return $entity;
        }
      }
    }

    foreach ($node->getFieldDefinitions() as $field_name => $definition) {
      if ($definition->getType() !== 'file' || !$node->hasField($field_name) || $node->get($field_name)->isEmpty()) {
        continue;
      }
      foreach ($node->get($field_name)->referencedEntities() as $entity) {
        if ($entity instanceof FileInterface) {
          $mime = strtolower((string) $entity->getMimeType());
          $name = strtolower((string) $entity->getFilename());
          if ($mime === 'application/pdf' || str_ends_with($name, '.pdf')) {
            return $entity;
          }
        }
      }
    }

    return NULL;
  }

}
