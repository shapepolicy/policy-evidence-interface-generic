<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

/**
 * Plain Drupal service exporting filtered policy evidence records.
 *
 * Produces spreadsheet-safe UTF-8 CSV (with BOM for Excel), Zotero-ready
 * BibTeX (.bib), and Zotero/EndNote/NVivo-ready RIS (.ris) exports from
 * already access-filtered EvidenceSearchService results. Contains no MCP or
 * Tool API dependencies.
 */
class EvidenceExportService {

  /**
   * Supported export format metadata.
   *
   * @var array<string, array{ext: string, mime: string}>
   */
  public const FORMATS = [
    'csv' => [
      'ext' => 'csv',
      'mime' => 'text/csv; charset=UTF-8',
    ],
    'bibtex' => [
      'ext' => 'bib',
      'mime' => 'application/x-bibtex; charset=UTF-8',
    ],
    'ris' => [
      'ext' => 'ris',
      'mime' => 'application/x-research-info-systems; charset=UTF-8',
    ],
  ];

  /**
   * Normalizes a requested format name to csv, bibtex, or ris.
   */
  public function normalizeFormat(string $format): string {
    $norm = strtolower(trim($format));
    return match ($norm) {
      'bib', 'bibtex' => 'bibtex',
      'ris' => 'ris',
      default => 'csv',
    };
  }

  /**
   * Exports records in the requested format and returns payload + headers metadata.
   *
   * @param list<array<string, mixed>> $records
   *
   * @return array{format: string, filename: string, content_type: string, content: string}
   */
  public function export(array $records, string $format = 'csv'): array {
    $fmt = $this->normalizeFormat($format);
    $meta = self::FORMATS[$fmt];
    $content = match ($fmt) {
      'bibtex' => $this->exportBibtex($records),
      'ris' => $this->exportRis($records),
      default => $this->exportCsv($records),
    };

    return [
      'format' => $fmt,
      'filename' => sprintf('policy-evidence-export-%s.%s', date('Y-m-d'), $meta['ext']),
      'content_type' => $meta['mime'],
      'content' => $content,
    ];
  }

  /**
   * Builds a UTF-8 CSV (with BOM for Excel) containing bibliographic & rights metadata.
   *
   * @param list<array<string, mixed>> $records
   */
  public function exportCsv(array $records): string {
    $fh = fopen('php://temp', 'r+');
    if ($fh === FALSE) {
      return '';
    }

    // UTF-8 BOM ensures Microsoft Excel opens non-English titles cleanly.
    fwrite($fh, "\xEF\xBB\xBF");

    fputcsv($fh, [
      'NID',
      'Title',
      'Creators',
      'Publisher',
      'Publication Date',
      'Language',
      'Subjects',
      'Jurisdiction',
      'Resource Type',
      'Licence / Rights',
      'Primary Source URL',
      'Persistent Identifier',
      'Record URL',
      'Suggested Citation',
    ]);

    foreach ($records as $rec) {
      $dc = is_array($rec['dublin_core'] ?? NULL) ? $rec['dublin_core'] : [];
      $nid = (int) ($rec['nid'] ?? 0);
      $title = trim((string) ($rec['title'] ?? ''));
      $creators = implode('; ', $this->stringList($dc['dc.creator'] ?? []));
      $publisher = trim((string) ($dc['dc.publisher'] ?? ''));
      $date = trim((string) ($dc['dc.date'] ?? ''));
      $language = trim((string) ($dc['dc.language'] ?? ''));
      $subjects = implode('; ', $this->stringList($dc['dc.subject'] ?? []));
      $jurisdiction = implode('; ', $this->stringList($dc['dc.coverage'] ?? []));
      $types = implode('; ', $this->stringList($dc['dc.type'] ?? []));
      $rights = trim((string) ($dc['dc.rights'] ?? '')) ?: 'Metadata only — licence unverified';
      $source = trim((string) ($dc['dc.source'] ?? ''));
      $recordUrl = trim((string) ($rec['url'] ?? ''));
      $identifier = $this->pickPersistentIdentifier($this->stringList($dc['dc.identifier'] ?? []), $recordUrl);
      $citation = trim((string) ($rec['citation'] ?? ''));

      fputcsv($fh, [
        $nid,
        $this->sanitizeCsvCell($title),
        $this->sanitizeCsvCell($creators),
        $this->sanitizeCsvCell($publisher),
        $this->sanitizeCsvCell($date),
        $this->sanitizeCsvCell($language),
        $this->sanitizeCsvCell($subjects),
        $this->sanitizeCsvCell($jurisdiction),
        $this->sanitizeCsvCell($types),
        $this->sanitizeCsvCell($rights),
        $this->sanitizeCsvCell($source),
        $this->sanitizeCsvCell($identifier),
        $this->sanitizeCsvCell($recordUrl),
        $this->sanitizeCsvCell($citation),
      ]);
    }

    rewind($fh);
    $csv = (string) stream_get_contents($fh);
    fclose($fh);
    return $csv;
  }

