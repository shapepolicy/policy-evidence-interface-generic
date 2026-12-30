<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\Entity\EntityViewMode;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\workflows\Entity\Workflow;

/**
 * Idempotently installs the generic Dublin Core publication content model.
 *
 * Creates the `publication` content type (with author/submitted byline hidden),
 * controlled vocabularies, explicit Dublin Core + ingest tracking fields,
 * public & search_index entity view displays, and the
 * `policy_evidence_editorial` Content Moderation workflow without clobbering
 * existing fields or content. Contains no MCP or Tool API dependencies.
 */
class PublicationSchemaInstaller {

  public const BUNDLE = 'publication';

  public const WORKFLOW_ID = 'policy_evidence_editorial';

  /**
   * Internal ingest fields that must never appear in public or search views.
   *
   * @var list<string>
   */
  public const INTERNAL_FIELDS = [
    'field_ingest_source_id',
    'field_ingest_checksum',
    'field_ingest_notes',
    'field_ingest_extracted_text',
  ];

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ModuleHandlerInterface $moduleHandler,
    protected readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Ensures the publication bundle, fields, displays, vocabularies, and workflow exist.
   *
   * @return array{created: list<string>, existing: list<string>}
   */
  public function ensureSchema(): array {
    $created = [];
    $existing = [];

    // 1. Node bundle `publication` with revisions enabled and "By admin" hidden.
    $type = NodeType::load(self::BUNDLE);
    if (!$type) {
      $type = NodeType::create([
        'type' => self::BUNDLE,
        'name' => 'Publication',
        'description' => 'Policy evidence publication catalogued with standard Dublin Core (DCMI) metadata.',
        'new_revision' => TRUE,
        'display_submitted' => FALSE,
      ]);
      $type->save();
      $created[] = 'node_type:publication';
    }
    else {
      $dirty = FALSE;
      if (!$type->shouldCreateNewRevision()) {
        $type->setNewRevision(TRUE);
        $dirty = TRUE;
      }
      if ($type->displaySubmitted()) {
        $type->setDisplaySubmitted(FALSE);
        $dirty = TRUE;
      }
      if ($dirty) {
        $type->save();
      }
      $existing[] = 'node_type:publication';
    }

    // 2. Controlled vocabularies.
    $vocabularies = [
      'subjects' => 'Subjects',
      'jurisdictions' => 'Jurisdictions',
      'resource_types' => 'Resource Types',
      'collections' => 'Collections',
    ];
    foreach ($vocabularies as $vid => $label) {
      if (!Vocabulary::load($vid)) {
        Vocabulary::create(['vid' => $vid, 'name' => $label])->save();
        $created[] = "vocabulary:{$vid}";
      }
      else {
        $existing[] = "vocabulary:{$vid}";
      }
    }

    // 3. Explicit Dublin Core & ingest tracking fields.
    $scalarFields = [
      'field_dc_creator' => ['string', 'Creators (dc.creator)', -1],
      'field_dc_description' => ['string_long', 'Description / Summary (dc.description)', 1],
      'field_dc_publisher' => ['string', 'Publisher (dc.publisher)', 1],
      'field_dc_contributor' => ['string', 'Contributors (dc.contributor)', -1],
      'field_dc_date' => ['string', 'Publication Date (dc.date)', 1],
      'field_dc_format' => ['string', 'Format (dc.format)', -1],
      'field_dc_identifier' => ['string', 'Identifiers / DOI / Handle (dc.identifier)', -1],
      'field_dc_source' => ['string', 'Canonical Source URL (dc.source)', 1],
      'field_dc_language' => ['string', 'Language (dc.language)', 1],
      'field_dc_relation' => ['string', 'Related Resources (dc.relation)', -1],
      'field_dc_rights' => ['string', 'Rights / Licence (dc.rights)', 1],
      'field_dc_provenance' => ['string_long', 'Provenance (dc.provenance)', -1],
      // Ingest & editorial workflow tracking fields (hidden from MCP & public).
      'field_ingest_source_id' => ['string', 'Ingest Source Identifier', 1],
      'field_ingest_checksum' => ['string', 'Source File Checksum (SHA-256/MD5)', 1],
      'field_ingest_notes' => ['string_long', 'Ingest & Review Notes', 1],
      'field_ingest_extracted_text' => ['string_long', 'Extracted Source Text (Internal Only)', 1],
    ];

    foreach ($scalarFields as $name => [$typeName, $label, $cardinality]) {
      $added = $this->ensureField(self::BUNDLE, $name, $typeName, $label, $cardinality);
      if ($added) {
        $created[] = "field:{$name}";
      }
      else {
        $existing[] = "field:{$name}";
      }
    }

    $termFields = [
      'field_dc_subject' => ['subjects', 'Subjects (dc.subject)', -1],
      'field_dc_type' => ['resource_types', 'Resource Type (dc.type)', -1],
      'field_dc_coverage' => ['jurisdictions', 'Coverage / Jurisdiction (dc.coverage)', -1],
      'field_collection' => ['collections', 'Evidence Collection', -1],
    ];
    foreach ($termFields as $name => [$vid, $label, $cardinality]) {
      $added = $this->ensureTaxonomyField(self::BUNDLE, $name, $vid, $label, $cardinality);
      if ($added) {
        $created[] = "field:{$name}";
      }
      else {
        $existing[] = "field:{$name}";
      }
    }

    if ($this->ensureFileField(self::BUNDLE, 'field_pdf_file', 'PDF Attachment (Optional)')) {
      $created[] = 'field:field_pdf_file';
    }
    else {
      $existing[] = 'field:field_pdf_file';
    }

    // 4. Content Moderation workflow (if content_moderation is enabled).
    if ($this->moduleHandler->moduleExists('content_moderation') && $this->moduleHandler->moduleExists('workflows')) {
      if ($this->ensureEditorialWorkflow()) {
        $created[] = 'workflow:' . self::WORKFLOW_ID;
      }
      else {
        $existing[] = 'workflow:' . self::WORKFLOW_ID;
      }
    }

    // 5. Ensure internal ingest fields are always hidden from MCP responses.
    $settings = $this->configFactory->getEditable('policy_evidence_interface.settings');
    $hidden = $settings->get('content_policy.hidden_fields') ?? [];
    if (!is_array($hidden)) {
      $hidden = [];
    }
    $mergedHidden = array_values(array_unique(array_merge($hidden, self::INTERNAL_FIELDS)));
    if ($mergedHidden !== $hidden) {
      $settings->set('content_policy.hidden_fields', $mergedHidden)->save();
    }

    // 6. Configure public record, teaser, and search_index entity view displays.
    $this->ensureDisplayConfiguration($created, $existing);

    if ($created !== []) {
      $this->entityTypeManager->getAccessControlHandler('node')->resetCache();
    }

    return ['created' => $created, 'existing' => $existing];
  }

