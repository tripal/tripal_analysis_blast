<?php

namespace Drupal\tripal_analysis_blast\Services;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\field\Entity\FieldConfig;
use Drupal\tripal_analysis_blast\Plugin\Field\FieldType\ChadoBlastResultsTypeDefault;
use Drupal\tripal_chado\ChadoCustomTables\ChadoCustomTable;
use Drupal\tripal_chado\Database\ChadoConnection;
use Symfony\Component\Yaml\Yaml;

/**
 * Service for handling tripal_analysis_blast's rebuild logic.
 */
class TripalAnalysisBlastRebuildService {

  use StringTranslationTrait;

  /**
   * The chado connection used to query chado.
   *
   * @var Drupal\tripal_chado\Database\ChadoConnection
   */
  protected ChadoConnection $chado_connection;

  /**
   * Constructs a new TripalAnalysisBlastRebuildService object.
   *
   * @param Drupal\tripal_chado\Database\ChadoConnection $chado_connection
   *   The chado connection used to query chado.
   */
  public function __construct(
    ChadoConnection $chado_connection,
  ) {
    $this->chado_connection = $chado_connection;
  }

  /**
   * Executes the rebuild process for tripal_analysis_blast.
   *
   * This is used to implement hook_rebuild, which is run
   * on cache rebuild.
   */
  public function executeRebuild() {
    $this->createCustomChadoTables();
  }

  /**
   * Creates the custom chado tables used by this module.
   *
   * @param string|null $chado_schema_name
   *   Optional. The chado schema where the custom table will live. If no
   *   schema is specified then the default schema is used.
   *
   * @return void
   *   No return value.
   */
  public function createCustomChadoTables(?string $chado_schema_name = NULL): void {
print "\nCP1 createCustomChadoTables()\n";
    if (!$chado_schema_name) {
      $chado_schema_name = $this->chado_connection->getSchemaName();
print "CP2 schema $chado_schema_name\n";
    }

    $config = __DIR__ . '/../../config/other/tripal_analysis_blast.custom_tables.yml';
    $table_schemas = Yaml::parseFile($config);
    foreach ($table_schemas as $table_name => $table_schema) {
      if (!$this->chado_connection->schema()->tableExists($table_name)) {
        // Table does not exist, so create it.
print "CP3 create table $table_name\n";
        $customTable = new ChadoCustomTable($table_name, $chado_schema_name);
        $force = FALSE;
        $customTable->setTableSchema($table_schema, $force);
        $customTable->setLocked(TRUE);
      }
    }
  }

  /**
   * Deletes the custom chado tables used by this module.
   *
   * This is intended to be called only when this module is uninstalled.
   *
   * @param string|null $chado_schema_name
   *   Optional. The chado schema where the custom tables live. If no
   *   schema is specified then the default schema is used.
   *
   * @return void
   *   No return value.
   */
  public function dropCustomChadoTables(?string $chado_schema_name = NULL): void {
    if (!$chado_schema_name) {
      $chado_schema_name = $this->chado_connection->getSchemaName();
    }
    $config = __DIR__ . '/../../config/other/tripal_analysis_blast.custom_tables.yml';
    $table_schemas = Yaml::parseFile($config);
    // Drop tables in reverse order of how they were created.
    $table_schemas = array_reverse($table_schemas);
    foreach (array_keys($table_schemas) as $table_name) {
      $customTable = new ChadoCustomTable($table_name, $chado_schema_name);
      $existing_schema = $customTable->getTableSchema();
      if ($existing_schema) {
        $customTable->delete();
      }
    }
  }

  /**
   * Adds fields from this module to compatible existing content types.
   *
   * Specifically, this adds the chado_blast_results field to all existing
   * feature content types, e.g. gene and mrna.
   *
   * @return array
   *   Status messages, empty if no fields were added.
   */
  public function addTripalAnalysisBlastFields(): array {
    $messages = [];

    // This is the ID of the field to install.
    $field_plugin_id = 'chado_blast_results';

    // The fields service will be used to add the field from its definition.
    /** @var \Drupal\tripal\Services\TripalFieldCollection $fields_service **/
    $fields_service = \Drupal::service('tripal.tripalfield_collection');

    // The entity type manager service is used to get the list of bundles.
    /** @var \Drupal\Core\Entity\EntityTypeManager $entity_type_manager **/
    $entity_type_manager = \Drupal::entityTypeManager();

    // Get a list of all content types (i.e. bundles).
    $entity_type_storage = $entity_type_manager->getStorage('tripal_entity_type');
    /** @var \Drupal\tripal\Entity\TripalEntityType[] $bundles **/
    $bundles = $entity_type_storage->loadMultiple();

    // For each content type (bundle), get its base table.
    /** @var Drupal\tripal\Entity\TripalEntityType $bundle **/
    foreach ($bundles as $bundle) {

      // Directly call discover() for only the chado_blast_results field
      // to get the field definition. If the base table is anything
      // other than 'feature', this will return an empty array.
      $field_definitions = ChadoBlastResultsTypeDefault::discover($bundle, $field_plugin_id, [], [], []);

      // If there is a field definition in the returned array, add the
      // field to the bundle. If by chance the field already exists,
      // it will be skipped. This call generates a log message.
      foreach ($field_definitions as $field_definition) {
        // Update field name in definition to match conventions.
        $field_definition['name'] = $bundle->getId() . '_' . $field_definition['name'];

        // Skip if field already exists.
        $machine_name = $bundle->getId() . '_' . $field_plugin_id;
        $field = FieldConfig::loadByName('tripal_entity', $bundle->getId(), $machine_name);
        if (!$field instanceof FieldConfig) {
          // Add the field to the bundle. A logger message is also generated.
          $messages[] = $this->t('Added the "@field_plugin_id" field to the "@bundle_id" content type.',
            ['@field_plugin_id' => $field_plugin_id, '@bundle_id' => $bundle->getId()]);
          $fields_service->addBundleField($field_definition);
        }
      }
    }
    return $messages;
  }

