<?php

/**
 * @file
 * Confirmation form for rolling back one logged change.
 */

namespace Drupal\penn_onetrust\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\penn_onetrust\ActionLogger;
use Drupal\penn_onetrust\Remediator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Restores the original field value recorded in a log entry.
 */
class RollbackConfirmForm extends ConfirmFormBase {

  protected ?array $logEntry = NULL;

  public function __construct(
    protected readonly ActionLogger $actionLogger,
    protected readonly Remediator $remediator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('penn_onetrust.action_logger'),
      $container->get('penn_onetrust.remediator')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'penn_onetrust_rollback_confirm';
  }

  /**
   * Loads the log entry from the route parameter.
   *
   * @return bool
   *   TRUE when the entry exists and can be offered for rollback.
   */
  public function buildForm(array $form, FormStateInterface $form_state, int $log_id = 0): array {
    $this->logEntry = $this->actionLogger->load($log_id);
    if ($this->logEntry === NULL || $this->logEntry['action'] !== ActionLogger::ACTION_FIXED) {
      $this->messenger()->addError($this->t('Log entry #@id does not exist or cannot be rolled back.', ['@id' => $log_id]));
      return $this->redirect('penn_onetrust.report_log')->toRenderable();
    }

    $form = parent::buildForm($form, $form_state);
    $form['#attached']['library'][] = 'penn_onetrust/admin';
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    $entry = $this->logEntry;
    return $this->t('Roll back the change to @type #@id (@field)?', [
      '@type' => $entry['entity_type'],
      '@id' => $entry['entity_id'],
      '@field' => $entry['field_name'],
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    $entry = $this->logEntry;
    $original = json_decode((string) $entry['original_value'], TRUE);
    $preview = is_string($original) && mb_strlen($original) > 400
      ? mb_substr($original, 0, 400) . '…'
      : (string) $original;

    return '<p>' . $this->t('The field will be restored to its exact value before the fix was applied (applied @when by user #@uid). If the content has been edited since, the rollback will be refused to avoid overwriting those edits.', [
      '@when' => \Drupal::service('date.formatter')->format((int) $entry['created'], 'medium'),
      '@uid' => $entry['uid'],
    ]) . '</p><pre class="penn-onetrust-snippet">' . htmlspecialchars($preview) . '</pre>';
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return new Url('penn_onetrust.report_log');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Roll back');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $result = $this->remediator->rollback($this->logEntry);
    if ($result === TRUE) {
      $this->messenger()->addStatus($this->t('Rolled back log entry #@id. The restore itself is also logged.', ['@id' => $this->logEntry['lid']]));
    }
    else {
      $this->messenger()->addWarning($this->t('Could not roll back log entry #@id: @reason', [
        '@id' => $this->logEntry['lid'],
        '@reason' => $result,
      ]));
    }
    $form_state->setRedirect('penn_onetrust.report_log');
  }

}