  /**
   * Configures default, teaser, and search_index view displays for publications.
   *
   * @param list<string> $created
   * @param list<string> $existing
   */
  public function ensureDisplayConfiguration(array &$created = [], array &$existing = []): void {
    $allRawFieldsToHide = array_merge(self::INTERNAL_FIELDS, [
      'field_dc_creator',
      'field_dc_description',
      'field_dc_publisher',
      'field_dc_contributor',
      'field_dc_date',
      'field_dc_format',
      'field_dc_identifier',
      'field_dc_source',
      'field_dc_language',
      'field_dc_relation',
      'field_dc_rights',
      'field_dc_provenance',
      'field_dc_subject',
      'field_dc_type',
      'field_dc_coverage',
      'field_collection',
      'field_pdf_file',
      // Legacy APO-style fields that may coexist on upgraded sites.
      'body',
      'field_authors',
      'field_publisher',
      'field_publication_date',
      'field_subjects',
      'field_jurisdiction',
      'field_resource_type',
      'field_language',
      'field_licence',
      'field_source_url',
      'field_identifiers',
    ]);

    // 1. Default (full) public record display: render persona-ordered presenter
    // component and hide raw duplicate/internal/unverified-PDF fields.
    $defaultDisplay = EntityViewDisplay::load('node.' . self::BUNDLE . '.default');
    $defaultIsNew = !$defaultDisplay;
    if (!$defaultDisplay) {
      $defaultDisplay = EntityViewDisplay::create([
        'targetEntityType' => 'node',
        'bundle' => self::BUNDLE,
        'mode' => 'default',
        'status' => TRUE,
      ]);
    }
    $defaultDisplay->setComponent('pei_publication_record', [
      'weight' => 0,
      'region' => 'content',
    ]);
    $defaultDisplay->removeComponent('pei_publication_teaser');
    foreach ($allRawFieldsToHide as $fieldName) {
      $defaultDisplay->removeComponent($fieldName);
    }
    $defaultDisplay->setStatus(TRUE)->save();
    if ($defaultIsNew) {
      $created[] = 'view_display:node.publication.default';
    }
    else {
      $existing[] = 'view_display:node.publication.default';
    }

    // 2. Teaser display: render compact presenter summary without raw fields.
    if (EntityViewMode::load('node.teaser')) {
      $teaserDisplay = EntityViewDisplay::load('node.' . self::BUNDLE . '.teaser');
      $teaserIsNew = !$teaserDisplay;
      if (!$teaserDisplay) {
        $teaserDisplay = EntityViewDisplay::create([
          'targetEntityType' => 'node',
          'bundle' => self::BUNDLE,
          'mode' => 'teaser',
          'status' => TRUE,
        ]);
      }
      $teaserDisplay->setComponent('pei_publication_teaser', [
        'weight' => 0,
        'region' => 'content',
      ]);
      $teaserDisplay->removeComponent('pei_publication_record');
      foreach ($allRawFieldsToHide as $fieldName) {
        $teaserDisplay->removeComponent($fieldName);
      }
      $teaserDisplay->setStatus(TRUE)->save();
      if ($teaserIsNew) {
        $created[] = 'view_display:node.publication.teaser';
      }
      else {
        $existing[] = 'view_display:node.publication.teaser';
      }
    }

    // 3. Search index display: expose descriptions, subjects, publishers,
    // creators, jurisdictions, types, dates, and identifiers to Drupal search
    // while strictly hiding internal ingest fields and PDF attachments.
    if (EntityViewMode::load('node.search_index')) {
      $searchDisplay = EntityViewDisplay::load('node.' . self::BUNDLE . '.search_index');
      $searchIsNew = !$searchDisplay;
      if (!$searchDisplay) {
        $searchDisplay = EntityViewDisplay::create([
          'targetEntityType' => 'node',
          'bundle' => self::BUNDLE,
          'mode' => 'search_index',
          'status' => TRUE,
        ]);
      }

      $searchableTextFields = [
        'field_dc_description' => 0,
        'field_dc_publisher' => 1,
        'field_dc_creator' => 2,
        'field_dc_contributor' => 3,
        'field_dc_date' => 4,
        'field_dc_identifier' => 5,
        'field_dc_relation' => 6,
        'body' => 10,
        'field_publisher' => 11,
        'field_authors' => 12,
        'field_publication_date' => 13,
        'field_identifiers' => 14,
      ];
      foreach ($searchableTextFields as $fieldName => $weight) {
        $fieldConfig = FieldConfig::loadByName('node', self::BUNDLE, $fieldName);
        if (!$fieldConfig) {
          continue;
        }
        $formatter = in_array($fieldConfig->getType(), ['text', 'text_long', 'text_with_summary'], TRUE)
          ? 'text_default'
          : 'basic_string';
        if ($fieldConfig->getType() === 'string') {
          $formatter = 'string';
        }
        $searchDisplay->setComponent($fieldName, [
          'type' => $formatter,
          'label' => 'hidden',
          'weight' => $weight,
          'region' => 'content',
          'settings' => [],
        ]);
      }

      $searchableTermFields = [
        'field_dc_subject' => 20,
        'field_dc_coverage' => 21,
        'field_dc_type' => 22,
        'field_collection' => 23,
        'field_subjects' => 24,
        'field_jurisdiction' => 25,
        'field_resource_type' => 26,
      ];
      foreach ($searchableTermFields as $fieldName => $weight) {
        if (!FieldConfig::loadByName('node', self::BUNDLE, $fieldName)) {
          continue;
        }
        $searchDisplay->setComponent($fieldName, [
          'type' => 'entity_reference_label',
          'label' => 'hidden',
          'weight' => $weight,
          'region' => 'content',
          'settings' => ['link' => FALSE],
        ]);
      }

      // Strictly hide internal notes, extracted text, PDFs, and UI chrome.
      foreach (array_merge(self::INTERNAL_FIELDS, [
        'field_pdf_file',
        'field_dc_provenance',
        'field_dc_source',
        'field_dc_rights',
        'field_dc_language',
        'field_dc_format',
        'field_licence',
        'field_language',
        'field_source_url',
        'pei_publication_record',
        'pei_publication_teaser',
        'links',
        'content_moderation_control',
      ]) as $hiddenField) {
        $searchDisplay->removeComponent($hiddenField);
      }

      $searchDisplay->setStatus(TRUE)->save();
      if ($searchIsNew) {
        $created[] = 'view_display:node.publication.search_index';
      }
      else {
        $existing[] = 'view_display:node.publication.search_index';
      }
    }
  }

