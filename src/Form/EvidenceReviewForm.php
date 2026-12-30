<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\policy_evidence_interface\Service\DublinCoreNormalizer;
use Drupal\policy_evidence_interface\Service\EvidenceReviewService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Side-by-side Step 3 editorial review, licence verification, and publish form.
 */
final class EvidenceReviewForm extends FormBase {

  public function __construct(
    protected readonly EvidenceReviewService $reviewService,
    protected readonly DublinCoreNormalizer $dublinCoreNormalizer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('policy_evidence_interface.review'),
      $container->get('policy_evidence_interface.dublin_core_normalizer'),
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

    $form['nav'] = [
      '#type' => 'container',
      '#attributes' => ['style' => 'margin-bottom: 1rem; display: flex; gap: 1rem; flex-wrap: wrap;'],
      'back' => Link::fromTextAndUrl($this->t('← Back to review queue'), Url::fromRoute('policy_evidence_interface.review_queue'))->toRenderable(),
      'edit' => Link::fromTextAndUrl($this->t('Edit full record / manually attach PDF'), Url::fromRoute('entity.node.edit_form', ['node' => $node->id()]))->toRenderable(),
      'view' => Link::fromTextAndUrl($this->t('View Drupal node'), Url::fromRoute('entity.node.canonical', ['node' => $node->id()]))->toRenderable(),
    ];

    $form['header'] = [
      '#markup' => '<h2>' . Html::escape((string) $node->label()) . ' <small>(NID #' . (int) $node->id() . ' — ' . Html::escape($currentState) . ')</small></h2>',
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

    // Right column: Dublin Core Metadata + 5-Point QA Scorecard.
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

    // Editorial Decision Box.
    $form['decision'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Step 3 — Editorial Decision'),
    ];

    $form['decision']['rights_override'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Verify or update dc.rights licence (optional)'),
      '#default_value' => (string) ($dc['dc.rights'] ?? ''),
      '#description' => $this->t('Leave blank to publish as metadata-only (PDF access remains blocked under strict policy) or enter a verified licence such as CC-BY-4.0.'),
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
      '#target_state' => 'published',
    ];
    $form['actions']['needs_review'] = [
      '#type' => 'submit',
      '#value' => $this->t('Mark Needs Review'),
      '#name' => 'transition_needs_review',
      '#target_state' => 'needs_review',
    ];
    $form['actions']['draft'] = [
      '#type' => 'submit',
      '#value' => $this->t('Return to Draft'),
      '#name' => 'transition_draft',
      '#target_state' => 'draft',
    ];
    $form['actions']['archive'] = [
      '#type' => 'submit',
      '#value' => $this->t('Archive'),
      '#name' => 'transition_archived',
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
    $targetState = (string) ($trigger['#target_state'] ?? 'needs_review');
    $note = trim((string) $form_state->getValue('review_note')) ?: NULL;
    $rights = trim((string) $form_state->getValue('rights_override')) ?: NULL;

    $result = $this->reviewService->transitionDraft(
      $nid,
      $targetState,
      $this->currentUser(),
      $note,
      $rights,
      FALSE,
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
