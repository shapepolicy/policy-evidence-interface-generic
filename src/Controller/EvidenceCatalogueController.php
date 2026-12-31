<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Controller;

use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\policy_evidence_interface\Service\EvidenceExportService;
use Drupal\policy_evidence_interface\Service\EvidenceSearchService;
use Drupal\policy_evidence_interface\Service\PublicationSchemaInstaller;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public Policy Evidence Catalogue with faceted filters, strict/permissive search, and bulk export.
 */
final class EvidenceCatalogueController extends ControllerBase {

  /**
   * Records displayed per page on /evidence.
   */
  private const PAGE_SIZE = 20;

  /**
   * Maximum records exported in a single bulk download.
   */
  private const MAX_EXPORT_RECORDS = 500;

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
    protected readonly EvidenceExportService $exportService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('policy_evidence_interface.evidence_search'),
      $container->get('policy_evidence_interface.export'),
    );
  }

  /**
   * Renders the filterable public evidence catalogue at /evidence.
   */
  public function browse(Request $request): array {
    $params = $this->extractFilterParams($request);
    $page = max(1, (int) $request->query->get('page', 1));
    $offset = ($page - 1) * self::PAGE_SIZE;

    $facets = $this->evidenceSearch->getAvailableFacets(PublicationSchemaInstaller::BUNDLE, $this->currentUser());
    $search = $this->evidenceSearch->search(
      $params['q'],
      PublicationSchemaInstaller::BUNDLE,
      self::PAGE_SIZE,
      $this->currentUser(),
      $params['filters'],
      $offset,
    );

    $totalMatched = $search['total_matched'];
    $results = $search['results'];
    $totalPages = max(1, (int) ceil($totalMatched / self::PAGE_SIZE));
    $hasActiveFilters = $params['q'] !== ''
      || $params['subject'] !== ''
      || $params['publisher'] !== ''
      || $params['year'] !== ''
      || $params['language'] !== ''
      || $params['jurisdiction'] !== ''
      || $params['rights'] !== 'all'
      || $params['mode'] === 'permissive';

    $baseUrl = Url::fromRoute('policy_evidence_interface.catalogue')->toString();

    $html = '<div class="pei-catalogue">';
    $html .= '<form method="get" action="' . Html::escape($baseUrl) . '" class="pei-catalogue__form" role="search" aria-label="Filter policy evidence">';

    $html .= '<div class="pei-catalogue__search-row">';
    $html .= '<div class="pei-catalogue__search-field">';
    $html .= '<label for="pei-q" class="pei-catalogue__label">Search titles, summaries, subjects, or publishers</label>';
    $html .= '<input type="search" id="pei-q" name="q" value="' . Html::escape($params['q']) . '" class="pei-catalogue__input" placeholder="e.g. Cybersecurity, Online Harms, Monetary Authority..." />';
    $html .= '</div>';
    $html .= '<div class="pei-catalogue__search-actions">';
    $html .= '<button type="submit" class="button button--primary pei-catalogue__submit">Search &amp; filter</button>';
    if ($hasActiveFilters) {
      $html .= ' <a href="' . Html::escape($baseUrl) . '" class="pei-catalogue__clear">Clear filters</a>';
    }
    $html .= '</div>';
    $html .= '</div>';

    $strictChecked = $params['mode'] === 'strict' ? ' checked' : '';
    $permChecked = $params['mode'] === 'permissive' ? ' checked' : '';
    $html .= '<fieldset class="pei-catalogue__mode">';
    $html .= '<legend class="pei-catalogue__legend">Keyword match mode</legend>';
    $html .= '<label class="pei-catalogue__radio"><input type="radio" name="mode" value="strict"' . $strictChecked . ' /> <strong>Strict</strong> (match all words)</label>';
    $html .= '<label class="pei-catalogue__radio"><input type="radio" name="mode" value="permissive"' . $permChecked . ' /> <strong>Permissive</strong> (match any word)</label>';
    $html .= '</fieldset>';

    $html .= '<div class="pei-catalogue__filters">';
    $html .= $this->renderSelect('pei-subject', 'subject', 'Subject', $facets['subjects'], $params['subject'], 'All subjects');
    $html .= $this->renderSelect('pei-publisher', 'publisher', 'Publisher', $facets['publishers'], $params['publisher'], 'All publishers');
    $html .= $this->renderSelect('pei-year', 'year', 'Publication Year', $facets['years'], $params['year'], 'All years');

    $langOptions = [];
    foreach ($facets['languages'] as $code => $count) {
      $langOptions[$code] = sprintf('%s (%d)', $this->formatLanguageLabel((string) $code), $count);
    }
    $html .= $this->renderPreformattedSelect('pei-language', 'language', 'Language', $langOptions, $params['language'], 'All languages');

    if ($facets['jurisdictions'] !== []) {
      $html .= $this->renderSelect('pei-jurisdiction', 'jurisdiction', 'Jurisdiction', $facets['jurisdictions'], $params['jurisdiction'], 'All jurisdictions');
    }

    $rightsOptions = [
      'verified' => sprintf('Explicit licence recorded (%d)', $facets['rights_status']['verified']),
      'metadata_only' => sprintf('Metadata only — licence unverified (%d)', $facets['rights_status']['metadata_only']),
    ];
    $html .= $this->renderPreformattedSelect('pei-rights', 'rights', 'Licence / Rights', $rightsOptions, $params['rights'] === 'all' ? '' : $params['rights'], 'All licence statuses');
    $html .= '</div>';

    $html .= '</form>';

    // Results summary bar + bulk export links (CSV, BibTeX, RIS).
    $html .= '<div class="pei-catalogue__summary-bar">';
    if ($totalMatched === 0) {
      $html .= '<p class="pei-catalogue__count"><strong>0 published records</strong> match your current search and filters.</p>';
    }
    else {
      $start = $offset + 1;
      $end = min($offset + count($results), $totalMatched);
      $html .= '<p class="pei-catalogue__count">Showing <strong>' . $start . '–' . $end . '</strong> of <strong>' . $totalMatched . '</strong> published record' . ($totalMatched === 1 ? '' : 's') . '.</p>';

      $exportQueryBase = $this->buildQueryParams(
        $params['q'],
        $params['subject'],
        $params['publisher'],
        $params['year'],
        $params['language'],
        $params['jurisdiction'],
        $params['rights'],
        $params['mode'],
        1,
      );
      $csvUrl = Url::fromRoute('policy_evidence_interface.catalogue_export', [], ['query' => $exportQueryBase + ['format' => 'csv']])->toString();
      $bibUrl = Url::fromRoute('policy_evidence_interface.catalogue_export', [], ['query' => $exportQueryBase + ['format' => 'bibtex']])->toString();
      $risUrl = Url::fromRoute('policy_evidence_interface.catalogue_export', [], ['query' => $exportQueryBase + ['format' => 'ris']])->toString();

      $html .= '<div class="pei-catalogue__export-bar" role="group" aria-label="Bulk export filtered results">';
      $html .= '<span class="pei-catalogue__export-label">Export results:</span>';
      $html .= '<a class="button" href="' . Html::escape($csvUrl) . '">Export CSV</a>';
      $html .= '<a class="button" href="' . Html::escape($bibUrl) . '">Export BibTeX</a>';
      $html .= '<a class="button" href="' . Html::escape($risUrl) . '">Export RIS</a>';
      $html .= '</div>';
    }
    $html .= '</div>';

    if ($results === []) {
      $html .= '<div class="pei-catalogue__empty">';
      $html .= '<p>No published policy evidence records matched your query.</p>';
      $tips = [];
      if ($params['mode'] === 'strict' && str_contains($params['q'], ' ')) {
        $permUrl = Url::fromRoute('policy_evidence_interface.catalogue', [], [
          'query' => $this->buildQueryParams($params['q'], $params['subject'], $params['publisher'], $params['year'], $params['language'], $params['jurisdiction'], $params['rights'], 'permissive', 1),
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
          $metaParts[] = '<span><strong>Language:</strong> ' . Html::escape($this->formatLanguageLabel($itemLang)) . '</span>';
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
              'query' => $this->buildQueryParams($params['q'], $subjLabel, $params['publisher'], $params['year'], $params['language'], $params['jurisdiction'], $params['rights'], $params['mode'], 1),
            ])->toString();
            $html .= '<li><a class="pei-record__tag pei-record__tag--link" href="' . Html::escape($subjUrl) . '">' . Html::escape($subjLabel) . '</a></li>';
          }
          $html .= '</ul>';
        }

        $html .= '</li>';
      }
      $html .= '</ol>';
    }

    if ($totalPages > 1) {
      $html .= '<nav class="pei-catalogue__pager" aria-label="Pagination">';
      if ($page > 1) {
        $prevUrl = Url::fromRoute('policy_evidence_interface.catalogue', [], [
          'query' => $this->buildQueryParams($params['q'], $params['subject'], $params['publisher'], $params['year'], $params['language'], $params['jurisdiction'], $params['rights'], $params['mode'], $page - 1),
        ])->toString();
        $html .= '<a class="button" href="' . Html::escape($prevUrl) . '">← Previous</a>';
      }
      $html .= '<span class="pei-catalogue__page-info">Page ' . $page . ' of ' . $totalPages . '</span>';
      if ($page < $totalPages) {
        $nextUrl = Url::fromRoute('policy_evidence_interface.catalogue', [], [
          'query' => $this->buildQueryParams($params['q'], $params['subject'], $params['publisher'], $params['year'], $params['language'], $params['jurisdiction'], $params['rights'], $params['mode'], $page + 1),
        ])->toString();
        $html .= '<a class="button" href="' . Html::escape($nextUrl) . '">Next →</a>';
      }
      $html .= '</nav>';
    }

    $html .= '</div>';

    return [
      '#type' => 'markup',
      '#markup' => Markup::create($html),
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
   * Streams a bulk CSV, BibTeX, or RIS download for the active catalogue filters.
   */
  public function export(Request $request): Response {
    $params = $this->extractFilterParams($request);
    $format = (string) $request->query->get('format', 'csv');

    $search = $this->evidenceSearch->search(
      $params['q'],
      PublicationSchemaInstaller::BUNDLE,
      self::MAX_EXPORT_RECORDS,
      $this->currentUser(),
      $params['filters'],
      0,
    );

    $exported = $this->exportService->export($search['results'], $format);

    return new Response($exported['content'], 200, [
      'Content-Type' => $exported['content_type'],
      'Content-Disposition' => 'attachment; filename="' . $exported['filename'] . '"',
      'Cache-Control' => 'no-store, private',
      'X-Content-Type-Options' => 'nosniff',
    ]);
  }

  /**
   * Extracts normalized filter and search query parameters from the request.
   *
   * @return array<string, mixed>
   */
  protected function extractFilterParams(Request $request): array {
    $q = trim((string) $request->query->get('q', ''));
    $subject = trim((string) $request->query->get('subject', ''));
    $publisher = trim((string) $request->query->get('publisher', ''));
    $year = trim((string) $request->query->get('year', ''));
    $language = strtolower(trim((string) $request->query->get('language', '')));
    $jurisdiction = trim((string) $request->query->get('jurisdiction', ''));
    $rights = strtolower(trim((string) $request->query->get('rights', 'all')));
    if (!in_array($rights, ['all', 'verified', 'metadata_only'], TRUE)) {
      $rights = 'all';
    }
    $mode = strtolower(trim((string) $request->query->get('mode', 'strict'))) === 'permissive'
      ? 'permissive'
      : 'strict';

    return [
      'q' => $q,
      'subject' => $subject,
      'publisher' => $publisher,
      'year' => $year,
      'language' => $language,
      'jurisdiction' => $jurisdiction,
      'rights' => $rights,
      'mode' => $mode,
      'filters' => [
        'subject' => $subject,
        'publisher' => $publisher,
        'year' => $year,
        'language' => $language,
        'jurisdiction' => $jurisdiction,
        'rights_status' => $rights,
        'match_mode' => $mode,
      ],
    ];
  }

  /**
   * Formats an ISO 639-1 / BCP-47 language code (e.g. en, ar-sa) cleanly.
   */
  protected function formatLanguageLabel(string $code): string {
    $norm = strtolower(trim($code));
    $base = explode('-', $norm)[0];
    $label = self::LANGUAGE_LABELS[$norm] ?? self::LANGUAGE_LABELS[$base] ?? strtoupper($norm);
    return sprintf('%s (%s)', $label, $norm);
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