  /**
   * Ensures the `policy_evidence_editorial` content moderation workflow exists.
   */
  protected function ensureEditorialWorkflow(): bool {
    $workflow = Workflow::load(self::WORKFLOW_ID);
    if ($workflow) {
      /** @var \Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface $typePlugin */
      $typePlugin = $workflow->getTypePlugin();
      $bundles = $typePlugin->getBundlesForEntityType('node');
      if (!in_array(self::BUNDLE, $bundles, TRUE)) {
        $typePlugin->addEntityTypeAndBundle('node', self::BUNDLE);
        $workflow->save();
      }
      return FALSE;
    }

    $workflow = Workflow::create([
      'id' => self::WORKFLOW_ID,
      'label' => 'Policy Evidence Editorial Workflow',
      'type' => 'content_moderation',
      'type_settings' => [
        'states' => [
          'draft' => [
            'label' => 'Draft',
            'published' => FALSE,
            'default_revision' => FALSE,
            'weight' => -2,
          ],
          'needs_review' => [
            'label' => 'Needs Review',
            'published' => FALSE,
            'default_revision' => FALSE,
            'weight' => -1,
          ],
          'published' => [
            'label' => 'Published',
            'published' => TRUE,
            'default_revision' => TRUE,
            'weight' => 0,
          ],
          'archived' => [
            'label' => 'Archived',
            'published' => FALSE,
            'default_revision' => TRUE,
            'weight' => 1,
          ],
        ],
        'transitions' => [
          'create_new_draft' => [
            'label' => 'Save Draft',
            'from' => ['draft', 'needs_review', 'published', 'archived'],
            'to' => 'draft',
            'weight' => 0,
          ],
          'submit_for_review' => [
            'label' => 'Submit for Review',
            'from' => ['draft', 'needs_review'],
            'to' => 'needs_review',
            'weight' => 1,
          ],
          'publish' => [
            'label' => 'Approve & Publish',
            'from' => ['draft', 'needs_review', 'published', 'archived'],
            'to' => 'published',
            'weight' => 2,
          ],
          'archive' => [
            'label' => 'Archive / Reject',
            'from' => ['draft', 'needs_review', 'published'],
            'to' => 'archived',
            'weight' => 3,
          ],
        ],
        'entity_types' => [
          'node' => [self::BUNDLE],
        ],
        'default_moderation_state' => 'draft',
      ],
    ]);
    $workflow->save();
    return TRUE;
  }

