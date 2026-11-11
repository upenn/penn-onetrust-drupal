<?php

/**
 * @file
 * Applies automatic embed fixes to content, with revisioning and rollback.
 */

namespace Drupal\penn_onetrust;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\penn_onetrust\Embed\EmbedEngine;
use Drupal\penn_onetrust\Embed\RemediationResult;

/**
 * Rewrites embeds in text fields and restores logged originals on rollback.
 *
 * Only Vimeo (DNT) and YouTube (youtube-nocookie.com) are rewritten. Every
 * field rewrite is logged with its full original and new value so any change
 * can be rolled back exactly.
 */
class Remediator {

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly EmbedDetectorManager $detectorManager,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly ActionLogger $logger,
  ) {}

  /**
   * Whether the module is allowed to modify content right now.
   */
  public function isAutoFixEnabled(): bool {
    return $this->configFactory->get('penn_onetrust.settings')->get('mode') === 'auto_fix';
  }

  /**
   * Builds the pure engine over all auto-fixing handlers.
   *
   * @return \Drupal\penn_onetrust\Embed\EmbedEngine
   */
  public function getEngine(): EmbedEngine {
    $handlers = [];
    $includePlaceholders = (bool) $this->configFactory->get('penn_onetrust.settings')->get('add_consent_placeholders');
    foreach ($this->detectorManager->getDetectors() as $detector) {
      if ($detector->supportsAutoFix() || $includePlaceholders) {
        $handlers[$detector->getPluginId()] = $detector->getHandler();
      }
    }
    return new EmbedEngine($handlers);
  }

  /**
   * Remediate an HTML fragment without touching any entity.
   */
  public function remediateHtml(string $html): RemediationResult {
    return $this->getEngine()->remediateHtml($html, $this->handlerOptions());
  }

  /**
   * Remediate an HTML fragment only for specific embed types.
   *
   * @param string[] $embedTypes
   *   Handler/detector IDs to restrict the pass to.
   */
  public function remediateHtmlFor(array $embedTypes, string $html): RemediationResult {
    $handlers = [];
    foreach ($this->detectorManager->getDetectors($embedTypes) as $id => $detector) {
      $handlers[$id] = $detector->getHandler();
    }
    return (new EmbedEngine($handlers))->remediateHtml($html, $this->handlerOptions());
  }

  /**
   * Rewrites provider markup served inside core's oEmbed iframe document.
   *
   * Only the YouTube (nocookie) and Vimeo (DNT) URL rewrites apply.
   * Placeholders are never added: the placeholder script does not run inside
   * that document, so a placeholder there would never load.
   */
  public function rewriteOembedHtml(string $html): RemediationResult {
    $handlers = [];
    foreach ($this->detectorManager->getDetectors(['youtube', 'vimeo']) as $id => $detector) {
      $handlers[$id] = $detector->getHandler();
    }
    $options = ['add_consent_placeholders' => FALSE] + $this->handlerOptions();
    return (new EmbedEngine($handlers))->remediateHtml($html, $options);
  }

  /**
   * Applies all safe fixes to one entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to remediate. It is saved only when something changed.
   * @param string[]|null $embedTypes
   *   Restrict remediation to these embed types, or NULL for all.
   *
   * @return array
   *   Summary: changed (bool), changes (array), log_ids (array),
   *   revision_created (bool).
   */
  public function remediateEntity(ContentEntityInterface $entity, ?array $embedTypes = NULL): array {
    $config = $this->configFactory->get('penn_onetrust.settings');
    $engine = $this->getEngine();
    if ($embedTypes !== NULL) {
      $handlers = [];
      foreach ($this->detectorManager->getDetectors($embedTypes) as $id => $detector) {
        $handlers[$id] = $detector->getHandler();
      }
      $engine = new EmbedEngine($handlers);
    }
    $options = $this->handlerOptions();

    $summary = ['changed' => FALSE, 'changes' => [], 'log_ids' => [], 'revision_created' => FALSE];
    $pendingLogs = [];

    $fieldDefinitions = $entity->getFieldDefinitions();
    foreach ($fieldDefinitions as $fieldName => $definition) {
      if (!in_array($definition->getType(), Scanner::FIXABLE_FIELD_TYPES, TRUE)) {
        continue;
      }

      foreach ($entity->getTranslationLanguages() as $langcode => $language) {
        $translation = $entity->getTranslation($langcode);
        $items = $translation->get($fieldName);
        $value = $items->value;
        if (!is_string($value) || $value === '') {
          continue;
        }

        $result = $engine->remediateHtml($value, $options);
        if (!$result->hasChanges()) {
          continue;
        }

        $items->value = $result->getHtml();
        $summary['changed'] = TRUE;
        $summary['changes'] = array_merge($summary['changes'], array_map(
          static fn(array $change): array => $change + ['field_name' => $fieldName, 'langcode' => $langcode],
          $result->getChanges()
        ));
        $pendingLogs[] = [
          'entity_type' => $entity->getEntityTypeId(),
          'entity_id' => $entity->id(),
          'bundle' => $entity->bundle(),
          'field_name' => $fieldName,
          'langcode' => $langcode,
          'embed_type' => implode(', ', array_unique(array_column($result->getChanges(), 'embed_type'))),
          'original_value' => $value,
          'new_value' => $result->getHtml(),
          'message' => $this->summarizeChanges($result->getChanges()),
        ];
      }
    }

    if (!$summary['changed']) {
      return $summary;
    }

    if ($entity instanceof RevisionLogInterface && $config->get('create_revisions')) {
      $entity->setNewRevision(TRUE);
      $entity->setRevisionLogMessage('OneTrust remediation: ' . $this->summarizeChanges($summary['changes']));
      $entity->setRevisionCreationTime(\time());
      $summary['revision_created'] = TRUE;
    }
    $this->entityTypeManager->getStorage($entity->getEntityTypeId())->save($entity);

    foreach ($pendingLogs as $entry) {
      $summary['log_ids'][] = $this->logger->log(ActionLogger::ACTION_FIXED, $entry);
    }
    return $summary;
  }

  /**
   * Restores the original field value recorded in a log entry.
   *
   * @param array $logRow
   *   A row from the action log with action ACTION_FIXED.
   *
   * @return true|string
   *   TRUE on success, or an error string explaining why not.
   */
  public function rollback(array $logRow) {
    $storage = $this->entityTypeManager->getStorage($logRow['entity_type']);
    $entity = $storage->load($logRow['entity_id']);
    if (!$entity instanceof ContentEntityInterface) {
      return 'The item it was applied to no longer exists.';
    }

    $langcode = (string) $logRow['langcode'];
    if ($langcode !== '' && !$entity->hasTranslation($langcode)) {
      return 'The translation it was applied to no longer exists.';
    }
    $translation = $langcode !== '' ? $entity->getTranslation($langcode) : $entity;

    $fieldName = (string) $logRow['field_name'];
    if (!$translation->hasField($fieldName)) {
      return 'The field it was applied to no longer exists.';
    }

    $loggedNew = json_decode((string) $logRow['new_value'], TRUE);
    $original = json_decode((string) $logRow['original_value'], TRUE);
    if (!is_string($original)) {
      return 'This log entry has no stored original to restore.';
    }

    $current = $translation->get($fieldName)->value;
    if ($current !== $loggedNew) {
      return 'The content has been edited since the fix was applied; rolling back would overwrite those edits. Restore it from the entity revision history instead.';
    }

    $translation->get($fieldName)->value = $original;
    if ($entity instanceof RevisionLogInterface && $this->configFactory->get('penn_onetrust.settings')->get('create_revisions')) {
      $entity->setNewRevision(TRUE);
      $entity->setRevisionLogMessage('OneTrust remediation rolled back (log entry #' . $logRow['lid'] . ').');
      $entity->setRevisionCreationTime(\time());
    }
    $storage->save($entity);

    $this->logger->log(ActionLogger::ACTION_ROLLED_BACK, [
      'entity_type' => $logRow['entity_type'],
      'entity_id' => $logRow['entity_id'],
      'bundle' => $logRow['bundle'],
      'field_name' => $fieldName,
      'langcode' => $langcode,
      'embed_type' => $logRow['embed_type'],
      'original_value' => $loggedNew,
      'new_value' => $original,
      'message' => 'Rolled back log entry #' . $logRow['lid'] . ': ' . $logRow['message'],
    ]);
    return TRUE;
  }

  /**
   * Handler options from configuration.
   */
  protected function handlerOptions(): array {
    $config = $this->configFactory->get('penn_onetrust.settings');
    return [
      'vimeo_dnt_value' => (string) $config->get('vimeo_dnt_value'),
      'add_consent_placeholders' => (bool) $config->get('add_consent_placeholders'),
      'consent_placeholder_category' => (string) $config->get('consent_placeholder_category'),
      'consent_placeholder_heading' => (string) $config->get('consent_placeholder_heading'),
      'consent_placeholder_message' => (string) $config->get('consent_placeholder_message'),
      'consent_placeholder_button_label' => (string) $config->get('consent_placeholder_button_label'),
    ];
  }

  /**
   * Compact human summary of a change list.
   */
  protected function summarizeChanges(array $changes): string {
    $lines = [];
    foreach ($changes as $change) {
      $lines[] = $change['embed_type'] . ': ' . $change['from'] . ' → ' . $change['to'];
    }
    return implode("\n", $lines);
  }

}
