<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Controller;

use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\policy_evidence_interface\Service\EvidenceIngestService;
use Drupal\policy_evidence_interface\Service\EvidenceReviewService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Editorial review queue listing policy evidence drafts, QA scorecards, and missing-field pills.
 */
final class EvidenceReviewQueueController extends ControllerBase {

  public function __construct(
    protected readonly EvidenceReviewService $reviewService,
    protected readonly EvidenceIngestService $ingestService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('policy_evidence_interface.review'),
      $container->get('policy_evidence_interface.ingest'),
    );
  }

  /**
   * Renders the Step 3 editorial review queue page.
   */
  public function overview(Request $request): array {
    $state = trim((string) $request->query->get('state', 'pending'));
    $allowedFilters = ['pending', 'needs_review', 'draft', 'published', 'archived', 'all'];
    if (!in_array($state, $allowedFilters, TRUE)) {
      $state = 'pending';
    }

    $missingFilter = strtolower(trim((string) $request->query->get('missing', 'all')));
    $allowedMissing = ['all', 'summary', 'rights', 'publisher', 'date', 'subjects', 'title', 'source'];
    if (!in_array($missingFilter, $allowedMissing, TRUE)) {
      $missingFilter = 'all';
    }

    $sort = strtolower(trim((string) $request->query->get('sort', 'changed')));
    $allowedSorts = ['changed', 'qa_score', 'missing', 'title', 'publisher', 'date', 'state'];
    if (!in_array($sort, $allowedSorts, TRUE)) {
      $sort = 'changed';
    }
    $dir = strtolower(trim((string) $request->query->get('dir', $sort === 'qa_score' ? 'asc' : 'desc'))) === 'asc'
      ? 'asc'
      : 'desc';

    $config = $this->config('policy_evidence_interface.settings');
    $killSwitch = (bool) $config->get('workflow.manual_override');
    $retention = $this->ingestService->getPdfRetentionPolicy();

    $build = [];

    if ($killSwitch) {
      $build['kill_switch_banner'] = [
        '#markup' => '<div class="messages messages--warning"><strong>' . $this->t('Emergency Manual Override is ACTIVE') . ':</strong> ' . $this->t('All MCP write/ingest/review tools are paused. Human editors can continue reviewing and publishing here.') . '</div>',
      ];
    }

    $build['toolbar'] = [
      '#type' => 'container',
      '#attributes' => ['style' => 'margin-bottom: 1rem; display: flex; gap: 1rem; flex-wrap: wrap; align-items: center;'],
      'add' => Link::fromTextAndUrl($this->t('+ Add evidence source'), Url::fromRoute('policy_evidence_interface.add_evidence'), ['attributes' => ['class' => ['button', 'button--primary']]])->toRenderable(),
      'bulk' => Link::fromTextAndUrl($this->t('Bulk ingest'), Url::fromRoute('policy_evidence_interface.bulk_ingest'), ['attributes' => ['class' => ['button']]])->toRenderable(),
      'catalogue' => Link::fromTextAndUrl($this->t('Public catalogue'), Url::fromRoute('policy_evidence_interface.catalogue'), ['attributes' => ['class' => ['button']]])->toRenderable(),
      'settings' => Link::fromTextAndUrl($this->t('Workflow &amp; MCP settings'), Url::fromRoute('policy_evidence_interface.policy_evidence_interface_settings'), ['attributes' => ['class' => ['button']]])->toRenderable(),
      'meta' => [
        '#markup' => '<span style="margin-left:auto; font-size: 0.9em;">' . $this->t('PDF retention: <strong>@policy</strong> | Step 3 mode: <strong>@mode</strong>', [
          '@policy' => $retention,
          '@mode' => (string) ($config->get('workflow.step3_mode') ?? 'ai_assisted_mcp'),
        ]) . '</span>',
      ],
    ];

    // State filter row.
    $filterLabels = [
      'pending' => $this->t('Pending review (Draft + Needs review)'),
      'needs_review' => $this->t('Needs review'),
      'draft' => $this->t('Draft'),
      'published' => $this->t('Published'),
      'archived' => $this->t('Archived'),
      'all' => $this->t('All records'),
    ];
    $filterLinks = [];
    foreach ($filterLabels as $key => $label) {
      $url = Url::fromRoute('policy_evidence_interface.review_queue', [], [
        'query' => $this->queueQuery($key, $missingFilter, $sort, $dir),
      ]);
      $attrs = $key === $state ? ['style' => 'font-weight: bold; text-decoration: underline;'] : [];
      $filterLinks[] = Link::fromTextAndUrl($label, $url, ['attributes' => $attrs])->toString();
    }
    $build['filters'] = [
      '#markup' => '<p><strong>' . $this->t('State:') . '</strong> ' . implode(' | ', $filterLinks) . '</p>',
    ];

    // Missing-field filter row for rapid bulk triage (Tessa & Owen).
    $missingLabels = [
      'all' => $this->t('Any'),
      'summary' => $this->t('Missing summary'),
      'rights' => $this->t('Missing rights'),
      'publisher' => $this->t('Missing publisher'),
      'date' => $this->t('Missing date'),
      'subjects' => $this->t('Missing subjects'),
      'source' => $this->t('Missing source'),
    ];
    $missingLinks = [];
    foreach ($missingLabels as $mKey => $mLabel) {
      $url = Url::fromRoute('policy_evidence_interface.review_queue', [], [
        'query' => $this->queueQuery($state, $mKey, $sort, $dir),
      ]);
      $attrs = $mKey === $missingFilter ? ['style' => 'font-weight: bold; text-decoration: underline;'] : [];
      $missingLinks[] = Link::fromTextAndUrl($mLabel, $url, ['attributes' => $attrs])->toString();
    }
    $build['missing_filters'] = [
      '#markup' => '<p><strong>' . $this->t('Missing field:') . '</strong> ' . implode(' | ', $missingLinks) . '</p>',
    ];

    $items = $this->reviewService->listQueue($state, 100, $missingFilter, $sort, $dir);
    $rows = [];
    foreach ($items as $item) {
      $nid = (int) $item['nid'];
      $score = $item['scorecard'];
      $rightsVal = trim((string) ($item['dc.rights'] ?? ''));
      $rightsDisplay = $rightsVal !== ''
        ? $rightsVal
        : $this->t('Missing (metadata-only)');

      $missingList = (array) ($item['missing_fields'] ?? []);
      if ($missingList === []) {
        $missingHtml = '<span class="pei-record__badge pei-record__badge--verified">Complete</span>';
      }
      else {
        $pills = [];
        foreach ($missingList as $fieldName) {
          $pills[] = '<span class="pei-record__badge pei-record__badge--metadata-only">' . Html::escape((string) $fieldName) . '</span>';
        }
        $missingHtml = '<div style="display:flex; flex-wrap:wrap; gap:0.25rem;">' . implode('', $pills) . '</div>';
      }

      $reviewLink = Link::fromTextAndUrl($this->t('Review'), Url::fromRoute('policy_evidence_interface.review_draft', ['node' => $nid]))->toString();
      $editLink = Link::fromTextAndUrl($this->t('Edit'), Url::fromRoute('entity.node.edit_form', ['node' => $nid]))->toString();

      $rows[] = [
        $nid,
        Link::fromTextAndUrl((string) $item['title'], Url::fromRoute('policy_evidence_interface.review_draft', ['node' => $nid])),
        (string) $item['moderation_state'],
        (string) ($item['dc.publisher'] ?: '—'),
        (string) ($item['dc.date'] ?: '—'),
        sprintf('%d/%d%s', $score['passed'], $score['total'], $score['ready_for_publish'] ? ' (Ready)' : ' (Needs info)'),
        ['data' => ['#markup' => $missingHtml]],
        $rightsDisplay,
        substr((string) $item['changed'], 0, 16),
        ['data' => ['#markup' => $reviewLink . ' | ' . $editLink]],
      ];
    }

    $sortHeader = function (string $label, string $colKey) use ($state, $missingFilter, $sort, $dir): array {
      $nextDir = ($sort === $colKey && $dir === 'asc') ? 'desc' : 'asc';
      $arrow = $sort === $colKey ? ($dir === 'asc' ? ' ↑' : ' ↓') : '';
      $url = Url::fromRoute('policy_evidence_interface.review_queue', [], [
        'query' => $this->queueQuery($state, $missingFilter, $colKey, $nextDir),
        'attributes' => ['aria-label' => 'Sort by ' . $label],
      ]);
      return [
        'data' => Link::fromTextAndUrl($label . $arrow, $url)->toRenderable(),
      ];
    };

    $build['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('NID'),
        $sortHeader('Title', 'title'),
        $sortHeader('State', 'state'),
        $sortHeader('Publisher', 'publisher'),
        $sortHeader('Date', 'date'),
        $sortHeader('QA Score', 'qa_score'),
        $sortHeader('Missing fields', 'missing'),
        $this->t('dc.rights'),
        $sortHeader('Updated', 'changed'),
        $this->t('Actions'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No publication records match the current filters.'),
    ];

    $build['#attached']['library'][] = 'policy_evidence_interface/publication_record';
    $build['#cache']['max-age'] = 0;
    return $build;
  }

  /**
   * Builds clean query parameters preserving queue state, missing filter, and sort.
   *
   * @return array<string, string>
   */
  protected function queueQuery(string $state, string $missing, string $sort, string $dir): array {
    $q = ['state' => $state];
    if ($missing !== 'all') {
      $q['missing'] = $missing;
    }
    if ($sort !== 'changed') {
      $q['sort'] = $sort;
      $q['dir'] = $dir;
    }
    elseif ($dir !== 'desc') {
      $q['dir'] = $dir;
    }
    return $q;
  }

}
