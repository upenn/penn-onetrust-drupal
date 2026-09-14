<?php

/**
 * @file
 * Confirmation form before applying automatic fixes site-wide.
 */

namespace Drupal\penn_onetrust\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\penn_onetrust\Batch\BatchRunner;

/**
 * Asks for explicit confirmation before the bulk remediation batch runs.
 */
class ApplyConfirmForm extends ConfirmFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'penn_onetrust_apply_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Apply automatic fixes to all content on this site?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    $results = \Drupal::service('penn_onetrust.scanner')->getStoredResults();
    $fixable = $results['totals']['status']['fixable'] ?? 0;

    $description = '<p>' . $this->t('This will process every node, custom block and media text field and rewrite:') . '</p>';
    $description .= '<ul>
      <li>' . $this->t('YouTube embeds from youtube.com to youtube-nocookie.com (path and parameters preserved)') . '</li>
      <li>' . $this->t('Vimeo embeds by adding the DNT parameter') . '</li>
    </ul>';
    $description .= '<p>' . $this->t('Google Maps, Wistia and Box embeds are <strong>never</strong> rewritten automatically; they stay on the report with manual guidance.') . '</p>';

    if ($results['kind'] !== NULL) {
      $description .= '<p>' . $this->t('Your latest scan found <strong>@count auto-fixable embed(s)</strong>. Consider running “Preview fixes” first to see the exact planned changes.', ['@count' => $fixable]) . '</p>';
    }
    $description .= '<p>' . $this->t('Every change is written to the action log with its original value and can be rolled back individually. Revisionable content also gets a new revision.') . '</p>';
    return $description;
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return new Url('penn_onetrust.report');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Apply fixes');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildForm($form, $form_state);
    $form['#attached']['library'][] = 'penn_onetrust/admin';

    $remediator = \Drupal::service('penn_onetrust.remediator');
    if (!$remediator->isAutoFixEnabled()) {
      $form['blocked'] = [
        '#markup' => '<div class="penn-onetrust-notice penn-onetrust-notice--error">' . $this->t('The module is in <strong>report-only</strong> mode, so fixes cannot be applied. Switch the mode on the <a href=":url">settings page</a> first.', [
          ':url' => Url::fromRoute('penn_onetrust.settings')->toString(),
        ]) . '</div>',
      ];
      $form['actions']['submit']['#disabled'] = TRUE;
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $entityTypes = \Drupal::service('penn_onetrust.scanner')->getApplicableEntityTypes();
    if ($entityTypes === []) {
      $this->messenger()->addWarning($this->t('There is no content to remediate on this site.'));
      $form_state->setRedirect('penn_onetrust.report');
      return;
    }
    batch_set(BatchRunner::buildApplyBatch($entityTypes));
    $form_state->setRedirect('penn_onetrust.report');
  }

}
