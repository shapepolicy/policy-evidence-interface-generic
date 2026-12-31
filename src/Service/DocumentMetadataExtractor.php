<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Plain Drupal service extracting suggested Dublin Core fields from document text.
 *
 * Uses deterministic front-matter heuristics and embedded PDF/HTML metadata to
 * pre-fill blank draft fields so assistants do not have to re-type every field
 * by hand. Never guesses an open reuse licence when no explicit licence text
 * appears, and reports which fields were auto-filled so editors can verify and
 * correct them. Contains no MCP or Tool API dependencies.
 */
class DocumentMetadataExtractor {

  /**
   * High-frequency stopword profiles for lightweight Latin-script language detection.
   *
   * @var array<string, list<string>>
   */
  private const LATIN_STOPWORDS = [
    'en' => ['the', 'and', 'for', 'that', 'with', 'this', 'from', 'which', 'shall', 'policy', 'government'],
    'de' => ['der', 'die', 'das', 'und', 'für', 'von', 'mit', 'nicht', 'gesetz', 'bundesministerium'],
    'fr' => ['les', 'des', 'pour', 'dans', 'avec', 'une', 'sur', 'par', 'politique', 'ministère'],
    'es' => ['los', 'las', 'para', 'por', 'con', 'del', 'una', 'que', 'política', 'ley'],
    'pt' => ['para', 'com', 'dos', 'das', 'uma', 'que', 'pela', 'política', 'decreto', 'lei'],
    'id' => ['yang', 'dan', 'untuk', 'dengan', 'dalam', 'dari', 'undang', 'peraturan', 'pemerintah'],
  ];

  public function __construct(
    protected readonly ?EntityTypeManagerInterface $entityTypeManager = NULL,
  ) {}

