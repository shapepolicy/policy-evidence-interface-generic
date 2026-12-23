<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\policy_evidence_interface\Service\DspaceRestHarvesterService;
use Drupal\policy_evidence_interface\Service\EvidenceIngestService;
use Drupal\policy_evidence_interface\Service\OaiPmhHarvesterService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Bulk evidence upload & repository harvest form (OAI-PMH, DSpace 7 REST, CSV).
 */
final class BulkEvidenceIngestForm extends FormBase {

  public function __construct(
    protected readonly OaiPmhHarvesterService $oaiHarvester,
    protected readonly DspaceRestHarvesterService $dspaceHarvester,
    protected readonly EvidenceIngestService $ingestService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('policy_evidence_interface.oai_harvester'),
      $container->get('policy_evidence_interface.dspace_harvester'),
      $container->get('policy_evidence_interface.ingest'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'policy_evidence_interface_bulk_ingest';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('policy_evidence_interface.settings');
    $retention = $this->ingestService->getPdfRetentionPolicy();

    $form['nav'] = [
      '#type' => 'container',
      '#attributes' => ['style' => 'margin-bottom: 1rem; display: flex; gap: 1rem; flex-wrap: wrap;'],
      'add' => Link::fromTextAndUrl($this->t('+ Add single source'), Url::fromRoute('policy_evidence_interface.add_evidence'))->toRenderable(),
      'queue' => Link::fromTextAndUrl($this->t('Editorial review queue'), Url::fromRoute('policy_evidence_interface.review_queue'))->toRenderable(),
      'settings' => Link::fromTextAndUrl($this->t('Workflow &amp; PDF retention settings'), Url::fromRoute('policy_evidence_interface.policy_evidence_interface_settings'))->toRenderable(),
    ];

    $form['retention_info'] = [
      '#type' => 'markup',
      '#markup' => '<div class="messages messages--status">' . $this->t('All harvested items land in unpublished <strong>Draft / Needs Review</strong> with duplicate detection. Active PDF retention policy: <strong>@policy</strong>. For full multi-thousand-record harvests, use the Drush CLI (<code>drush pei:harvest-oai</code> or <code>drush pei:harvest-dspace</code>).', ['@policy' => $retention]) . '</div>',
    ];

    $form['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Bulk Ingest Method'),
      '#options' => [
        'oai_pmh' => $this->t('OAI-PMH Harvest (recommended — supports xoai TEXT bitstreams &amp; incremental sync)'),
        'dspace_rest' => $this->t('DSpace 7 REST API Collection (full collection coverage, e.g. all 2,126 ANU Atlas items)'),
        'csv_upload' => $this->t('CSV Bulk Upload (spreadsheet of URLs &amp; Dublin Core columns)'),
      ],
      '#default_value' => 'oai_pmh',
      '#required' => TRUE,
    ];

    $form['collection'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Collection label'),
      '#default_value' => (string) ($config->get('ingest.default_collection') ?? 'ANU Global Tech Policy Atlas'),
    ];

    // OAI-PMH section.
    $form['oai'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('OAI-PMH Harvest Settings'),
      '#states' => ['visible' => [':input[name="mode"]' => ['value' => 'oai_pmh']]],
    ];
    $form['oai']['oai_base_url'] = [
      '#type' => 'url',
      '#title' => $this->t('OAI-PMH endpoint URL'),
      '#default_value' => (string) ($config->get('ingest.oai_base_url') ?? 'https://openresearch-repository.anu.edu.au/server/oai/request'),
    ];
    $form['oai']['oai_set_spec'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Set spec'),
      '#default_value' => (string) ($config->get('ingest.oai_set_spec') ?? 'col_1885_275548'),
    ];
    $form['oai']['oai_prefix'] = [
      '#type' => 'select',
      '#title' => $this->t('Metadata prefix'),
      '#options' => [
        'xoai' => $this->t('xoai (rich DSpace XML with PDF/TEXT links &amp; MD5)'),
        'oai_dc' => $this->t('oai_dc (standard Dublin Core XML)'),
      ],
      '#default_value' => 'xoai',
    ];
    $form['oai']['oai_from'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Incremental "from" date (optional, YYYY-MM-DD)'),
      '#placeholder' => '2026-01-01',
    ];
    $form['oai']['oai_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Max records in this web batch'),
      '#default_value' => 10,
      '#min' => 1,
      '#max' => 100,
    ];
    $form['oai']['oai_fetch_text'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Extract front-matter text / PDF metadata (respects PDF retention policy)'),
      '#default_value' => TRUE,
    ];

