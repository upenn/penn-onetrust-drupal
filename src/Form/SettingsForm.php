<?php

/**
 * @file
 * Module settings form.
 */

namespace Drupal\penn_onetrust\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\penn_onetrust\BannerSuppressor;
use Drupal\penn_onetrust\ScriptInserter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configures script injection and remediation behavior.
 */
class SettingsForm extends ConfigFormBase {

  public function __construct(
    protected readonly ScriptInserter $scriptInserter,
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('penn_onetrust.script_inserter'),
      $container->get('config.factory'),
      $container->get('config.typed')
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['penn_onetrust.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'penn_onetrust_settings';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('penn_onetrust.settings');
    $form = parent::buildForm($form, $form_state);

    $form['#attached']['library'][] = 'penn_onetrust/admin';
    $form['#attributes']['class'][] = 'penn-onetrust-form';

    $guid = $this->scriptInserter->getDomainScript();
    if ($guid === '') {
      $this->messenger()->addWarning($this->t('No OneTrust domain script ID is saved yet, so the consent scripts are not being injected. The university-wide ID has been filled in below; save this form to start injecting.'));
    }
    elseif ($this->scriptInserter->isTestMode()) {
      $this->messenger()->addWarning($this->t('Test mode: the ID ends in “-test”, so OneTrust serves its test script and banner and no consent is recorded against production data. Remove “-test” from the ID below before launch.'));
    }

    $production = ScriptInserter::DEFAULT_DOMAIN_SCRIPT;
    $test = $production . ScriptInserter::TEST_SUFFIX;

    $form['scripts'] = [
      '#type' => 'details',
      '#title' => $this->t('OneTrust consent scripts'),
      '#open' => TRUE,
      '#attributes' => ['class' => ['penn-onetrust-form-section']],
    ];
    $form['scripts']['domain_script'] = [
      '#type' => 'textfield',
      '#title' => $this->t('OneTrust domain script ID'),
      '#default_value' => $guid !== '' ? $guid : $production,
      '#description' => $this->t('Pre-filled with the university-wide OneTrust ID, which every site on the upenn.edu domain shares. Change it only if OneTrust has issued your site its own ID. The module never sends it anywhere except cdn.cookielaw.org.')
        . '<br><strong>' . $this->t('Testing:') . '</strong> ' . $this->t('add <code>-test</code> to the end of the ID and save. OneTrust then serves its test script and banner, so nothing is recorded against production consent data. Remove <code>-test</code> before launch.')
        . '<br>' . $this->t('Production: <code>@production</code>', ['@production' => $production])
        . '<br>' . $this->t('Test: <code>@test</code>', ['@test' => $test]),
      '#maxlength' => 128,
    ];
    $form['scripts']['script_injection'] = [
      '#type' => 'radios',
      '#title' => $this->t('How the scripts are added to the page head'),
      '#default_value' => $config->get('script_injection'),
      '#options' => [
        'module' => $this->t('Inject with this module (recommended)'),
        'manual' => $this->t('Manual: I will paste the snippet into my theme'),
      ],
      '#description' => $this->t('<strong>Ordering guarantee and its limits:</strong> The OneTrust SDK (otSDKStub.js) should be the <em>first script</em> in the page head. In module mode, the tags are attached with the lowest weight Drupal offers, which places them before every script attached through Drupal’s pipeline on standard themes. It cannot beat scripts hard-coded in a custom html.html.twig or page template. Enable verification below (on by default) and the module will warn you in the logs and on the audit report if anything renders before the OneTrust SDK. For a hard guarantee on a heavily customized theme, use manual mode and paste the snippet before all other tags in html.html.twig.'),
    ];
    $form['scripts']['manual_snippet'] = [
      '#type' => 'details',
      '#title' => $this->t('Snippet for manual mode'),
      '#states' => ['visible' => [':input[name="script_injection"]' => ['value' => 'manual']]],
      'snippet' => [
        '#markup' => '<p class="penn-onetrust-meta">' . $this->t('Paste this as the first item inside <code>&lt;head&gt;</code> in your theme’s <code>html.html.twig</code> (copy it to your theme first — never edit a base theme directly):') . '</p><pre class="penn-onetrust-snippet">' . htmlspecialchars($this->scriptInserter->getManualSnippet()) . '</pre>',
      ],
    ];
    $form['scripts']['optanon_wrapper'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include the empty OptanonWrapper callback'),
      '#default_value' => $config->get('optanon_wrapper'),
      '#description' => $this->t('OneTrust calls OptanonWrapper() when consent changes. Leave enabled unless your own code defines it.'),
    ];
    $form['scripts']['skip_admin_paths'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Skip injection on admin pages'),
      '#default_value' => $config->get('skip_admin_paths'),
    ];
    $form['scripts']['suppress_banner'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Hide the banner on non-production hostnames'),
      '#default_value' => (bool) $config->get('suppress_banner'),
      '#description' => $this->t('On the hostnames listed below, the OneTrust scripts are not injected at all: no banner, no auto-blocking, and blocked-content placeholders load their embeds unconditionally. Meant for development and staging sites where the persistent banner gets in the way of testing. Applies to module injection only — in manual mode, remove the snippet from your theme on those sites instead.'),
    ];
    $form['scripts']['suppress_banner_hosts'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Non-production hostnames'),
      '#default_value' => (string) $config->get('suppress_banner_hosts'),
      '#description' => $this->t('One hostname per line; lines starting with # are ignored. A pattern like <em>*.staging.example.com</em> matches subdomains only, never the bare domain. On Pantheon, enter dev/test/multidev platform domains exactly (e.g. <em>dev-my-site.pantheonsite.io</em>) rather than a wildcard, which would also match your live environment. Because configuration is normally deployed unchanged to every environment, list only hostnames that do not serve production — never your production hostname.'),
      '#rows' => 5,
      '#states' => ['visible' => [':input[name="suppress_banner"]' => ['checked' => TRUE]]],
    ];
    $form['scripts']['verify_head_order'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Verify script order on rendered pages'),
      '#default_value' => $config->get('verify_head_order'),
      '#description' => $this->t('Checks the final HTML of pages and warns (site log + audit report) if any script renders before otSDKStub.js.'),
    ];

    $form['remediation'] = [
      '#type' => 'details',
      '#title' => $this->t('Embed remediation'),
      '#open' => TRUE,
      '#attributes' => ['class' => ['penn-onetrust-form-section']],
    ];
    $form['remediation']['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Mode'),
      '#default_value' => $config->get('mode'),
      '#options' => [
        'report_only' => $this->t('Report only — audit content and show what would change; never modify anything'),
        'auto_fix' => $this->t('Auto-fix — rewrite embeds in content, enable bulk fixes, and rewrite and consent-gate oEmbed media at render time'),
      ],
      '#description' => $this->t('Start in report-only mode, review the audit report with your content editors, then switch to auto-fix. All automatic rewrites are reversible from the action log.'),
    ];
    $form['remediation']['vimeo_dnt_value'] = [
      '#type' => 'select',
      '#title' => $this->t('Vimeo DNT parameter value'),
      '#default_value' => $config->get('vimeo_dnt_value'),
      '#options' => [
        '1' => $this->t('dnt=1 (Vimeo’s documented form)'),
        'true' => $this->t('dnt=true'),
      ],
    ];
    $form['remediation']['create_revisions'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Create a new revision for every change'),
      '#default_value' => (bool) $config->get('create_revisions'),
      '#description' => $this->t('Recommended. Applies to revisionable content types (nodes, media, custom blocks); provides a second safety net besides the action log.'),
    ];
    $form['remediation']['rewrite_oembed'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Rewrite oEmbed media at render time'),
      '#default_value' => (bool) $config->get('rewrite_oembed'),
      '#description' => $this->t('When auto-fix is on, remote video media (URL fields) play from youtube-nocookie.com / Vimeo with DNT without changing the stored URL. Turn off if your site renders media through a custom pipeline that handles this itself.'),
    ];
    $form['remediation']['gate_oembed'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Gate oEmbed media behind OneTrust consent'),
      '#default_value' => (bool) $config->get('gate_oembed'),
      '#description' => $this->t('When auto-fix is on, remote video media (YouTube, Vimeo and other oEmbed providers) load only after visitors accept the OneTrust category set under “Blocked-content placeholders” (C0004 by default). Until then they see a placeholder with a button that opens the cookie preferences. Editors still see the media in admin pages and the editor preview. Nothing in stored content changes. Media are not gated when module injection is selected but no domain script ID is set, because nothing could ever grant consent.'),
    ];
    $form['remediation']['placeholders'] = [
      '#type' => 'details',
      '#title' => $this->t('Blocked-content placeholders'),
      '#open' => (bool) $config->get('add_consent_placeholders'),
    ];
    // The category and text below apply to content placeholders and to gated
    // oEmbed media alike.
    $placeholderFieldStates = [
      'visible' => [
        [':input[name="add_consent_placeholders"]' => ['checked' => TRUE]],
        'or',
        [':input[name="gate_oembed"]' => ['checked' => TRUE]],
      ],
    ];
    $form['remediation']['placeholders']['add_consent_placeholders'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Add placeholders for iframe embeds that OneTrust will block'),
      '#default_value' => (bool) $config->get('add_consent_placeholders'),
      '#description' => $this->t('Does two things. <strong>In stored content:</strong> when auto-fix mode is enabled and fixes are applied, manual iframe embeds in the “Breaks embedded content” and “May break a form or transaction” buckets are wrapped in a visitor-facing placeholder and loaded only after the selected OneTrust category is active. <strong>On every page:</strong> any iframe that OneTrust blocks after the page loads (its src moved to data-src and given an optanon-category class) gets the same placeholder instead of a blank box. This includes videos that a theme’s click-to-play player adds when the visitor presses play. UserWay accessibility widgets are skipped and should be exempt from blocking instead. Remote video media rendered by Drupal core’s oEmbed formatter are gated separately by “Gate oEmbed media behind OneTrust consent” and show their placeholder whether or not this is checked.'),
    ];
    $form['remediation']['placeholders']['consent_placeholder_category'] = [
      '#type' => 'textfield',
      '#title' => $this->t('OneTrust category ID'),
      '#default_value' => $config->get('consent_placeholder_category') ?: 'C0004',
      '#description' => $this->t('Usually C0004 for targeting/marketing cookies. Use the category ID configured in your OneTrust template.'),
      '#maxlength' => 5,
      '#states' => $placeholderFieldStates,
    ];
    $form['remediation']['placeholders']['consent_placeholder_heading'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Placeholder heading'),
      '#default_value' => $config->get('consent_placeholder_heading'),
      '#states' => $placeholderFieldStates,
    ];
    $form['remediation']['placeholders']['consent_placeholder_message'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Placeholder message'),
      '#default_value' => $config->get('consent_placeholder_message'),
      '#rows' => 2,
      '#states' => $placeholderFieldStates,
    ];
    $form['remediation']['placeholders']['consent_placeholder_button_label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Preference button label'),
      '#default_value' => $config->get('consent_placeholder_button_label'),
      '#states' => $placeholderFieldStates,
    ];

