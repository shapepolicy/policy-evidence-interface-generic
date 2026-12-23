<?php

declare(strict_types=1);

namespace Drupal\policy_evidence_interface\Drush\Commands;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\UserSession;
use Drupal\policy_evidence_interface\Service\DspaceRestHarvesterService;
use Drupal\policy_evidence_interface\Service\EvidenceIngestService;
use Drupal\policy_evidence_interface\Service\OaiPmhHarvesterService;
use Drupal\policy_evidence_interface\Service\PublicationSchemaInstaller;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands for PEI publication schema setup and bulk repository harvests.
 */
final class EvidenceIngestCommands extends DrushCommands {

  public function __construct(
    protected readonly PublicationSchemaInstaller $schemaInstaller,
    protected readonly OaiPmhHarvesterService $oaiHarvester,
    protected readonly DspaceRestHarvesterService $dspaceHarvester,
    protected readonly EvidenceIngestService $ingestService,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('policy_evidence_interface.schema_installer'),
      $container->get('policy_evidence_interface.oai_harvester'),
      $container->get('policy_evidence_interface.dspace_harvester'),
      $container->get('policy_evidence_interface.ingest'),
      $container->get('config.factory'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * Idempotently ensures the publication content type, Dublin Core fields, and editorial workflow exist.
   */
  #[CLI\Command(name: 'pei:setup-schema', aliases: ['pei-schema'])]
  #[CLI\Usage(name: 'drush pei:setup-schema', description: 'Create/verify the publication bundle, Dublin Core fields, vocabularies, and Content Moderation workflow.')]
  public function setupSchema(): void {
    $report = $this->schemaInstaller->ensureSchema();
    $this->logger()?->success(sprintf(
      'Publication schema ready. Created: %d item(s); Existing: %d item(s).',
      count($report['created'] ?? []),
      count($report['existing'] ?? []),
    ));
    if (!empty($report['created'])) {
      $this->output()->writeln('Created: ' . implode(', ', $report['created']));
    }
  }

  /**
   * Harvest records from an OAI-PMH endpoint into unpublished Draft/Needs Review.
   */
  #[CLI\Command(name: 'pei:harvest-oai', aliases: ['pei-oai'])]
  #[CLI\Option(name: 'url', description: 'OAI-PMH base URL (defaults to module settings).')]
  #[CLI\Option(name: 'set', description: 'OAI-PMH set spec (defaults to ANU Tech Policy Atlas col_1885_275548).')]
  #[CLI\Option(name: 'prefix', description: 'Metadata prefix: xoai (default) or oai_dc.')]
  #[CLI\Option(name: 'limit', description: 'Maximum number of records to harvest (1-500).')]
  #[CLI\Option(name: 'from', description: 'Optional incremental datestamp (YYYY-MM-DD).')]
  #[CLI\Option(name: 'collection', description: 'Collection label for dc.relation.')]
  #[CLI\Option(name: 'no-text', description: 'Skip downloading remote TEXT/PDF bitstreams.')]
  #[CLI\Usage(name: 'drush pei:harvest-oai --limit=10', description: 'Harvest 10 records from the configured ANU OAI-PMH set into unpublished drafts.')]
  public function harvestOai(array $options = [
    'url' => '',
    'set' => '',
    'prefix' => 'xoai',
    'limit' => 10,
    'from' => '',
    'collection' => '',
    'no-text' => FALSE,
  ]): void {
    $cfg = $this->configFactory->get('policy_evidence_interface.settings');
    $baseUrl = trim((string) ($options['url'] ?: $cfg->get('ingest.oai_base_url') ?: 'https://openresearch-repository.anu.edu.au/server/oai/request'));
    $setSpec = trim((string) ($options['set'] ?: $cfg->get('ingest.oai_set_spec') ?: 'col_1885_275548'));
    $collection = trim((string) ($options['collection'] ?: $cfg->get('ingest.default_collection') ?: 'ANU Global Tech Policy Atlas'));
    $from = trim((string) ($options['from'] ?? '')) ?: NULL;

    $account = $this->resolveAdminAccount();
    $retention = $this->ingestService->getPdfRetentionPolicy();
    $this->output()->writeln(sprintf('Harvesting up to %d OAI-PMH records (%s, set=%s, pdf_retention=%s)...', (int) $options['limit'], $options['prefix'], $setSpec, $retention));

    $summary = $this->oaiHarvester->harvest(
      $baseUrl,
      $setSpec,
      $account,
      (string) $options['prefix'],
      (int) $options['limit'],
      $collection,
      $from,
      empty($options['no-text']),
    );

    $this->logger()?->success(sprintf(
      'OAI-PMH harvest complete: harvested=%d created=%d updated=%d duplicates=%d nids=[%s]',
      $summary['harvested'],
      $summary['created'],
      $summary['updated'],
      $summary['duplicates'],
      implode(',', $summary['nids']),
    ));
    foreach ($summary['errors'] as $err) {
      $this->logger()?->warning($err);
    }
  }

  /**
   * Harvest records from a DSpace 7 REST collection into unpublished Draft/Needs Review.
   */
  #[CLI\Command(name: 'pei:harvest-dspace', aliases: ['pei-dspace'])]
  #[CLI\Option(name: 'api-url', description: 'DSpace 7 REST API base URL.')]
  #[CLI\Option(name: 'collection-uuid', description: 'DSpace 7 collection UUID.')]
  #[CLI\Option(name: 'limit', description: 'Maximum records to harvest (1-500).')]
  #[CLI\Option(name: 'page', description: 'Starting page index (0-based).')]
  #[CLI\Option(name: 'collection', description: 'Collection label for dc.relation.')]
  #[CLI\Option(name: 'no-bitstreams', description: 'Skip fetching bitstream metadata/PDF/TEXT.')]
  #[CLI\Usage(name: 'drush pei:harvest-dspace --limit=10 --page=0', description: 'Harvest 10 items from the ANU DSpace 7 REST collection.')]
  public function harvestDspace(array $options = [
    'api-url' => '',
    'collection-uuid' => '',
    'limit' => 10,
    'page' => 0,
    'collection' => '',
    'no-bitstreams' => FALSE,
  ]): void {
    $cfg = $this->configFactory->get('policy_evidence_interface.settings');
    $apiUrl = trim((string) ($options['api-url'] ?: $cfg->get('ingest.dspace_api_url') ?: 'https://openresearch-repository.anu.edu.au/server/api'));
    $uuid = trim((string) ($options['collection-uuid'] ?: $cfg->get('ingest.dspace_collection_uuid') ?: '19efa5f3-4767-492b-8da4-d755e79be4a0'));
    $collection = trim((string) ($options['collection'] ?: $cfg->get('ingest.default_collection') ?: 'ANU Global Tech Policy Atlas'));

    $account = $this->resolveAdminAccount();
    $retention = $this->ingestService->getPdfRetentionPolicy();
    $this->output()->writeln(sprintf('Harvesting up to %d DSpace 7 items (uuid=%s, page=%d, pdf_retention=%s)...', (int) $options['limit'], $uuid, (int) $options['page'], $retention));

    $summary = $this->dspaceHarvester->harvestCollection(
      $apiUrl,
      $uuid,
      $account,
      (int) $options['limit'],
      (int) $options['page'],
      $collection,
      empty($options['no-bitstreams']),
    );

    $this->logger()?->success(sprintf(
      'DSpace REST harvest complete: harvested=%d/%d created=%d updated=%d duplicates=%d nids=[%s]',
      $summary['harvested'],
      $summary['total_available'],
      $summary['created'],
      $summary['updated'],
      $summary['duplicates'],
      implode(',', $summary['nids']),
    ));
    foreach ($summary['errors'] as $err) {
      $this->logger()?->warning($err);
    }
  }

  /**
   * Loads user 1 or falls back to a synthetic admin session for CLI harvests.
   */
  private function resolveAdminAccount() {
    $admin = $this->entityTypeManager->getStorage('user')->load(1);
    return $admin ?: new UserSession(['uid' => 1, 'name' => 'cli-harvester', 'roles' => ['authenticated', 'administrator']]);
  }

}
