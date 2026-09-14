<?php

/**
 * @file
 * "Manage Cookies" button block.
 */

namespace Drupal\penn_onetrust\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Form\FormStateInterface;

/**
 * Provides the university-required "Manage Cookies" footer link.
 *
 * Renders a button carrying the ot-sdk-show-settings class, which OneTrust
 * binds to open the cookie preferences panel.
 *
 * @Block(
 *   id = "penn_onetrust_cookie_settings",
 *   admin_label = @Translation("Manage Cookies (OneTrust)")
 * )
 */
final class CookieSettingsButtonBlock extends BlockBase {

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return ['button_label' => ''] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function blockForm($form, FormStateInterface $form_state): array {
    $form['button_label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Button label'),
      '#default_value' => $this->configuration['button_label'],
      '#placeholder' => (string) $this->config('penn_onetrust.settings')->get('cookie_button_label'),
      '#description' => $this->t('Leave empty to use the label configured in Penn OneTrust settings.'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state): void {
    $this->configuration['button_label'] = (string) $form_state->getValue('button_label');
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $label = trim($this->configuration['button_label']);
    if ($label === '') {
      $label = (string) $this->config('penn_onetrust.settings')->get('cookie_button_label');
    }
    if ($label === '') {
      $label = 'Manage Cookies';
    }

    return [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => $label,
      '#attributes' => [
        'type' => 'button',
        'class' => ['ot-sdk-show-settings'],
      ],
      '#cache' => [
        'tags' => Cache::mergeTags($this->getCacheTags(), ['config:penn_onetrust.settings']),
      ],
    ];
  }

}