  /**
   * Extracts suggested Dublin Core fields from extracted text & embedded metadata.
   *
   * @param array<string, mixed> $embeddedMetadata
   * @param list<string>|null $knownSubjects
   *
   * @return array{suggested: array<string, mixed>, sources: array<string, string>}
   */
  public function extract(
    string $extractedText,
    array $embeddedMetadata = [],
    ?string $sourceUrl = NULL,
    ?array $knownSubjects = NULL,
  ): array {
    $suggested = [];
    $sources = [];

    $cleanText = trim($extractedText);
    $front = mb_substr($cleanText, 0, 4500, 'UTF-8');

    // 1. Title: prefer meaningful embedded title; else infer from Page 1 heading.
    $embeddedTitle = trim((string) ($embeddedMetadata['dc.title'] ?? ''));
    if ($this->isMeaningfulTitle($embeddedTitle)) {
      $suggested['dc.title'] = $embeddedTitle;
      $sources['dc.title'] = 'embedded document metadata';
    }
    else {
      $inferredTitle = $this->inferTitleFromText($front);
      if ($inferredTitle !== NULL) {
        $suggested['dc.title'] = $inferredTitle;
        $sources['dc.title'] = 'front-page heading';
      }
    }

    // 2. Creators: carry forward embedded creators when present.
    if (!empty($embeddedMetadata['dc.creator'])) {
      $creators = array_values(array_filter(array_map('trim', (array) $embeddedMetadata['dc.creator'])));
      $creators = array_values(array_filter($creators, static fn (string $c): bool => !preg_match('/^(user|admin|owner|author|hp|dell|lenovo)$/i', $c)));
      if ($creators !== []) {
        $suggested['dc.creator'] = $creators;
        $sources['dc.creator'] = 'embedded document metadata';
      }
    }

    // 3. Publisher: prefer embedded publisher; else detect institutional line.
    $embeddedPublisher = trim((string) ($embeddedMetadata['dc.publisher'] ?? ''));
    if ($embeddedPublisher !== '') {
      $suggested['dc.publisher'] = $embeddedPublisher;
      $sources['dc.publisher'] = 'embedded document metadata';
    }
    else {
      $inferredPub = $this->inferPublisherFromText($front);
      if ($inferredPub !== NULL) {
        $suggested['dc.publisher'] = $inferredPub;
        $sources['dc.publisher'] = 'front-matter organisation header';
      }
    }

    // 4. Publication Date (year): embedded or explicit publication date line.
    $embeddedDate = trim((string) ($embeddedMetadata['dc.date'] ?? ''));
    if ($embeddedDate !== '' && preg_match('/\b(19|20)\d{2}\b/', $embeddedDate)) {
      $suggested['dc.date'] = $embeddedDate;
      $sources['dc.date'] = 'embedded document metadata';
    }
    else {
      $inferredDate = $this->inferYearFromText($front, $sourceUrl);
      if ($inferredDate !== NULL) {
        $suggested['dc.date'] = $inferredDate;
        $sources['dc.date'] = 'document date cue';
      }
    }

    // 5. Language: embedded or detected from script / stopwords.
    $embeddedLang = strtolower(trim((string) ($embeddedMetadata['dc.language'] ?? '')));
    if ($embeddedLang !== '') {
      $suggested['dc.language'] = $embeddedLang;
      $sources['dc.language'] = 'embedded document metadata';
    }
    elseif ($cleanText !== '') {
      $detectedLang = $this->detectLanguage($front);
      if ($detectedLang !== NULL) {
        $suggested['dc.language'] = $detectedLang;
        $sources['dc.language'] = 'text language detection';
      }
    }

    // 6. Summary / Description: embedded or Executive Summary / lead paragraph.
    $embeddedDesc = trim((string) ($embeddedMetadata['dc.description'] ?? ''));
    if (mb_strlen($embeddedDesc, 'UTF-8') >= 30) {
      $suggested['dc.description'] = $embeddedDesc;
      $sources['dc.description'] = 'embedded document metadata';
    }
    elseif ($cleanText !== '') {
      $inferredSummary = $this->inferSummaryFromText($cleanText);
      if ($inferredSummary !== NULL) {
        $suggested['dc.description'] = $inferredSummary;
        $sources['dc.description'] = 'front-matter summary paragraph';
      }
    }

    // 7. Subjects: match only against existing controlled vocabulary terms.
    if ($cleanText !== '') {
      $vocab = $knownSubjects ?? $this->listKnownSubjects();
      $matchedSubjects = $this->matchKnownSubjects($front, $vocab);
      if ($matchedSubjects !== []) {
        $suggested['dc.subject'] = $matchedSubjects;
        $sources['dc.subject'] = 'matched existing subjects vocabulary';
      }
    }

    // 8. Licence / Rights: STRICT explicit detection only — never guess open reuse!
    $embeddedRights = trim((string) ($embeddedMetadata['dc.rights'] ?? ''));
    if ($embeddedRights !== '') {
      $suggested['dc.rights'] = $embeddedRights;
      $sources['dc.rights'] = 'embedded document metadata';
    }
    elseif ($cleanText !== '') {
      $explicitRights = $this->detectExplicitRights($cleanText);
      if ($explicitRights !== NULL) {
        $suggested['dc.rights'] = $explicitRights;
        $sources['dc.rights'] = 'explicit licence statement in document';
      }
    }

    return [
      'suggested' => $suggested,
      'sources' => $sources,
    ];
  }

  /**
   * Loads existing controlled subject term labels from Drupal taxonomy.
   *
   * @return list<string>
   */
  public function listKnownSubjects(): array {
    if ($this->entityTypeManager === NULL) {
      return [];
    }
    try {
      $terms = $this->entityTypeManager->getStorage('taxonomy_term')->loadByProperties(['vid' => 'subjects']);
      $labels = [];
      foreach ($terms as $term) {
        $name = trim((string) $term->label());
        if ($name !== '') {
          $labels[] = $name;
        }
      }
      return array_values(array_unique($labels));
    }
    catch (\Throwable) {
      return [];
    }
  }

