<?php

namespace Drupal\tripal_analysis_blast\Plugin\Field\FieldType;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tripal\TripalField\Attribute\TripalFieldType;
use Drupal\tripal\Entity\TripalEntityType;
use Drupal\tripal_chado\TripalField\ChadoFieldItemBase;
use Drupal\tripal_chado\TripalStorage\ChadoIntStoragePropertyType;
use Drupal\tripal_chado\TripalStorage\ChadoTextStoragePropertyType;
use Drupal\tripal_analysis_blast\Plugin\TripalImporter\BlastImporter;

/**
 * Plugin implementation of the blast results field type.
 */
#[TripalFieldType(
  id: 'chado_blast_results',
  category: 'tripal_chado',
  label: new TranslatableMarkup('Chado BLAST Analysis Results'),
  description: new TranslatableMarkup('Results of a sequence database search using BLAST.'),
  default_widget: 'chado_blast_results_widget_default',
  default_formatter: 'chado_blast_results_formatter_default',
)]
class ChadoBlastResultsTypeDefault extends ChadoFieldItemBase {

  /**
   * The unique identifier of this field.
   *
   * NOTE: must match the id in the Attribute.
   *
   * @var string
   */
  public static $id = "chado_blast_results";

  /**
   * Flag to indicate a base column selector should be shown.
   *
   * @var bool
   *   When TRUE the ChadoFieldItemBase parent class will add a base column
   *   select list on the field configuration form. When FALSE, no selector
   *   will be available.
   */
  protected static $select_base_column = FALSE;

  /**
   * Valid column types to pass to the ChadoFieldItemBase parent class.
   *
   * @var array
   *   Columns of the types listed here will be added to the select list on
   *   the field configuration form.
   */
  protected static $valid_base_column_types = ['int', 'bigint', 'serial'];

  /**
   * {@inheritdoc}
   */
  public static function defaultFieldSettings(): array {
    $field_settings = parent::defaultFieldSettings();
    $field_settings['termIdSpace'] = 'format';
    $field_settings['termAccession'] = '1333';
    return $field_settings;
  }

  /**
   * {@inheritdoc}
   */
  public static function defaultStorageSettings(): array {
    $storage_settings = parent::defaultStorageSettings();

    $storage_settings['storage_plugin_id'] = 'chado_storage';
    $storage_settings['storage_plugin_settings']['base_table'] = 'feature';
    $storage_settings['storage_plugin_settings']['base_column'] = 'feature_id';

    return $storage_settings;
  }

  /**
   * {@inheritdoc}
   */
  public function storageSettingsForm(array &$form, FormStateInterface $form_state, $has_data): array {
    $elements = parent::storageSettingsForm($form, $form_state, $has_data);
    // Partially fixes bug from issue #2568 if try to add to incompatible type.
    $elements ??= [];
    return $elements;
  }

  /**
   * {@inheritdoc}
   */
  public static function tripalTypes($field_definition): array {

    // Retrieve the storage settings.
    $entity_type_id = $field_definition->getTargetEntityTypeId();
    $storage_settings = $field_definition->getSetting('storage_plugin_settings');
    $base_table = $storage_settings['base_table'] ?? 'feature';

    // This field only supports one table, so many items can be hardcoded.
    $base_pkey_col = 'feature_id';
    $hit_term = 'format:1333';

    $properties = [];

    // Define the base table record id.
    $properties[] = new ChadoIntStoragePropertyType($entity_type_id, self::$id, 'record_id', self::$record_id_term, [
      'action' => 'store_id',
      'drupal_store' => TRUE,
      'path' => $base_table . '.' . $base_pkey_col,
    ]);

    // This property will store the json encoded blast hit.
    $properties[] = new ChadoTextStoragePropertyType($entity_type_id, self::$id, 'hit_data', $hit_term, [
      'action' => 'function',
      'drupal_store' => TRUE,
      // __CLASS__ resolves to 'Drupal\tripal_analysis_blast\Plugin\Field\FieldType\FormatBlastResultsTypeItem'
      'namespace' => __CLASS__,
      'function' => 'getEncodedBlast',
    ]);

    return $properties;
  }

