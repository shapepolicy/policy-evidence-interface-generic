<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;

/**
 * Plain Drupal service orchestrating Steps 1 & 2 of the evidence ingest flow.
 *
 * Accepts a single URL, uploaded PDF, or normalized feed envelope (OAI-PMH,
 * DSpace REST, CSV), checks for duplicates, extracts metadata & front-matter
 * text while enforcing the configurable PDF retention policy
 * (extract_and_delete | store_hidden | store_and_attach), and saves an
 * unpublished Draft / Needs Review publication node. Supports enriching an
 * existing unpublished draft that lacked extracted text (e.g. after a WAF 403
 * block) when the user manually uploads the PDF. Contains no MCP or Tool API
 * dependencies.
 */
class EvidenceIngestService {

  /**
   * Ensures schema setup runs once per PHP request/CLI process during bulk runs.
   */
  protected bool $schemaEnsured = FALSE;

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly FileSystemInterface $fileSystem,
    protected readonly DublinCoreNormalizer $dublinCoreNormalizer,
    protected readonly DublinCoreMetadataWriter $dublinCoreWriter,
    protected readonly IngestSourceFetcher $sourceFetcher,
    protected readonly PublicationSchemaInstaller $schemaInstaller,
    protected readonly ?DocumentMetadataExtractor $metadataExtractor = NULL,
  ) {}

  /**
   * Returns the configured PDF retention policy.
   */
  public function getPdfRetentionPolicy(): string {
    $policy = (string) ($this->configFactory
      ->get('policy_evidence_interface.settings')
      ->get('ingest.pdf_retention') ?? 'extract_and_delete');

    return in_array($policy, ['extract_and_delete', 'store_hidden', 'store_and_attach'], TRUE)
      ? $policy
      : 'extract_and_delete';
  }

  /**
   * Finds an existing publication node matching source ID, URL, or checksum.
   */
  public function findDuplicate(?string $sourceId = NULL, ?string $sourceUrl = NULL, ?string $checksum = NULL): ?NodeInterface {
    $storage = $this->entityTypeManager->getStorage('node');

    if ($sourceId !== NULL && trim($sourceId) !== '') {
      $nids = $this->queryFieldMatch('field_ingest_source_id', trim($sourceId));
      if ($nids !== []) {
        $node = $storage->load(reset($nids));
        if ($node instanceof NodeInterface) {
          return $node;
        }
      }
    }

    if ($checksum !== NULL && trim($checksum) !== '') {
      $nids = $this->queryFieldMatch('field_ingest_checksum', trim($checksum));
      if ($nids !== []) {
        $node = $storage->load(reset($nids));
        if ($node instanceof NodeInterface) {
          return $node;
        }
      }
    }

    if ($sourceUrl !== NULL && trim($sourceUrl) !== '') {
      foreach (['field_dc_source', 'field_source_url', 'field_dc_identifier', 'field_identifiers'] as $field) {
        $nids = $this->queryFieldMatch($field, trim($sourceUrl));
        if ($nids !== []) {
          $node = $storage->load(reset($nids));
          if ($node instanceof NodeInterface) {
            return $node;
          }
        }
      }
    }

    return NULL;
  }

  /**
   * Ingests a source envelope into an unpublished Draft / Needs Review node.
   *
   * Supported keys in $envelope:
   * - source_id (string): stable upsert key (e.g. OAI identifier / UUID / URL)
   * - source_url (string): canonical webpage or Handle URL
   * - pdf_url (string): optional remote PDF URL to extract/download
   * - text_url (string): optional remote plain-text URL (e.g. DSpace TEXT bundle)
   * - local_pdf_path (string): optional uploaded/staged local PDF path
   * - file_entity (FileInterface): optional already-uploaded Drupal File entity
   * - pdf_retention (string): optional override (extract_and_delete|store_hidden|store_and_attach)
   * - metadata (array<string, mixed>): pre-populated Dublin Core terms (dc.*)
   * - collection (string): collection label (e.g. "ANU Global Tech Policy Atlas")
   * - provenance (string): audit provenance line
   * - moderation_state (string): 'draft' or 'needs_review' (never 'published'!)
   * - update_existing (bool): update duplicate instead of returning duplicate notice
   *
   * @return array<string, mixed>
   */
  public function ingest(array $envelope, AccountInterface $account): array {
    if (!$this->schemaEnsured) {
      $this->schemaInstaller->ensureSchema();
      $this->schemaEnsured = TRUE;
    }

    $retention = isset($envelope['pdf_retention']) && in_array($envelope['pdf_retention'], ['extract_and_delete', 'store_hidden', 'store_and_attach'], TRUE)
      ? (string) $envelope['pdf_retention']
      : $this->getPdfRetentionPolicy();

    $sourceUrl = trim((string) ($envelope['source_url'] ?? ''));
    $pdfUrl = trim((string) ($envelope['pdf_url'] ?? ''));
    $textUrl = trim((string) ($envelope['text_url'] ?? ''));
    $sourceId = trim((string) ($envelope['source_id'] ?? ($sourceUrl ?: $pdfUrl)));
    $localPdfPath = isset($envelope['local_pdf_path']) ? (string) $envelope['local_pdf_path'] : NULL;
    $uploadedFile = ($envelope['file_entity'] ?? NULL) instanceof FileInterface ? $envelope['file_entity'] : NULL;
    $updateExisting = (bool) ($envelope['update_existing'] ?? FALSE);
    $hasManualPdfUpload = ($uploadedFile instanceof FileInterface)
      || ($localPdfPath !== NULL && $localPdfPath !== '' && file_exists($localPdfPath));

    $warnings = [];
    $extractedText = '';
    $checksum = trim((string) ($envelope['checksum'] ?? ''));
    $fetchedMeta = [];
    $fileToAttach = NULL;
    $pdfStored = FALSE;

    // 1. Inspect local uploaded File entity or local PDF path if provided.
    if ($uploadedFile instanceof FileInterface) {
      $realPath = $this->fileSystem->realpath($uploadedFile->getFileUri());
      if ($realPath && file_exists($realPath)) {
        $inspect = $this->sourceFetcher->inspectLocalPdf($realPath);
        if ($inspect['ok']) {
          $extractedText = (string) ($inspect['extracted_text'] ?? '');
          $checksum = $checksum ?: (string) ($inspect['checksum'] ?? '');
          $fetchedMeta = $inspect['embedded_metadata'] ?? [];
          if (!empty($inspect['detected_rights']) && empty($fetchedMeta['dc.rights'])) {
            $fetchedMeta['dc.rights'] = $inspect['detected_rights'];
          }
          if (!$inspect['extractable']) {
            $warnings[] = 'Uploaded PDF appears scanned or non-extractable (OCR may be needed).';
          }
        }
        else {
          $warnings[] = $inspect['error'] ?? 'Could not parse uploaded PDF.';
        }
      }

      if ($retention === 'extract_and_delete') {
        // Strict mode: remove uploaded PDF after extracting metadata/text.
        $uploadedFile->delete();
        $pdfStored = FALSE;
        $warnings[] = 'PDF deleted after extraction per extract_and_delete retention policy.';
      }
      else {
        $fileToAttach = $uploadedFile;
        $pdfStored = TRUE;
      }
    }
    elseif ($localPdfPath !== NULL && $localPdfPath !== '' && file_exists($localPdfPath)) {
      $inspect = $this->sourceFetcher->inspectLocalPdf($localPdfPath);
      if ($inspect['ok']) {
        $extractedText = (string) ($inspect['extracted_text'] ?? '');
        $checksum = $checksum ?: (string) ($inspect['checksum'] ?? '');
        $fetchedMeta = $inspect['embedded_metadata'] ?? [];
        if (!empty($inspect['detected_rights'])) {
          $fetchedMeta['dc.rights'] = $inspect['detected_rights'];
        }
        if (in_array($retention, ['store_hidden', 'store_and_attach'], TRUE)) {
          $bytes = file_get_contents($localPdfPath);
          if ($bytes !== FALSE) {
            $fileToAttach = $this->sourceFetcher->persistPdfBytes($bytes, basename($localPdfPath));
            $pdfStored = $fileToAttach instanceof FileInterface;
          }
        }
      }
      else {
        $warnings[] = $inspect['error'] ?? 'Could not parse staged PDF.';
      }
    }
    // 2. Otherwise fetch remote PDF / TEXT / source URL when supplied.
    elseif (($envelope['fetch_remote'] ?? TRUE) && ($pdfUrl !== '' || $textUrl !== '' || $sourceUrl !== '')) {
      // If extract_and_delete is active and a lightweight TEXT bitstream exists
      // (e.g. DSpace xoai TEXT bundle), prefer it to avoid downloading huge PDFs!
      if ($retention === 'extract_and_delete' && $textUrl !== '') {
        $fetched = $this->sourceFetcher->fetchUrl($textUrl, 'extract_and_delete');
        if ($fetched['ok']) {
          $extractedText = (string) ($fetched['extracted_text'] ?? '');
          $checksum = $checksum ?: (string) ($fetched['checksum'] ?? '');
          if (!empty($fetched['detected_rights'])) {
            $fetchedMeta['dc.rights'] = $fetched['detected_rights'];
          }
        }
        elseif ($pdfUrl !== '') {
          $fetched = $this->sourceFetcher->fetchUrl($pdfUrl, $retention);
          if ($fetched['ok']) {
            $extractedText = (string) ($fetched['extracted_text'] ?? '');
            $checksum = $checksum ?: (string) ($fetched['checksum'] ?? '');
            $fetchedMeta = $fetched['embedded_metadata'] ?? [];
            if (!empty($fetched['detected_rights'])) {
              $fetchedMeta['dc.rights'] = $fetched['detected_rights'];
            }
          }
          else {
            $warnings[] = $fetched['error'] ?? 'Remote text/PDF fetch failed.';
          }
        }
      }
      else {
        $targetUrl = $pdfUrl !== '' ? $pdfUrl : $sourceUrl;
        $fetched = $this->sourceFetcher->fetchUrl($targetUrl, $retention);
        if ($fetched['ok']) {
          $extractedText = (string) ($fetched['extracted_text'] ?? '');
          $checksum = $checksum ?: (string) ($fetched['checksum'] ?? '');
          $fetchedMeta = $fetched['embedded_metadata'] ?? [];
          if (!empty($fetched['detected_rights']) && empty($fetchedMeta['dc.rights'])) {
            $fetchedMeta['dc.rights'] = $fetched['detected_rights'];
          }
          if (($fetched['file_entity'] ?? NULL) instanceof FileInterface) {
            $fileToAttach = $fetched['file_entity'];
            $pdfStored = TRUE;
          }
          if (isset($fetched['extractable']) && !$fetched['extractable']) {
            $warnings[] = 'Remote document has low extractable text ratio.';
          }
        }
        else {
          $warnings[] = $fetched['error'] ?? 'Remote fetch failed.';
        }
      }
    }

    // 3. Duplicate check (with automatic enrichment when uploading a PDF for an
    // existing unpublished draft that previously had no extracted text, e.g.
    // after a government WAF 403 block).
    $existing = $this->findDuplicate($sourceId ?: NULL, $sourceUrl ?: NULL, $checksum ?: NULL);
    $enrichingEmptyDraft = FALSE;
    if ($existing instanceof NodeInterface && !$updateExisting) {
      $existingHasText = $existing->hasField('field_ingest_extracted_text')
        && trim((string) $existing->get('field_ingest_extracted_text')->value) !== '';
      if (!$existing->isPublished() && !$existingHasText && $hasManualPdfUpload && ($extractedText !== '' || $fileToAttach instanceof FileInterface)) {
        $updateExisting = TRUE;
        $enrichingEmptyDraft = TRUE;
      }
      else {
        return [
          'ok' => TRUE,
          'action' => 'duplicate',
          'nid' => (int) $existing->id(),
          'title' => (string) $existing->label(),
          'pdf_retention_applied' => $retention,
          'pdf_stored' => FALSE,
          'warnings' => array_merge($warnings, ["Duplicate matched existing node {$existing->id()}."]),
        ];
      }
    }

    // 4. Merge explicit envelope metadata over extracted metadata, then auto-fill
    // any remaining blank Dublin Core fields from front-matter text (without
    // overwriting explicit human inputs or structured repository metadata).
    $providedMeta = is_array($envelope['metadata'] ?? NULL) ? $envelope['metadata'] : [];
    $mergedMeta = $fetchedMeta;
    foreach ($providedMeta as $k => $v) {
      if ($v !== NULL && $v !== '' && $v !== []) {
        $mergedMeta[$k] = $v;
      }
    }
    $explicitTitle = trim((string) ($envelope['title'] ?? ''));
    if ($explicitTitle !== '' && empty($mergedMeta['dc.title']) && empty($mergedMeta['title'])) {
      $mergedMeta['dc.title'] = $explicitTitle;
    }

    $autoFilledKeys = [];
    if ($extractedText !== '' && ($envelope['auto_fill'] ?? TRUE)) {
      $extractor = $this->metadataExtractor ?? new DocumentMetadataExtractor($this->entityTypeManager);
      $extracted = $extractor->extract($extractedText, $fetchedMeta, $sourceUrl ?: $pdfUrl);
      foreach ($extracted['suggested'] as $dcKey => $val) {
        if ($val === NULL || $val === '' || $val === []) {
          continue;
        }
        $alreadySet = !empty($mergedMeta[$dcKey])
          || ($dcKey === 'dc.title' && !empty($mergedMeta['title']));
        if (!$alreadySet) {
          $mergedMeta[$dcKey] = $val;
          $autoFilledKeys[] = $dcKey;
        }
      }
      if ($autoFilledKeys !== []) {
        $warnings[] = 'Auto-filled from document (please check & edit if needed): ' . implode(', ', $autoFilledKeys) . '.';
      }
    }
    if ($sourceUrl !== '' && empty($mergedMeta['dc.source'])) {
      $mergedMeta['dc.source'] = $sourceUrl;
    }
    elseif ($pdfUrl !== '' && empty($mergedMeta['dc.source'])) {
      $mergedMeta['dc.source'] = $pdfUrl;
    }

    $title = trim((string) ($mergedMeta['dc.title'] ?? $mergedMeta['title'] ?? ($envelope['title'] ?? '')));
    if ($existing instanceof NodeInterface && $title === '') {
      $existingLabel = trim((string) $existing->label());
      if ($existingLabel !== '' && !str_starts_with($existingLabel, 'Untitled ')) {
        $title = $existingLabel;
      }
    }
    if ($title === '') {
      $title = $sourceUrl !== '' ? 'Untitled Submission (' . parse_url($sourceUrl, PHP_URL_HOST) . ')' : 'Untitled Policy Evidence Draft';
      $warnings[] = 'No title detected; placeholder assigned for cataloguing.';
    }
    if (mb_strlen($title, 'UTF-8') > 255) {
      $fullTitle = $title;
      $title = $this->truncateString($title, 255);
      $warnings[] = 'Title exceeded Drupal\'s 255-character limit and was shortened; full title preserved in notes.';
      if (empty($mergedMeta['dc.description'])) {
        $mergedMeta['dc.description'] = 'Full title: ' . $fullTitle;
      }
    }
    $mergedMeta['dc.title'] = $title;

    if (empty($mergedMeta['dc.rights'])) {
      $existingRights = $existing instanceof NodeInterface
        ? trim((string) ($this->dublinCoreNormalizer->normalize($existing)['dc.rights'] ?? ''))
        : '';
      if ($existingRights === '') {
        $warnings[] = 'No explicit dc.rights licence detected; flagged for editorial rights check.';
      }
    }

    // Provenance audit line.
    $provenanceLine = $enrichingEmptyDraft
      ? sprintf(
        'Enriched draft via manual PDF upload on %s (pdf_retention=%s, user=%s).',
        date('Y-m-d'),
        $retention,
        $account->getAccountName() ?: 'uid:' . $account->id(),
      )
      : trim((string) ($envelope['provenance'] ?? sprintf(
        'Ingested on %s (source=%s, pdf_retention=%s, user=%s).',
        date('Y-m-d'),
        $sourceId ?: 'manual-upload',
        $retention,
        $account->getAccountName() ?: 'uid:' . $account->id(),
      )));
    $provList = $existing instanceof NodeInterface
      ? (array) ($this->dublinCoreNormalizer->normalize($existing)['dc.provenance'] ?? [])
      : [];
    if (isset($mergedMeta['dc.provenance'])) {
      $provList = array_merge($provList, (array) $mergedMeta['dc.provenance']);
    }
    $provList[] = $provenanceLine;
    $mergedMeta['dc.provenance'] = array_values(array_unique(array_filter(array_map('strval', $provList))));

    // 5. Create or load publication node (ALWAYS unpublished in Step 1/2!).
    $targetState = ($envelope['moderation_state'] ?? 'draft') === 'needs_review' ? 'needs_review' : 'draft';
    $action = $existing instanceof NodeInterface ? 'updated' : 'created';
    $node = $existing instanceof NodeInterface ? $existing : Node::create([
      'type' => PublicationSchemaInstaller::BUNDLE,
      'title' => $title,
      'uid' => (int) $account->id(),
      'status' => 0,
    ]);

    $node->setTitle($title);
    $node->setUnpublished();
    if ($node->hasField('moderation_state')) {
      $node->set('moderation_state', $targetState);
    }
    if ($node->hasField('field_ingest_source_id') && $sourceId !== '') {
      $node->set('field_ingest_source_id', $this->truncateString($sourceId, 255));
    }
    if ($node->hasField('field_ingest_checksum') && $checksum !== '') {
      $node->set('field_ingest_checksum', $checksum);
    }
    if ($node->hasField('field_ingest_extracted_text') && $extractedText !== '') {
      $node->set('field_ingest_extracted_text', $extractedText);
    }
    $noteLines = $warnings;
    $explicitNote = trim((string) ($envelope['notes'] ?? ''));
    if ($explicitNote !== '') {
      array_unshift($noteLines, $explicitNote);
    }
    if ($enrichingEmptyDraft) {
      array_unshift($noteLines, 'Manually uploaded PDF extracted and attached to draft.');
    }
    if ($node->hasField('field_ingest_notes') && ($noteLines !== [] || $enrichingEmptyDraft)) {
      $node->set('field_ingest_notes', implode("\n", $noteLines));
    }
    if ($fileToAttach instanceof FileInterface && $node->hasField('field_pdf_file')) {
      $node->set('field_pdf_file', ['target_id' => $fileToAttach->id()]);
    }
    if (!empty($envelope['collection']) && $node->hasField('field_collection')) {
      $termStorage = $this->entityTypeManager->getStorage('taxonomy_term');
      $colName = trim((string) $envelope['collection']);
      $found = $termStorage->loadByProperties(['vid' => 'collections', 'name' => $colName]);
      $term = $found !== [] ? reset($found) : $termStorage->create(['vid' => 'collections', 'name' => $colName]);
      if ($term->isNew()) {
        $term->save();
      }
      $node->set('field_collection', [['target_id' => $term->id()]]);
    }

    $node->setNewRevision(TRUE);
    $node->setRevisionLogMessage($provenanceLine);
    $node->setRevisionUserId((int) $account->id());
    $node->save();

    // Apply mapped Dublin Core fields via DublinCoreNormalizer field map.
    $metaToWrite = $mergedMeta;
    unset($metaToWrite['dc.title'], $metaToWrite['title']);
    if ($metaToWrite !== []) {
      $this->applyDublinCoreFields($node, $metaToWrite);
      $node->save();
    }

    $dc = $this->dublinCoreNormalizer->normalize($node);

    return [
      'ok' => TRUE,
      'action' => $action,
      'nid' => (int) $node->id(),
      'title' => (string) $node->label(),
      'moderation_state' => $targetState,
      'pdf_retention_applied' => $retention,
      'pdf_stored' => $pdfStored,
      'extracted_text_preview' => mb_substr($extractedText, 0, 4000, 'UTF-8'),
      'extracted_text_length' => mb_strlen($extractedText, 'UTF-8'),
      'dublin_core' => $dc,
      'auto_filled_fields' => $autoFilledKeys,
      'warnings' => $warnings,
    ];
  }

  /**
   * Parses and ingests a CSV string of records (bulk upload helper).
   *
   * Expected header columns (case-insensitive, flexible): title, source_url,
   * pdf_url, creator, publisher, date, subject, description, type, language,
   * coverage, rights, identifier, collection.
   *
   * @return array{total: int, created: int, updated: int, duplicates: int, errors: list<string>, nids: list<int>}
   */
  public function ingestCsv(string $csvContent, AccountInterface $account, ?string $defaultCollection = NULL, int $limit = 100): array {
    $lines = preg_split('/\r\n|\r|\n/', trim($csvContent)) ?: [];
    if (count($lines) < 2) {
      return ['total' => 0, 'created' => 0, 'updated' => 0, 'duplicates' => 0, 'errors' => ['CSV must include a header row and at least one data row.'], 'nids' => []];
    }

    $headers = array_map(static fn ($h) => strtolower(trim((string) $h)), str_getcsv(array_shift($lines)));
    $summary = ['total' => 0, 'created' => 0, 'updated' => 0, 'duplicates' => 0, 'errors' => [], 'nids' => []];

    foreach ($lines as $idx => $line) {
      if (trim($line) === '' || $summary['total'] >= $limit) {
        continue;
      }
      $row = str_getcsv($line);
      $assoc = [];
      foreach ($headers as $colIdx => $colName) {
        $assoc[$colName] = trim((string) ($row[$colIdx] ?? ''));
      }

      $meta = [];
      $map = [
        'title' => 'dc.title',
        'dc.title' => 'dc.title',
        'description' => 'dc.description',
        'dc.description' => 'dc.description',
        'publisher' => 'dc.publisher',
        'dc.publisher' => 'dc.publisher',
        'date' => 'dc.date',
        'dc.date' => 'dc.date',
        'language' => 'dc.language',
        'dc.language' => 'dc.language',
        'rights' => 'dc.rights',
        'dc.rights' => 'dc.rights',
        'licence' => 'dc.rights',
      ];
      foreach ($map as $csvCol => $dcKey) {
        if (!empty($assoc[$csvCol])) {
          $meta[$dcKey] = $assoc[$csvCol];
        }
      }
      foreach (['creator' => 'dc.creator', 'dc.creator' => 'dc.creator', 'subject' => 'dc.subject', 'dc.subject' => 'dc.subject', 'type' => 'dc.type', 'coverage' => 'dc.coverage', 'identifier' => 'dc.identifier'] as $csvCol => $dcKey) {
        if (!empty($assoc[$csvCol])) {
          $meta[$dcKey] = array_values(array_filter(array_map('trim', preg_split('/[;|]/', $assoc[$csvCol]) ?: [])));
        }
      }

      $sourceUrl = $assoc['source_url'] ?? $assoc['url'] ?? $assoc['dc.source'] ?? '';
      $pdfUrl = $assoc['pdf_url'] ?? '';
      $collection = $assoc['collection'] ?? $defaultCollection ?? '';

      $res = $this->ingest([
        'source_id' => $assoc['source_id'] ?? $assoc['identifier'] ?? $sourceUrl ?: ('csv-row-' . ($idx + 2) . '-' . substr(hash('sha256', $line), 0, 8)),
        'source_url' => $sourceUrl,
        'pdf_url' => $pdfUrl,
        'collection' => $collection,
        'metadata' => $meta,
        'moderation_state' => 'needs_review',
        'provenance' => sprintf('Imported via CSV bulk upload (row %d) on %s.', $idx + 2, date('Y-m-d')),
      ], $account);

      $summary['total']++;
      if (!$res['ok']) {
        $summary['errors'][] = 'Row ' . ($idx + 2) . ': ' . ($res['error'] ?? 'Unknown error');
      }
      else {
        $summary['nids'][] = (int) $res['nid'];
        if ($res['action'] === 'created') {
          $summary['created']++;
        }
        elseif ($res['action'] === 'updated') {
          $summary['updated']++;
        }
        elseif ($res['action'] === 'duplicate') {
          $summary['duplicates']++;
        }
      }
    }

    return $summary;
  }

  /**
   * Queries published or unpublished nodes matching a field value.
   *
   * @return array<int|string, int|string>
   */
  protected function queryFieldMatch(string $fieldName, string $value): array {
    $definitions = $this->entityTypeManager->getStorage('node')->getEntityType();
    $fieldDefs = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions($definitions->id());
    if (!isset($fieldDefs[$fieldName])) {
      return [];
    }
    return $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition($fieldName, $value)
      ->range(0, 1)
      ->execute();
  }

  /**
   * Writes mapped Dublin Core values directly onto a Draft node during ingest.
   *
   * @param array<string, mixed> $metadata
   */
  protected function applyDublinCoreFields(NodeInterface $node, array $metadata): void {
    foreach ($metadata as $rawKey => $value) {
      $key = strtolower(trim((string) $rawKey));
      $term = str_starts_with($key, 'dc.') ? substr($key, 3) : $key;
      $fieldName = $this->dublinCoreNormalizer->resolveFieldName($node, $term);
      if ($fieldName === NULL) {
        continue;
      }

      $definition = $node->getFieldDefinition($fieldName);
      if ($definition === NULL) {
        continue;
      }

      $values = is_array($value) ? array_values($value) : [$value];
      $strings = array_values(array_filter(
        array_map(static fn (mixed $v): string => trim((string) $v), $values),
        static fn (string $v): bool => $v !== '',
      ));
      if ($strings === []) {
        continue;
      }

      $fieldType = $definition->getType();
      if ($fieldType === 'entity_reference' && $definition->getSetting('target_type') === 'taxonomy_term') {
        $handlerSettings = $definition->getSetting('handler_settings') ?? [];
        $targetBundles = array_values($handlerSettings['target_bundles'] ?? []);
        $termStorage = $this->entityTypeManager->getStorage('taxonomy_term');
        $termIds = [];
        foreach ($strings as $label) {
          $label = $this->truncateString($label, 255);
          $props = ['name' => $label];
          if (count($targetBundles) === 1) {
            $props['vid'] = $targetBundles[0];
          }
          $found = $termStorage->loadByProperties($props);
          if ($found !== []) {
            $t = reset($found);
            $termIds[] = ['target_id' => $t->id()];
          }
          elseif ($targetBundles !== []) {
            $t = $termStorage->create(['vid' => $targetBundles[0], 'name' => $label]);
            $t->save();
            $termIds[] = ['target_id' => $t->id()];
          }
        }
        if ($termIds !== []) {
          $node->set($fieldName, $termIds);
        }
      }
      elseif (in_array($fieldType, ['text', 'text_long', 'text_with_summary'], TRUE)) {
        $node->set($fieldName, array_map(static fn (string $s): array => ['value' => $s], $strings));
      }
      elseif ($fieldType === 'link') {
        $node->set($fieldName, array_map(static fn (string $s): array => ['uri' => $s], $strings));
      }
      else {
        if ($fieldType === 'string') {
          $maxLen = (int) ($definition->getFieldStorageDefinition()->getSetting('max_length') ?: 255);
          $strings = array_map(fn (string $s): string => $this->truncateString($s, $maxLen), $strings);
        }
        $cardinality = $definition->getFieldStorageDefinition()->getCardinality();
        $node->set($fieldName, $cardinality === 1 ? $strings[0] : $strings);
      }
    }
  }

  /**
   * Truncates a UTF-8 string cleanly to fit a VARCHAR column limit.
   */
  protected function truncateString(string $value, int $maxLength = 255): string {
    if ($maxLength <= 3 || mb_strlen($value, 'UTF-8') <= $maxLength) {
      return $value;
    }
    $cut = mb_substr($value, 0, $maxLength - 1, 'UTF-8');
    $lastSpace = mb_strrpos($cut, ' ', 0, 'UTF-8');
    if ($lastSpace !== FALSE && $lastSpace > (int) ($maxLength * 0.65)) {
      $cut = mb_substr($cut, 0, $lastSpace, 'UTF-8');
    }
    return rtrim($cut, " \t\n\r\0\x0B,;:-") . '…';
  }

}