  /**
   * Checks whether an embedded PDF/HTML title looks like a real document title.
   */
  protected function isMeaningfulTitle(string $title): bool {
    if (mb_strlen($title, 'UTF-8') < 6) {
      return FALSE;
    }
    if (preg_match('/^(microsoft word|untitled|document\s*\d*|powerpoint|slide\s*1|index\.html)/i', $title)) {
      return FALSE;
    }
    if (preg_match('/\.(pdf|docx?|pptx?)$/i', $title)) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Infers a clean front-page title from Page 1 extracted lines.
   */
  protected function inferTitleFromText(string $text): ?string {
    if ($text === '') {
      return NULL;
    }
    $lines = preg_split('/\R+/', $text) ?: [];
    $checked = 0;
    foreach ($lines as $rawLine) {
      $line = trim((string) preg_replace('/\s+/u', ' ', $rawLine));
      if ($line === '' || preg_match('/^\[Page \d+ of \d+\]$/i', $line)) {
        continue;
      }
      $checked++;
      if ($checked > 15) {
        break;
      }
      $len = mb_strlen($line, 'UTF-8');
      if ($len < 10 || $len > 180) {
        continue;
      }
      // Skip boilerplate, pure dates/numbers, URLs, ISBN/ISSN, copyright lines, or single-word headers.
      if (preg_match('#^(https?://|www\.|isbn|issn|doi:|©|copyright\b|table of contents|contents$|references$|bibliography$|appendix|\d+$)#i', $line)) {
        continue;
      }
      if (substr_count($line, ' ') < 1 && mb_strlen($line, 'UTF-8') < 25) {
        continue;
      }
      // Require meaningful letter density.
      $letters = preg_match_all('/\p{L}/u', $line);
      if (($letters / max($len, 1)) < 0.5) {
        continue;
      }
      return $line;
    }
    return NULL;
  }

  /**
   * Infers a government/institutional publisher from front-matter text.
   */
  protected function inferPublisherFromText(string $text): ?string {
    if ($text === '') {
      return NULL;
    }
    $sample = mb_substr($text, 0, 2200, 'UTF-8');

    // Explicit "Published by X" cue.
    if (preg_match('/Published by\s+([A-Z][\p{L}0-9\s,&\-\'()]{3,90}?)(?:\.|,?\s+(?:in\s+)?(?:19|20)\d{2}|\R)/u', $sample, $m)) {
      return trim($m[1], " \t\n\r.,;:-");
    }

    // Well-known institutional / departmental header lines.
    $lines = preg_split('/\R+/', $sample) ?: [];
    $orgRegex = '/\b(?:Department of|Ministry of|Parliament of|Australian Parliament House|Office of the|Commission\b|Authority\b|Reserve Bank|Central Bank|Federal Trade Commission|European Commission|European Parliament|Attorney-General\'s Department|Treasury|OECD|UNESCO|World Bank|Institute of|University of)\b/i';
    foreach (array_slice($lines, 0, 25) as $rawLine) {
      $line = trim((string) preg_replace('/\s+/u', ' ', $rawLine));
      $len = mb_strlen($line, 'UTF-8');
      if ($len < 4 || $len > 110) {
        continue;
      }
      if (preg_match($orgRegex, $line) && !str_ends_with($line, '.')) {
        return trim($line, " \t\n\r,;:-");
      }
    }

    return NULL;
  }

  /**
   * Extracts a realistic publication year (1975–2030) from front-matter cues.
   */
  protected function inferYearFromText(string $text, ?string $sourceUrl = NULL): ?string {
    $currentMax = (int) date('Y') + 1;
    $isValidYear = static fn (int $y): bool => $y >= 1975 && $y <= $currentMax;

    // 1. Explicit "Published/Issued/© ... YYYY" or "Month YYYY".
    $months = '(?:January|February|March|April|May|June|July|August|September|October|November|December)';
    if (preg_match('/(?:Published|Issued|Updated|Released|©|Copyright|' . $months . ')[^\n]{0,30}\b((?:19|20)\d{2})\b/i', $text, $m)) {
      $y = (int) $m[1];
      if ($isValidYear($y)) {
        return (string) $y;
      }
    }

    // 2. First plausible year in the first 1,000 characters.
    $head = mb_substr($text, 0, 1000, 'UTF-8');
    if (preg_match('/\b((?:19|20)\d{2})\b/', $head, $m)) {
      $y = (int) $m[1];
      if ($isValidYear($y)) {
        return (string) $y;
      }
    }

    // 3. Fallback to year embedded in filename/URL (e.g. 2023_Australian_Constitution.pdf).
    if ($sourceUrl !== NULL && preg_match('/(?:^|[\/_\-])((?:19|20)\d{2})(?:[\/_\-.]|$)/', $sourceUrl, $m)) {
      $y = (int) $m[1];
      if ($isValidYear($y)) {
        return (string) $y;
      }
    }

    return NULL;
  }

  /**
   * Detects ISO 639-1 language code from script unicode ranges or stopword frequency.
   */
  protected function detectLanguage(string $text): ?string {
    $sample = mb_substr($text, 0, 2500, 'UTF-8');
    $totalLetters = preg_match_all('/\p{L}/u', $sample);
    if ($totalLetters < 15) {
      return NULL;
    }

    // Non-Latin script detection first.
    $kana = preg_match_all('/[\x{3040}-\x{30FF}]/u', $sample);
    if ($kana >= 8) {
      return 'ja';
    }
    $hangul = preg_match_all('/[\x{AC00}-\x{D7AF}]/u', $sample);
    if ($hangul >= 8) {
      return 'ko';
    }
    $han = preg_match_all('/\p{Han}/u', $sample);
    if ($han >= 12) {
      return 'zh';
    }
    $arabic = preg_match_all('/\p{Arabic}/u', $sample);
    if ($arabic >= 12) {
      return 'ar';
    }
    $hebrew = preg_match_all('/\p{Hebrew}/u', $sample);
    if ($hebrew >= 12) {
      return 'he';
    }
    $cyrillic = preg_match_all('/\p{Cyrillic}/u', $sample);
    if ($cyrillic >= 12) {
      return 'ru';
    }

    // Latin-script stopword scoring.
    $words = preg_split('/[^\p{L}]+/u', mb_strtolower($sample, 'UTF-8')) ?: [];
    $counts = array_count_values(array_filter($words, static fn (string $w): bool => mb_strlen($w, 'UTF-8') >= 3));
    $bestLang = NULL;
    $bestScore = 0;
    foreach (self::LATIN_STOPWORDS as $lang => $stopwords) {
      $score = 0;
      foreach ($stopwords as $sw) {
        $score += $counts[$sw] ?? 0;
      }
      if ($score > $bestScore) {
        $bestScore = $score;
        $bestLang = $lang;
      }
    }

    return $bestScore >= 3 ? $bestLang : NULL;
  }

  /**
   * Extracts a clean Executive Summary / Abstract or lead prose paragraph.
   */
  protected function inferSummaryFromText(string $text): ?string {
    // 1. Prefer text immediately following an Executive Summary / Abstract / Overview heading.
    if (preg_match('/(?:^|\R)\s*(?:Executive\s+Summary|Abstract|Summary|Overview)\s*(?:\R|:)\s*(.{80,900}?)(?:\R{2,}|$)/is', $text, $m)) {
      $candidate = $this->cleanParagraph($m[1]);
      if ($this->looksLikeProse($candidate)) {
        return $this->trimToSentences($candidate, 420);
      }
    }

    // 2. Fall back to the first substantial narrative paragraph.
    $paragraphs = preg_split('/\R{2,}/', $text) ?: [];
    foreach (array_slice($paragraphs, 0, 20) as $rawPara) {
      // Remove [Page X of Y] markers inside paragraph chunks.
      $stripped = preg_replace('/\[Page \d+ of \d+\]\s*/i', '', $rawPara) ?? $rawPara;
      $candidate = $this->cleanParagraph($stripped);
      if ($this->looksLikeProse($candidate)) {
        return $this->trimToSentences($candidate, 420);
      }
    }

    return NULL;
  }

  /**
   * Matches front-matter text against existing controlled vocabulary subject labels.
   *
   * @param list<string> $vocab
   *
   * @return list<string>
   */
  protected function matchKnownSubjects(string $text, array $vocab): array {
    if ($text === '' || $vocab === []) {
      return [];
    }
    $lowerText = mb_strtolower($text, 'UTF-8');
    $matches = [];
    $skipTerms = ['other', 'general', 'unknown', 'draft document', 'government document'];
    foreach ($vocab as $term) {
      $label = trim($term);
      if (mb_strlen($label, 'UTF-8') < 4 || in_array(mb_strtolower($label, 'UTF-8'), $skipTerms, TRUE)) {
        continue;
      }
      // Match whole term or comma-separated sub-phrases (e.g. "Privacy" in "Privacy, Data Protection").
      $phrases = array_filter(array_map('trim', explode(',', $label)), static fn (string $p): bool => mb_strlen($p, 'UTF-8') >= 5);
      $phrases[] = $label;
      foreach ($phrases as $phrase) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote(mb_strtolower($phrase, 'UTF-8'), '/') . '(?![\p{L}\p{N}])/u', $lowerText)) {
          $matches[] = $label;
          break;
        }
      }
      if (count($matches) >= 5) {
        break;
      }
    }
    return array_values(array_unique($matches));
  }

  /**
   * Detects explicit Creative Commons or Crown Copyright statements without guessing.
   */
  protected function detectExplicitRights(string $text): ?string {
    if (preg_match('/\bCC[\s-]?BY(?:-(?:NC|ND|SA))*(?:[\s-]+[0-9]+(?:\.[0-9]+)*)?/i', $text, $m)) {
      return rtrim(strtoupper(preg_replace('/\s+/', '-', trim($m[0])) ?? trim($m[0])), '.');
    }
    if (preg_match('/Creative Commons Attribution[^.\n]{0,80}/i', $text, $m)) {
      return trim($m[0]);
    }
    return NULL;
  }

  /**
   * Collapses internal line breaks and spaces inside a candidate paragraph.
   */
  protected function cleanParagraph(string $raw): string {
    return trim((string) preg_replace('/\s+/u', ' ', $raw));
  }

  /**
   * Checks whether a candidate string looks like narrative prose rather than TOC/header noise.
   */
  protected function looksLikeProse(string $text): bool {
    $len = mb_strlen($text, 'UTF-8');
    if ($len < 80) {
      return FALSE;
    }
    // Reject table-of-contents dotted leaders, copyright boilerplate, or ALL-CAPS disclaimers.
    if (str_contains($text, '....') || preg_match('/^(?:table of contents|all rights reserved|isbn\b|all translations on this site)/i', $text)) {
      return FALSE;
    }
    $upperCount = preg_match_all('/[A-Z]/', $text);
    $lowerCount = preg_match_all('/[a-z]/', $text);
    if ($upperCount > 30 && $lowerCount === 0) {
      return FALSE;
    }
    $letters = preg_match_all('/\p{L}/u', $text);
    if (($letters / max($len, 1)) < 0.55) {
      return FALSE;
    }
    // Should contain at least one sentence terminator (Latin or CJK).
    return (bool) preg_match('/[.!?。！？]/u', $text);
  }

  /**
   * Trims a summary paragraph cleanly at a sentence or word boundary.
   */
  protected function trimToSentences(string $text, int $maxLength = 420): string {
    if (mb_strlen($text, 'UTF-8') <= $maxLength) {
      return $text;
    }
    $cut = mb_substr($text, 0, $maxLength, 'UTF-8');
    $lastDot = max(
      (int) mb_strrpos($cut, '. ', 0, 'UTF-8'),
      (int) mb_strrpos($cut, '。', 0, 'UTF-8'),
    );
    if ($lastDot > (int) ($maxLength * 0.55)) {
      return trim(mb_substr($cut, 0, $lastDot + 1, 'UTF-8'));
    }
    $lastSpace = mb_strrpos($cut, ' ', 0, 'UTF-8');
    if ($lastSpace !== FALSE && $lastSpace > (int) ($maxLength * 0.6)) {
      $cut = mb_substr($cut, 0, $lastSpace, 'UTF-8');
    }
    return rtrim($cut, " \t\n\r,;:-") . '…';
  }

}