  /**
   * Migrates tripal 3 terms from tripal CV and DB to local CV and DB.
   *
   * @return string
   *   A report of changes made. Empty string if no changes made.
   */
  public function migrateTripalTerms(): string {
    $report = '';
    $terms = [
      'analysis_blast_settings',
      'analysis_blast_blastdb',
      'analysis_blast_blastfile',
      'analysis_blast_blastparameters',
      'analysis_blast_no_parsed',
      'analysis_blast_query_re',
      'analysis_blast_query_type',
      'analysis_blast_query_uniquename',
      'analysis_blast_blastfile_ext',
      'analysis_blast_is_concat',
      'analysis_blast_search_keywords',
      'blast_match_name',
      'blast_match_description',
      'blast_match_organism',
      'blast_match_accession',
      'blast_database',
      'blast_evalue',
      'blast_score',
      'blast_pid',
      'analysis_blast_output_iteration_hits',
      'analysis_blast_besthit_query',
      'analysis_blast_besthit_match',
      'analysis_blast_besthit_description',
      'analysis_blast_besthit_evalue',
      'analysis_blast_besthit_identity',
      'analysis_blast_besthit_length',
    ];

    // Lookup record IDs of new DB and CV.
    $query = $this->chado_connection->select('1:db', 'db');
    $query->condition('name', 'local', '=');
    $query->fields('db', ['db_id']);
    $local_db_id = $query->execute()->fetchField();
    if (!$local_db_id) {
      $report = 'tripal_analysis_blast: "local" database does not exist, cannot continue.';
      return $report;
    }
    $query = $this->chado_connection->select('1:cv', 'cv');
    $query->condition('name', 'local', '=');
    $query->fields('cv', ['cv_id']);
    $local_cv_id = $query->execute()->fetchField();
    if (!$local_cv_id) {
      $report = 'tripal_analysis_blast: "local" vocabulary does not exist, cannot continue.';
      return $report;
    }

    // Update db_id in the dbxref from tripal to local.
    $query = $this->chado_connection->select('1:cvterm', 'T');
    $query->join('1:dbxref', 'X', '[T].dbxref_id=[X].dbxref_id');
    $query->join('1:db', 'D', '[X].db_id=[X].db_id');
    $query->condition('T.name', $terms, 'IN');
    $query->condition('D.name', 'tripal', '=');
    $query->addField('X', 'dbxref_id', 'dbxref_id');
    $dbxref_ids = $query->execute()->fetchCol();
    if ($dbxref_ids) {
      $report .= 'tripal_analysis_blast: Updating ' . count($dbxref_ids) . ' dbxref records from tripal to local DB.';
      $update = $this->chado_connection->update('1:dbxref');
      $update->condition('dbxref_id', $dbxref_ids, 'IN');
      $update->fields(['db_id' => $local_db_id]);
      try {
        $update->execute();
      }
      catch (\Throwable $e) {
        $report .= ' Exception: ' . $e->getMessage();
        return $report;
      }
    }

    // Update cv_id in the cvterm from tripal to local.
    $query = $this->chado_connection->select('1:cvterm', 'T');
    $query->join('1:cv', 'V', '[T].cv_id=[V].cv_id');
    $query->condition('T.name', $terms, 'IN');
    $query->condition('V.name', 'tripal', '=');
    $query->addField('T', 'cvterm_id', 'cvterm_id');
    $cvterm_ids = $query->execute()->fetchCol();
    if ($cvterm_ids) {
      $report .= ' tripal_analysis_blast: Updating ' . count($cvterm_ids) . ' cvterm records from tripal to local CV.';
      $update = $this->chado_connection->update('1:cvterm');
      $update->condition('cvterm_id', $cvterm_ids, 'IN');
      $update->fields(['cv_id' => $local_cv_id]);
      try {
        $update->execute();
      }
      catch (\Throwable $e) {
        $report .= ' Exception: ' . $e->getMessage();
        return $report;
      }
    }

    return $report;
  }

}
