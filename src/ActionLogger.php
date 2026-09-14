<?php

/**
 * @file
 * Persistent action log with rollback data.
 */

namespace Drupal\penn_onetrust;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Datetime\DrupalDateTime;

/**
 * Records every action the module performs, for review and rollback.
 *
 * One row is written per entity field (per language) that was changed, so a
 * rollback restores the exact previous content of that field.
 */
class ActionLogger {

  /**
   * Action names recorded in the log.
   */
  public const ACTION_FIXED = 'fixed';

  public const ACTION_FLAGGED = 'flagged';

  public const ACTION_ROLLED_BACK = 'rolled_back';

  public const ACTION_SCAN = 'scan';

  /**
   * Maximum length stored in the message column before truncation.
   */
  private const MESSAGE_LENGTH = 1024;

  public function __construct(
    protected readonly Connection $database,
    protected readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * Writes one log entry.
   *
   * @param string $action
   *   One of the ACTION_* constants.
   * @param array $entry
   *   Keys: entity_type, entity_id, bundle, field_name, langcode,
   *   embed_type, original_value, new_value, message.
   *
   * @return int
   *   The log entry ID.
   */
  public function log(string $action, array $entry): int {
    $now = (new DrupalDateTime('now'))->getTimestamp();
    $record = [
      'uid' => $this->currentUser->id(),
      'created' => $now,
      'action' => $action,
      'entity_type' => (string) ($entry['entity_type'] ?? ''),
      'entity_id' => (string) ($entry['entity_id'] ?? ''),
      'bundle' => (string) ($entry['bundle'] ?? ''),
      'field_name' => (string) ($entry['field_name'] ?? ''),
      'langcode' => (string) ($entry['langcode'] ?? ''),
      'embed_type' => (string) ($entry['embed_type'] ?? ''),
      'original_value' => $this->serialize($entry['original_value'] ?? NULL),
      'new_value' => $this->serialize($entry['new_value'] ?? NULL),
      'message' => Unicode::truncate((string) ($entry['message'] ?? ''), self::MESSAGE_LENGTH, TRUE, TRUE),
    ];
    return (int) $this->database->insert('penn_onetrust_action_log')
      ->fields($record)
      ->execute();
  }

  /**
   * Loads one log entry.
   */
  public function load(int $id): ?array {
    $row = $this->database->select('penn_onetrust_action_log', 'l')
      ->fields('l')
      ->condition('lid', $id)
      ->execute()
      ->fetchAssoc();
    return $row ?: NULL;
  }

  /**
   * Loads recent log entries for the admin listing.
   *
   * @return array[]
   */
  public function loadRecent(int $limit = 50, int $offset = 0): array {
    return $this->database->select('penn_onetrust_action_log', 'l')
      ->fields('l')
      ->orderBy('lid', 'DESC')
      ->range($offset, $limit)
      ->execute()
      ->fetchAllAssoc('lid', \PDO::FETCH_ASSOC);
  }

  /**
   * Counts all entries, optionally filtered by action.
   */
  public function count(?string $action = NULL): int {
    $query = $this->database->select('penn_onetrust_action_log', 'l');
    if ($action !== NULL) {
      $query->condition('action', $action);
    }
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Deletes entries older than the given number of days.
   *
   * @return int
   *   Number of entries deleted.
   */
  public function purge(int $days): int {
    if ($days <= 0) {
      return 0;
    }
    $cutoff = (new DrupalDateTime('now'))->getTimestamp() - ($days * 86400);
    return (int) $this->database->delete('penn_onetrust_action_log')
      ->condition('created', $cutoff, '<')
      ->execute();
  }

  /**
   * Serializes values for storage.
   */
  private function serialize($value): string {
    if ($value === NULL || $value === '') {
      return '';
    }
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $json === FALSE ? '' : $json;
  }

}