  /**
   * {@inheritdoc}
   */
  public static function generateSampleValue(FieldDefinitionInterface $field_definition): array {
    $values = [];

    // Generate a generic empty value to use as a sample.
    $values[0] = [
      'record_id' => 1,
      'hit_data' => '',
    ];

    return $values;
  }

  /**
   * {@inheritDoc}
   *
   * @see \Drupal\tripal_chado\TripalField\ChadoFieldItemBase::isCompatible()
   */
  public function isCompatible(TripalEntityType $entity_type) : bool {
    // Get the base table for the content type.
    $base_table = $entity_type->getThirdPartySetting('tripal', 'chado_base_table');
    // This field only supports the chado.feature table.
    $compatible = ($base_table == 'feature');
    return $compatible;
  }

  /**
   * {@inheritDoc}
   *
   * @see \Drupal\tripal\TripalField\Interfaces\TripalFieldItemInterface::discover()
   */
  public static function discover(
    TripalEntityType $bundle,
    string $field_id,
    array $field_types,
    array $field_instances,
    array $options = [],
  ): array {

    // Specific settings for this field.
    $options += [
      'id' => self::$id,
      'table' => 'blast_hit_data',
      'name' => $bundle->id() . '_chado_blast_results',
      'base_column' => 'feature_id',
      'label' => 'Blast Results',
      'termIdSpace' => 'format',
      'termAccession' => '1333',
      'description' => 'Results of a sequence database search using BLAST.',
    ];
    // Call the parent discover() with this field's specific options.
    $field_list = parent::discover($bundle, $field_id, $field_types, $field_instances, $options);
    return $field_list;
  }

  /**
   * Retrieves blast hits and json encodes them.
   *
   * @param array $context
   *   Values that a callback function might need in order
   *   to calculate the field's final value.
   *
   * @return string
   *   Data encoded in json format.
   */
  public static function getEncodedBlast(array $context): string {

    // This will hold each of the tripalTypes values.
    $field_name = $context['field_name'];
    $delta = $context['delta'];
    $values = $context['values'][$field_name][$delta];

    // This retrieves the feature_id value.
    $record_id = $values['record_id']['value']->getValue();

    // This will retrieve the blast hit data and convert to json format.
    $db_id = NULL;
    $hits = self::tripalGetFeatureBlastResults($record_id, $context, $db_id);
    $json = Json::encode($hits);
    return $json;
  }

