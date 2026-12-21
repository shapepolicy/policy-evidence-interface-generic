<?php

declare(strict_types=1);

namespace Drupal\Tests\policy_evidence_interface\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\tool\ExecutableResult;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Base class for Policy Evidence Interface kernel tests on mcp_server.
 */
abstract class PolicyEvidenceKernelTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'file',
    'text',
    'filter',
    'options',
    'taxonomy',
    'serialization',
    'consumers',
    'simple_oauth',
    'tool',
    'mcp_server',
    'mcp_server_tool_bridge',
    'mcp_server_oauth',
    'policy_evidence_interface',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);
    $this->installSchema('policy_evidence_interface', ['policy_evidence_interface_activity_log']);
    $this->installConfig(['system', 'node', 'filter', 'field', 'mcp_server', 'policy_evidence_interface']);

    // Ensure anonymous and authenticated roles exist with basic view access.
    if (!Role::load('anonymous')) {
      Role::create(['id' => 'anonymous', 'label' => 'Anonymous'])->save();
    }
    if (!Role::load('authenticated')) {
      Role::create(['id' => 'authenticated', 'label' => 'Authenticated'])->save();
    }
    $this->grantPermissions(Role::load('authenticated'), ['access content']);

    // Default acting user with standard content read permission.
    $viewer = $this->createUserWithPermissions(['access content']);
    $this->container->get('current_user')->setAccount($viewer);
  }

  /**
   * Creates a user with a dedicated role carrying the given permissions.
   *
   * @param list<string> $permissions
   */
  protected function createUserWithPermissions(array $permissions, ?string $roleId = NULL): User {
    $rid = $roleId ?? 'test_role_' . strtolower($this->randomMachineName(6));
    $role = Role::load($rid);
    if (!$role) {
      $role = Role::create(['id' => $rid, 'label' => $rid]);
    }
    foreach ($permissions as $perm) {
      $role->grantPermission($perm);
    }
    $role->save();

    $user = User::create([
      'name' => 'user_' . strtolower($this->randomMachineName(6)),
      'status' => 1,
      'roles' => [$rid],
    ]);
    $user->save();
    return $user;
  }

  /**
   * Grants permissions to a Role entity.
   *
   * @param list<string> $permissions
   */
  protected function grantPermissions(?Role $role, array $permissions): void {
    if (!$role) {
      return;
    }
    foreach ($permissions as $perm) {
      $role->grantPermission($perm);
    }
    $role->save();
  }

  /**
   * Creates a publication content type with Dublin Core + PDF + tag fields.
   */
  protected function createPublicationSchema(string $bundle = 'publication'): void {
    if (!NodeType::load($bundle)) {
      NodeType::create([
        'type' => $bundle,
        'name' => ucfirst($bundle),
      ])->save();
    }

    foreach (['tags' => 'Tags', 'subjects' => 'Subjects'] as $vid => $label) {
      if (!Vocabulary::load($vid)) {
        Vocabulary::create(['vid' => $vid, 'name' => $label])->save();
      }
    }

    $this->ensureField($bundle, 'field_dc_description', 'string_long', 'Description', 1);
    $this->ensureField($bundle, 'field_dc_creator', 'string', 'Creators', -1);
    $this->ensureField($bundle, 'field_dc_publisher', 'string', 'Publisher', 1);
    $this->ensureField($bundle, 'field_dc_date', 'string', 'Date', 1);
    $this->ensureField($bundle, 'field_dc_rights', 'string', 'Rights', 1);
    $this->ensureField($bundle, 'field_dc_identifier', 'string', 'Identifiers', -1);
    $this->ensureField($bundle, 'field_dc_provenance', 'string', 'Provenance', -1);
    $this->ensureField($bundle, 'field_internal_notes', 'string_long', 'Internal notes', 1);
    $this->ensureTaxonomyField($bundle, 'field_tags', 'tags', 'Tags');
    $this->ensureTaxonomyField($bundle, 'field_subjects', 'subjects', 'Subjects');
    $this->ensureFileField($bundle, 'field_pdf_file', 'PDF file');
  }

  /**
   * Adds a simple scalar or text field to a node bundle.
   */
  protected function ensureField(string $bundle, string $fieldName, string $type, string $label, int $cardinality = 1): void {
    if (!FieldStorageConfig::loadByName('node', $fieldName)) {
      FieldStorageConfig::create([
        'field_name' => $fieldName,
        'entity_type' => 'node',
        'type' => $type,
        'cardinality' => $cardinality,
      ])->save();
    }
    if (!FieldConfig::loadByName('node', $bundle, $fieldName)) {
      FieldConfig::create([
        'field_name' => $fieldName,
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => $label,
      ])->save();
    }
  }

  /**
   * Adds a taxonomy term reference field to a node bundle.
   */
  protected function ensureTaxonomyField(string $bundle, string $fieldName, string $vid, string $label): void {
    if (!FieldStorageConfig::loadByName('node', $fieldName)) {
      FieldStorageConfig::create([
        'field_name' => $fieldName,
        'entity_type' => 'node',
        'type' => 'entity_reference',
        'cardinality' => -1,
        'settings' => ['target_type' => 'taxonomy_term'],
      ])->save();
    }
    if (!FieldConfig::loadByName('node', $bundle, $fieldName)) {
      FieldConfig::create([
        'field_name' => $fieldName,
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => $label,
        'settings' => [
          'handler' => 'default:taxonomy_term',
          'handler_settings' => [
            'target_bundles' => [$vid => $vid],
          ],
        ],
      ])->save();
    }
  }

  /**
   * Adds a file field to a node bundle.
   */
  protected function ensureFileField(string $bundle, string $fieldName, string $label): void {
    if (!FieldStorageConfig::loadByName('node', $fieldName)) {
      FieldStorageConfig::create([
        'field_name' => $fieldName,
        'entity_type' => 'node',
        'type' => 'file',
        'cardinality' => 1,
      ])->save();
    }
    if (!FieldConfig::loadByName('node', $bundle, $fieldName)) {
      FieldConfig::create([
        'field_name' => $fieldName,
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => $label,
        'settings' => ['file_extensions' => 'pdf txt'],
      ])->save();
    }
  }

  /**
   * Creates a taxonomy term in the specified vocabulary.
   */
  protected function createTerm(string $vid, string $name): Term {
    $term = Term::create(['vid' => $vid, 'name' => $name]);
    $term->save();
    return $term;
  }

  /**
   * Copies a fixture PDF from tests/fixtures/ into public:// and saves a File.
   */
  protected function createPdfFileFromFixture(string $fixtureName): File {
    $source = dirname(__DIR__, 2) . '/fixtures/' . $fixtureName;
    $this->assertFileExists($source);

    $dir = 'public://pdfs';
    $this->container->get('file_system')->prepareDirectory($dir, 1);
    $dest = $dir . '/' . uniqid('test_', TRUE) . '_' . $fixtureName;
    copy($source, $this->container->get('file_system')->realpath($dir) . '/' . basename($dest));

    $file = File::create([
      'uri' => $dest,
      'filename' => $fixtureName,
      'filemime' => 'application/pdf',
      'status' => 1,
    ]);
    $file->save();
    return $file;
  }

  /**
   * Creates and saves a node with the given values.
   */
  protected function createPublicationNode(array $values): NodeInterface {
    $node = Node::create($values + [
      'type' => 'publication',
      'title' => 'Sample Policy Publication',
      'status' => 1,
    ]);
    $node->save();
    return $node;
  }

  /**
   * Executes a Drupal Tool API tool via ToolManager and returns ExecutableResult.
   */
  protected function runTool(string $toolId, array $inputs): ExecutableResult {
    /** @var \Drupal\tool\Tool\ToolManager $manager */
    $manager = $this->container->get('plugin.manager.tool');
    /** @var \Drupal\tool\Tool\ToolInterface $tool */
    $tool = $manager->createInstance($toolId);
    foreach ($inputs as $name => $value) {
      $tool->setInputValue($name, $value);
    }
    $tool->execute();
    return $tool->getResult();
  }

}
