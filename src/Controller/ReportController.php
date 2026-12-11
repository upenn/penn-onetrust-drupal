<?php

/**
 * @file
 * Embed audit dashboard, action log, CSV export and batch starters.
 */

namespace Drupal\penn_onetrust\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Url;
use Drupal\penn_onetrust\ActionLogger;
use Drupal\penn_onetrust\Batch\BatchRunner;
use Drupal\penn_onetrust\Scanner;
use Drupal\penn_onetrust\ScriptInserter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;
/**
 * Returns the audit report, action log, CSV export and starts batches.
 */
class ReportController extends ControllerBase {

  public function __construct(
    protected readonly Scanner $scanner,
    protected readonly ActionLogger $actionLogger,
    protected readonly StateInterface $state,
    protected readonly DateFormatterInterface $dateFormatter,
  ) {
    // The entity type manager is inherited from ControllerBase; use
    // $this->entityTypeManager() so the readonly promotion here cannot
    // collide with the parent's non-readonly property (fatal on PHP 8.4).
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('penn_onetrust.scanner'),
      $container->get('penn_onetrust.action_logger'),
      $container->get('state'),
      $container->get('date.formatter')
    );
  }

  /**
   * Audit dashboard with summary cards and the findings table.
   */
  public function dashboard(): array {
    $results = $this->scanner->getStoredResults();
    $config = $this->config('penn_onetrust.settings');

    $build = [];
    $build['#attached']['library'][] = 'penn_onetrust/admin';
    $build['#cache']['max-age'] = 0;

    $build['header'] = [
      '#theme' => 'penn_onetrust_dashboard',
      '#mode' => (string) $config->get('mode'),
      '#mode_label' => $config->get('mode') === 'auto_fix' ? $this->t('Auto-fix') : $this->t('Report only'),
      '#status_items' => $this->statusItems(),
      '#summary_cards' => $this->summaryCards($results),
      '#actions' => $this->actionLinks($results),
      '#notice' => $this->dashboardNotice(),
    ];

    $build['findings'] = $this->findingsTable($results);
    return $build;
  }

  /**
   * Status strip variables for the dashboard header.
   */
  protected function statusItems(): array {
    $config = $this->config('penn_onetrust.settings');
    $items = [];

    $guid = (string) $config->get('domain_script');
    $items[] = [
      'label' => $this->t('OneTrust script ID'),
      'value' => match (TRUE) {
        $guid === '' => $this->t('Not set'),
        ScriptInserter::isTestId($guid) => $this->t('@guid (test mode)', ['@guid' => $guid]),
        default => $guid,
      },
      'state' => match (TRUE) {
        $guid === '' => 'error',
        ScriptInserter::isTestId($guid) => 'warn',
        default => 'ok',
      },
    ];

    $items[] = [
      'label' => $this->t('Script injection'),
      'value' => $config->get('script_injection') === 'manual' ? $this->t('Manual (theme template)') : $this->t('By this module'),
      'state' => 'ok',
    ];

    $head = $this->state->get('penn_onetrust.head_check', []);
    if (empty($head)) {
      $items[] = [
        'label' => $this->t('Script order'),
        'value' => $this->t('Not checked yet'),
        'state' => 'warn',
      ];
    }
    elseif (!empty($head['ok'])) {
      $items[] = [
        'label' => $this->t('Script order'),
        'value' => $this->t('Verified first in head (@time)', [
          '@time' => $this->dateFormatter->format($head['time'], 'short'),
        ]),
        'state' => 'ok',
      ];
    }
    else {
      $items[] = [
        'label' => $this->t('Script order'),
        'value' => $this->t('Problem detected — see notice below'),
        'state' => 'error',
      ];
    }

    return $items;
  }

  /**
   * Summary cards from stored scan totals.
   *
   * Owner-facing severity buckets first (what visitors would lose), then the
   * most common embed types.
   */
  protected function summaryCards(array $results): array {
    $cards = [
      [
        'label' => $this->t('Auto-fixable'),
        'value' => (string) ($results['totals']['status']['fixable'] ?? 0),
        'tone' => 'blue',
      ],
      [
        'label' => $this->t('Breaks embedded content'),
        'value' => (string) ($results['totals']['severity']['breaks_content'] ?? 0),
        'tone' => 'red',
      ],
      [
        'label' => $this->t('May break a form or transaction'),
        'value' => (string) ($results['totals']['severity']['may_break_workflow'] ?? 0),
        'tone' => 'gold',
      ],
      [
        'label' => $this->t('Needs review (provider unclear)'),
        'value' => (string) ($results['totals']['severity']['needs_review'] ?? 0),
        'tone' => 'gray',
      ],
    ];

    // Top embed types by count, capped so a long tail of providers doesn't
    // flood the dashboard.
    $types = $results['totals']['embed_type'] ?? [];
    arsort($types);
    foreach (array_slice($types, 0, 6, TRUE) as $embedType => $count) {
      $cards[] = [
        'label' => $embedType,
        'value' => (string) $count,
        'tone' => 'gray',
      ];
    }
    return $cards;
  }

  /**
   * Primary action links.
   */
  protected function actionLinks(array $results): array {
    $canApply = $this->currentUser()->hasPermission('run penn onetrust remediation')
      && $this->config('penn_onetrust.settings')->get('mode') === 'auto_fix';

    $actions = [
      '#type' => 'actions',
      'scan' => [
        '#type' => 'link',
        '#title' => $results['kind'] === NULL ? $this->t('Run first scan') : $this->t('Re-run scan'),
        '#url' => Url::fromRoute('penn_onetrust.report_scan'),
        '#attributes' => ['class' => ['button', 'button--primary', 'button--penn-primary']],
      ],
      'preview' => [
        '#type' => 'link',
        '#title' => $this->t('Preview fixes'),
        '#url' => Url::fromRoute('penn_onetrust.report_preview'),
        '#attributes' => ['class' => ['button']],
      ],
      'export' => [
        '#type' => 'link',
        '#title' => $this->t('Export CSV'),
        '#url' => Url::fromRoute('penn_onetrust.report_export'),
        '#attributes' => ['class' => ['button']],
      ],
    ];
    if ($canApply) {
      $actions['apply'] = [
        '#type' => 'link',
        '#title' => $this->t('Apply fixes'),
        '#url' => Url::fromRoute('penn_onetrust.report_apply'),
        '#attributes' => ['class' => ['button', 'button--penn-danger']],
      ];
    }
    return $actions;
  }

  /**
   * Contextual warnings rendered under the dashboard header.
   */
  protected function dashboardNotice(): array {
    $notices = [];
    $config = $this->config('penn_onetrust.settings');

    if ((string) $config->get('domain_script') === '') {
      $notices['guid'] = [
        'tone' => 'error',
        'message' => $this->t('No OneTrust domain script ID is configured, so the consent scripts are not being injected. Save <a href=":url">Penn OneTrust settings</a> to use the university-wide ID.', [
          ':url' => Url::fromRoute('penn_onetrust.settings')->toString(),
        ]),
      ];
    }
    elseif (ScriptInserter::isTestId((string) $config->get('domain_script'))) {
      $notices['guid'] = [
        'tone' => 'info',
        'message' => $this->t('Test mode: the OneTrust ID ends in “-test”, so OneTrust serves its test script and banner and no consent is recorded against production data. Remove “-test” in <a href=":url">Penn OneTrust settings</a> before launch.', [
          ':url' => Url::fromRoute('penn_onetrust.settings')->toString(),
        ]),
      ];
    }

    $head = $this->state->get('penn_onetrust.head_check', []);
    if (!empty($head) && empty($head['ok'])) {
      $notices['head'] = [
        'tone' => 'error',
        'message' => $this->t('The OneTrust SDK (otSDKStub.js) is not the first script in the page head. Scripts that load before it can run before the visitor has given consent. Fix: switch to manual injection in <a href=":url">settings</a> and place the snippet before all scripts in html.html.twig, or remove hard-coded theme scripts.', [
          ':url' => Url::fromRoute('penn_onetrust.settings')->toString(),
        ]),
      ];
    }

    if ($config->get('mode') === 'report_only') {
      $notices['mode'] = [
        'tone' => 'info',
        'message' => $this->t('The module is in report-only mode: nothing on your site is being modified. Review the report, then switch to auto-fix in <a href=":url">settings</a> to enable automatic fixes and batch remediation.', [
          ':url' => Url::fromRoute('penn_onetrust.settings')->toString(),
        ]),
      ];
    }

    return $notices;
  }

  /**
   * Findings table.
   */
  protected function findingsTable(array $results): array {
    $rows = [];
    foreach ($results['findings'] as $finding) {
      $rows[] = $this->findingRow($finding);
    }

    if ($rows === []) {
      return [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => ['class' => ['penn-onetrust-empty']],
        '#value' => $results['kind'] === NULL
          ? (string) $this->t('No scan has been run yet. Click “Run first scan” to audit your content.')
          : (string) $this->t('The last scan found no affected embeds.'),
      ];
    }

    $header = [
      ['data' => $this->t('Embed'), 'class' => ['penn-onetrust-col-embed']],
      ['data' => $this->t('Status'), 'class' => ['penn-onetrust-col-status']],
      ['data' => $this->t('Where'), 'class' => ['penn-onetrust-col-where']],
      ['data' => $this->t('URL / detail'), 'class' => ['penn-onetrust-col-url']],
    ];

    $table = [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#attributes' => ['class' => ['penn-onetrust-table', 'penn-onetrust-table--findings']],
      '#empty' => $this->t('No findings.'),
    ];

    $meta = [];
    if ($results['kind'] !== NULL) {
      $kindLabel = $results['kind'] === 'preview' ? $this->t('fix preview') : $this->t('scan');
      $meta['#markup'] = '<p class="penn-onetrust-meta">' . $this->t('Last @kind: @date — @entities items scanned, @total findings.', [
        '@kind' => $kindLabel,
        '@date' => $this->dateFormatter->format((int) $results['created'], 'medium'),
        '@entities' => $results['entities_scanned'] ?? 0,
        '@total' => $results['total_findings'] ?? count($results['findings']),
      ]) . '</p>';
    }
    if (!empty($results['truncated'])) {
      $meta['truncated'] = [
        '#markup' => '<p class="penn-onetrust-meta penn-onetrust-meta--warn">' . $this->t('Showing the first @count findings; use the CSV export for the complete list.', ['@count' => count($results['findings'])]) . '</p>',
      ];
    }

    return ['meta' => $meta, 'table' => $table];
  }

  /**
   * Builds one findings table row.
   */
  protected function findingRow(array $finding): array {
    $statusLabels = [
      'fixable' => $this->t('Auto-fix available'),
      'manual' => $this->t('Needs attention'),
      'compliant' => $this->t('Already compliant'),
    ];
    $severityLabels = [
      'breaks_content' => $this->t('Breaks embedded content'),
      'may_break_workflow' => $this->t('May break a form or transaction'),
      'needs_review' => $this->t('Needs review'),
    ];

    $where = [
      'title' => ['#markup' => '<strong>' . htmlspecialchars((string) $finding['title'], ENT_QUOTES) . '</strong>'],
      'meta' => [
        '#markup' => '<div class="penn-onetrust-where-meta">' . htmlspecialchars($finding['entity_type'] . ' #' . $finding['entity_id'] . ' · ' . $finding['field_name'] . ' · ' . $finding['langcode']) . '</div>',
      ],
    ];
    if ($url = $this->entityEditUrl($finding)) {
      $where['edit'] = [
        '#type' => 'link',
        '#title' => $this->t('Edit'),
        '#url' => $url,
        '#attributes' => ['class' => ['penn-onetrust-edit-link']],
      ];
    }

    $detail = [
      'url' => ['#markup' => '<span class="penn-onetrust-url">' . htmlspecialchars((string) $finding['url'], ENT_QUOTES) . '</span>'],
    ];
    if (!empty($finding['detail'])) {
      $detail['detail'] = ['#markup' => '<div class="penn-onetrust-detail">' . htmlspecialchars((string) $finding['detail']) . '</div>'];
    }
    if (!empty($finding['suggestion'])) {
      $detail['suggestion'] = ['#markup' => '<div class="penn-onetrust-suggestion">' . htmlspecialchars((string) $finding['suggestion']) . '</div>'];
    }
    if (!empty($finding['preview_changes'])) {
      $items = [];
      foreach ($finding['preview_changes'] as $change) {
        $items[] = '<li>' . htmlspecialchars($change['from']) . ' → ' . htmlspecialchars($change['to']) . '</li>';
      }
      $detail['preview'] = ['#markup' => '<details class="penn-onetrust-preview"><summary>' . (string) $this->t('Planned change') . '</summary><ul>' . implode('', $items) . '</ul></details>'];
    }

    return [
      'data' => [
        ['data' => ['#markup' => '<span class="penn-onetrust-embed-label">' . htmlspecialchars((string) $finding['embed_type']) . '</span>']],
        ['data' => ['#markup' => '<span class="penn-onetrust-chip penn-onetrust-chip--' . htmlspecialchars($finding['status']) . '">' . (string) $statusLabels[$finding['status']] . '</span>'
          . (!empty($finding['severity']) && isset($severityLabels[$finding['severity']])
            ? '<div class="penn-onetrust-severity"><span class="penn-onetrust-chip penn-onetrust-chip--severity-' . htmlspecialchars($finding['severity']) . '">' . (string) $severityLabels[$finding['severity']] . '</span></div>'
            : '')]],
        ['data' => $where],
        ['data' => $detail],
      ],
    ];
  }

  /**
   * Edit URL for a finding's entity, when the entity type provides one.
   *
   * Link templates may be stored either as route names
   * (entity.node.edit_form) or as paths with placeholders
   * (/node/{node}/edit); both forms appear in the wild.
   */
  protected function entityEditUrl(array $finding): ?Url {
    $definition = $this->entityTypeManager()->getDefinition($finding['entity_type'], FALSE);
    if ($definition === NULL || !$definition->hasLinkTemplate('edit-form')) {
      return NULL;
    }
    $template = $definition->getLinkTemplate('edit-form');
    try {
      if (str_starts_with($template, '/')) {
        $path = preg_replace_callback('/\{([\w.]+)\}/', function ($m) use ($finding) {
          return $m[1] === $finding['entity_type'] ? (string) $finding['entity_id'] : $m[0];
        }, $template);
        return Url::fromUserInput($path);
      }
      return Url::fromRoute($template, [$finding['entity_type'] => $finding['entity_id']]);
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Action log page.
   */
  public function log(): array {
    $build = [
      '#attached' => ['library' => ['penn_onetrust/admin']],
      '#cache' => ['max-age' => 0],
    ];

    /** @var \Drupal\Core\Pager\PagerManagerInterface $pagerManager */
    $pagerManager = \Drupal::service('pager.manager');
    $total = $this->actionLogger->count();
    $page = $pagerManager->createPager($total, 50)->getCurrentPage();
    $entries = $this->actionLogger->loadRecent(50, $page * 50);

    if ($entries === []) {
      return $build + [
        'empty' => [
          '#type' => 'html_tag',
          '#tag' => 'div',
          '#attributes' => ['class' => ['penn-onetrust-empty']],
          '#value' => (string) $this->t('Nothing has been logged yet. Actions appear here once fixes are applied or rolled back.'),
        ],
      ];
    }

    $actionLabels = [
      ActionLogger::ACTION_FIXED => $this->t('Fixed'),
      ActionLogger::ACTION_ROLLED_BACK => $this->t('Rolled back'),
      ActionLogger::ACTION_FLAGGED => $this->t('Flagged'),
      ActionLogger::ACTION_SCAN => $this->t('Scan'),
    ];

    $rows = [];
    foreach ($entries as $entry) {
      $row = [
        'when' => $this->dateFormatter->format((int) $entry['created'], 'short'),
        'action' => ['data' => ['#markup' => '<span class="penn-onetrust-chip penn-onetrust-chip--' . htmlspecialchars((string) $entry['action']) . '">' . (string) ($actionLabels[$entry['action']] ?? $entry['action']) . '</span>']],
        'where' => htmlspecialchars($entry['entity_type'] . ' #' . $entry['entity_id'] . ($entry['bundle'] !== '' ? ' (' . $entry['bundle'] . ')' : '') . ' · ' . $entry['field_name'] . ' · ' . $entry['langcode']),
        'embed' => htmlspecialchars((string) $entry['embed_type']),
        'message' => ['data' => ['#markup' => '<span class="penn-onetrust-log-message">' . nl2br(htmlspecialchars((string) $entry['message'])) . '</span>']],
      ];
      if ($entry['action'] === ActionLogger::ACTION_FIXED) {
        $row['ops'] = [
          'data' => [
            '#type' => 'link',
            '#title' => $this->t('Roll back'),
            '#url' => Url::fromRoute('penn_onetrust.rollback', ['log_id' => $entry['lid']]),
            '#attributes' => ['class' => ['button', 'button--small', 'button--penn-danger']],
          ],
        ];
      }
      else {
        $row['ops'] = '';
      }
      $rows[] = ['data' => $row];
    }

    $build['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('When'),
        $this->t('Action'),
        $this->t('Where'),
        $this->t('Embed'),
        $this->t('What changed'),
        $this->t('Operations'),
      ],
      '#rows' => $rows,
      '#attributes' => ['class' => ['penn-onetrust-table', 'penn-onetrust-table--log']],
    ];
    $build['pager'] = ['#type' => 'pager'];
    return $build;
  }

  /**
   * CSV export of the most recent scan findings.
   */
  public function exportCsv(): Response {
    $results = $this->scanner->getStoredResults();
    $handle = fopen('php://temp', 'r+');

    // Explicit separators keep PHP 8.4+ from logging a deprecation for the
    // implicit $escape parameter.
    fputcsv($handle, ['entity_type', 'entity_id', 'bundle', 'title', 'langcode', 'field_name', 'embed_type', 'status', 'severity', 'url', 'detail', 'suggestion'], ',', '"', '');
    foreach ($results['findings'] as $finding) {
      fputcsv($handle, [
        $finding['entity_type'],
        $finding['entity_id'],
        $finding['bundle'],
        $finding['title'],
        $finding['langcode'],
        $finding['field_name'],
        $finding['embed_type'],
        $finding['status'],
        $finding['severity'] ?? '',
        $finding['url'],
        $finding['detail'],
        $finding['suggestion'],
      ], ',', '"', '');
    }

    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);

    return new Response($csv, 200, [
      'Content-Type' => 'text/csv; charset=utf-8',
      'Content-Disposition' => 'attachment; filename="penn-onetrust-embed-audit.csv"',
    ]);
  }

  /**
   * Starts a scan batch.
   */
  public function startScan(): Response {
    return $this->startBatch('scan');
  }

  /**
   * Starts a preview batch (dry run).
   */
  public function startPreview(): Response {
    return $this->startBatch('preview');
  }

  /**
   * Common batch bootstrap for scan and preview.
   */
  protected function startBatch(string $kind): Response {
    $types = $this->scanner->getApplicableEntityTypes();
    if ($types === []) {
      $this->messenger()->addWarning($this->t('There is no scannable content (nodes, custom blocks or media) on this site.'));
      return $this->redirect('penn_onetrust.report');
    }
    batch_set(BatchRunner::buildScanBatch($kind, $types));
    return batch_process(Url::fromRoute('penn_onetrust.report'));
  }

}
