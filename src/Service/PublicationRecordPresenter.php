<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;

/**
 * Builds persona-ordered public record and teaser views for publication nodes.
 *
 * Ordering reflects what external readers check first:
 * 1. Authority, publication date & licence/rights status (Samira, Liam, Priya)
 * 2. Summary / description (Chloe, Liam, Priya)
 * 3. Topics, jurisdiction, resource type, language & collection (Chloe, Priya, Liam)
 * 4. Primary source link, persistent identifiers, citation & provenance (Samira, Liam, Priya)
 *
 * Internal ingest tracking fields are never exposed, and PDF attachment links
 * are only rendered when permitted by ContentAccessPolicy.
 * Contains no MCP or Tool API dependencies.
 */
class PublicationRecordPresenter {

  /**
   * Common ISO 639-1 language code labels for human-readable display.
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
    protected readonly DublinCoreNormalizer $dublinCoreNormalizer,
    protected readonly ContentAccessPolicy $contentAccessPolicy,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * Builds the full public record render array for a publication node.
   *
   * @return array<string, mixed>
   */
  public function buildPublicRecord(NodeInterface $node, ?AccountInterface $account = NULL): array {
    $dc = $this->dublinCoreNormalizer->normalize($node);
    $canonicalUrl = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
    $citation = $this->dublinCoreNormalizer->formatCitation($dc, $canonicalUrl);

    $publisher = trim((string) ($dc['dc.publisher'] ?? ''));
    $creators = array_values(array_filter(array_map('trim', (array) ($dc['dc.creator'] ?? []))));
    $date = trim((string) ($dc['dc.date'] ?? ''));
    $rights = trim((string) ($dc['dc.rights'] ?? ''));
    $description = trim((string) ($dc['dc.description'] ?? ''));
    $subjects = array_values(array_filter(array_map('trim', (array) ($dc['dc.subject'] ?? []))));
    $coverage = array_values(array_filter(array_map('trim', (array) ($dc['dc.coverage'] ?? []))));
    $types = array_values(array_filter(array_map('trim', (array) ($dc['dc.type'] ?? []))));
    $language = trim((string) ($dc['dc.language'] ?? ''));
    $source = trim((string) ($dc['dc.source'] ?? ''));
    $provenance = array_values(array_filter(array_map('trim', (array) ($dc['dc.provenance'] ?? []))));

    // Exclude the node's own canonical URL from displayed external identifiers.
    $identifiers = array_values(array_filter(
      array_map('trim', (array) ($dc['dc.identifier'] ?? [])),
      static fn (string $id): bool => $id !== '' && $id !== $canonicalUrl,
    ));

    // Gather collection labels (field_collection + any dc.relation values).
    $collections = $this->extractCollections($node, (array) ($dc['dc.relation'] ?? []));

    // 1. Authority, Date & Rights header strip.
    $metaItems = [];
    if ($publisher !== '') {
      $metaItems[] = $this->renderMetaItem('Publisher', Html::escape($publisher));
    }
    if ($creators !== [] && !($publisher !== '' && count($creators) === 1 && strcasecmp($creators[0], $publisher) === 0)) {
      $label = count($creators) === 1 ? 'Author / Creator' : 'Authors / Creators';
      $metaItems[] = $this->renderMetaItem($label, Html::escape(implode('; ', $creators)));
    }
    if ($date !== '') {
      $metaItems[] = $this->renderMetaItem('Publication Date', Html::escape($date));
    }
    $metaItems[] = $this->renderMetaItem('Licence / Rights', $this->renderRightsBadge($rights));

    $sections = [];
    $sections[] = '<section class="pei-record__authority" aria-label="Publication authority and rights">'
      . '<dl class="pei-record__meta-grid">' . implode('', $metaItems) . '</dl>'
      . '</section>';

    // 2. Summary / Description (placed prominently for Chloe, Liam & Priya).
    if ($description !== '') {
      $paragraphs = preg_split('/\R{2,}/', $description) ?: [$description];
      $paraHtml = '';
      foreach ($paragraphs as $paragraph) {
        $trimmed = trim($paragraph);
        if ($trimmed !== '') {
          $paraHtml .= '<p>' . nl2br(Html::escape($trimmed)) . '</p>';
        }
      }
      if ($paraHtml !== '') {
        $sections[] = '<section class="pei-record__section pei-record__summary" aria-label="Summary">'
          . '<h2 class="pei-record__heading">Summary</h2>'
          . $paraHtml
          . '</section>';
      }
    }

    // 3. Topics & Context.
    $contextRows = [];
    if ($subjects !== []) {
      $tagsHtml = '<ul class="pei-record__tags">';
      foreach ($subjects as $subject) {
        $tagsHtml .= '<li class="pei-record__tag">' . Html::escape($subject) . '</li>';
      }
      $tagsHtml .= '</ul>';
      $contextRows[] = $this->renderDetailRow('Subjects', $tagsHtml);
    }
    if ($coverage !== []) {
      $contextRows[] = $this->renderDetailRow('Jurisdiction', Html::escape(implode(', ', $coverage)));
    }
    if ($types !== []) {
      $contextRows[] = $this->renderDetailRow('Resource Type', Html::escape(implode(', ', $types)));
    }
    if ($language !== '') {
      $contextRows[] = $this->renderDetailRow('Language', Html::escape($this->formatLanguage($language)));
    }
    if ($collections !== []) {
      $contextRows[] = $this->renderDetailRow('Collection', Html::escape(implode('; ', $collections)));
    }
    if ($contextRows !== []) {
      $sections[] = '<section class="pei-record__section" aria-label="Topics and context">'
        . '<h2 class="pei-record__heading">Topics &amp; context</h2>'
        . '<dl class="pei-record__dl">' . implode('', $contextRows) . '</dl>'
        . '</section>';
    }

    // 4. Primary Source, Identifiers, Citation, Document Access & Provenance.
    $sourceRows = [];
    if ($source !== '') {
      $sourceRows[] = $this->renderDetailRow('Primary Source', $this->formatLinkOrText($source));
    }
    if ($identifiers !== []) {
      $idItems = '';
      foreach ($identifiers as $identifier) {
        $idItems .= '<li>' . $this->formatLinkOrText($identifier) . '</li>';
      }
      $sourceRows[] = $this->renderDetailRow('Identifiers', '<ul class="pei-record__id-list">' . $idItems . '</ul>');
    }
    $sourceRows[] = $this->renderDetailRow(
      'Suggested Citation',
      '<p class="pei-record__citation">' . Html::escape($citation) . '</p>',
    );

    $pdfAccessHtml = $this->renderDocumentAccess($node, $source, $account);
    if ($pdfAccessHtml !== '') {
      $sourceRows[] = $this->renderDetailRow('Document Access', $pdfAccessHtml);
    }

    if ($provenance !== []) {
      $provItems = '';
      foreach ($provenance as $line) {
        $provItems .= '<li>' . Html::escape($line) . '</li>';
      }
      $sourceRows[] = $this->renderDetailRow('Provenance', '<ul class="pei-record__provenance-list">' . $provItems . '</ul>');
    }

    $sections[] = '<section class="pei-record__section" aria-label="Primary source and citation">'
      . '<h2 class="pei-record__heading">Primary source &amp; citation</h2>'
      . '<dl class="pei-record__dl">' . implode('', $sourceRows) . '</dl>'
      . '</section>';

    return [
      '#type' => 'markup',
      '#markup' => '<div class="pei-record">' . implode('', $sections) . '</div>',
      '#attached' => [
        'library' => ['policy_evidence_interface/publication_record'],
      ],
      '#cache' => [
        'tags' => array_merge($node->getCacheTags(), ['config:policy_evidence_interface.settings']),
        'contexts' => ['user.permissions'],
      ],
    ];
  }

