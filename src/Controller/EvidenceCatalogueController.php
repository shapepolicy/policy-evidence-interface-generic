<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Controller;

use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\policy_evidence_interface\Service\EvidenceSearchService;
use Drupal\policy_evidence_interface\Service\PublicationSchemaInstaller;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Public Policy Evidence Catalogue with faceted filters and strict/permissive search.
 */
final class EvidenceCatalogueController extends ControllerBase {

  /**
   * Records displayed per page on /evidence.
   */
  private const PAGE_SIZE = 20;

  /**
   * Human-readable labels for common ISO 639-1 language codes.
   *
   * @var array<string, string>
   */
  private const LANGUAGE_LABELS = [
    'ar' => 'Arabic',
    'de' => 'German',
    'en' => 'English',
    'es' => 'Spanish',
    'fr' => 'French',
    'he' => 'Hebrew',
    'id' => 'Indonesian',
    'it' => 'Italian',
    'ja' => 'Japanese',
    'ko' => 'Korean',
    'nl' => 'Dutch',
    'pt' => 'Portuguese',
    'ru' => 'Russian',
    'vi' => 'Vietnamese',
    'zh' => 'Chinese',
  ];

  public function __construct(
    protected readonly EvidenceSearchService $evidenceSearch,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('policy_evidence_interface.evidence_search'),
    );
  }

  /**
   * Renders the filterable public evidence catalogue at /evidence.
   */
  public function browse(Request $request): array {
    $query = trim((string) $request->query->get('q', ''));
    $subject = trim((string) $request->query->get('subject', ''));
    $publisher = trim((string) $request->query->get('publisher', ''));
    $year = trim((string) $request->query->get('year', ''));
    $language = strtolower(trim((string) $request->query->get('language', '')));
    $jurisdiction = trim((string) $request->query->get('jurisdiction', ''));
    $rightsStatus = strtolower(trim((string) $request->query->get('rights', 'all')));
    if (!in_array($rightsStatus, ['all', 'verified', 'metadata_only'], TRUE)) {
      $rightsStatus = 'all';
    }
    $matchMode = strtolower(trim((string) $request->query->get('mode', 'strict'))) === 'permissive'
      ? 'permissive'
      : 'strict';
    $page = max(1, (int) $request->query->get('page', 1));
    $offset = ($page - 1) * self::PAGE_SIZE;

    $filters = [
      'subject' => $subject,
      'publisher' => $publisher,
      'year' => $year,
      'language' => $language,
      'jurisdiction' => $jurisdiction,
      'rights_status' => $rightsStatus,
      'match_mode' => $matchMode,
    ];

    $facets = $this->evidenceSearch->getAvailableFacets(PublicationSchemaInstaller::BUNDLE, $this->currentUser());
    $search = $this->evidenceSearch->search(
      $query,
      PublicationSchemaInstaller::BUNDLE,
      self::PAGE_SIZE,
      $this->currentUser(),
      $filters,
      $offset,
    );

    $totalMatched = $search['total_matched'];
    $results = $search['results'];
    $totalPages = max(1, (int) ceil($totalMatched / self::PAGE_SIZE));
    $hasActiveFilters = $query !== '' || $subject !== '' || $publisher !== '' || $year !== '' || $language !== '' || $jurisdiction !== '' || $rightsStatus !== 'all' || $matchMode === 'permissive';

    $baseUrl = Url::fromRoute('policy_evidence_interface.catalogue')->toString();

    // Build GET filter form cleanly with native semantic HTML (single searchbox,
    // explicit <label> bindings, WCAG 2.2 AA contrast & 390px/640px responsive grid).
    $html = '<div class="pei-catalogue">';
    $html .= '<form method="get" action="' . Html::escape($baseUrl) . '" class="pei-catalogue__form" role="search" aria-label="Filter policy evidence">';

    $html .= '<div class="pei-catalogue__search-row">';
    $html .= '<div class="pei-catalogue__search-field">';
    $html .= '<label for="pei-q" class="pei-catalogue__label">Search titles, summaries, subjects, or publishers</label>';
    $html .= '<input type="search" id="pei-q" name="q" value="' . Html::escape($query) . '" class="pei-catalogue__input" placeholder="e.g. Cybersecurity, Online Harms, Monetary Authority..." />';
    $html .= '</div>';
    $html .= '<div class="pei-catalogue__search-actions">';
    $html .= '<button type="submit" class="button button--primary pei-catalogue__submit">Search &amp; filter</button>';
    if ($hasActiveFilters) {
      $html .= ' <a href="' . Html::escape($baseUrl) . '" class="pei-catalogue__clear">Clear filters</a>';
    }
    $html .= '</div>';
    $html .= '</div>';

    // Match mode radios (Strict vs Permissive — directly serves Chloe US-3.1).
    $strictChecked = $matchMode === 'strict' ? ' checked' : '';
    $permChecked = $matchMode === 'permissive' ? ' checked' : '';
    $html .= '<fieldset class="pei-catalogue__mode">';
    $html .= '<legend class="pei-catalogue__legend">Keyword match mode</legend>';
    $html .= '<label class="pei-catalogue__radio"><input type="radio" name="mode" value="strict"' . $strictChecked . ' /> <strong>Strict</strong> (match all words)</label>';
    $html .= '<label class="pei-catalogue__radio"><input type="radio" name="mode" value="permissive"' . $permChecked . ' /> <strong>Permissive</strong> (match any word)</label>';
    $html .= '</fieldset>';

    // Facet filter dropdowns: highest-impact three first (Subject, Publisher, Year),
    // followed by Language, Jurisdiction (when present), and Licence status.
    $html .= '<div class="pei-catalogue__filters">';
    $html .= $this->renderSelect('pei-subject', 'subject', 'Subject', $facets['subjects'], $subject, 'All subjects');
    $html .= $this->renderSelect('pei-publisher', 'publisher', 'Publisher', $facets['publishers'], $publisher, 'All publishers');
    $html .= $this->renderSelect('pei-year', 'year', 'Publication Year', $facets['years'], $year, 'All years');

    $langOptions = [];
    foreach ($facets['languages'] as $code => $count) {
      $label = self::LANGUAGE_LABELS[$code] ?? strtoupper($code);
      $langOptions[$code] = sprintf('%s (%s) (%d)', $label, $code, $count);
    }
    $html .= $this->renderPreformattedSelect('pei-language', 'language', 'Language', $langOptions, $language, 'All languages');

    if ($facets['jurisdictions'] !== []) {
      $html .= $this->renderSelect('pei-jurisdiction', 'jurisdiction', 'Jurisdiction', $facets['jurisdictions'], $jurisdiction, 'All jurisdictions');
    }

    $rightsOptions = [
      'verified' => sprintf('Explicit licence recorded (%d)', $facets['rights_status']['verified']),
      'metadata_only' => sprintf('Metadata only — licence unverified (%d)', $facets['rights_status']['metadata_only']),
    ];
    $html .= $this->renderPreformattedSelect('pei-rights', 'rights', 'Licence / Rights', $rightsOptions, $rightsStatus === 'all' ? '' : $rightsStatus, 'All licence statuses');
    $html .= '</div>';

    $html .= '</form>';

    // Results summary bar.
    $html .= '<div class="pei-catalogue__summary-bar">';
    if ($totalMatched === 0) {
      $html .= '<p class="pei-catalogue__count"><strong>0 published records</strong> match your current search and filters.</p>';
    }
    else {
      $start = $offset + 1;
      $end = min($offset + count($results), $totalMatched);
      $html .= '<p class="pei-catalogue__count">Showing <strong>' . $start . '–' . $end . '</strong> of <strong>' . $totalMatched . '</strong> published record' . ($totalMatched === 1 ? '' : 's') . '.</p>';
    }
    $html .= '</div>';

    // Results list or helpful empty-state guidance.
    if ($results === []) {
      $html .= '<div class="pei-catalogue__empty">';
      $html .= '<p>No published policy evidence records matched your query.</p>';
      $tips = [];
      if ($matchMode === 'strict' && str_contains($query, ' ')) {
        $permUrl = Url::fromRoute('policy_evidence_interface.catalogue', [], [
          'query' => $this->buildQueryParams($query, $subject, $publisher, $year, $language, $jurisdiction, $rightsStatus, 'permissive', 1),
        ])->toString();
        $tips[] = 'Try <a href="' . Html::escape($permUrl) . '">Permissive search (match any word)</a> to broaden multi-word queries.';
      }
      if ($hasActiveFilters) {
        $tips[] = '<a href="' . Html::escape($baseUrl) . '">Clear all filters</a> to browse all ' . (int) $facets['total_records'] . ' published records.';
      }
      $tips[] = 'Check spelling or pick a Subject, Publisher, or Year from the filters above.';
      $html .= '<ul><li>' . implode('</li><li>', $tips) . '</li></ul>';
      $html .= '</div>';
    }
    else {
      $html .= '<ol class="pei-catalogue__results">';
      foreach ($results as $item) {
        $dc = $item['dublin_core'];
        $nodeUrl = Url::fromRoute('entity.node.canonical', ['node' => (int) $item['nid']])->toString();
        $itemPub = trim((string) ($dc['dc.publisher'] ?? ''));
        $itemDate = trim((string) ($dc['dc.date'] ?? ''));
        $itemLang = strtolower(trim((string) ($dc['dc.language'] ?? '')));
        $itemRights = trim((string) ($dc['dc.rights'] ?? ''));
        $itemDesc = trim((string) ($dc['dc.description'] ?? ''));
        $itemSubjects = array_values(array_filter(array_map('trim', (array) ($dc['dc.subject'] ?? []))));

        $html .= '<li class="pei-catalogue__card">';
        $html .= '<h2 class="pei-catalogue__card-title"><a href="' . Html::escape($nodeUrl) . '">' . Html::escape((string) $item['title']) . '</a></h2>';

        $metaParts = [];
        if ($itemPub !== '') {
          $metaParts[] = '<span><strong>Publisher:</strong> ' . Html::escape($itemPub) . '</span>';
        }
        if ($itemDate !== '') {
          $metaParts[] = '<span><strong>Date:</strong> ' . Html::escape($itemDate) . '</span>';
        }
        if ($itemLang !== '') {
          $langName = self::LANGUAGE_LABELS[$itemLang] ?? strtoupper($itemLang);
          $metaParts[] = '<span><strong>Language:</strong> ' . Html::escape($langName . ' (' . $itemLang . ')') . '</span>';
        }
        $rightsBadge = $itemRights !== ''
          ? '<span class="pei-record__badge pei-record__badge--verified">' . Html::escape($itemRights) . '</span>'
          : '<span class="pei-record__badge pei-record__badge--metadata-only">Metadata only — licence unverified</span>';
        $metaParts[] = $rightsBadge;

        $html .= '<div class="pei-teaser__meta">' . implode('', $metaParts) . '</div>';

        if ($itemDesc !== '') {
          $snippet = mb_strlen($itemDesc, 'UTF-8') > 240
            ? rtrim(mb_substr($itemDesc, 0, 237, 'UTF-8')) . '...'
            : $itemDesc;
          $html .= '<p class="pei-teaser__summary">' . Html::escape($snippet) . '</p>';
        }

        if ($itemSubjects !== []) {
          $html .= '<ul class="pei-record__tags">';
          foreach (array_slice($itemSubjects, 0, 6) as $subjLabel) {
            $subjUrl = Url::fromRoute('policy_evidence_interface.catalogue', [], [
              'query' => $this->buildQueryParams($query, $subjLabel, $publisher, $year, $language, $jurisdiction, $rightsStatus, $matchMode, 1),
            ])->toString();
            $html .= '<li><a class="pei-record__tag pei-record__tag--link" href="' . Html::escape($subjUrl) . '">' . Html::escape($subjLabel) . '</a></li>';
          }
          $html .= '</ul>';
        }

        $html .= '</li>';
      }
      $html .= '</ol>';
    }

    // Pagination.
    if ($totalPages > 1) {
      $html .= '<nav class="pei-catalogue__pager" aria-label="Pagination">';
      if ($page > 1) {
        $prevUrl = Url::fromRoute('policy_evidence_interface.catalogue', [], [
          'query' => $this->buildQueryParams($query, $subject, $publisher, $year, $language, $jurisdiction, $rightsStatus, $matchMode, $page - 1),
        ])->toString();
        $html .= '<a class="button" href="' . Html::escape($prevUrl) . '">← Previous</a>';
      }
      $html .= '<span class="pei-catalogue__page-info">Page ' . $page . ' of ' . $totalPages . '</span>';
      if ($page < $totalPages) {
        $nextUrl = Url::fromRoute('policy_evidence_interface.catalogue', [], [
          'query' => $this->buildQueryParams($query, $subject, $publisher, $year, $language, $jurisdiction, $rightsStatus, $matchMode, $page + 1),
        ])->toString();
        $html .= '<a class="button" href="' . Html::escape($nextUrl) . '">Next →</a>';
      }
      $html .= '</nav>';
    }

    $html .= '</div>';

    return [
      '#type' => 'markup',
      '#markup' => $html,
      '#attached' => [
        'library' => ['policy_evidence_interface/publication_record'],
      ],
      '#cache' => [
        'contexts' => ['url.query_args', 'user.permissions'],
        'tags' => ['node_list', 'config:policy_evidence_interface.settings'],
      ],
    ];
  }

  /**
   * Renders a labelled dropdown select with item counts.
   *
   * @param array<string, int> $counts
   */
  protected function renderSelect(string $id, string $name, string $label, array $counts, string $selected, string $emptyLabel): string {
    $options = [];
    foreach ($counts as $value => $count) {
      $options[(string) $value] = sprintf('%s (%d)', (string) $value, $count);
    }
    return $this->renderPreformattedSelect($id, $name, $label, $options, $selected, $emptyLabel);
  }

  /**
   * Renders a labelled dropdown select from pre-formatted key => label pairs.
   *
   * @param array<string, string> $options
   */
  protected function renderPreformattedSelect(string $id, string $name, string $label, array $options, string $selected, string $emptyLabel): string {
    $html = '<div class="pei-catalogue__filter-item">';
    $html .= '<label for="' . Html::escape($id) . '" class="pei-catalogue__label">' . Html::escape($label) . '</label>';
    $html .= '<select id="' . Html::escape($id) . '" name="' . Html::escape($name) . '" class="pei-catalogue__select">';
    $html .= '<option value="">' . Html::escape($emptyLabel) . '</option>';
    foreach ($options as $val => $text) {
      $isSel = strcasecmp((string) $val, $selected) === 0 ? ' selected' : '';
      $html .= '<option value="' . Html::escape((string) $val) . '"' . $isSel . '>' . Html::escape($text) . '</option>';
    }
    $html .= '</select></div>';
    return $html;
  }

  /**
   * Builds non-empty query parameter arrays for clean bookmarkable URLs.
   *
   * @return array<string, string|int>
   */
  protected function buildQueryParams(
    string $query,
    string $subject,
    string $publisher,
    string $year,
    string $language,
    string $jurisdiction,
    string $rightsStatus,
    string $matchMode,
    int $page,
  ): array {
    $params = [];
    if ($query !== '') {
      $params['q'] = $query;
    }
    if ($subject !== '') {
      $params['subject'] = $subject;
    }
    if ($publisher !== '') {
      $params['publisher'] = $publisher;
    }
    if ($year !== '') {
      $params['year'] = $year;
    }
    if ($language !== '') {
      $params['language'] = $language;
    }
    if ($jurisdiction !== '') {
      $params['jurisdiction'] = $jurisdiction;
    }
    if ($rightsStatus !== '' && $rightsStatus !== 'all') {
      $params['rights'] = $rightsStatus;
    }
    if ($matchMode === 'permissive') {
      $params['mode'] = 'permissive';
    }
    if ($page > 1) {
      $params['page'] = $page;
    }
    return $params;
  }

}
