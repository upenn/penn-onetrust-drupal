<?php

/**
 * @file
 * Batch operations for scanning, previewing and applying remediation.
 */

namespace Drupal\penn_onetrust\Batch;

/**
 * Static callbacks for the Batch API.
 *
 * All methods are static because the Batch API invokes them in fresh requests;
 * services are fetched via \Drupal as is conventional for batch callbacks.
 */
final class BatchRunner {

  /**
   * Entities processed per batch operation.
   */
  private const CHUNK_SIZE = 25;

  /**
   * Builds a scan (or preview) batch.
   *
   * @param string $kind
   *   'scan' or 'preview'.
   * @param string[] $entityTypes
   *   Entity types to scan.
   */
  public static function buildScanBatch(string $kind, array $entityTypes): array {
    /** @var \Drupal\penn_onetrust\Scanner $scanner */
    $scanner = \Drupal::service('penn_onetrust.scanner');
    $operations = [];
    foreach ($entityTypes as $entityTypeId) {
      $ids = $scanner->collectIds($entityTypeId);
      foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
        $operations[] = [
          [static::class, 'operationScan'],
          [$entityTypeId, $chunk, $kind],
        ];
      }
    }

    return [
      'operations' => $operations,
      'finished' => [static::class, 'finishScan'],
      'title' => t('Scanning content for embeds'),
      'init_message' => t('Starting scan…'),
      'progress_message' => t('Processed @current of @total operations.'),
      'error_message' => t('The scan encountered an unrecoverable error.'),
    ];
  }

  /**
   * Batch operation: scan a chunk of entities.
   */
  public static function operationScan(string $entityTypeId, array $ids, string $kind, array &$context): void {
    if (!isset($context['results']['rows'])) {
      $context['results'] += [
        'kind' => $kind,
        'rows' => [],
        'entities_scanned' => 0,
        'entity_types' => [],
        'errors' => 0,
      ];
    }
    $context['results']['entity_types'][$entityTypeId] = $entityTypeId;

    /** @var \Drupal\penn_onetrust\Scanner $scanner */
    $scanner = \Drupal::service('penn_onetrust.scanner');
    $storage = \Drupal::entityTypeManager()->getStorage($entityTypeId);

    foreach ($ids as $id) {
      $entity = $storage->load($id);
      if ($entity === NULL) {
        continue;
      }
      try {
        $context['results']['rows'] = array_merge(
          $context['results']['rows'],
          $scanner->scanEntity($entity, NULL, $kind === 'preview')
        );
      }
      catch (\Throwable $e) {
        $context['results']['errors']++;
        \Drupal::logger('penn_onetrust')->error('Scan failed for @type @id: @message', [
          '@type' => $entityTypeId,
          '@id' => $id,
          '@message' => $e->getMessage(),
        ]);
      }
      $context['results']['entities_scanned']++;
    }
    $context['message'] = t('Scanned @count items in @type.', [
      '@count' => count($ids),
      '@type' => $entityTypeId,
    ]);
  }

  /**
   * Batch finished callback: stores results and reports the summary.
   */
  public static function finishScan(bool $success, array $results, array $operations): void {
    /** @var \Drupal\penn_onetrust\Scanner $scanner */
    $scanner = \Drupal::service('penn_onetrust.scanner');
    $messenger = \Drupal::messenger();

    if (!$success) {
      $messenger->addError(t('The scan did not complete. Check the site log for details.'));
      return;
    }

    $rows = $results['rows'] ?? [];
    $scanner->storeResults($results['kind'] ?? 'scan', $rows, [
      'entities_scanned' => $results['entities_scanned'] ?? 0,
      'entity_types' => array_values($results['entity_types'] ?? []),
      'errors' => $results['errors'] ?? 0,
    ]);

    $totals = ['fixable' => 0, 'manual' => 0, 'compliant' => 0];
    foreach ($rows as $row) {
      if (isset($totals[$row['status']])) {
        $totals[$row['status']]++;
      }
    }

    if ($rows === []) {
      $messenger->addStatus(t('Scan complete: no affected embeds found in @count items scanned.', [
        '@count' => $results['entities_scanned'] ?? 0,
      ]));
      return;
    }

    $messenger->addStatus(t('Scan complete: @count items scanned, @fixable embed(s) can be fixed automatically, @manual need attention, @compliant already compliant.', [
      '@count' => $results['entities_scanned'] ?? 0,
      '@fixable' => $totals['fixable'],
      '@manual' => $totals['manual'],
      '@compliant' => $totals['compliant'],
    ]));
    if (!empty($results['errors'])) {
      $messenger->addWarning(t('@errors items could not be scanned; see the site log.', [
        '@errors' => $results['errors'],
      ]));
    }
  }

  /**
   * Builds an apply batch.
   *
   * @param string[] $entityTypes
   *   Entity types to remediate.
   * @param string[]|null $embedTypes
   *   Restrict to these embed types, or NULL for all.
   */
  public static function buildApplyBatch(array $entityTypes, ?array $embedTypes = NULL): array {
    /** @var \Drupal\penn_onetrust\Scanner $scanner */
    $scanner = \Drupal::service('penn_onetrust.scanner');
    $operations = [];
    foreach ($entityTypes as $entityTypeId) {
      $ids = $scanner->collectIds($entityTypeId);
      foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
        $operations[] = [
          [static::class, 'operationApply'],
          [$entityTypeId, $chunk, $embedTypes],
        ];
      }
    }

    return [
      'operations' => $operations,
      'finished' => [static::class, 'finishApply'],
      'title' => t('Applying embed fixes'),
      'init_message' => t('Preparing remediation…'),
      'progress_message' => t('Processed @current of @total operations.'),
      'error_message' => t('Remediation encountered an unrecoverable error.'),
    ];
  }

  /**
   * Batch operation: remediate a chunk of entities.
   */
  public static function operationApply(string $entityTypeId, array $ids, ?array $embedTypes, array &$context): void {
    if (!isset($context['results']['entities_changed'])) {
      $context['results'] += [
        'entities_changed' => 0,
        'changes' => 0,
        'log_ids' => [],
        'errors' => 0,
      ];
    }

    /** @var \Drupal\penn_onetrust\Remediator $remediator */
    $remediator = \Drupal::service('penn_onetrust.remediator');
    if (!$remediator->isAutoFixEnabled()) {
      // The mode was switched away from auto-fix mid-run; stop making changes.
      $context['results']['aborted'] = TRUE;
      return;
    }

    $storage = \Drupal::entityTypeManager()->getStorage($entityTypeId);
    foreach ($ids as $id) {
      $entity = $storage->load($id);
      if ($entity === NULL) {
        continue;
      }
      try {
        $summary = $remediator->remediateEntity($entity, $embedTypes);
        if ($summary['changed']) {
          $context['results']['entities_changed']++;
          $context['results']['changes'] += count($summary['changes']);
          $context['results']['log_ids'] = array_merge($context['results']['log_ids'], $summary['log_ids']);
        }
      }
      catch (\Throwable $e) {
        $context['results']['errors']++;
        \Drupal::logger('penn_onetrust')->error('Remediation failed for @type @id: @message', [
          '@type' => $entityTypeId,
          '@id' => $id,
          '@message' => $e->getMessage(),
        ]);
      }
    }
    $context['message'] = t('Remediated chunk of @count @type items.', [
      '@count' => count($ids),
      '@type' => $entityTypeId,
    ]);
  }

  /**
   * Batch finished callback for apply runs.
   */
  public static function finishApply(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(t('Remediation did not complete. Already-applied changes are logged and can be rolled back individually.'));
      return;
    }
    if (!empty($results['aborted'])) {
      $messenger->addWarning(t('Remediation stopped because the module was switched back to report-only mode.'));
      return;
    }
    if (($results['entities_changed'] ?? 0) === 0) {
      $messenger->addStatus(t('Remediation complete: nothing needed changing.'));
      return;
    }
    $messenger->addStatus(t('Remediation complete: @entities item(s) changed across @changes embed fix(es). Every change is in the action log and can be rolled back.', [
      '@entities' => $results['entities_changed'],
      '@changes' => $results['changes'],
    ]));
    if (!empty($results['errors'])) {
      $messenger->addWarning(t('@errors items could not be processed; see the site log.', [
        '@errors' => $results['errors'],
      ]));
    }
  }

}
