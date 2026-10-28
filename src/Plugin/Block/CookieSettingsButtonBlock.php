<?php

/**
 * @file
 * "Manage Cookies" button block.
 */

namespace Drupal\penn_onetrust\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\penn_onetrust\BannerSuppressor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the university-required "Manage Cookies" footer link.
 *
 * Renders a button carrying the ot-sdk-show-settings class, which OneTrust
 * binds to open the cookie preferences panel. Hidden on hosts where the
 * banner is suppressed, since the button cannot work without OneTrust.
 *
 * @Block(
 *   id = "penn_onetrust_cookie_settings",
 *   admin_label = @Translation("Manage Cookies (OneTrust)")
 * )
 */
final class CookieSettingsButtonBlock extends BlockBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly BannerSuppressor $bannerSuppressor,
    protected readonly ConfigFactoryInterface $configFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('penn_onetrust.banner_suppressor'),
      $container->get('config.factory')
    );
  }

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
      '#placeholder' => (string) $this->configFactory->get('penn_onetrust.settings')->get('cookie_button_label'),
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
    if ($this->bannerSuppressor->isSuppressed()) {
      return [
        '#cache' => [
          'contexts' => ['url.site'],
          'tags' => ['config:penn_onetrust.settings'],
        ],
      ];
    }

    $label = trim($this->configuration['button_label']);
    if ($label === '') {
      $label = (string) $this->configFactory->get('penn_onetrust.settings')->get('cookie_button_label');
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
