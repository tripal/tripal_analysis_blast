<?php

namespace Drupal\tripal_analysis_blast\Plugin\TripalImporter;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Messenger\Messenger;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\file\FileRepositoryInterface;
use Drupal\tripal\TripalImporter\Attribute\TripalImporter;
use Drupal\tripal\Services\TripalFileRetriever;
use Drupal\tripal\Services\TripalLogger;
use Drupal\tripal\TripalBackendPublish\PluginManager\TripalBackendPublishManager;
use Drupal\tripal_chado\ChadoBuddy\PluginManagers\ChadoBuddyPluginManager;
use Drupal\tripal_chado\Controller\ChadoCVTermAutocompleteController;
use Drupal\tripal_chado\Database\ChadoConnection;
use Drupal\tripal_chado\Plugin\ChadoBuddy\ChadoCvtermBuddy;
use Drupal\tripal_chado\Plugin\ChadoBuddy\ChadoDbxrefBuddy;
use Drupal\tripal_chado\TripalImporter\ChadoImporterBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

// @todo add when available after PR #2610:  file_seekable: TRUE, but prob not needed because of splitxml?
/**
 * Blast result importer implementation of the TripalImporterBase.
 */
#[TripalImporter(
  id: 'blast_importer',
  label: new TranslatableMarkup('Chado BLAST XML Results Loader'),
  description: new TranslatableMarkup('Import a BLAST XML file into Chado'),
  file_types: [
    'xml',
  ],
  upload_description: new TranslatableMarkup('Please provide the XML file.'),
  upload_title: new TranslatableMarkup('XML FILE'),
  use_analysis: TRUE,
  require_analysis: TRUE,
  button_text: new TranslatableMarkup('Import Blast XML file'),
  file_upload: TRUE,
  file_local: TRUE,
  file_remote: TRUE,
  file_required: TRUE,
  publish: [
    'bundle' => [],
  ],
)]
class BlastImporter extends ChadoImporterBase {

  use StringTranslationTrait;

  /**
   * Used to store the manager so we can create various buddies.
   *
   * @var Drupal\tripal_chado\ChadoBuddy\PluginManagers\ChadoBuddyPluginManager
   */
  protected ChadoBuddyPluginManager $buddy_manager;

  /**
   * Provide the dbxref buddy instance.
   *
   * @var \Drupal\tripal_chado\Plugin\ChadoBuddy\ChadoDbxrefBuddy
   */
  protected ChadoDbxrefBuddy $dbxref_buddy;

  /**
   * Provide the cvterm buddy instance.
   *
   * @var \Drupal\tripal_chado\Plugin\ChadoBuddy\ChadoCvtermBuddy
   */
  protected ChadoCvtermBuddy $cvterm_buddy;

  /**
   * Drupal file repository service.
   *
   * @var Drupal\file\FileRepositoryInterface
   */
  protected FileRepositoryInterface $file_repository;

  /**
   * Drupal file system interface service.
   *
   * @var Drupal\Core\File\FileSystemInterface
   */
  protected FileSystemInterface $file_system;

  /**
   * Temporary files used during import.
   *
   * @var array
   *
   * @todo remove, the parent class will declare this after PR #2610.
   */
  protected array $temporary_files = [];

  /**
   * Cached records from the public.tripal_analysis_blast table.
   *
   * Array key is db_id.
   *
   * @var array
   */
  protected static array $parsers = [];

  /**
   * Summary statistics.
   *
   * @var array
   */
  protected array $statistics = ['files' => 0, 'iterations' => 0, 'hits' => 0];

  /**
   * Verbose flag used for debugging.
   *
   * @var bool
   */
  protected static bool $debug = FALSE;

