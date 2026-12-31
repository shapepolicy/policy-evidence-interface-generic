<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\policy_evidence_interface\Service\DocumentMetadataExtractor;
use Drupal\policy_evidence_interface\Service\DublinCoreNormalizer;
use Drupal\policy_evidence_interface\Service\EvidenceReviewService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Side-by-side Step 3 editorial review, inline correction, licence verification, and publish form.
 */
final class EvidenceReviewForm extends FormBase {

  public function __construct(
    protected readonly EvidenceReviewService $reviewService,
    protected readonly DublinCoreNormalizer $dublinCoreNormalizer,
    protected readonly DocumentMetadataExtractor $metadataExtractor,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('policy_evidence_interface.review'),
      $container->get('policy_evidence_interface.dublin_core_normalizer'),
      $container->get('policy_evidence_interface.metadata_extractor'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'policy_evidence_interface_review_draft';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    if (!$node instanceof NodeInterface) {
      $form['missing'] = ['#markup' => '<p>' . $this->t('Record not found.') . '</p>'];
      return $form;
    }

    $form_state->set('review_nid', (int) $node->id());
    $dc = $this->dublinCoreNormalizer->normalize($node);
    $citation = $this->dublinCoreNormalizer->formatCitation($dc, $node->toUrl('canonical', ['absolute' => TRUE])->toString());
    $scorecard = $this->reviewService->evaluateScorecard($node);
    $currentState = $this->reviewService->getModerationState($node);

    $form['#attached']['library'][] = 'policy_evidence_interface/publication_record';

    $form['nav'] = [
      '#type' => 'container',
      '#attributes' => ['style' => 'margin-bottom: 1rem; display: flex; gap: 1rem; flex-wrap: wrap;'],
      'back' => Link::fromTextAndUrl($this->t('← Back to review queue'), Url::fromRoute('policy_evidence_interface.review_queue'))->toRenderable(),
      'edit' => Link::fromTextAndUrl($this->t('Edit full record / manually attach PDF'), Url::fromRoute('entity.node.edit_form', ['node' => $node->id()]))->toRenderable(),
      'view' => Link::fromTextAndUrl($this->t('View Drupal node'), Url::fromRoute('entity.node.canonical', ['node' => $node->id()]))->toRenderable(),
    ];

    $missingPills = '';
    if (!empty($scorecard['missing_fields'])) {
      $pills = array_map(
        static fn (string $f): string => '<span class="pei-record__badge pei-record__badge--metadata-only">' . Html::escape($f) . '</span>',
        $scorecard['missing_fields'],
      );
      $missingPills = '<div style="margin: 0.5rem 0 1rem; display: flex; gap: 0.35rem; flex-wrap: wrap; align-items: center;"><strong>Missing details:</strong> ' . implode('', $pills) . '</div>';
    }

    $form['header'] = [
      '#markup' => '<h2>' . Html::escape((string) $node->label()) . ' <small>(NID #' . (int) $node->id() . ' — ' . Html::escape($currentState) . ')</small></h2>' . $missingPills,
    ];

    // Two-column review layout.
    $form['grid'] = [
      '#type' => 'container',
      '#attributes' => ['style' => 'display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 1.5rem; margin-bottom: 1.5rem;'],
    ];

    // Left column: Source & Extracted Front-Matter Text.
    $sourceUrl = (string) ($dc['dc.source'] ?? '');
    $extractedText = $node->hasField('field_ingest_extracted_text') ? trim((string) $node->get('field_ingest_extracted_text')->value) : '';
    $ingestNotes = $node->hasField('field_ingest_notes') ? trim((string) $node->get('field_ingest_notes')->value) : '';
    $sourceId = $node->hasField('field_ingest_source_id') ? trim((string) $node->get('field_ingest_source_id')->value) : '';
    $hasPdf = $node->hasField('field_pdf_file') && !$node->get('field_pdf_file')->isEmpty();

    $leftHtml = '<p><strong>Source URL:</strong> ' . ($sourceUrl !== '' ? '<a href="' . Html::escape($sourceUrl) . '" target="_blank" rel="noopener">' . Html::escape($sourceUrl) . '</a>' : '<em>None recorded</em>') . '</p>';
    $leftHtml .= '<p><strong>Ingest Source ID:</strong> <code>' . Html::escape($sourceId ?: 'manual') . '</code></p>';
    $leftHtml .= '<p><strong>Stored PDF file:</strong> ' . ($hasPdf ? 'Attached on record' : 'None stored (deleted after extraction or metadata-only)') . '</p>';
    if (!$node->isPublished() && $extractedText === '' && !$hasPdf && $sourceUrl !== '') {
      $enrichUrl = Url::fromRoute('policy_evidence_interface.add_evidence', [], [
        'query' => ['source_url' => $sourceUrl],
      ])->toString();
      $leftHtml .= '<div class="messages messages--warning" style="margin: 0.75rem 0;">'
        . '<strong>No document text extracted yet.</strong> If the publisher\'s website blocked automated download, open the Source URL above in your browser, save the PDF to your computer, and '
        . '<a href="' . Html::escape($enrichUrl) . '">upload the downloaded PDF to enrich this draft</a> (without creating a duplicate).'
        . '</div>';
    }
    if ($ingestNotes !== '') {
      $leftHtml .= '<p><strong>Ingest &amp; Review Notes:</strong></p><pre style="white-space: pre-wrap; background: #f5f5f5; padding: 0.75rem; border-radius: 4px; max-height: 160px; overflow-y: auto;">' . Html::escape($ingestNotes) . '</pre>';
    }
    $leftHtml .= '<p><strong>Extracted Front-Matter Text (internal preview):</strong></p>';
    $leftHtml .= '<pre style="white-space: pre-wrap; background: #f8f9fa; padding: 0.75rem; border: 1px solid #ddd; border-radius: 4px; max-height: 360px; overflow-y: auto;">' . Html::escape($extractedText !== '' ? $extractedText : 'No extracted text stored on this draft.') . '</pre>';

    $form['grid']['left'] = [
      '#type' => 'details',
      '#title' => $this->t('Source &amp; Extracted Text'),
      '#open' => TRUE,
      'content' => ['#markup' => $leftHtml],
    ];

    // Right column: Grouped Dublin Core cards + 5-Point QA Scorecard.
    $summaryText = trim((string) ($dc['dc.description'] ?? ''));
    $rightsText = trim((string) ($dc['dc.rights'] ?? ''));
    $publisherText = trim((string) ($dc['dc.publisher'] ?? ''));

    $groupedCardsHtml = '<div class="dc-group-summary" style="background:#f6f8fa; border:1px solid #d0d7de; border-radius:6px; padding:0.75rem 1rem; margin-bottom:0.75rem;">'
      . '<strong>Summary (dc.description):</strong> '
      . ($summaryText !== '' ? Html::escape($summaryText) : '<em>Missing — add or edit summary below.</em>')
      . '</div>';
    $groupedCardsHtml .= '<div class="dc-group-rights" style="background:#fff9e6; border:1px solid #e6cc80; border-radius:6px; padding:0.75rem 1rem; margin-bottom:0.75rem;">'
      . '<strong>Publisher vs. Copyright / Reuse Licence:</strong><br>'
      . '<span><strong>Publisher (attribution):</strong> ' . ($publisherText !== '' ? Html::escape($publisherText) : '<em>Missing</em>') . '</span><br>'
      . '<span><strong>Licence / Rights (dc.rights):</strong> ' . ($rightsText !== '' ? Html::escape($rightsText) : '<em>Missing — defaults to metadata-only</em>') . '</span><br>'
      . '<small>Publisher attribution is not an open reuse licence. Only record a licence (e.g. CC-BY-4.0) if the source explicitly states reuse terms.</small>'
      . '</div>';

    $dcRows = [];
    foreach ($dc as $term => $val) {
      if ($val === NULL || $val === '' || $val === []) {
        continue;
      }
      $display = is_array($val) ? implode('; ', $val) : (string) $val;
      $dcRows[] = [$term, $display];
    }

    $scoreRows = [];
    foreach ($scorecard['checks'] as $key => $check) {
      $badge = $check['pass'] ? 'PASS' : strtoupper((string) $check['status']);
      $scoreRows[] = [$key, $badge, $check['detail']];
    }

    $form['grid']['right'] = [
      '#type' => 'details',
      '#title' => $this->t('Dublin Core Metadata &amp; 5-Point QA Scorecard (@passed/@total)', [
        '@passed' => $scorecard['passed'],
        '@total' => $scorecard['total'],
      ]),
      '#open' => TRUE,
      'grouped_cards' => ['#markup' => $groupedCardsHtml],
      'citation' => [
        '#markup' => '<p><strong>Formatted citation:</strong> ' . Html::escape($citation) . '</p>',
      ],
      'dc_table' => [
        '#type' => 'table',
        '#header' => [$this->t('Dublin Core Term'), $this->t('Value')],
        '#rows' => $dcRows,
      ],
      'score_heading' => ['#markup' => '<h4>' . $this->t('QA &amp; Licence Scorecard') . '</h4>'],
      'score_table' => [
        '#type' => 'table',
        '#header' => [$this->t('Check'), $this->t('Status'), $this->t('Detail')],
        '#rows' => $scoreRows,
      ],
    ];

    // Step 3 — Inline Metadata Check/Correction & Editorial Decision Box.
    $form['decision'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Step 3 — Check/Edit Metadata &amp; Editorial Decision'),
    ];

    $form['decision']['edit_title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Title (dc.title)'),
      '#default_value' => (string) $node->label(),
      '#maxlength' => 255,
    ];

    $form['decision']['inline_meta'] = [
      '#type' => 'container',
      '#attributes' => ['style' => 'display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 0.75rem;'],
    ];
    $form['decision']['inline_meta']['edit_publisher'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Publisher (dc.publisher)'),
      '#default_value' => $publisherText,
      '#maxlength' => 255,
    ];
    $form['decision']['inline_meta']['edit_date'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Publication Date (dc.date)'),
      '#default_value' => (string) ($dc['dc.date'] ?? ''),
      '#placeholder' => 'YYYY or YYYY-MM-DD',
      '#maxlength' => 64,
    ];
    $form['decision']['inline_meta']['edit_language'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Language (dc.language)'),
      '#default_value' => (string) ($dc['dc.language'] ?? ''),
      '#placeholder' => 'en, de, ja, zh...',
      '#maxlength' => 32,
    ];

    $form['decision']['edit_description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Edit summary (dc.description)'),
      '#default_value' => $summaryText,
      '#rows' => 3,
      '#description' => $this->t('Check any auto-filled summary against the extracted text on the left and edit directly here.'),
    ];

