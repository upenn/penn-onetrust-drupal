<?php

/**
 * @file
 * Drush commands for scanning and bulk remediating embeds.
 *
 * Requires Drush 12 or newer (attribute-based commands).
 */

namespace Drupal\penn_onetrust\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\penn_onetrust\Scanner;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Penn OneTrust scan and remediation commands.
 */
final class PennOnetrustCommands extends DrushCommands {

  /**
   * Output columns of penn-onetrust:scan.
   */
  public const SCAN_FIELDS = [
    'entity_type' => 'Entity type',
    'entity_id' => 'Entity ID',
    'title' => 'Title',
    'field' => 'Field',
    'langcode' => 'Language',
    'embed' => 'Embed',
    'status' => 'Status',
    'severity' => 'Severity',
    'url' => 'URL',
  ];

  /**
   * Output columns of penn-onetrust:preview and penn-onetrust:apply.
   *
   * Shared so that apply --dry-run (which returns preview rows) and a real
   * apply produce the same columns.
   */
  public const CHANGE_FIELDS = [
    'entity_type' => 'Entity type',
    'entity_id' => 'Entity ID',
    'field' => 'Field',
    'langcode' => 'Language',
    'embed' => 'Embed',
    'from' => 'From',
    'to' => 'To',
    'log_ids' => 'Log IDs',
  ];

  /**
   * Scans content for embeds affected by OneTrust auto-blocking.
   */
  #[CLI\Command(name: 'penn-onetrust:scan', aliases: ['pots'])]
  #[CLI\Option(name: 'entity-types', description: 'Comma-separated entity types to scan (defaults to node,block_content,media as available).')]
  #[CLI\Option(name: 'embeds', description: 'Comma-separated embed types to restrict to (youtube, vimeo, google_maps, wistia, box).')]
  #[CLI\FieldLabels(labels: self::SCAN_FIELDS)]
  #[CLI\DefaultTableFields(fields: ['entity_type', 'entity_id', 'field', 'embed', 'status', 'severity', 'url'])]
  #[CLI\Usage(name: 'drush penn-onetrust:scan --format=csv > audit.csv', description: 'Export the full audit as CSV, with a header row.')]
  #[CLI\Usage(name: 'terminus drush site.env -- penn-onetrust:scan --format=csv > audit.csv', description: 'The same on Pantheon. The "--" keeps Terminus from taking --format for itself.')]
  public function scan(array $options = ['entity-types' => NULL, 'embeds' => NULL, 'format' => 'table']): RowsOfFields {
    /** @var \Drupal\penn_onetrust\Scanner $scanner */
    $scanner = \Drupal::service('penn_onetrust.scanner');
    $rows = $this->runScan($scanner, $options['entity-types'], $options['embeds']);
    $this->summary($options, dt('Scanned @count items, found @findings affected embed(s).', [
      '@count' => $this->scanned,
      '@findings' => count($rows),
    ]));
    return new RowsOfFields($this->compactRows($rows));
  }

  /**
   * Previews the exact automatic fixes that would be applied (dry run).
   */
  #[CLI\Command(name: 'penn-onetrust:preview', aliases: ['potp'])]
  #[CLI\Option(name: 'entity-types', description: 'Comma-separated entity types to scan.')]
  #[CLI\Option(name: 'embeds', description: 'Comma-separated embed types to restrict to.')]
  #[CLI\FieldLabels(labels: self::CHANGE_FIELDS)]
  #[CLI\DefaultTableFields(fields: ['entity_type', 'entity_id', 'field', 'embed', 'from', 'to'])]
  #[CLI\Usage(name: 'drush penn-onetrust:preview --format=csv > planned-changes.csv', description: 'Export the planned changes as CSV.')]
  public function preview(array $options = ['entity-types' => NULL, 'embeds' => NULL, 'format' => 'table']): RowsOfFields {
    /** @var \Drupal\penn_onetrust\Scanner $scanner */
    $scanner = \Drupal::service('penn_onetrust.scanner');
    $rows = $this->runScan($scanner, $options['entity-types'], $options['embeds'], TRUE);

    $changes = [];
    foreach ($rows as $row) {
      foreach ($row['preview_changes'] ?? [] as $change) {
        $changes[] = [
          'entity_type' => $row['entity_type'],
          'entity_id' => $row['entity_id'],
          'field' => $row['field_name'],
          'langcode' => $row['langcode'],
          'embed' => $change['embed_type'],
          'from' => $change['from'],
          'to' => $change['to'],
          'log_ids' => '',
        ];
      }
    }
    $this->summary($options, dt('Dry run: @count planned change(s). Nothing was modified.', ['@count' => count($changes)]));
    return new RowsOfFields($changes);
  }

