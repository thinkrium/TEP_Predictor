<?php

namespace Drupal\thinkrium_predictor\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\thinkrium_predictor\Form\PredictorForm;

class PredictorController extends ControllerBase {

  public function forecast(): array {
    return $this->formBuilder()->getForm(
      PredictorForm::class
    );
  }

}