    $form['logging'] = [
      '#type' => 'details',
      '#title' => $this->t('Action log and footer link'),
      '#open' => FALSE,
      '#attributes' => ['class' => ['penn-onetrust-form-section']],
    ];
    $form['logging']['log_detections'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Also write detections (not just fixes) to the action log'),
      '#default_value' => (bool) $config->get('log_detections'),
      '#description' => $this->t('Off by default: scans can find thousands of embeds and this keeps the log focused on actual changes.'),
    ];
    $form['logging']['log_retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Keep log entries for (days)'),
      '#default_value' => $config->get('log_retention_days'),
      '#min' => 0,
      '#max' => 3650,
      '#description' => $this->t('Entries older than this are removed during cron. 0 keeps them forever. Keep at least as long as your rollback window.'),
    ];
    $form['logging']['cookie_button_label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('“Manage Cookies” button label'),
      '#default_value' => $config->get('cookie_button_label'),
      '#description' => $this->t('Used by the “Manage Cookies (OneTrust)” block that satisfies the university footer-link requirement.'),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    $guid = trim((string) $form_state->getValue('domain_script'));
    if ($guid !== '' && !preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}(-test)?$/', $guid)) {
      $form_state->setErrorByName('domain_script', $this->t('Enter the OneTrust ID exactly as issued, e.g. <code>@production</code>, or with <code>-test</code> on the end for testing.', [
        '@production' => ScriptInserter::DEFAULT_DOMAIN_SCRIPT,
      ]));
    }
    if ($form_state->getValue('add_consent_placeholders')) {
      $category = (string) $form_state->getValue('consent_placeholder_category');
      if (!preg_match('/^C\d{4}$/', $category)) {
        $form_state->setErrorByName('consent_placeholder_category', $this->t('Enter a OneTrust category ID in the format C0004.'));
      }
    }
    if ($form_state->getValue('suppress_banner') && BannerSuppressor::parsePatterns((string) $form_state->getValue('suppress_banner_hosts')) === []) {
      $form_state->setErrorByName('suppress_banner_hosts', $this->t('List at least one hostname to suppress the banner on, or turn the option off.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('penn_onetrust.settings')
      ->set('domain_script', trim($form_state->getValue('domain_script')))
      ->set('script_injection', $form_state->getValue('script_injection'))
      ->set('optanon_wrapper', (bool) $form_state->getValue('optanon_wrapper'))
      ->set('skip_admin_paths', (bool) $form_state->getValue('skip_admin_paths'))
      ->set('suppress_banner', (bool) $form_state->getValue('suppress_banner'))
      ->set('suppress_banner_hosts', trim((string) $form_state->getValue('suppress_banner_hosts')))
      ->set('verify_head_order', (bool) $form_state->getValue('verify_head_order'))
      ->set('mode', $form_state->getValue('mode'))
      ->set('vimeo_dnt_value', (string) $form_state->getValue('vimeo_dnt_value'))
      ->set('create_revisions', (bool) $form_state->getValue('create_revisions'))
      ->set('rewrite_oembed', (bool) $form_state->getValue('rewrite_oembed'))
      ->set('gate_oembed', (bool) $form_state->getValue('gate_oembed'))
      ->set('add_consent_placeholders', (bool) $form_state->getValue('add_consent_placeholders'))
      ->set('consent_placeholder_category', (string) $form_state->getValue('consent_placeholder_category'))
      ->set('consent_placeholder_heading', (string) $form_state->getValue('consent_placeholder_heading'))
      ->set('consent_placeholder_message', (string) $form_state->getValue('consent_placeholder_message'))
      ->set('consent_placeholder_button_label', (string) $form_state->getValue('consent_placeholder_button_label'))
      ->set('log_detections', (bool) $form_state->getValue('log_detections'))
      ->set('log_retention_days', (int) $form_state->getValue('log_retention_days'))
      ->set('cookie_button_label', (string) $form_state->getValue('cookie_button_label'))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