  /**
   * Builds a compact teaser summary for publication listings and frontpage views.
   *
   * @return array<string, mixed>
   */
  public function buildTeaser(NodeInterface $node): array {
    $dc = $this->dublinCoreNormalizer->normalize($node);
    $publisher = trim((string) ($dc['dc.publisher'] ?? ''));
    $date = trim((string) ($dc['dc.date'] ?? ''));
    $rights = trim((string) ($dc['dc.rights'] ?? ''));
    $subjects = array_values(array_filter(array_map('trim', (array) ($dc['dc.subject'] ?? []))));
    $description = trim((string) ($dc['dc.description'] ?? ''));

    $metaParts = [];
    if ($publisher !== '') {
      $metaParts[] = '<span><strong>Publisher:</strong> ' . Html::escape($publisher) . '</span>';
    }
    if ($date !== '') {
      $metaParts[] = '<span><strong>Date:</strong> ' . Html::escape($date) . '</span>';
    }
    $metaParts[] = $this->renderRightsBadge($rights);

    $html = '<div class="pei-teaser">';
    $html .= '<div class="pei-teaser__meta">' . implode('', $metaParts) . '</div>';

    if ($description !== '') {
      $snippet = mb_strlen($description, 'UTF-8') > 240
        ? rtrim(mb_substr($description, 0, 237, 'UTF-8')) . '...'
        : $description;
      $html .= '<p class="pei-teaser__summary">' . Html::escape($snippet) . '</p>';
    }

    if ($subjects !== []) {
      $html .= '<ul class="pei-record__tags">';
      foreach (array_slice($subjects, 0, 5) as $subject) {
        $html .= '<li class="pei-record__tag">' . Html::escape($subject) . '</li>';
      }
      $html .= '</ul>';
    }

    $html .= '</div>';

    return [
      '#type' => 'markup',
      '#markup' => $html,
      '#attached' => [
        'library' => ['policy_evidence_interface/publication_record'],
      ],
      '#cache' => [
        'tags' => array_merge($node->getCacheTags(), ['config:policy_evidence_interface.settings']),
      ],
    ];
  }

