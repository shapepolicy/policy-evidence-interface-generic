<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\policy_evidence_interface\Service\EvidenceIngestService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * APO-style Step 1 submission form: add a single URL or PDF into Draft/Review.
 */
final class AddEvidenceSourceForm extends FormBase {

  public function __construct(
    protected readonly EvidenceIngestService $ingestService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('policy_evidence_interface.ingest'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'policy_evidence_interface_add_evidence_source';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('policy_evidence_interface.settings');
    $retention = $this->ingestService->getPdfRetentionPolicy();

    $prefillUrl = trim((string) $this->getRequest()->query->get('source_url', ''));
    if ($prefillUrl !== '' && (!filter_var($prefillUrl, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $prefillUrl))) {
      $prefillUrl = '';
    }

    $retentionNotice = match ($retention) {
      'extract_and_delete' => $this->t('Active PDF retention policy: <strong>Extract metadata &amp; delete PDF</strong>. Uploaded or linked PDFs are parsed for front-matter text and embedded metadata, then deleted so third-party PDFs are not stored in the repository.'),
      'store_hidden' => $this->t('Active PDF retention policy: <strong>Store hidden (internal review only)</strong>. PDFs are saved for human reviewers and hidden from public display and MCP tools.'),
      default => $this->t('Active PDF retention policy: <strong>Store &amp; attach</strong>. PDFs are attached to the publication record (MCP PDF extraction still requires an explicit, non-restricted dc.rights licence).'),
    };

    $form['nav'] = [
      '#type' => 'container',
      '#attributes' => ['style' => 'margin-bottom: 1rem; display: flex; gap: 1rem; flex-wrap: wrap;'],
      'bulk' => Link::fromTextAndUrl($this->t('Bulk ingest (OAI-PMH / DSpace / CSV)'), Url::fromRoute('policy_evidence_interface.bulk_ingest'))->toRenderable(),
      'queue' => Link::fromTextAndUrl($this->t('Editorial review queue'), Url::fromRoute('policy_evidence_interface.review_queue'))->toRenderable(),
      'settings' => Link::fromTextAndUrl($this->t('Workflow &amp; PDF retention settings'), Url::fromRoute('policy_evidence_interface.policy_evidence_interface_settings'))->toRenderable(),
    ];

    $form['policy_banner'] = [
      '#type' => 'markup',
      '#markup' => '<div class="messages messages--status">' . $retentionNotice . '</div>',
    ];

    if ($prefillUrl !== '') {
      $form['enrich_banner'] = [
        '#type' => 'markup',
        '#markup' => '<div class="messages messages--warning">' . $this->t('Uploading a PDF with this Source URL will extract its text and update the existing unpublished draft without creating a duplicate.') . '</div>',
      ];
    }

    $form['source'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Step 1 — Provide a Source URL and/or PDF'),
    ];

    $form['source']['source_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Source URL, Handle, or PDF link'),
      '#default_value' => $prefillUrl,
      '#description' => $this->t('Canonical web page, repository handle, or direct PDF URL (e.g. https://openresearch-repository.anu.edu.au/...). If a government site blocks automatic download, save the PDF in your browser and upload it below with the same Source URL.'),
      '#required' => FALSE,
    ];

    $form['source']['pdf_upload'] = [
      '#type' => 'file',
      '#title' => $this->t('Upload a PDF document (optional)'),
      '#description' => $this->t('Maximum 25 MB. Handled according to the PDF retention policy shown above. You can also upload a downloaded PDF here with the same Source URL to enrich an existing draft.'),
    ];

    $form['hints'] = [
      '#type' => 'details',
      '#title' => $this->t('Optional Metadata Hints (Step 2 can refine these)'),
      '#open' => TRUE,
    ];

    $form['hints']['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Title'),
      '#description' => $this->t('Leave blank to auto-detect from the web page or PDF metadata.'),
      '#maxlength' => 255,
    ];

    $form['hints']['collection'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Collection / Source Group'),
      '#default_value' => (string) ($config->get('ingest.default_collection') ?? ''),
      '#description' => $this->t('Recorded in dc.relation and provenance.'),
    ];

    $form['hints']['rights'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Licence / Rights (dc.rights)'),
      '#description' => $this->t('Leave blank if unknown — records with blank dc.rights default to metadata-only and are flagged for human verification in Step 3.'),
      '#placeholder' => 'e.g. CC-BY-4.0',
    ];

    $form['hints']['target_state'] = [
      '#type' => 'select',
      '#title' => $this->t('Initial editorial state'),
      '#options' => [
        'draft' => $this->t('Draft (for cataloguing / AI enrichment)'),
        'needs_review' => $this->t('Needs review (ready for editorial check)'),
      ],
      '#default_value' => 'draft',
    ];