  /**
   * Ensures a scalar/text field storage and bundle instance exist.
   */
  protected function ensureField(string $bundle, string $name, string $type, string $label, int $cardinality = 1): bool {
    $created = FALSE;
    if (!FieldStorageConfig::loadByName('node', $name)) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => $type,
        'cardinality' => $cardinality,
      ])->save();
      $created = TRUE;
    }
    if (!FieldConfig::loadByName('node', $bundle, $name)) {
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => $label,
      ])->save();
      $created = TRUE;
    }
    return $created;
  }

  /**
   * Ensures a taxonomy entity_reference field exists.
   */
  protected function ensureTaxonomyField(string $bundle, string $name, string $vid, string $label, int $cardinality = -1): bool {
    $created = FALSE;
    if (!FieldStorageConfig::loadByName('node', $name)) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => 'entity_reference',
        'cardinality' => $cardinality,
        'settings' => ['target_type' => 'taxonomy_term'],
      ])->save();
      $created = TRUE;
    }
    if (!FieldConfig::loadByName('node', $bundle, $name)) {
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => $label,
        'settings' => [
          'handler' => 'default:taxonomy_term',
          'handler_settings' => [
            'target_bundles' => [$vid => $vid],
            'auto_create' => FALSE,
          ],
        ],
      ])->save();
      $created = TRUE;
    }
    return $created;
  }

  /**
   * Ensures a PDF file field exists.
   */
  protected function ensureFileField(string $bundle, string $name, string $label): bool {
    $created = FALSE;
    if (!FieldStorageConfig::loadByName('node', $name)) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => 'file',
        'cardinality' => 1,
      ])->save();
      $created = TRUE;
    }
    if (!FieldConfig::loadByName('node', $bundle, $name)) {
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => $label,
        'settings' => ['file_extensions' => 'pdf'],
      ])->save();
      $created = TRUE;
    }
    return $created;
  }

}