    // DSpace 7 REST section.
    $form['dspace'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('DSpace 7 REST Collection Settings'),
      '#states' => ['visible' => [':input[name="mode"]' => ['value' => 'dspace_rest']]],
    ];
    $form['dspace']['dspace_api_url'] = [
      '#type' => 'url',
      '#title' => $this->t('DSpace 7 REST API base URL'),
      '#default_value' => (string) ($config->get('ingest.dspace_api_url') ?? 'https://openresearch-repository.anu.edu.au/server/api'),
    ];
    $form['dspace']['dspace_collection_uuid'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Collection UUID'),
      '#default_value' => (string) ($config->get('ingest.dspace_collection_uuid') ?? '19efa5f3-4767-492b-8da4-d755e79be4a0'),
    ];
    $form['dspace']['dspace_start_page'] = [
      '#type' => 'number',
      '#title' => $this->t('Start page (0-indexed)'),
      '#default_value' => 0,
      '#min' => 0,
    ];
    $form['dspace']['dspace_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Max records in this web batch'),
      '#default_value' => 10,
      '#min' => 1,
      '#max' => 100,
    ];
    $form['dspace']['dspace_fetch_bitstreams'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Fetch bitstream text/PDF metadata (respects PDF retention policy)'),
      '#default_value' => TRUE,
    ];

    // CSV section.
    $form['csv'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('CSV Bulk Upload'),
      '#states' => ['visible' => [':input[name="mode"]' => ['value' => 'csv_upload']]],
    ];
    $form['csv']['csv_file'] = [
      '#type' => 'file',
      '#title' => $this->t('Upload CSV file'),
      '#description' => $this->t('Recognised headers: title, url, pdf_url, creator, date, publisher, subject, language, rights, type, description, collection.'),
    ];
    $form['csv']['csv_text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Or paste CSV rows directly'),
      '#rows' => 6,
      '#placeholder' => "title,url,creator,date,publisher,rights,description\nAI Safety Brief,https://example.org/brief,Jane Doe,2026,Shape Policy,CC-BY-4.0,Summary text",
    ];
    $form['csv']['csv_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Max rows to process'),
      '#default_value' => 25,
      '#min' => 1,
      '#max' => 100,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Run Bulk Ingest into Drafts'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $mode = (string) $form_state->getValue('mode');
    $collection = trim((string) $form_state->getValue('collection')) ?: NULL;
    $account = $this->currentUser();

    if ($mode === 'oai_pmh') {
      $summary = $this->oaiHarvester->harvest(
        trim((string) $form_state->getValue('oai_base_url')),
        trim((string) $form_state->getValue('oai_set_spec')),
        $account,
        (string) $form_state->getValue('oai_prefix'),
        (int) $form_state->getValue('oai_limit'),
        $collection,
        trim((string) $form_state->getValue('oai_from')) ?: NULL,
        (bool) $form_state->getValue('oai_fetch_text'),
      );
      $this->reportSummary('OAI-PMH harvest', $summary);
    }
    elseif ($mode === 'dspace_rest') {
      $summary = $this->dspaceHarvester->harvestCollection(
        trim((string) $form_state->getValue('dspace_api_url')),
        trim((string) $form_state->getValue('dspace_collection_uuid')),
        $account,
        (int) $form_state->getValue('dspace_limit'),
        (int) $form_state->getValue('dspace_start_page'),
        $collection,
        (bool) $form_state->getValue('dspace_fetch_bitstreams'),
      );
      $this->reportSummary('DSpace 7 REST harvest', $summary);
    }
    else {
      $csvContent = trim((string) $form_state->getValue('csv_text'));
      $files = $this->getRequest()->files->all();
      $uploaded = $files['files']['csv_file'] ?? $files['csv_file'] ?? NULL;
      if ($uploaded instanceof UploadedFile && $uploaded->isValid()) {
        $csvContent = (string) file_get_contents($uploaded->getPathname());
      }
      if ($csvContent === '') {
        $this->messenger()->addError($this->t('Please upload a CSV file or paste CSV content.'));
        return;
      }
      $summary = $this->ingestService->ingestCsv(
        $csvContent,
        $account,
        $collection,
        (int) $form_state->getValue('csv_limit'),
      );
      $this->reportSummary('CSV bulk ingest', $summary);
    }

    $form_state->setRedirect('policy_evidence_interface.review_queue');
  }

  /**
   * Displays a formatted batch summary message.
   *
   * @param array<string, mixed> $summary
   */
  private function reportSummary(string $label, array $summary): void {
    $processed = (int) ($summary['harvested'] ?? $summary['total'] ?? $summary['processed'] ?? 0);
    $this->messenger()->addStatus($this->t('@label finished: @processed processed, @created created, @updated updated, @dups duplicates skipped.', [
      '@label' => $label,
      '@processed' => $processed,
      '@created' => (int) ($summary['created'] ?? 0),
      '@updated' => (int) ($summary['updated'] ?? 0),
      '@dups' => (int) ($summary['duplicates'] ?? 0),
    ]));
    foreach ($summary['errors'] ?? [] as $err) {
      $this->messenger()->addWarning($this->t('@err', ['@err' => $err]));
    }
  }

}