  /**
   * Applies automatic fixes (Vimeo DNT, YouTube nocookie) in bulk.
   */
  #[CLI\Command(name: 'penn-onetrust:apply', aliases: ['pota'])]
  #[CLI\Option(name: 'entity-types', description: 'Comma-separated entity types to remediate.')]
  #[CLI\Option(name: 'embeds', description: 'Comma-separated embed types to restrict to.')]
  #[CLI\Option(name: 'dry-run', description: 'Show what would change without modifying anything.')]
  #[CLI\Option(name: 'force', description: 'Apply even if the module is in report-only mode (the mode is not changed).')]
  #[CLI\Usage(name: 'drush penn-onetrust:apply --dry-run', description: 'Preview all changes first.')]
  #[CLI\Usage(name: 'drush penn-onetrust:apply --embeds=vimeo --force', description: 'Fix only Vimeo embeds even in report-only mode.')]
  #[CLI\FieldLabels(labels: self::CHANGE_FIELDS)]
  #[CLI\DefaultTableFields(fields: ['entity_type', 'entity_id', 'field', 'embed', 'from', 'to', 'log_ids'])]
  public function apply(array $options = [
    'entity-types' => NULL,
    'embeds' => NULL,
    'dry-run' => FALSE,
    'force' => FALSE,
    'format' => 'table',
  ]): RowsOfFields {
    /** @var \Drupal\penn_onetrust\Remediator $remediator */
    $remediator = \Drupal::service('penn_onetrust.remediator');
    /** @var \Drupal\penn_onetrust\Scanner $scanner */
    $scanner = \Drupal::service('penn_onetrust.scanner');

    if (!$remediator->isAutoFixEnabled() && empty($options['force'])) {
      throw new \Exception(dt('The module is in report-only mode. Re-run with --force, or switch the mode at /admin/config/system/penn-onetrust.'));
    }
    if (!empty($options['dry-run'])) {
      return $this->preview([
        'entity-types' => $options['entity-types'],
        'embeds' => $options['embeds'],
        'format' => $options['format'],
      ]);
    }

    $entityTypes = $this->resolveEntityTypes($scanner, $options['entity-types']);
    $embedTypes = $this->resolveEmbedTypes($options['embeds']);
    $results = [];

    foreach ($entityTypes as $entityTypeId) {
      $storage = \Drupal::entityTypeManager()->getStorage($entityTypeId);
      foreach (array_chunk($scanner->collectIds($entityTypeId), 25) as $chunk) {
        foreach ($storage->loadMultiple($chunk) as $entity) {
          $summary = $remediator->remediateEntity($entity, $embedTypes);
          foreach ($summary['changes'] as $change) {
            $results[] = [
              'entity_type' => $entityTypeId,
              'entity_id' => $entity->id(),
              'field' => $change['field_name'] ?? '',
              'langcode' => $change['langcode'] ?? '',
              'embed' => $change['embed_type'],
              'from' => $change['from'],
              'to' => $change['to'],
              'log_ids' => implode(',', $summary['log_ids']),
            ];
          }
        }
      }
    }

    $this->summary($options, dt('Applied @count fix(es); every change is in the action log.', ['@count' => count($results)]));
    return new RowsOfFields($results);
  }

  /**
   * Logs a command's closing summary without polluting exported data.
   *
   * Drush logs to stderr, but some wrappers (Terminus over SSH, CI runners)
   * merge stderr into stdout. For machine-readable formats the summary is
   * logged at info level, shown only with -v, so redirected output contains
   * nothing but the data.
   */
  protected function summary(array $options, string $message): void {
    if (($options['format'] ?? 'table') === 'table') {
      $this->logger()->success($message);
      return;
    }
    $this->logger()->info($message);
  }

  /**
   * Entities scanned by the most recent command invocation.
   */
  protected int $scanned = 0;

  /**
   * Runs a scan (or preview) and returns the full report rows.
   *
   * @return array[]
   *   Full scan rows (also stored for the UI report).
   */
  protected function runScan(Scanner $scanner, ?string $entityTypesOption, ?string $embedsOption, bool $preview = FALSE): array {
    $entityTypes = $this->resolveEntityTypes($scanner, $entityTypesOption);
    $embedTypes = $this->resolveEmbedTypes($embedsOption);
    $detectors = \Drupal::service('plugin.manager.embed_detector')->getDetectors($embedTypes);

    $rows = [];
    $this->scanned = 0;
    foreach ($entityTypes as $entityTypeId) {
      $storage = \Drupal::entityTypeManager()->getStorage($entityTypeId);
      foreach (array_chunk($scanner->collectIds($entityTypeId), 50) as $chunk) {
        foreach ($storage->loadMultiple($chunk) as $entity) {
          $this->scanned++;
          foreach ($scanner->scanEntity($entity, $detectors, $preview) as $row) {
            $rows[] = $row;
          }
        }
      }
    }

    // Keep the UI report in sync with what the CLI just scanned.
    $scanner->storeResults($preview ? 'preview' : 'scan', $rows, [
      'entities_scanned' => $this->scanned,
      'entity_types' => $entityTypes,
    ]);
    return $rows;
  }

  /**
   * Compacts full rows for Drush table/CSV output.
   */
  protected function compactRows(array $rows): array {
    return array_map(static fn(array $row): array => [
      'entity_type' => $row['entity_type'],
      'entity_id' => $row['entity_id'],
      'title' => $row['title'],
      'field' => $row['field_name'],
      'langcode' => $row['langcode'],
      'embed' => $row['embed_type'],
      'status' => $row['status'],
      'severity' => $row['severity'] ?? '',
      'url' => $row['url'],
    ], $rows);
  }

  /**
   * Resolves the entity types option.
   */
  protected function resolveEntityTypes(Scanner $scanner, ?string $option): array {
    if ($option !== NULL && $option !== '') {
      return array_filter(array_map('trim', explode(',', $option)), 'strlen');
    }
    return $scanner->getApplicableEntityTypes();
  }

  /**
   * Resolves the embed types option.
   */
  protected function resolveEmbedTypes(?string $option): ?array {
    if ($option === NULL || $option === '') {
      return NULL;
    }
    return array_values(array_filter(array_map('trim', explode(',', $option)), 'strlen'));
  }

}