  /**
   * Builds a Zotero-compatible UTF-8 BibTeX (.bib) file.
   *
   * @param list<array<string, mixed>> $records
   */
  public function exportBibtex(array $records): string {
    $entries = [];
    foreach ($records as $rec) {
      $dc = is_array($rec['dublin_core'] ?? NULL) ? $rec['dublin_core'] : [];
      $nid = (int) ($rec['nid'] ?? 0);
      $title = trim((string) ($rec['title'] ?? 'Untitled'));
      $creators = $this->stringList($dc['dc.creator'] ?? []);
      $publisher = trim((string) ($dc['dc.publisher'] ?? ''));
      $date = trim((string) ($dc['dc.date'] ?? ''));
      $year = $this->extractYear($date);
      $language = trim((string) ($dc['dc.language'] ?? ''));
      $subjects = $this->stringList($dc['dc.subject'] ?? []);
      $description = trim((string) ($dc['dc.description'] ?? ''));
      $rights = trim((string) ($dc['dc.rights'] ?? '')) ?: 'Metadata only — licence unverified';
      $source = trim((string) ($dc['dc.source'] ?? ''));
      $recordUrl = trim((string) ($rec['url'] ?? ''));
      $primaryUrl = $source !== '' ? $source : $recordUrl;
      $doi = $this->extractDoi($this->stringList($dc['dc.identifier'] ?? []));

      $citeKey = $this->buildCiteKey($creators[0] ?? $publisher ?: $title, $year, $nid);

      $fields = [];
      $fields[] = '  title = {{' . $this->escapeBibtex($title) . '}}';
      if ($creators !== []) {
        $authorValue = implode(' and ', array_map(
          fn (string $c): string => '{' . $this->escapeBibtex($c) . '}',
          $creators,
        ));
        $fields[] = '  author = {' . $authorValue . '}';
      }
      elseif ($publisher !== '') {
        $fields[] = '  author = {{' . $this->escapeBibtex($publisher) . '}}';
      }
      if ($publisher !== '') {
        $fields[] = '  institution = {' . $this->escapeBibtex($publisher) . '}';
      }
      if ($year !== '') {
        $fields[] = '  year = {' . $year . '}';
      }
      if ($language !== '') {
        $fields[] = '  language = {' . $this->escapeBibtex($language) . '}';
      }
      if ($subjects !== []) {
        $fields[] = '  keywords = {' . $this->escapeBibtex(implode(', ', $subjects)) . '}';
      }
      if ($description !== '') {
        $fields[] = '  abstract = {' . $this->escapeBibtex($this->collapseWhitespace($description)) . '}';
      }
      if ($doi !== '') {
        $fields[] = '  doi = {' . $this->escapeBibtex($doi) . '}';
      }
      if ($primaryUrl !== '') {
        $fields[] = '  url = {' . $this->escapeBibtex($primaryUrl) . '}';
      }
      $noteParts = ['Licence / Rights: ' . $rights];
      if ($recordUrl !== '' && $recordUrl !== $primaryUrl) {
        $noteParts[] = 'Catalogue record: ' . $recordUrl;
      }
      $fields[] = '  note = {' . $this->escapeBibtex(implode(' | ', $noteParts)) . '}';

      $entries[] = "@techreport{{$citeKey},\n" . implode(",\n", $fields) . "\n}";
    }

    return implode("\n\n", $entries) . ($entries !== [] ? "\n" : '');
  }