  /**
   * Renders a single authority strip definition item.
   */
  protected function renderMetaItem(string $label, string $valueHtml): string {
    return '<div class="pei-record__meta-item"><dt>' . Html::escape($label) . '</dt><dd>' . $valueHtml . '</dd></div>';
  }

  /**
   * Renders a definition-list row for detailed metadata sections.
   */
  protected function renderDetailRow(string $label, string $valueHtml): string {
    return '<dt>' . Html::escape($label) . '</dt><dd>' . $valueHtml . '</dd>';
  }

  /**
   * Renders a clear, high-contrast rights/licence status badge.
   */
  protected function renderRightsBadge(string $rights): string {
    if ($rights === '') {
      return '<span class="pei-record__badge pei-record__badge--metadata-only">Metadata only — reuse licence not yet verified</span>';
    }

    $restrictedPatterns = $this->configFactory
      ->get('policy_evidence_interface.settings')
      ->get('content_policy.pdf_restricted_rights_patterns');
    $isRestricted = FALSE;
    if (is_array($restrictedPatterns)) {
      $lower = mb_strtolower($rights);
      foreach ($restrictedPatterns as $pattern) {
        $needle = mb_strtolower(trim((string) $pattern));
        if ($needle !== '' && str_contains($lower, $needle)) {
          $isRestricted = TRUE;
          break;
        }
      }
    }

    $modifier = $isRestricted ? 'pei-record__badge--restricted' : 'pei-record__badge--verified';
    return '<span class="pei-record__badge ' . $modifier . '">' . Html::escape($rights) . '</span>';
  }

  /**
   * Renders a permitted PDF link or a copyright-safe metadata-only notice.
   */
  protected function renderDocumentAccess(NodeInterface $node, string $sourceUrl, ?AccountInterface $account): string {
    if ($node->hasField('field_pdf_file') && !$node->get('field_pdf_file')->isEmpty()) {
      foreach ($node->get('field_pdf_file')->referencedEntities() as $entity) {
        if (!$entity instanceof FileInterface) {
          continue;
        }
        if ($this->contentAccessPolicy->checkFileAccess($entity, $node, $account) === NULL) {
          $url = $this->fileUrlGenerator->generateAbsoluteString($entity->getFileUri());
          $name = $entity->getFilename() ?: 'Download PDF';
          return '<a href="' . Html::escape($url) . '">' . Html::escape('Download PDF (' . $name . ')') . '</a>';
        }
      }
    }

    if ($sourceUrl !== '') {
      return '<p class="pei-record__access-note">No PDF is hosted on this page. Use the Primary Source link above to view the original document.</p>';
    }

    return '';
  }

  /**
   * Formats an HTTP(S) URL as a safe external link, or escapes plain text.
   */
  protected function formatLinkOrText(string $value): string {
    $trimmed = trim($value);
    if (preg_match('#^https?://#i', $trimmed) && filter_var($trimmed, FILTER_VALIDATE_URL)) {
      $escaped = Html::escape($trimmed);
      return '<a href="' . $escaped . '" target="_blank" rel="noopener noreferrer">' . $escaped . '</a>';
    }
    return Html::escape($trimmed);
  }

  /**
   * Formats an ISO 639-1 code as a human-readable language label when known.
   */
  protected function formatLanguage(string $code): string {
    $norm = strtolower(trim($code));
    $base = explode('-', $norm)[0];
    if (isset(self::LANGUAGE_LABELS[$norm])) {
      return self::LANGUAGE_LABELS[$norm] . ' (' . $norm . ')';
    }
    if (isset(self::LANGUAGE_LABELS[$base])) {
      return self::LANGUAGE_LABELS[$base] . ' (' . $norm . ')';
    }
    return $code;
  }

  /**
   * Extracts collection labels from field_collection and dc.relation.
   *
   * @param list<mixed> $relations
   *
   * @return list<string>
   */
  protected function extractCollections(NodeInterface $node, array $relations): array {
    $values = [];
    if ($node->hasField('field_collection') && !$node->get('field_collection')->isEmpty()) {
      foreach ($node->get('field_collection')->referencedEntities() as $term) {
        $label = trim((string) $term->label());
        if ($label !== '' && !in_array($label, $values, TRUE)) {
          $values[] = $label;
        }
      }
    }
    foreach ($relations as $relation) {
      $label = trim((string) $relation);
      if ($label !== '' && !in_array($label, $values, TRUE)) {
        $values[] = $label;
      }
    }
    return $values;
  }

}