    $form['hints']['notes'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Submitter note (internal only)'),
      '#rows' => 2,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Ingest into Draft'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $sourceUrl = trim((string) $form_state->getValue('source_url'));
    $title = trim((string) $form_state->getValue('title'));
    $uploaded = $this->getUploadedPdf();

    if ($uploaded !== NULL) {
      if (!$uploaded->isValid()) {
        $form_state->setErrorByName('pdf_upload', $this->t('The PDF upload failed. Please try again.'));
        return;
      }
      $ext = strtolower((string) pathinfo($uploaded->getClientOriginalName(), PATHINFO_EXTENSION));
      if ($ext !== 'pdf') {
        $form_state->setErrorByName('pdf_upload', $this->t('Only .pdf files may be uploaded here.'));
        return;
      }
      if (($uploaded->getSize() ?? 0) > 25 * 1024 * 1024) {
        $form_state->setErrorByName('pdf_upload', $this->t('Uploaded PDF exceeds the 25 MB limit.'));
        return;
      }
    }

    if ($sourceUrl === '' && $uploaded === NULL && $title === '') {
      $form_state->setErrorByName('source_url', $this->t('Provide a Source URL, upload a PDF, or enter a Title to create a draft.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $envelope = [
      'source_url' => trim((string) $form_state->getValue('source_url')),
      'title' => trim((string) $form_state->getValue('title')),
      'collection' => trim((string) $form_state->getValue('collection')),
      'moderation_state' => (string) $form_state->getValue('target_state'),
      'notes' => trim((string) $form_state->getValue('notes')),
      'provenance' => 'Submitted via Drupal Add Evidence Source form by ' . $this->currentUser()->getAccountName(),
      'metadata' => [],
    ];

    $rights = trim((string) $form_state->getValue('rights'));
    if ($rights !== '') {
      $envelope['metadata']['dc.rights'] = $rights;
    }

    $tempCopy = NULL;
    $uploaded = $this->getUploadedPdf();
    if ($uploaded !== NULL && $uploaded->isValid()) {
      $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $uploaded->getClientOriginalName()) ?: 'upload.pdf';
      $tempCopy = sys_get_temp_dir() . '/pei_form_' . bin2hex(random_bytes(6)) . '_' . $safeName;
      if (@copy($uploaded->getPathname(), $tempCopy)) {
        $envelope['local_pdf_path'] = $tempCopy;
      }
    }

    try {
      $result = $this->ingestService->ingest($envelope, $this->currentUser());
    }
    finally {
      if ($tempCopy !== NULL && file_exists($tempCopy)) {
        @unlink($tempCopy);
      }
    }

    if (!$result['ok']) {
      $this->messenger()->addError($this->t('Ingest failed: @error', ['@error' => $result['error'] ?? 'Unknown error']));
      return;
    }

    $nid = (int) $result['nid'];
    if ($result['action'] === 'duplicate') {
      $this->messenger()->addWarning($this->t('Duplicate record detected: existing node #@nid was matched and not duplicated.', ['@nid' => $nid]));
    }
    elseif ($result['action'] === 'updated') {
      $this->messenger()->addStatus($this->t('Updated unpublished draft #@nid with extracted text and metadata (state: @state, PDF retention: @policy, PDF stored: @stored).', [
        '@nid' => $nid,
        '@state' => $result['moderation_state'] ?? 'draft',
        '@policy' => $result['pdf_retention_applied'] ?? 'extract_and_delete',
        '@stored' => !empty($result['pdf_stored']) ? 'yes' : 'no',
      ]));
    }
    else {
      $this->messenger()->addStatus($this->t('Created unpublished draft #@nid (state: @state, PDF retention: @policy, PDF stored: @stored).', [
        '@nid' => $nid,
        '@state' => $result['moderation_state'] ?? 'draft',
        '@policy' => $result['pdf_retention_applied'] ?? 'extract_and_delete',
        '@stored' => !empty($result['pdf_stored']) ? 'yes' : 'no',
      ]));
    }

    foreach ($result['warnings'] ?? [] as $warn) {
      $this->messenger()->addWarning($this->t('@warn', ['@warn' => $warn]));
    }

    $form_state->setRedirect('policy_evidence_interface.review_draft', ['node' => $nid]);
  }

  /**
   * Retrieves an uploaded Symfony UploadedFile from the current request.
   */
  private function getUploadedPdf(): ?UploadedFile {
    $files = $this->getRequest()->files->all();
    $candidate = $files['files']['pdf_upload'] ?? $files['pdf_upload'] ?? NULL;
    return $candidate instanceof UploadedFile ? $candidate : NULL;
  }

}