  /**
   * Builds a Zotero/EndNote/NVivo-compatible RIS (.ris) file.
   *
   * @param list<array<string, mixed>> $records
   */
  public function exportRis(array $records): string {
    $blocks = [];
    foreach ($records as $rec) {
      $dc = is_array($rec['dublin_core'] ?? NULL) ? $rec['dublin_core'] : [];
      $nid = (int) ($rec['nid'] ?? 0);
      $title = $this->collapseWhitespace((string) ($rec['title'] ?? 'Untitled'));
      $creators = $this->stringList($dc['dc.creator'] ?? []);
      $publisher = $this->collapseWhitespace((string) ($dc['dc.publisher'] ?? ''));
      $date = trim((string) ($dc['dc.date'] ?? ''));
      $year = $this->extractYear($date);
      $language = trim((string) ($dc['dc.language'] ?? ''));
      $subjects = $this->stringList($dc['dc.subject'] ?? []);
      $description = $this->collapseWhitespace((string) ($dc['dc.description'] ?? ''));
      $rights = trim((string) ($dc['dc.rights'] ?? '')) ?: 'Metadata only — licence unverified';
      $source = trim((string) ($dc['dc.source'] ?? ''));
      $recordUrl = trim((string) ($rec['url'] ?? ''));
      $identifiers = $this->stringList($dc['dc.identifier'] ?? []);
      $doi = $this->extractDoi($identifiers);

      $lines = [];
      $lines[] = 'TY  - RPRT';
      $lines[] = 'ID  - pei-' . $nid;
      $lines[] = 'TI  - ' . $title;
      foreach ($creators as $creator) {
        $lines[] = 'AU  - ' . $this->collapseWhitespace($creator);
      }
      if ($publisher !== '') {
        $lines[] = 'PB  - ' . $publisher;
      }
      if ($year !== '') {
        $lines[] = 'PY  - ' . $year;
      }
      if ($date !== '' && $date !== $year) {
        $lines[] = 'DA  - ' . $this->collapseWhitespace($date);
      }
      if ($language !== '') {
        $lines[] = 'LA  - ' . $language;
      }
      foreach ($subjects as $subject) {
        $lines[] = 'KW  - ' . $this->collapseWhitespace($subject);
      }
      if ($description !== '') {
        $lines[] = 'AB  - ' . $description;
      }
      if ($doi !== '') {
        $lines[] = 'DO  - ' . $doi;
      }
      if ($source !== '') {
        $lines[] = 'UR  - ' . $source;
      }
      elseif ($recordUrl !== '') {
        $lines[] = 'UR  - ' . $recordUrl;
      }
      $lines[] = 'N1  - Licence / Rights: ' . $rights;
      if ($recordUrl !== '' && $recordUrl !== $source) {
        $lines[] = 'N1  - Catalogue record: ' . $recordUrl;
      }
      $lines[] = 'ER  - ';

      $blocks[] = implode("\r\n", $lines);
    }

    return implode("\r\n\r\n", $blocks) . ($blocks !== [] ? "\r\n" : '');
  }

  /**
   * Neutralizes Excel spreadsheet formula injection (=, +, -, @ prefixes).
   */
  protected function sanitizeCsvCell(string $value): string {
    $trimmed = ltrim($value, " \t");
    if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], TRUE)) {
      return "'" . $value;
    }
    return $value;
  }

  /**
   * Escapes BibTeX special characters while preserving UTF-8 text.
   */
  protected function escapeBibtex(string $value): string {
    $map = [
      '\\' => '\\textbackslash{}',
      '{' => '\\{',
      '}' => '\\}',
      '&' => '\\&',
      '%' => '\\%',
      '#' => '\\#',
      '_' => '\\_',
      '$' => '\\$',
    ];
    return strtr($value, $map);
  }

  /**
   * Builds an ASCII-safe, deterministic BibTeX citation key.
   */
  protected function buildCiteKey(string $seed, string $year, int $nid): string {
    $ascii = preg_replace('/[^a-zA-Z0-9]+/', '', strtolower($seed)) ?: 'record';
    $prefix = substr($ascii, 0, 22);
    return $prefix . ($year !== '' ? $year : 'nd') . '_n' . $nid;
  }

  /**
   * Extracts a 4-digit publication year when present.
   */
  protected function extractYear(string $date): string {
    return preg_match('/(19|20)\d{2}/', $date, $m) ? $m[0] : '';
  }

  /**
   * Extracts a DOI string if one is present among dc.identifier values.
   *
   * @param list<string> $identifiers
   */
  protected function extractDoi(array $identifiers): string {
    foreach ($identifiers as $id) {
      if (preg_match('#^(?:https?://(?:dx\.)?doi\.org/|doi:\s*)(10\.\S+)$#i', $id, $m)) {
        return $m[1];
      }
      if (preg_match('#^(10\.\d{4,9}/\S+)$#', $id, $m)) {
        return $m[1];
      }
    }
    return '';
  }

  /**
   * Picks the first persistent identifier (DOI, Handle, or catalog code) excluding canonical URL.
   *
   * @param list<string> $identifiers
   */
  protected function pickPersistentIdentifier(array $identifiers, string $canonicalUrl): string {
    $filtered = array_values(array_filter(
      $identifiers,
      static fn (string $id): bool => $id !== '' && $id !== $canonicalUrl,
    ));
    foreach ($filtered as $id) {
      if (stripos($id, 'doi') !== FALSE || stripos($id, 'hdl') !== FALSE || str_starts_with($id, '10.')) {
        return $id;
      }
    }
    return $filtered[0] ?? '';
  }

  /**
   * Collapses line breaks and repeated spaces into single spaces.
   */
  protected function collapseWhitespace(string $value): string {
    return trim((string) preg_replace('/\s+/u', ' ', $value));
  }

  /**
   * Normalizes a scalar or array value into a clean list of non-empty strings.
   *
   * @return list<string>
   */
  protected function stringList(mixed $raw): array {
    $arr = is_array($raw) ? $raw : [$raw];
    return array_values(array_filter(
      array_map(static fn (mixed $v): string => trim((string) $v), $arr),
      static fn (string $v): bool => $v !== '',
    ));
  }

}