  /**
   * Implements ContainerFactoryPluginInterface->create().
   *
   * We are injecting additional dependencies here beyond the
   * parent class: ChadoBuddyPluginManager, FileRepositoryInterface,
   * and FileSystemInterface.
   *
   * @param Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   *
   * @return static
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('tripal_chado.chado_buddy'),
      $container->get('tripal_chado.database'),
      $container->get('messenger'),
      $container->get('tripal.logger'),
      $container->get('tripal.fileretriever'),
      $container->get('tripal.backend_publish'),
      $container->get('file.repository'),
      $container->get('file_system'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    ChadoBuddyPluginManager $buddy_manager,
    ChadoConnection $connection,
    Messenger $messenger,
    TripalLogger $logger,
    TripalFileRetriever $fileretriever,
    TripalBackendPublishManager $publish_manager,
    FileRepositoryInterface $file_repository,
    FileSystemInterface $file_system,
  ) {
    parent::__construct(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $connection,
      $messenger,
      $logger,
      $fileretriever,
      $publish_manager,
    );
    $this->buddy_manager = $buddy_manager;
    $this->dbxref_buddy = $this->buddy_manager->createInstance('chado_dbxref_buddy', []);
    $this->cvterm_buddy = $this->buddy_manager->createInstance('chado_cvterm_buddy', []);
    $this->file_repository = $file_repository;
    $this->file_system = $file_system;
  }

  /**
   * {@inheritdoc}
   */
  public function form($form, &$form_state) {

    $form = [];

    // The parent adds a chado schema select element.
    $form = parent::form($form, $form_state);
    // Get the sequence ontology cv_id.
    $cv_records = $this->cvterm_buddy->getCv(['cv.name' => 'sequence'], []);
    if (count($cv_records) != 1) {
      throw new \Exception('Cannot find the "sequence" ontology');
    }
    $sequence_cv_id = $cv_records[0]->getValue('cv.cv_id');

    $form_state_values = $form_state->getValues();
    $form_state_input = $form_state->getUserInput();

    // Default values can come in the following ways:
    // If we are reconstructing the form from a failed validation or ajax
    // callback then use $form_state_values.
    // If we are rebuilding the form from after submission (from an ajax
    // call) then the values are in the $form_state_input array.
    $blastdb_id = $form_state_values['blastdb_id'] ?? $form_state_input['blastdb_id'] ?? NULL;
    $blastfile_ext = $form_state_values['blastfile_ext'] ?? $form_state_input['blastfile_ext'] ?? '';
    $query_re = $form_state_values['query_re'] ?? $form_state_input['query_re'] ?? '';
    $query_type = $form_state_values['query_type'] ?? $form_state_input['query_type'] ?? '';
    $query_uniquename = $form_state_values['query_uniquename'] ?? $form_state_input['query_uniquename'] ?? 0;

    $form['blastdb_id'] = $this->getDbSelectElement($blastdb_id);

    $form['analysis_id'] = [
      '#title' => $this->t('Blast Search Analysis'),
      '#type' => 'select',
      '#description' => $this->t('Choose the analysis to which the uploaded data will be associated. This will be the analysis that describes how the BLAST search was performed.'),
      '#required' => FALSE,
      '#options' => $this->getAnalyses(FALSE),
      '#empty_option' => $this->t('- Select -'),
      '#required' => TRUE,
    ];

    $form['blastfile_ext'] = [
      '#title' => $this->t('Blast XML file extension'),
      '#type' => 'textfield',
      '#description' => $this->t('If a directory is provided for the blast file setting above,
        then a file extension can be provided here. Files with this extension in the directory will be parsed.
        If no extension is provided, then files with a .xml extension will be parsed within the directory.
        Please provide the extension without the preceeding period (e.g. "out" rather than ".out"'),
      '#default_value' => $blastfile_ext,
    ];

    $form['no_parsed'] = [
      '#title' => $this->t('Number of hits to be parsed'),
      '#type' => 'number',
      '#description' => $this->t("The number of hits to be parsed. Tripal will parse only the top 10 hits if you input '10' in this field. Enter a value of zero to parse all hits. Default is to parse only the top 25 hits per match."),
      '#default_value' => '25',
      '#min' => 0,
    ];

    $form['query_re'] = [
      '#title' => $this->t('Query Name RE'),
      '#type' => 'textfield',
      '#description' => $this->t('Enter the regular expression that will extract the
      feature name from the query line in the blast results.
      This should be the same as the definition line in the query FASTA file.
      For example, to retrieve the first word enter %regex here.
      This option is is only required when the query does not identically match a feature
      in the database. If not specified, then %default is used.',
      ['%regex' => '/^(\S+)/', '%default' => '/^(.*?)\s.*$/']),
      '#default_value' => $query_re,
    ];

    $form['query_type'] = [
      '#title' => $this->t('Query Type'),
      '#type' => 'textfield',
      '#description' => $this->t('Please select the Sequence Ontology term that describes
      the query sequences used for blasting.
      This is only necessary if two or more sequences in the chado feature table
      have the same name.'),
      '#default_value' => $query_type,
      '#autocomplete_route_name' => 'tripal_chado.cvterm_autocomplete',
      '#autocomplete_route_parameters' => ['count' => 5, 'cv_id' => $sequence_cv_id],
    ];

    $form['query_uniquename'] = [
      '#title' => $this->t('Use Unique Name'),
      '#type' => 'checkbox',
      '#description' => $this->t('Select this checkbox if the query name in the blast file
      matches the "uniquename" of the feature. By default, the blast results will be
      mapped to the "name" of the feature.'),
      '#default_value' => $query_uniquename,
    ];

    $form['advanced']['debug'] = [
      '#title' => $this->t('Verbose debug output'),
      '#type' => 'checkbox',
      '#description' => $this->t('Select this checkbox to output detailed progress
      messages for debugging problems with the importer.'),
      '#default_value' => 0,
    ];

    // Form elements for the uninstall or delete details element.
    $this->getUnloaderElements($form);

    return $form;
  }

  /**
   * Generates the database select form element.
   *
   * @param int|string|null $blastdb_id
   *   The default db_id value for the select element.
   *
   * @return array
   *   The element render array.
   */
  protected function getDbSelectElement(int|string|null $blastdb_id): array {
    // Get the case-insensitive sorted list of databases.
    $query = $this->connection->select('1:db', 'D');
    $query->fields('D', ['db_id', 'name']);
    $query->addExpression('LOWER(name)', 'lower_name');
    $query->orderBy('lower_name');
    $results = $query->execute();
    while ($db_obj = $results->fetchObject()) {
      $dbs[$db_obj->db_id] = $db_obj->name;
    }

    $add_db_page = Link::fromTextAndUrl($this->t('add the database'), Url::fromUri('base://admin/tripal/terms/chado_db'))->toString();
    $settings_page = Link::fromTextAndUrl($this->t('settings page'), Url::fromUri('base://admin/tripal/extension/tripal_analysis_blast/configuration'))->toString();
    $element = [
      '#title' => $this->t('Database'),
      '#type' => 'select',
      '#description' => $this->t('The database used for the blast analysis.
        If the database does not appear in this list, please @add_database.
        Each database may have a different format for each match.
        This blast module will attempt to extract the match name,
        match accession, and organism from each match.
        To ensure the parser is able to properly extract this information,
        please set the proper regular expression values on the @settings_page.
        Databases from NCBI have a built-in parser. On the Blast Settings page,
        simply click the box "Use GenBank style parser"',
        [
          '@add_database' => $add_db_page,
          '@settings_page' => $settings_page,
        ]),
      '#options' => $dbs,
      '#empty_option' => $this->t('- Select -'),
      '#default_value' => $blastdb_id ?: '',
      '#required' => TRUE,
    ];
    return $element;

  }

  /**
   * Generates the deletion form elements.
   *
   * @param array &$form
   *   The form render array to be modified.
   *
   * @return void
   *   No return value, modifies &$form directly.
   */
  protected function getUnloaderElements(array &$form): void {

    // Add the details element. Weight it to come after the advanced options
    // which has a weight of 9.
    $form['unloader'] = [
      '#type' => 'details',
      '#title' => $this->t('Unloader'),
      '#weight' => 10,
    ];

    // Add the appropriate form element(s).
    $existing_analyses = $this->getAnalyses(TRUE);
    if ($existing_analyses) {
      $form['unloader']['description'] = [
        '#markup' => '<p>'
        . $this->t('This sub-form allows you to remove BLAST results that were previously imported. Be careful as this action cannot be undone.')
        . '</p>',
      ];

      $form['unloader']['existing_analysis_id'] = [
        '#title' => $this->t('Existing BLAST Search Analysis'),
        '#type' => 'select',
        '#description' => $this->t('Choose the analysis which has BLAST results that you want to delete.'),
        // Required but only for the deletion submit, will validate separately.
        '#required' => FALSE,
        '#options' => $existing_analyses,
        '#empty_option' => $this->t('- Select -'),
      ];

      $form['unloader']['submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Permanently Remove BLAST Results'),
        '#name' => 'unload',
        // The required fields in the main form can be empty.
        '#limit_validation_errors' => [
          ['existing_analysis_id'],
        ],
        '#validate' => [
          [$this, 'formValidateUnload'],
        ],
        '#submit' => [
          [$this, 'formSubmitUnload'],
        ],
      ];
    }
    else {
      $form['unloader']['existing_analysis_id'] = [
        '#markup' => '<p>'
        . $this->t('No analyses currently have BLAST results.')
        . '</p>',
      ];
    }
  }

  /**
   * Generates a list of analyses and creates a form select element.
   *
   * @param bool $has_blast
   *   If true, only list analyses that have blast results associated.
   *
   * @return array
   *   A list of analyses suitable for a select form element.
   */
  protected function getAnalyses(bool $has_blast): array {
    // Get the list of analyses which have blast results.
    $query = $this->connection->select('1:analysis', 'A');
    if ($has_blast) {
      $query->join('1:blast_hit_data', 'B', '[A].analysis_id = [B].analysis_id');
    }
    $query->fields('A', ['analysis_id', 'name']);
    $query->orderBy('A.name');
    $analyses = [];
    $results = $query->execute();
    while ($analysis = $results->fetchObject()) {
      $analyses[$analysis->analysis_id] = $analysis->name;
    }
    return $analyses;
  }

  /**
   * {@inheritdoc}
   */
  public function formValidate($form, &$form_state) {
    $values = $form_state->getValues();

    // Validate the file extension.
    if ($values['blastfile_ext'] && !preg_match('/^[A-Za-z]+$/', $values['blastfile_ext'])) {
      $form_state->setErrorByName('blastfile_ext', 'The extension should consist of only letters.');
    }

    // Validate the query regular expression.
    if ($values['query_re']) {
      $result = @preg_match($values['query_re'], '');
      if ($result === FALSE) {
        $form_state->setErrorByName('query_re', 'The regular expression is not valid.');
      }
      elseif (!preg_match('/.\(.+\)./', $values['query_re'])) {
        $form_state->setErrorByName('query_re', 'The regular expression must contain parentheses to capture a value.');
      }
    }

    // Validate the query type, if specified.
    if ($values['query_type']) {
      $cv_autocomplete = new ChadoCVTermAutocompleteController();
      $query_type_id = $cv_autocomplete->getCVtermId($values['query_type'], 'sequence');
      if (!$query_type_id) {
        $form_state->setErrorByName('query_type', 'The query type is not valid. Let the autocomplete add the ID in parentheses.');
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function formSubmit($form, &$form_state) {
    $triggering_element = $form_state->getTriggeringElement()['#name'] ?? '';
    $form_state->setValue('triggering_element', $triggering_element);

    // Extract the query cvterm_id from the string from the form
    // query_type field. This should never fail as it was validated.
    $query_type = $form_state->getValue('query_type');
    if ($query_type) {
      $cv_autocomplete = new ChadoCVTermAutocompleteController();
      $query_type_id = $cv_autocomplete->getCVtermId($query_type, 'sequence');
      $form_state->setValue('query_type', $query_type_id);
    }
  }

  /**
   * Form validation for the unload button.
   *
   * @param array &$form
   *   The form array definition.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state object.
   *
   * @return void
   *   No return value.
   */
  public function formValidateUnload(array &$form, FormStateInterface $form_state): void {
    // Validates that an analysis was specified.
    $values = $form_state->getValues();
    if (!$values['existing_analysis_id']) {
      $form_state->setErrorByName('existing_analysis_id', $this->t('An Existing BLAST Search Analysis is required'));
    }
  }

  /**
   * Submit handler for the unload button.
   *
   * This submit is not managed by the parent class, so here we need to create
   * the tripal job ourselves.
   *
   * @param array $form
   *   The form array definition.
   * @param \Drupal\Core\Form\FormStateInterface &$form_state
   *   The form state object.
   *
   * @return void
   *   No return value.
   */
  public function formSubmitUnload(array $form, FormStateInterface &$form_state): void {
    // We use the triggering element to signal to the run() function what to do.
    $triggering_element = $form_state->getTriggeringElement()['#name'] ?? 'unload';
    $form_state->setValue('triggering_element', $triggering_element);

    $form_values = $form_state->getValues();
    $user_input = $form_state->getUserInput();
    $run_args = [
      'triggering_element' => $triggering_element,
      'existing_analysis_id' => $form_values['existing_analysis_id'],
      'schema_name' => $user_input['schema_name'],
    ];

    // We need a placeholder for the file because the importer definition
    // has file_required set as TRUE.
    $file_details = ['file_local' => 'placeholder'];

    // Create and submit the importer job.
    $importer_manager = \Drupal::service('tripal.importer');
    $importer = $importer_manager->createInstance($this->getPluginId());

    try {
      $importer->createImportJob($run_args, $file_details);
      $importer->submitJob();
    }
    catch (\Exception $e) {
      \Drupal::messenger()->addMessage('Cannot submit import: ' . $e->getMessage(), 'error');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function run() {
    $arguments = $this->arguments['run_args'];
    self::$debug = $arguments['debug'] ?? FALSE;
    self::debugMsg('run() arguments', $arguments);

    $triggering_element = $arguments['triggering_element'];
    if ($triggering_element == 'unload') {
      // Handle unload.
      $existing_analysis_id = (int) $arguments['existing_analysis_id'] ?? 0;
      $this->handleUnload($existing_analysis_id);
    }
    else {
      // Handle import.
      $analysis_id = (int) $arguments['analysis_id'];
      $blastdb_id = (int) $arguments['blastdb_id'];
      $blastfile = trim($this->arguments['files'][0]['file_path']);
      $blastfile_ext = trim($arguments['blastfile_ext']);
      $no_parsed = $arguments['no_parsed'];
      $query_re = trim($arguments['query_re']);
      $query_type_id = $arguments['query_type'];
      $query_uniquename = $arguments['query_uniquename'];
      // @todo search_keywords is treated as a boolean, not a list.
      $search_keywords = 1;
      $this->parseXMLFile(
        $analysis_id,
        $blastdb_id,
        $blastfile,
        $no_parsed,
        $blastfile_ext,
        $query_re,
        $query_type_id,
        $query_uniquename,
        $search_keywords,
      );
      $file_suffix = $this->formatPlural($this->statistics['files'], '', 's');
      $this->logger->notice('T_blastXML_summary: Processed ' . $this->statistics['files'] . ' XML file' . $file_suffix . '.');
      $this->logger->notice('T_blastXML_summary: The file' . $file_suffix . ' contained ' . $this->statistics['iterations'] . ' query sequences.');
      $this->logger->notice('T_blastXML_summary: Stored ' . $this->statistics['hits'] . ' individual blast hits.');
    }
  }

  /**
   * This function is a wrapper for the parseXml() function.
   *
   * If a directory of blast results is provided then this function will
   * iterate through all files and call the parseXML file individually for
   * each. Otherwise, if a single XML file is provided it will call the
   * function for just that file.
   *
   * @param int $analysis_id
   *   The analysis ID that the blast results belong to.
   * @param int $blastdb_id
   *   The chado db_id of the database blasted against.
   * @param string $blastfile
   *   The directory path containing a collection of blast XML files or the
   *   path to a single XML file. If a directory is provided the function will
   *   iterate through all of the files with the extension provided by the
   *   $blast_ext argument and extract results.
   * @param string $no_parsed
   *   The number of hits to keep, or "All" to keep all hits.
   * @param string $blastfile_ext
   *   If the $blastfile argument is a directory path rather than a file, then
   *   this function will look for files with the extension provided.
   * @param string $query_re
   *   The regular expression that can uniquely identify the query name.
   *   This parameter is required if the feature name is not the
   *   first word in the blast query name.
   * @param int|string $query_type_id
   *   The pkey of the feature type (e.g. 'gene', 'mRNA', 'contig') of the
   *   query. It must be a valid Sequence Ontology term. This will be an
   *   empty string if it was not supplied.
   * @param int $query_uniquename
   *   If 1, match to the feature uniquename. If 0, match to the feature name.
   * @param string $search_keywords
   *   The list of fields to extract from the blast results and store as
   *   a separate entry in the analysisfeatureprop table. The list should be
   *   a single string with elements separated with a bar '|'. The valid values
   *   include: 'blast_match_name', 'blast_match_description',
   *   'blast_match_organism', 'blast_match_accession', 'blast_database',
   *   'blast_evalue', 'blast_score'.
   *
   * @return void
   *   No return value, sends status to logger.
   */
  protected function parseXmlFile(
    int $analysis_id,
    int $blastdb_id,
    string $blastfile,
    string $no_parsed,
    string $blastfile_ext,
    string $query_re,
    int|string $query_type_id,
    int $query_uniquename,
    string $search_keywords,
  ): void {
    try {
      $files_to_parse = [];
      // If user supplied a single file (e.g. blast.xml).
      if (is_file($blastfile)) {
        $files_to_parse[] = $blastfile;
      }
      // Otherwise, $blastfile is a directory. Iterate through all
      // of the xml files in it.
      else {
        if (!$blastfile_ext) {
          $blastfile_ext = 'xml';
        }

        // Parsing all files in the directory.
        $dir_handle = @opendir($blastfile);
        if (!$dir_handle) {
          $this->logger->error('T_blastXML_load: Unable to open directory "@blastfile"',
            ['@blastfile' => $blastfile]);
          return;
        }
        $files_to_parse = [];
        while ($file = readdir($dir_handle)) {
          if (preg_match("/^.*\.$blastfile_ext/i", $file)) {
            $files_to_parse[] = $blastfile . '/' . $file;
          }
        }
        if (!$files_to_parse) {
          $this->logger->error('T_blastXML_load: No valid files found in directory "@blastfile"',
            ['@blastfile' => $blastfile]);
          return;
        }
      }
      self::debugMsg('list of files to import', $files_to_parse);

      $total_files = count($files_to_parse);
      $this->statistics['files'] = $total_files;

      // Determines the number of <Iteration> elements in all files.
      // This will be used to show percent progress.
      $this->statistics['iterations'] = $this->countIterations($files_to_parse);
      $this->setTotalItems($this->statistics['iterations']);

      $no_file = 0;
      foreach ($files_to_parse as $file) {
        $no_file++;
        if ($total_files > 1) {
          $this->logger->notice('T_blastXML_load: File @no_file of @total_files: @file',
            ['@no_file' => $no_file, '@total_files' => $total_files, '@file' => basename($file)]);
        }
        $success = $this->parseXML($analysis_id, $blastdb_id, $file,
          $no_parsed, $blastfile_ext, $query_re, $query_type_id, $query_uniquename,
          $search_keywords);
        if (!$success) {
          // Do not process more files if there was an error.
          break;
        }
      }
    }
    catch (Exception $e) {
      $this->logger->error('T_blastXML_load: Exception parsing "@blastfile"',
        ['@blastfile' => $blastfile]);
    }
  }

  /**
   * Rapid search for <Iteration> elements in a list of files.
   *
   * This is used to allow us to show progress. XML is not parsed,
   * we just use str_contains which is faster than preg_match.
   *
   * @return int
   *   A count of how many were found.
   */
  protected function countIterations(array $files_to_parse): int {
    $iterations = 0;
    foreach ($files_to_parse as $file) {
      $handle = fopen($file, 'r');
      while (($line = fgets($handle)) !== FALSE) {
        if (str_contains($line, '<Iteration>')) {
          $iterations++;
        }
      }
      fclose($handle);
    }
    return $iterations;
  }

  /**
   * Parse Blast XML Output file and store in the analysisfeatureprop table.
   *
   * Parse NCBI BLAST XML results into chunks of XML for each feature and store
   * them in the analysisfeatureprop table.
   *
   * @param int $analysis_id
   *   The analysis ID that the blast results belong to.
   * @param int $blastdb_id
   *   The database blasted against.
   * @param string $blastfile
   *   The directory path containing a collection of blast XML files or a
   *   path to a single XML file. If a directory is provided the function will
   *   iterate through all of the files with the extension provided by the
   *   $blast_ext argument and extract results.
   * @param string $no_parsed
   *   The number of hits to keep.
   * @param string $blastfile_ext
   *   If the $blastfile argument is a directory path rather than a file then
   *   this function will look for files with the extension provided.
   * @param string $query_re
   *   The regular expression that can uniquely identify the query name.
   *   This parameter is required if the feature name is not the
   *   first word in the blast query name.
   * @param int|string $query_type_id
   *   The feature type (e.g. 'gene', 'mRNA', 'contig') of the query. It must
   *   be a valid Sequence Ontology term. Empty string if not supplied.
   * @param int $query_uniquename
   *   If 1, match to the feature uniquename. If 0, match to the feature name.
   * @param string $search_keywords
   *   The list of fields to extract from the blast results and store as
   *   a separate entry in the analysisfeatureprop table. The list should be
   *   a single string with elements separated with a bar '|'. The valid values
   *   include: 'blast_match_name', 'blast_match_description',
   *   'blast_match_organism', 'blast_match_accession', 'blast_database',
   *   'blast_evalue', 'blast_score'.
   *
   * @return bool
   *   TRUE for success or FALSE for error.
   */
  protected function parseXml(
    int $analysis_id,
    int $blastdb_id,
    string $blastfile,
    string $no_parsed,
    string $blastfile_ext,
    string $query_re,
    int|string $query_type_id,
    string $query_uniquename,
    string $search_keywords,
  ): bool {

    // Get the cvterm_id for 'analysis_blast_output_iteration_hits' which
    // is required for inserting into the analysisfeatureprop table.
    $cvterm_records = $this->cvterm_buddy->getCvterm([
      'cv.name' => 'local',
      'cvterm.name' => 'analysis_blast_output_iteration_hits',
    ], []);
    if (count($cvterm_records) != 1) {
      $this->logger->error("T_blastXML_load: Cannot find the \"local:analysis_blast_output_iteration_hits\" cv term.");
      return FALSE;
    }
    $type_id = $cvterm_records[0]->getValue('cvterm.cvterm_id');
    self::debugMsg('cvterm_id retrieved for analysis_blast_output_iteration_hits', $type_id);

    // Retrieve the blast database object.
    $query = $this->connection->select('1:db', 'D');
    $query->fields('D');
    $query->condition('D.db_id', $blastdb_id, '=');
    $blastdb_object = $query->execute()->fetchObject();
    if (!$blastdb_object) {
      throw new \Exception("Error, could not retrieve blast database from db_id=$blastdb_id");
    }

    // Retrieve the analysis object.
    $query = $this->connection->select('1:analysis', 'A');
    $query->fields('A');
    $query->condition('A.analysis_id', $analysis_id, '=');
    $analysis_object = $query->execute()->fetchObject();

    // Validate readability of the XML file as the job runner
    // may not have the same access as the web server.
    if (!is_readable($blastfile)) {
      $this->logger->error("T_blastXML_load: Could not open the XML file \"$blastfile\". Check that the file exists and that permissions are correct.");
      return FALSE;
    }

    // If the file is a set of concatenated files then this will split
    // them so that we can process each one separately.
    $this->splitXml($blastfile);
    if (count($this->temporary_files) > 1) {
      $this->setTotalItems(count($this->temporary_files));
    }
    foreach ($this->temporary_files as $file) {
      $this->logger->notice('T_blastXML_load: Parsing file "' . $file . '" from "' . $blastfile . '"');

      // Open the file and iterate through the nodes until we
      // get to the BlastOutput_iterations section.
      $blastoutput = new \XMLReader();
      $blastoutput->open($file);
      while ($blastoutput->read()) {
        if ($blastoutput->nodeType == \XMLReader::ELEMENT) {
          if (strcmp($blastoutput->name, 'BlastOutput_iterations') == 0) {
            // Iterate through each Iteration (without descending into the
            // subtree) to count the number of iterations in the file.
            while ($blastoutput->read()) {
              if ($blastoutput->nodeType == \XMLReader::ELEMENT) {
                // This should be the <Iteration> tag.
                $success = $this->handleIteration($blastoutput, $analysis_object, $blastdb_object, $blastfile,
                  $no_parsed, $blastfile_ext, $query_re, $query_type_id, $query_uniquename,
                  $search_keywords, $type_id);
                if (!$success) {
                  return FALSE;
                }
                $this->addItemsHandled(1);
              }
            }
          }
        }
      }
    }
    return TRUE;
  }

  /**
   * Splits a multi-result xml file into individual temporary files.
   *
   * The number of temporary files created will match the number of
   * <BlastOutput> sections. There may be one or several.
   *
   * @param string $blastfile
   *   A blast XML file name containing one or more <BlastOutput> elements.
   *
   * @return bool
   *   TRUE for success, FALSE for error.
   *   The file system real paths to the temporary files are stored
   *   in the class variable $this->temporary_files.
   */
  protected function splitXml(string $blastfile): bool {
    $this->cleanFile();
    $out_fh = NULL;

    // @todo use $this->tripalFopen() to support .gz files
    // once PR #2610 is merged.
    $in_fh = fopen($blastfile, "r");
    while (!feof($in_fh)) {
      $line = fgets($in_fh);
      // This skips blank lines.
      if (trim($line)) {
        if (!$out_fh) {
          $temp_name = 'temporary://tripal_analysis_blast_temp_' . getmypid() . '_' . count($this->temporary_files) . '.xml';
          $real_path = $this->file_system->realpath($temp_name);
          $this->temporary_files[] = $real_path;
          $out_fh = fopen($real_path, 'w');
        }
        fwrite($out_fh, $line . "\n");
      }
      // If the line ended a set of blast output XML then
      // close the current temporary file.
      if (preg_match("/<\/BlastOutput>/", $line)) {
        fclose($out_fh);
        $out_fh = NULL;
      }
    }
    fclose($in_fh);
    if (!$this->temporary_files || $out_fh) {
      $this->logger->error('T_blastXML_load: The file "' . $blastfile . '" does not contain valid blast XML');
      if ($out_fh) {
        fclose($out_fh);
      }
      $this->cleanFile();
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Removes any temporary files created during import.
   *
   * @todo can remove as the parent class defines this function after PR #2610.
   *
   * @return void
   *   No return value.
   */
  public function cleanFile() {
    foreach ($this->temporary_files as $temporary_file) {
      if (file_exists($temporary_file)) {
        unlink($temporary_file);
      }
    }
    $this->temporary_files = [];
  }

  /**
   * Process one <Iteration> element.
   *
   * @param object $blastoutput
   *   An XMLReader object holding blast output.
   * @param object $analysis_object
   *   A record from chado holding one analysis.
   * @param object $blastdb_object
   *   A record from chado holding one db.
   * @param string $blastfile
   *   A single blast XML file.
   * @param string $no_parsed
   *   The number of hits to keep.
   * @param string $blastfile_ext
   *   If the $blastfile argument is a directory path rather than a file then
   *   this function will look for files with the extension provided.
   * @param string $query_re
   *   The regular expression that can uniquely identify the query name.
   *   This parameter is required if the feature name is not the
   *   first word in the blast query name.
   * @param int|string $query_type_id
   *   The feature type (e.g. 'gene', 'mRNA', 'contig') of the query. It must
   *   be a valid Sequence Ontology term. Empty string if not supplied.
   * @param int $query_uniquename
   *   If 1, match to the feature uniquename. If 0, match to the feature name.
   * @param string $search_keywords
   *   The list of fields to extract from the blast results and store as
   *   a separate entry in the analysisfeatureprop table. The list should be
   *   a single string with elements separated with a bar '|'. The valid values
   *   include: 'blast_match_name', 'blast_match_description',
   *   'blast_match_organism', 'blast_match_accession', 'blast_database',
   *   'blast_evalue', 'blast_score'.
   * @param int $type_id
   *   The cvterm_id for analysis_blast_output_iteration_hits.
   *
   * @return bool
   *   TRUE for success or FALSE for error.
   */
  protected function handleIteration(
    object $blastoutput,
    object $analysis_object,
    object $blastdb_object,
    string $blastfile,
    string $no_parsed,
    string $blastfile_ext,
    string $query_re,
    int|string $query_type_id,
    int $query_uniquename,
    string $search_keywords,
    int $type_id,
  ): bool {

    self::debugMsg('handleIteration');
    $feature_id = 0;
    $analysisfeature_id = 0;
    $iteration_tags_xml = '';
    $num_hits = 1;

    // Iterate though the child nodes of the <Iteration> tag.
    while ($blastoutput->read()) {
      // If we've hit the closing tag (</Iteration>) then return.
      if ($blastoutput->nodeType == \XMLReader::END_ELEMENT) {
        if (strcmp($blastoutput->name, 'Iteration') == 0) {
          return TRUE;
        }
      }
      // Act based on the type of element.
      if ($blastoutput->nodeType == \XMLReader::ELEMENT) {
        $tag_name = $blastoutput->name;
        $blastoutput->read();
        $value = $blastoutput->value;

        switch ($tag_name) {

          // If the node is <Iteration_query-def>.
          case 'Iteration_query-def':

            $iteration_tags_xml .= "  <$tag_name>$value</$tag_name>\n";

            // If the user provided a query RE to extract the feature name
            // then use that now.
            if ($query_re and preg_match($query_re, $value, $matches)) {
              $feature = $matches[1];
              self::debugMsg('Iteration_query-def, retrieved feature using user regex ' . $query_re . ' from ' . $value, $feature);
            }
            // If not a query RE or match then use the default word before
            // a space as the feature name.
            elseif (preg_match('/^(.*?)\s.*$/', $value, $matches)) {
              $feature = $matches[1];
              self::debugMsg('Iteration_query-def, retrieved feature using default regex /^(.*?)\s.*$/ from ' . $value, $feature);
            }
            // If no match up to the first space then just use the entire
            // string.
            else {
              $feature = $value;
              self::debugMsg('Iteration_query-def, no regex match for feature, use entire value', $feature);
            }

            if (!$feature and $query_re) {
              $this->logger->error("T_blastXML_load: Cannot find feature in '$value' using the " .
                "regular expression: $query_re");
              return FALSE;
            }

            // Now find the feature in chado.
            $query = $this->connection->select('1:feature', 'F');
            $query->addField('F', 'feature_id', 'feature_id');
            $suffix = '';
            if ($query_uniquename) {
              $query->condition('F.uniquename', $feature, '=');
              $suffix .= ' in the "uniquename" column';
            }
            else {
              $query->condition('F.name', $feature, '=');
              $suffix .= ' in the "name" column';
            }
            if ($query_type_id) {
              $query->condition('F.type_id', $query_type_id, '=');
              $suffix .= " using type_id $query_type_id";
            }
            $feature_arr = $query->execute()->fetchAll();
            if (!$feature_arr) {
              $this->logger->error("T_blastXML_load: Database query failed when searching for feature \"$value\"$suffix.");
              return FALSE;
            }
            if (count($feature_arr) > 1) {
              $this->logger->error("T_blastXML_load: Ambiguous: Feature \"$feature\" matches more than one feature$suffix and is being skipped");
              continue 2;
            }
            // @todo this one never happens? Caught above.
            if (count($feature_arr) == 0) {
              $this->logger->error("T_blastXML_load: Failed: Feature \"$feature\" cannot find a matching feature in the database$suffix.");
              continue 2;
            }
            $feature_id = $feature_arr[0]->feature_id;
            self::debugMsg('Iteration_query-def, looked up feature_id for feature ' . $feature, $feature_id);
            break;

          // If the node is <Iteration_hits>.
          case 'Iteration_hits':
            if (!$feature_id) {
              $this->logger->error("T_blastXML_load: Cannot add blast results as feature_id is missing.");
              continue 2;
            }
            // We are going to store the XML in the analysisfeatureprop
            // table so we need to rebuild it.
            $xml_content = "<Iteration>\n" . $iteration_tags_xml . "    <$tag_name>\n";

            // Iterate through each of the <Hit> tags, extract the XML,
            // and add to our $xml_content.
            while ($blastoutput->next()) {

              // If we've reached the node </Iteration> then break out
              // of the while loop.
              if ($blastoutput->nodeType == \XMLReader::END_ELEMENT) {
                if (strcmp($blastoutput->name, 'Iteration_hits') == 0) {
                  break;
                }
              }
              // For each hit, just get the contents as a block of XML. We'll
              // store it as XML in the analysisfeatureprop table.
              if ($blastoutput->nodeType == \XMLReader::ELEMENT) {
                if (strcmp($blastoutput->name, 'Hit') == 0) {
                  // Parse only the hits requested to parse.
                  if ($no_parsed == 0 or $num_hits <= $no_parsed) {
                    // Don't need ending \n as it's included in readInnerXML().
                    $xml_content .= "<Hit>";
                    $xml_content .= $blastoutput->readInnerXML();
                    // Don't need spacing before tag as it's included
                    // in readInnerXML().
                    $xml_content .= "</Hit>\n";
                    $this->statistics['hits']++;
                  }
                }
                $num_hits++;
              }
            }
            $xml_content .= "\n  </$tag_name>\n</Iteration>";

            // Make sure this iteration doesn't already exist in
            // analysisfeatureprop. If it does, update instead of insert.
            $sql = "SELECT AFP.analysisfeature_id, AFP.analysisfeatureprop_id
            FROM {1:analysisfeatureprop} AFP
              INNER JOIN {1:analysisfeature} AF ON AF.analysisfeature_id = AFP.analysisfeature_id
            WHERE feature_id = :feature_id AND analysis_id = :analysis_id AND type_id = :type_id";
            $results = $this->connection->query($sql, [
              ':feature_id' => $feature_id,
              ':analysis_id' => $analysis_object->analysis_id,
              ':type_id' => $type_id,
            ]);
            $analysisfeatureprop = $results->fetchObject();

            // If the analysis feature already exists then get that record.
            $query = $this->connection->select('1:analysisfeature', 'AF');
            $query->addField('AF', 'analysisfeature_id', 'analysisfeature_id');
            $query->condition('AF.feature_id', $feature_id, '=');
            $query->condition('AF.analysis_id', $analysis_object->analysis_id, '=');
            $analysisfeature_id = $query->execute()->fetchField();
            if (!$analysisfeature_id) {
              $query = $this->connection->insert('1:analysisfeature');
              $query->fields(['feature_id' => $feature_id, 'analysis_id' => $analysis_object->analysis_id]);
              $analysisfeature_id = $query->execute();
              if (!$analysisfeature_id) {
                $this->logger->error("T_blastXML_load: Cannot add analysis feature record for $feature.");
                continue 2;
              }
              self::debugMsg('Iteration_hits, inserted analysisfeature_id', $analysisfeature_id);
            }
            else {
              self::debugMsg('Iteration_hits, existing analysisfeature_id', $analysisfeature_id);
            }

            // If the analysisfeatureprop record exists then update it.
            if ($analysisfeatureprop) {
              $sql = "UPDATE {1:analysisfeatureprop}
              SET value = :xml_content
              WHERE analysisfeatureprop_id = :analysisfeatureprop_id";
              $success = $this->connection->query($sql, [
                ':xml_content' => $xml_content,
                'analysisfeatureprop_id' => $analysisfeatureprop->analysisfeatureprop_id,
              ]);
              self::debugMsg('Iteration_hits, updated analysisfeatureprop record for analysisfeatureprop_id', $analysisfeatureprop->analysisfeatureprop_id);
              if (!$success) {
                $this->logger->error("T_blastXML_load: Cannot update analysis feature property record for $feature.");
                continue 2;
              }
            }
            // If the analyisfeatureprop record doesn't exist then add it.
            else {
              // Add the analysisfeatureprop record.
              $values = [
                'analysisfeature_id' => $analysisfeature_id,
                'type_id' => $type_id,
                'value' => $xml_content,
                'rank' => 0,
              ];
              $query = $this->connection->insert('1:analysisfeatureprop');
              $query->fields($values);
              $analysisfeatureprop_id = $query->execute();
              self::debugMsg('Iteration_hits, added analysisfeatureprop record for analysisfeatureprop_id', $analysisfeatureprop_id);
              if (!$analysisfeatureprop_id) {
                $this->logger->error("T_blastXML_load: Cannot add analysis feature property record.");
                continue 2;
              }
            }
            // If the user wants to store the keywords then do so.
            // @todo currently search_keywords is hardcoded as "1".
            if ($search_keywords) {

              // Remove any existing entries. we'll replace them.
              self::debugMsg('removing existing blast_hit_data records for analysis_feature_id', $analysisfeature_id);
              $query = $this->connection->delete('1:blast_hit_data');
              $query->condition('analysisfeature_id', $analysisfeature_id, '=');
              $query->execute();

              // Get the blast object.
              $blast_obj = self::getResultObject($this->connection, $xml_content, $blastdb_object, $feature_id, $analysis_object);

              // Iterate through the hits and add the records to the
              // blast_hit_data table.
              for ($i = 0; $i < $blast_obj->number_hits; $i++) {
                // Add the organism to the blast_organisms table, but
                // first check to make sure it doesn't already exist.
                // Note that this is not connected to chado.organism_id.
                $blast_org_name = $blast_obj->hits_array[$i]['hit_organism'];
                if ($blast_org_name) {
                  $query = $this->connection->select('1:blast_organisms', 'O');
                  $query->addField('O', 'blast_org_id', 'blast_org_id');
                  $query->condition('O.blast_org_name', $blast_org_name, '=');
                  $blast_org_id = $query->execute()->fetchField();
                  // If this organism doesn't exist then add it.
                  if (!$blast_org_id) {
                    self::debugMsg('inserting new organism into blast_organisms table', $blast_org_name);
                    $query = $this->connection->insert('1:blast_organisms');
                    $query->fields(['blast_org_name' => $blast_org_name]);
                    $blast_org_id = $query->execute();
                    if (!$blast_org_id) {
                      $this->logger->error("T_blastXML_load: Failed to add blast organism: '$blast_org_name'");
                      return FALSE;
                    }
                  }
                }

                $values = [
                  'analysisfeature_id' => $analysisfeature_id,
                  'analysis_id' => $analysis_object->analysis_id,
                  'feature_id' => $feature_id,
                  'db_id' => $blastdb_object->db_id,
                  'hit_num' => $i + 1,
                  'hit_name' => $blast_obj->hits_array[$i]['hit_name'],
                  'hit_url' => $blast_obj->hits_array[$i]['hit_url'],
                  'hit_description' => $blast_obj->hits_array[$i]['description'],
                  'hit_organism' => $blast_org_name,
                  'blast_org_id' => $blast_org_id,
                  'hit_accession' => $blast_obj->hits_array[$i]['accession'],
                  'hit_best_eval' => $blast_obj->hits_array[$i]['best_evalue'],
                  'hit_best_score' => $blast_obj->hits_array[$i]['best_score'],
                  'hit_pid' => $blast_obj->hits_array[$i]['percent_identity'],
                ];
                // Full debug only on the first hit to reduce amount of output.
                if ($i == 0) {
                  self::debugMsg('inserting into blast_hit_data table hit # ' . ($i + 1), $values);
                }
                else {
                  self::debugMsg('inserting into blast_hit_data table hit # ' . ($i + 1));
                }
                $query = $this->connection->insert('1:blast_hit_data');
                $query->fields($values);
                // Because this table has no primary key, we have no return
                // value to check. Catch any exception instead.
                try {
                  $query->execute();
                }
                catch (\Throwable $e) {
                  $this->logger->error("T_blastXML_load: Failed to add keywords for searching: '$feature': " . $e->getMessage());
                  return FALSE;
                }
              }
            } // end if ($search_keywords) ...
            break;

          default:
            $iteration_tags_xml .= "  <$tag_name>$value</$tag_name>\n";
            break;
        }
      }
    }
    return FALSE;
  }

  /**
   * Parses the BLAST XML for a single iteration (feature matches).
   *
   * An object is returned containing the results.
   *
   * This function is static because it is also called from the callback
   * for the field type ChadoBlastResultsTypeDefault.
   *
   * @param Drupal\tripal_chado\Database\ChadoConnection $chado_connection
   *   The chado connection used to query chado.
   * @param string $xml_string
   *   The XML results for a single iteration. The XML should begin with the
   *   <Iteration> tag.
   * @param object $db
   *   An instantiated object containing the database record of the database
   *   the features were blasted against.
   * @param string $feature_id
   *   The feature ID to which this blast XML belongs.
   * @param object $analysis
   *   An instantiated object containing the analysis record of the blast
   *   analysis.
   *
   * @return object|null
   *   An object with the following fields:
   *
   *      Incoming arguments:
   *        $blast_obj->analysis     (the analysis object)
   *        $blast_obj->db           (the database object)
   *        $blast_obj->max          (the maximum number of hits)
   *        $blast_obj->feature_id   (the feature ID of this match)
   *
   *      Meta Information about the results
   *        $blast_obj->xml_tag      (the feature name)
   *        $blast_obj->number_hits  (the number of hits in the array)
   *        $blast_obj->title        (the database name, or analysis if
   *                                  no dbname)
   *
   *      The hits array. The variable $i indicates an index variable
   *      that needs to be used for accessing the hits.
   *        $blast_obj->hits_array
   *        $blast_obj->hits_array[$i]['arrowr_url']
   *        $blast_obj->hits_array[$i]['accession']
   *        $blast_obj->hits_array[$i]['hit_name']
   *        $blast_obj->hits_array[$i]['hit_url']
   *        $blast_obj->hits_array[$i]['best_evalue']
   *        $blast_obj->hits_array[$i]['best_score']
   *        $blast_obj->hits_array[$i]['percent_identity']
   *        $blast_obj->hits_array[$i]['description']
   *
   *      The HSPs for a given hit. The variable $j indicates an index
   *      variable that needs to be used for accessing the HSPs.
   *        $blast_obj->hits_array[$i]['hsp'][$j]['query_frame']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['hsp_num']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['bit_score']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['score']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['evalue']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['query_frame']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['qseq']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['midline']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['hseq']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['hit_from']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['hit_to']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['identity']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['align_len']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['positive']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['query_from']
   *        $blast_obj->hits_array[$i]['hsp'][$j]['query_to'].
   */
  public static function getResultObject(
    ChadoConnection $chado_connection,
    string $xml_string,
    object $db,
    string $feature_id,
    object $analysis,
  ): ?object {
    // Initialize the object that we will return.
    $blast_object = new \stdClass();
    $blast_object->xml = $xml_string;

    // Get the parser using db_id.
    // This parser is cached in a class variable.
    if (array_key_exists($db->db_id, self::$parsers)) {
      $parser = self::$parsers[$db->db_id];
    }
    else {
      // Static function so no service injection.
      $drupal_connection = \Drupal::service('database');
      $query = $drupal_connection->select('tripal_analysis_blast', 'T');
      $query->condition('T.db_id', $db->db_id, '=');
      $query->fields('T', []);
      $parser = $query->execute()->fetchObject();
      self::$parsers[$db->db_id] = $parser;
      self::debugMsg('Retrieved parser for db_id=' . $db->db_id, $parser);
    }

    // Initialize default regex and variable values.
    $hit_info = [
      'regex_hit_id' => '/^Hit_id::(.*?)\s.*$/',
      'hit_id' => '',
      'regex_hit_accession' => '/^Hit_id::(.*?)\s.*$/',
      'accession' => '',
      'regex_hit_def' => '/^Hit_id::.*?\s(.*)$/',
      'hit_def' => '',
      'regex_hit_organism' => '',
      'hit_organism' => '',
      'db_organism' => '',
    ];
    $db_name = '';
    $is_genbank = '';

    // Set defaults.
    if ($parser) {
      $hit_info['regex_hit_id'] = $parser->regex_hit_id;
      $hit_info['regex_hit_accession'] = $parser->regex_hit_accession;
      $hit_info['regex_hit_def'] = $parser->regex_hit_def;
      $hit_info['regex_hit_organism'] = $parser->regex_hit_organism;
      // @todo this will be of the format "Genus species (123)".
      $hit_info['db_organism'] = $parser->hit_organism;

      $db_name = $parser->displayname;
      $is_genbank = $parser->genbank_style;
    }

    // Get analysis information.
    $blast_object->analysis = $analysis;
    $db->displayname = $db_name;
    $blast_object->db = $db;
    if (!$db_name) {
      $blast_object->title = $analysis->name;
    }
    else {
      $blast_object->title = $db_name;
    }

    // Load the XML. This XML is an portion of the original XML
    // file with only a single iteration. An iteration is
    // essentially all the hits for a single query sequence.
    $xml = new \XMLReader();
    $xml->xml($xml_string);

    // Iterate though the child nodes of the <Iteration> tag.
    while ($xml->read()) {
      // If we've hit the closing tag (</Iteration>) then return.
      if ($xml->nodeType == \XMLReader::END_ELEMENT) {
        if (strcmp($xml->name, 'Iteration') == 0) {
          // we're done.
          return NULL;
        }
      }

      // If this is the start of an iteration element.
      if ($xml->nodeType == \XMLReader::ELEMENT) {
        $iteration_element_name = $xml->name;
        $xml->read();
        $iteration_element_value = $xml->value;

        switch ($iteration_element_name) {
          case 'Iteration_query-def':
            $blast_object->xml_tag = $iteration_element_value;
            break;

          case 'Iteration_hits':
            $blast_object->xml_tag = $iteration_element_value;

            // Add the links for updating blast info using Ajax.
            $blast_object->feature_id = $feature_id;

            // Initalize hit variables.
            $hits_array = [];
            $hit_count = 0;
            $number_hits = 0;
            $hit_info['accession'] = '';
            $hit_info['hit_name'] = '';
            $hit_info['description'] = '';
            $hit_info['hit_organism'] = 'Unknown';

            // Initalize hsp variables.
            $hsp_array = [];
            $counter = 0;
            $best_evalue = 0;
            $best_score = 0;
            $best_identity = 0;
            $best_len = 0;

            // Iterate through hits.
            while ($xml->read()) {

              // If we're at the begining of the hit then reset variables.
              if ($xml->nodeType == \XMLReader::ELEMENT) {
                if (strcmp($xml->name, 'Hit') == 0) {
                  $hsp_array = [];
                  $counter = 0;
                  $best_evalue = 0;
                  $best_score = 0;
                  $best_identity = 0;
                  $best_len = 0;
                  $hit_info['accession'] = '';
                  $hit_info['hit_name'] = '';
                  $hit_info['description'] = '';
                  $hit_info['hit_organism'] = 'Unknown';
                }
              }

              // If we're at the beginning of any other element
              // then collect data.
              if ($xml->nodeType == \XMLReader::ELEMENT) {
                $hit_element_name = $xml->name;
                $xml->read();
                $hit_element_value = $xml->value;

                // In NCBI BLAST XML output (-outfmt 5), <Hit_id> stores the
                // database sequence identifier, while <Hit_def> stores the
                // sequence description (or the full FASTA header when custom
                // databases are built without -parse_seqids).
                // Example of SwissProt hit:
                // <Hit_id>sp|P51139|MSK3_MEDSA</Hit_id>
                // <Hit_def>Glycogen synthase kinase-3 homolog MsK-3
                //   OS=Medicago sativa OX=3879 GN=MSK-3 PE=2 SV=2</Hit_def>
                // <Hit_accession>P51139</Hit_accession>
                switch ($hit_element_name) {
                  case 'Hit_id':
                    // If parsing "name, acc, desc" from three tags (1/3)
                    if ($is_genbank) {
                      $hit_info['hit_name'] = $hit_element_value;
                    }
                    else {
                      self::checkForRegex($hit_element_name, $hit_element_value, $hit_info);
                    }
                    break;

                  case 'Hit_def':
                    if ($is_genbank) {
                      $hit_info['description'] = $hit_element_value;
                      // Look for the organism in the definition.
                      $hit_organism = preg_replace('/^.*\[(.*?)\].*$/', "$1", $hit_element_value, 1, $count);
                      if ($count == 0) {
                        $hit_organism = 'Unknown';
                      }
                    }
                    else {
                      if ($hit_element_value != 'No definition line') {
                        self::checkForRegex($hit_element_name, $hit_element_value, $hit_info);
                      }
                    }
                    break;

                  case 'Hit_accession':
                    // If parsing "name, acc, desc" from three tags (3/3)
                    if ($is_genbank) {
                      $hti_info['accession'] = $hit_element_value;
                    }
                    else {
                      self::checkForRegex($hit_element_name, $hit_element_value, $hit_info);
                    }
                    break;

                  case 'Hit_hsps':
                    // Iterate through the HSP children.
                    while ($xml->read()) {

                      // If we're at the beginning of a new element
                      // then collect data.
                      if ($xml->nodeType == \XMLReader::ELEMENT) {
                        $hsp_element_name = $xml->name;
                        $xml->read();
                        $hsp_info = $xml->value;
                        switch ($hsp_element_name) {
                          case 'Hsp_num':
                            $hsp_num = $hsp_info;
                            break;

                          case 'Hsp_bit-score':
                            $hsp_bit_score = $hsp_info;
                            break;

                          case 'Hsp_score':
                            $hsp_score = $hsp_info;
                            // Use the first score for this set of HSPs
                            // as the best score. This get's shown as
                            // info for the overall match.
                            if (!$best_score) {
                              $best_score = $hsp_score;
                            }
                            break;

                          case 'Hsp_evalue':
                            $hsp_evalue = $hsp_info;
                            // Use the first evalue for this set of HSPs
                            // as the best evalue. This get's shown as
                            // info for the overall match.
                            if (!$best_evalue) {
                              $best_evalue = $hsp_evalue;
                            }
                            break;

                          case 'Hsp_query-from':
                            $hsp_query_from = $hsp_info;
                            break;

                          case 'Hsp_query-to':
                            $hsp_query_to = $hsp_info;
                            break;

                          case 'Hsp_hit-from':
                            $hsp_hit_from = $hsp_info;
                            break;

                          case 'Hsp_hit-to':
                            $hsp_hit_to = $hsp_info;
                            break;

                          case 'Hsp_query-frame':
                            $hsp_query_frame = $hsp_info;
                            break;

                          case 'Hsp_identity':
                            $hsp_identity = $hsp_info;
                            // Use the first evalue for this set of HSPs
                            // as the best evalue. This get's shown as
                            // info for the overall match.
                            if (!$best_identity) {
                              $best_identity = $hsp_identity;
                            }
                            break;

                          case 'Hsp_positive':
                            $hsp_positive = $hsp_info;
                            break;

                          case 'Hsp_align-len':
                            $hsp_align_len = $hsp_info;
                            // Use the first evalue for this set of HSPs
                            // as the best evalue. This get's shown as
                            // info for the overall match.
                            if (!$best_len) {
                              $best_len = $hsp_align_len;
                            }
                            break;

                          case 'Hsp_qseq':
                            $hsp_qseq = $hsp_info;
                            break;

                          case 'Hsp_hseq':
                            $hsp_hseq = $hsp_info;
                            break;

                          case 'Hsp_midline':
                            $hsp_midline = $hsp_info;
                            break;
                        }
                        // End switch ($hsp_element_name) { ...
                      }
                      // End if ($xml->nodeType == \XMLReader::ELEMENT) { ...
                      // If we're at the end of the HSP then set the values
                      // that we gather through previous iterations in this
                      // while loop.
                      if ($xml->nodeType == \XMLReader::END_ELEMENT) {
                        if (strcmp($xml->name, 'Hsp') == 0) {
                          $hsp_content = [];
                          $hsp_content['hsp_num'] = $hsp_num;
                          $hsp_content['bit_score'] = $hsp_bit_score;
                          $hsp_content['score'] = $hsp_score;
                          $hsp_content['evalue'] = $hsp_evalue;
                          $hsp_content['query_frame'] = $hsp_query_frame;
                          $hsp_content['qseq'] = $hsp_qseq;
                          $hsp_content['midline'] = $hsp_midline;
                          $hsp_content['hseq'] = $hsp_hseq;
                          $hsp_content['hit_from'] = $hsp_hit_from;
                          $hsp_content['hit_to'] = $hsp_hit_to;
                          $hsp_content['identity'] = $hsp_identity;
                          $hsp_content['align_len'] = $hsp_align_len;
                          $hsp_content['positive'] = $hsp_positive;
                          $hsp_content['query_from'] = $hsp_query_from;
                          $hsp_content['query_to'] = $hsp_query_to;
                          $hsp_array[$counter] = $hsp_content;
                          $counter++;
                        }

                        // If we're at the end of the <Hit_hsps> element then
                        // break out of this while loop.
                        if (strcmp($xml->name, 'Hit_hsps') == 0) {
                          break;
                        }
                      }
                      // End if
                      // ($xml->nodeType == \XMLReader::END_ELEMENT) { ...
                    }
                    // End while ($xml->read()) { ...
                    break;
                }
                // End switch ($hit_element_name) { ...
              }
              // End if ($xml->nodeType == \XMLReader::ELEMENT) { ...
              // If we're at the end of the <Hit> then add this hit to the
              // hits_array.
              if ($xml->nodeType == \XMLReader::END_ELEMENT) {
                if (strcmp($xml->name, 'Hit') == 0) {

                  $number_hits++;
                  $hits_array[$hit_count]['accession'] = $hit_info['accession'];
                  $hits_array[$hit_count]['hit_organism'] = $hit_info['hit_organism'];
                  $hits_array[$hit_count]['hit_name'] = $hit_info['hit_name'];

                  if ($hit_info['accession'] && $db->urlprefix) {
                    // Replace {accession} placeholder with accession if this
                    // placeholder is present, otherwise append the accession
                    // to the url.
                    $hit_url = $db->urlprefix;
                    if (!preg_replace('/{accession}/', $hit_info['accession'], $hit_url)) {
                      $hit_url .= $hit_info['accession'];
                    }
                    $hits_array[$hit_count]['hit_url'] = $hit_url;
                  }
                  else {
                    // Test if this is another feature in the database.
                    $sql = "SELECT feature_id FROM {1:feature} WHERE uniquename = :uniquename";
                    $hit_feature_id = $chado_connection->query($sql, [':uniquename' => $hit_info['hit_name']])->fetchField();
                    // If it is, add link to that feature.
                    if ($hit_feature_id) {
                      // @todo check this, seems odd.
                      $hits_array[$hit_count]['hit_url'] = "ID$hit_feature_id";
                    }
                    else {
                      $hits_array[$hit_count]['hit_url'] = NULL;
                    }
                  }

                  $hits_array[$hit_count]['best_evalue'] = $best_evalue;
                  $hits_array[$hit_count]['best_score'] = $best_score;

                  if (!empty($best_len)) {
                    $percent_identity = number_format($best_identity / $best_len * 100, 2);
                    $hits_array[$hit_count]['percent_identity'] = $percent_identity;
                  }

                  $hits_array[$hit_count]['description'] = $hit_info['description'];

                  // If there is at least one HSP.
                  if (isset($hsp_array[0]['query_frame'])) {
                    $hits_array[$hit_count]['hsp'] = $hsp_array;
                  }
                  else {
                    $hits_array[$hit_count]['hsp'] = [];
                  }

                  $hit_count++;
                }
                // End if (strcmp($xml->name, 'Hit') == 0) { ...
              }
              // End if ($xml->nodeType == \XMLReader::END_ELEMENT) ...
            }
            // End while ($xml->read()) { ...
            // End case 'Iteration_hits': ...
            break;

        }
        // End switch ($tag_name) { ...
      }
      // End if ($xml->nodeType == \XMLReader::ELEMENT) { ...
    }
    // End while ($xml->read()) { ...
    $blast_object->number_hits = $number_hits;
    $blast_object->hits_array = $hits_array;
    return $blast_object;
  }

  /**
   * Evaluates an xml element for regex pattern matches.
   *
   * @param string $element
   *   Xml element type, either 'Hit_id', 'Hit_def', or 'Hit_accession'.
   * @param string $value
   *   Value of the xml element.
   * @param array &$hit_info
   *   Array with regex strings and extracted values.
   *
   * @return void
   *   No return value, modifies &$hit_info.
   */
  protected static function checkForRegex(string $element, string $value, array &$hit_info): void {
    // The list of items to check: regex => variable.
    $to_check = [
      'regex_hit_accession' => 'accession',
      'regex_hit_id' => 'hit_name',
      'regex_hit_def' => 'description',
      'regex_hit_organism' => 'hit_organism',
    ];
    // Including the element here as a prefix allows the regex to be
    // made specific for a specific xml element.
    $keyed_value = $element . '::' . $value;
    // Earlier form validation guarantees that all regex strings
    // include a capture in parentheses.
    foreach ($to_check as $regex_id => $variable) {
      if ($hit_info[$regex_id] && preg_match($hit_info[$regex_id], $keyed_value, $matches)) {
        $hit_info[$variable] = $matches[1];
      }
    }
  }

  /**
   * Prints debug messages if debug flag is set.
   *
   * This function is static so that we can call it from
   * static function getResultObject().
   *
   * @param string $message
   *   A message to give context to the variable.
   * @param mixed $variable
   *   An optional variable to print with print_r.
   *
   * @return void
   *   No return value.
   */
  protected static function debugMsg(string $message, mixed $variable = '*omitted*'): void {
    if (self::$debug) {
      // The $variable parameter can be omitted.
      if (is_string($variable) && $variable == '*omitted*') {
        $output = '';
      }
      else {
        // I prefer var_dump over print_r for this because
        // it includes variable type.
        ob_start();
        var_dump($variable);
        $output = ': ' . rtrim(ob_get_clean());
      }
      // Static function so no service injection.
      $logger = \Drupal::service('tripal.logger');
      $logger->info('T_blastXML_debug: ' . $message . $output);
    }
  }

  /**
   * Removes all blast results associated with a particular analysis.
   *
   * This involves removing items in the blast_hit_data and
   * analysisfeatureprop tables. This latter table is linked through
   * the analysisfeature table.
   *
   * @param int $analysis_id
   *   Will remove blast records associated with this analysis.
   *
   * @return void
   *   No return value. Results returned as logger messages.
   */
  protected function handleUnload(int $analysis_id): void {
    if (!$analysis_id) {
      throw new \Exception('No analysis_id passed to handleUnload()');
    }
    $count_query = $this->connection->select('1:blast_hit_data', 'B');
    $count_query->condition('B.analysis_id', $analysis_id, '=');
    $existing_count = $count_query->countQuery()->execute()->fetchField();
    if ($existing_count) {
      $this->logger->notice('T_blastXML_unload: Removing ' . $existing_count . ' blast results');
      $delete_query_1 = $this->connection->delete('1:blast_hit_data');
      $delete_query_1->condition('analysis_id', $analysis_id, '=');
      $delete_query_1->execute();
      // Because of delete cascade, the following query will also delete
      // the analysisfeatureprop records.
      $delete_query_2 = $this->connection->delete('1:analysisfeature');
      $delete_query_2->condition('analysis_id', $analysis_id, '=');
      $delete_query_2->execute();
    }
    else {
      $this->logger->notice('T_blastXML_unload: No blast records available to remove');
    }
  }

}