    $form['decision']['rights_override'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Verify or update dc.rights licence (optional)'),
      '#default_value' => $rightsText,
      '#description' => $this->t('Publisher attribution is not an open reuse licence. Leave blank to publish as metadata-only (PDF access remains blocked under strict policy) or enter a verified licence such as CC-BY-4.0.'),
    ];

    $form['decision']['review_note'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Editorial review note'),
      '#rows' => 2,
      '#description' => $this->t('Saved on the revision log and internal ingest notes.'),
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['publish'] = [
      '#type' => 'submit',
      '#value' => $this->t('Approve & Publish'),
      '#name' => 'transition_published',
      '#button_type' => 'primary',
      '#review_action' => 'transition',
      '#target_state' => 'published',
    ];
    $form['actions']['save_edits'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save metadata edits'),
      '#name' => 'save_inline_edits',
      '#review_action' => 'save_edits',
    ];
    if ($extractedText !== '') {
      $form['actions']['autofill'] = [
        '#type' => 'submit',
        '#value' => $this->t('Auto-fill blank fields from extracted text'),
        '#name' => 'run_autofill',
        '#review_action' => 'autofill',
      ];
    }
    $form['actions']['needs_review'] = [
      '#type' => 'submit',
      '#value' => $this->t('Mark Needs Review'),
      '#name' => 'transition_needs_review',
      '#review_action' => 'transition',
      '#target_state' => 'needs_review',
    ];
    $form['actions']['draft'] = [
      '#type' => 'submit',
      '#value' => $this->t('Return to Draft'),
      '#name' => 'transition_draft',
      '#review_action' => 'transition',
      '#target_state' => 'draft',
    ];
    $form['actions']['archive'] = [
      '#type' => 'submit',
      '#value' => $this->t('Archive'),
      '#name' => 'transition_archived',
      '#review_action' => 'transition',
      '#target_state' => 'archived',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $nid = (int) $form_state->get('review_nid');
    $trigger = $form_state->getTriggeringElement();
    $action = (string) ($trigger['#review_action'] ?? 'transition');
    $note = trim((string) $form_state->getValue('review_note')) ?: NULL;
    $rights = trim((string) $form_state->getValue('rights_override'));

    $fieldEdits = [
      'dc.title' => (string) $form_state->getValue('edit_title'),
      'dc.publisher' => (string) $form_state->getValue('edit_publisher'),
      'dc.date' => (string) $form_state->getValue('edit_date'),
      'dc.language' => (string) $form_state->getValue('edit_language'),
      'dc.description' => (string) $form_state->getValue('edit_description'),
    ];

    if ($action === 'autofill') {
      $node = \Drupal::entityTypeManager()->getStorage('node')->load($nid);
      if ($node instanceof NodeInterface && $node->hasField('field_ingest_extracted_text')) {
        $text = trim((string) $node->get('field_ingest_extracted_text')->value);
        $dc = $this->dublinCoreNormalizer->normalize($node);
        $extracted = $this->metadataExtractor->extract($text, [], (string) ($dc['dc.source'] ?? ''));
        $toFill = [];
        foreach (['dc.title', 'dc.publisher', 'dc.date', 'dc.language', 'dc.description', 'dc.rights'] as $k) {
          $cur = trim((string) ($dc[$k] ?? ''));
          $isBlank = $cur === '' || ($k === 'dc.title' && str_starts_with($cur, 'Untitled '));
          if ($isBlank && !empty($extracted['suggested'][$k])) {
            $toFill[$k] = (string) $extracted['suggested'][$k];
          }
        }
        if ($toFill === []) {
          $this->messenger()->addStatus($this->t('No additional blank fields could be inferred from the extracted text.'));
        }
        else {
          $this->reviewService->applyInlineEdits($nid, $toFill, $this->currentUser(), 'Auto-filled blank fields from extracted text: ' . implode(', ', array_keys($toFill)));
          $this->messenger()->addStatus($this->t('Auto-filled @fields from extracted text — please review and adjust if needed.', [
            '@fields' => implode(', ', array_keys($toFill)),
          ]));
        }
      }
      $form_state->setRedirect('policy_evidence_interface.review_draft', ['node' => $nid]);
      return;
    }

    if ($action === 'save_edits') {
      $fieldEdits['dc.rights'] = $rights;
      $res = $this->reviewService->applyInlineEdits($nid, $fieldEdits, $this->currentUser(), $note);
      if (!$res['ok']) {
        $this->messenger()->addError($this->t('Could not save edits: @error', ['@error' => $res['error'] ?? 'Unknown error']));
        return;
      }
      $this->messenger()->addStatus($this->t('Saved metadata edits on record #@nid.', ['@nid' => $nid]));
      $form_state->setRedirect('policy_evidence_interface.review_draft', ['node' => $nid]);
      return;
    }

    $targetState = (string) ($trigger['#target_state'] ?? 'needs_review');
    $result = $this->reviewService->transitionDraft(
      $nid,
      $targetState,
      $this->currentUser(),
      $note,
      $rights !== '' ? $rights : NULL,
      FALSE,
      $fieldEdits,
    );

    if (!$result['ok']) {
      $this->messenger()->addError($this->t('Transition failed: @error', ['@error' => $result['error'] ?? 'Unknown error']));
      return;
    }

    $this->messenger()->addStatus($this->t('Record #@nid moved to "@state" (published: @pub).', [
      '@nid' => $nid,
      '@state' => $result['moderation_state'],
      '@pub' => !empty($result['published']) ? 'yes' : 'no',
    ]));
    $form_state->setRedirect('policy_evidence_interface.review_queue');
  }

}
