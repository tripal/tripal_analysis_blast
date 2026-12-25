<?php

namespace Drupal\tripal_analysis_blast\Form;

use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\tripal_analysis_blast\Services\TripalAnalysisBlastRebuildService;
use Drupal\tripal_chado\Controller\ChadoOrganismFormElementController;
use Drupal\tripal_chado\Database\ChadoConnection;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Defines TripalAnalysisBlastFieldInstallationForm class.
 *
 * Constructs admin pages field installation page.
 * Page is laid out in tabs/task.
 *
 * @see tripal_analysis_blast.links.tasks.yml
 */
class TripalAnalysisBlastFieldInstallationForm extends FormBase {

  /**
   * The tripal_analysis_blast rebuild service.
   *
   * @var Drupal\tripal_analysis_blast\Services\TripalAnalysisBlastRebuildService
   */
  protected TripalAnalysisBlastRebuildService $rebuild_service;

  /**
   * Constructs a TripalAnalysisBlastConfigurationForm.
   *
   * @param Drupal\tripal_analysis_blast\Services\TripalAnalysisBlastRebuildService $rebuild_service
   *   The rebuild service of this module.
   */
  public function __construct(
    TripalAnalysisBlastRebuildService $rebuild_service,
  ) {
    $this->rebuild_service = $rebuild_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('tripal_analysis_blast.rebuild_service'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'tripal_analysis_blast_field_installation';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {

    // This form consists of basically a single button.
    $form['description'] = [
      '#markup' => '<p>' .
          $this->t('This tool allows you to easily install the Blast Results field
          defined by this module on any content types that do not yet have this field
          available. Content types that support this field are those based on the
          chado.feature table, for example "Gene" or "mRNA".') .
          '</p>',
    ];
    $form['install'] = [
      '#type' => 'submit',
      '#value' => $this->t('Install Fields'),
      '#name' => 'submit',
    ];
    $form['cancel'] = [
      '#type' => 'submit',
      '#value' => $this->t('Cancel'),
      '#name' => 'cancel',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $trigger = $form_state->getTriggeringElement();
    $triggering_element = $trigger['#name'] ?? '';

    if ($triggering_element == 'submit') {
      $messages = $this->rebuild_service->addTripalAnalysisBlastFields();
      if ($messages) {
        foreach ($messages as $message) {
          $this->messenger()->addStatus($message);
        }
      }
      else {
        $this->messenger()->addStatus($this->t('No fields needed to be added'));
      }
    }

    // Both submit and cancel will redirect to our dashboard.
    $form_state->setRedirect('tripal_analysis_blast.dashboard');
  }

}
