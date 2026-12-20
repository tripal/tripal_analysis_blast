<?php

namespace Drupal\tripal_analysis_blast\Controller;

use Drupal\Core\Controller\ControllerBase;

/**
 * Defines TripalAnalysisBlastHelpController class.
 */
class TripalAnalysisBlastHelpController extends ControllerBase {

  /**
   * Returns a render-able array to create a help page.
   *
   * A list of variables (context links presented in the interface) is used
   * and is defined in the hook_theme implementation of this module.
   */
  public function help() {
    return [
      // Tripal Analysis Blast Help page theme.
      '#theme' => 'theme-tripal-analysis-blast-help',
      '#attached' => [
        'library' => ['tripal_analysis_blast/tripal-analysis-blast-admin'],
      ],
    ];
  }

}