  /**
   * Get a blast result from the chado.analysisfeature_prop table.
   *
   * @param int $feature_id
   *   The feature_id of the feature.
   * @param array $context
   *   The context array originally passed to the callback.
   * @param int|null $db_id
   *   Optional. Specify a database id. This is useful if a feature was
   *   blast'ed against multipe databases and you only need to retrieve
   *   results for a specific set.
   *
   * @return array
   *   An array of blast hit objects.
   */
  protected static function tripalGetFeatureBlastResults(int $feature_id, array $context, ?int $db_id = NULL): array {

    $chado_connection = \Drupal::service('tripal_chado.database');
    $entity_lookup_manager = \Drupal::service('tripal.tripal_entity.lookup');

    // Get the blast results stored as XML from the chado.analysisfeatureprop
    // table. The type for the property is named
    // 'analysis_blast_output_iteration_hits' and is found in the 'local'
    // controlled vocabulary (in tripal3 it was in the 'tripal' vocabulary).
    // This CV term was added by this module.
    $query1 = $chado_connection->select('1:analysisfeature', 'AF');
    $query1->join('1:analysisfeatureprop', 'P', '[AF].analysisfeature_id = [P].analysisfeature_id');
    $query1->join('1:cvterm', 'T', '[P].type_id = [T].cvterm_id');
    $query1->join('1:cv', 'V', '[T].cv_id = [V].cv_id');
    $query1->join('1:analysis', 'A', '[AF].analysis_id = [A].analysis_id');
    $query1->join('1:feature', 'F', '[AF].feature_id = [F].feature_id');
    $query1->addField('AF', 'analysis_id', 'analysis_id');
    $query1->addField('P', 'analysisfeature_id', 'analysisfeature_id');
    $query1->addField('P', 'value', 'blast_xml');
    $query1->addField('F', 'name', 'feature_name');
    $query1->addField('F', 'uniquename', 'feature_uniquename');
    $query1->addField('F', 'residues', 'feature_residues');
    $query1->fields('A', [
      'name', 'description', 'program', 'programversion', 'algorithm',
      'sourcename', 'sourceversion', 'sourceuri', 'timeexecuted',
    ]);
    $query1->condition('T.name', 'analysis_blast_output_iteration_hits', '=');
    $query1->condition('V.name', 'local', '=');
    $query1->condition('AF.feature_id', $feature_id, '=');
    $analysisfeatures = $query1->execute()->fetchAll();
    if (!$analysisfeatures) {
      return [];
    }

    // Retrieve the data to be provided to the formatter.
    $blast_object_array = [];
    $blast_object_counter = 0;
    foreach ($analysisfeatures as $analysisfeature) {
      // Values from query1 that we will need.
      $blast_xml = $analysisfeature->blast_xml;
      $analysisfeature_id = $analysisfeature->analysisfeature_id;
      $analysis_id = $analysisfeature->analysis_id;

      // Get the complete analysis object.
      $query2 = $chado_connection->select('1:analysis', 'A');
      $query2->fields('A', []);
      $query2->condition('A.analysis_id', $analysis_id, '=');
      $analysis_object = $query2->execute()->fetchObject();

      // Get the analysis entity_id if it is published.
      $analysis_entity_id = $entity_lookup_manager->getEntityId(
        $analysis_id,
        NULL,
        NULL,
        'analysis'
      );
      $analysis_object->entity_id = $analysis_entity_id;

      // Get the blast_hit_data record for this analysisfeature record.
      $query3 = $chado_connection->select('1:blast_hit_data', 'B');
      $query3->fields('B', ['db_id']);
      $query3->condition('B.analysisfeature_id', $analysisfeature_id, '=');
      $blast_settings = $query3->execute()->fetchObject();
      $adb_id = NULL;
      if ($blast_settings) {
        $adb_id = $blast_settings->db_id;
      }

      // If the calling function specified a database to show then we want to
      // check that with the database id of the analysis we're looking at. If
      // they don't match then skip this blast.
      // @todo This currently never happens, so evaluate if we still need this.
      if ($db_id && $adb_id != $db_id) {
        continue;
      }

      // Analysis db ($adb_id) will be null when there are no blast hits for
      // this feature.
      if ($adb_id) {
        // Get the database object.
        $query4 = $chado_connection->select('1:db', 'D');
        $query4->fields('D', []);
        $query4->condition('D.db_id', $adb_id, '=');
        $db_object = $query4->execute()->fetchObject();

        // Parse the BLAST XML.
        $blast_object = BlastImporter::getResultObject($chado_connection, $blast_xml, $db_object, $feature_id, $analysis_object);

        // Add other information that we will need.
        $blast_object->analysis = $analysis_object;
        $blast_object->feature_name = $analysisfeature->feature_name;
        $blast_object->feature_uniquename = $analysisfeature->feature_uniquename;
        $blast_object->feature_residues = $analysisfeature->feature_residues;

        // Add everything to the array of blast results that will be
        // returned by this function.
        $blast_object_array[$blast_object_counter] = $blast_object;
        $blast_object_counter++;
      }
    }

    return $blast_object_array;
  }

}
