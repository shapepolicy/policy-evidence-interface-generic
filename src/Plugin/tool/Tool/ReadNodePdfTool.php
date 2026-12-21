<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\policy_evidence_interface\Service\PdfReaderService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Thin Tool API adapter exposing PdfReaderService through Tool Bridge.
 */
#[Tool(
  id: 'policy_evidence_interface:read_node_pdf',
  label: new TranslatableMarkup('Read publication PDF page'),
  description: new TranslatableMarkup('Extract readable text from a specific 1-based page of a PDF attached to a published catalogue record by its numeric node ID (nid). Enforces Drupal access and dc.rights licence rules.'),
  operation: ToolOperation::Read,
  permission: 'access content',
  input_definitions: [
    'nid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The numeric record ID (nid) of the publication whose PDF attachment should be read.'),
      constraints: [
        'Range' => ['min' => 1],
      ],
    ),
    'page_start' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Page number'),
      description: new TranslatableMarkup('1-based page number to extract. Defaults to 1.'),
      required: FALSE,
      default_value: 1,
      constraints: [
        'Range' => ['min' => 1],
      ],
    ),
  ],
  output_definitions: [
    'nid' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('Numeric node ID of the publication.'),
    ),
    'title' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('Publication title.'),
    ),
    'file_name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('File name'),
      description: new TranslatableMarkup('Filename of the PDF attachment.'),
    ),
    'file_uri' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('File URI'),
      description: new TranslatableMarkup('Drupal stream wrapper URI of the PDF attachment.'),
    ),
    'page' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Page'),
      description: new TranslatableMarkup('1-based page number extracted.'),
    ),
    'total_pages' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Total pages'),
      description: new TranslatableMarkup('Total number of pages in the PDF.'),
    ),
    'text' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Extracted text'),
      description: new TranslatableMarkup('Normalized plain text extracted from the requested page.'),
    ),
    'cached' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Cached'),
      description: new TranslatableMarkup('Whether the extracted page text was served from cache.'),
    ),
  ],
)]
final class ReadNodePdfTool extends ToolBase {

  protected PdfReaderService $pdfReader;


  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->pdfReader = $container->get('policy_evidence_interface.pdf_reader');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $nid = (int) ($values['nid'] ?? 0);
    $pageStart = (int) ($values['page_start'] ?? 1);

    $result = $this->pdfReader->readPage($nid, $pageStart, $this->currentUser);
    if (!$result['ok']) {
      return ExecutableResult::failure($this->t('@error', ['@error' => $result['error'] ?? 'Failed to read PDF.']));
    }

    return ExecutableResult::success(
      $this->t('Extracted page @page of @total from node @nid.', [
        '@page' => $result['page'],
        '@total' => $result['total_pages'],
        '@nid' => $result['nid'],
      ]),
      [
        'nid' => $result['nid'],
        'title' => $result['title'],
        'file_name' => $result['file_name'],
        'file_uri' => $result['file_uri'],
        'page' => $result['page'],
        'total_pages' => $result['total_pages'],
        'text' => $result['text'],
        'cached' => $result['cached'],
      ],
    );
  }

}
