<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\policy_evidence_interface\Service\EvidenceIngestService;
use Drupal\policy_evidence_interface\Service\EvidenceReviewService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Editorial review queue listing policy evidence drafts & QA scorecards.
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
      'settings' => Link::fromTextAndUrl($this->t('Workflow &amp; MCP settings'), Url::fromRoute('policy_evidence_interface.policy_evidence_interface_settings'), ['attributes' => ['class' => ['button']]])->toRenderable(),
      'meta' => [
        '#markup' => '<span style="margin-left:auto; font-size: 0.9em;">' . $this->t('PDF retention: <strong>@policy</strong> | Step 3 mode: <strong>@mode</strong>', [
          '@policy' => $retention,
          '@mode' => (string) ($config->get('workflow.step3_mode') ?? 'ai_assisted_mcp'),
        ]) . '</span>',
      ],
    ];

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
      $url = Url::fromRoute('policy_evidence_interface.review_queue', [], ['query' => ['state' => $key]]);
      $attrs = $key === $state ? ['style' => 'font-weight: bold; text-decoration: underline;'] : [];
      $filterLinks[] = Link::fromTextAndUrl($label, $url, ['attributes' => $attrs])->toString();
    }
    $build['filters'] = [
      '#markup' => '<p><strong>' . $this->t('Filter:') . '</strong> ' . implode(' | ', $filterLinks) . '</p>',
    ];

    $items = $this->reviewService->listQueue($state, 100);
    $rows = [];
    foreach ($items as $item) {
      $nid = (int) $item['nid'];
      $score = $item['scorecard'];
      $rightsVal = trim((string) ($item['dc.rights'] ?? ''));
      $rightsDisplay = $rightsVal !== ''
        ? $rightsVal
        : $this->t('Missing (metadata-only)');

      $reviewLink = Link::fromTextAndUrl($this->t('Review'), Url::fromRoute('policy_evidence_interface.review_draft', ['node' => $nid]))->toString();
      $editLink = Link::fromTextAndUrl($this->t('Edit'), Url::fromRoute('entity.node.edit_form', ['node' => $nid]))->toString();

      $rows[] = [
        $nid,
        Link::fromTextAndUrl((string) $item['title'], Url::fromRoute('policy_evidence_interface.review_draft', ['node' => $nid])),
        (string) $item['moderation_state'],
        (string) ($item['dc.publisher'] ?: '—'),
        (string) ($item['dc.date'] ?: '—'),
        sprintf('%d/%d%s', $score['passed'], $score['total'], $score['ready_for_publish'] ? ' (Ready)' : ' (Needs info)'),
        $rightsDisplay,
        substr((string) $item['changed'], 0, 16),
        ['data' => ['#markup' => $reviewLink . ' | ' . $editLink]],
      ];
    }

    $build['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('NID'),
        $this->t('Title'),
        $this->t('State'),
        $this->t('Publisher'),
        $this->t('Date'),
        $this->t('QA Score'),
        $this->t('dc.rights'),
        $this->t('Updated'),
        $this->t('Actions'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No publication records match the "@state" filter yet. Use "Add evidence source" or "Bulk ingest" to bring records in.', ['@state' => $state]),
    ];

    $build['#cache']['max-age'] = 0;
    return $build;
  }

}
