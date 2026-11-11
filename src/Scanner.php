<?php

/**
 * @file
 * Scans content entities for embeds affected by OneTrust auto-blocking.
 */

namespace Drupal\penn_onetrust;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\penn_onetrust\Embed\Finding;
use Drupal\penn_onetrust\EmbedDetector\EmbedDetectorInterface;

/**
 * Finds problematic embeds across text fields and media source fields.
 *
 * The scanner never writes to content; it produces report rows that are
 * stored in state for the report page and CSV export.
 */
class Scanner {

  /**
   * Entity types scanned by default.
   */
  public const DEFAULT_ENTITY_TYPES = ['node', 'block_content', 'media'];

  /**
   * Field types whose values the module can safely rewrite.
   */
  public const FIXABLE_FIELD_TYPES = ['text_long', 'text_with_summary'];

  /**
   * Maximum findings kept in state; larger scans are truncated with a note.
   */
  public const MAX_STORED_ROWS = 5000;

  /**
   * State key holding the most recent scan results.
   */
  public const STATE_KEY = 'penn_onetrust.scan_results';

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly EntityFieldManagerInterface $entityFieldManager,
    protected readonly EmbedDetectorManager $detectorManager,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly StateInterface $state,
  ) {}

  /**
   * Entity type IDs among the defaults that exist on this site.
   *
   * @return string[]
   */
  public function getApplicableEntityTypes(): array {
    $applicable = [];
    foreach (self::DEFAULT_ENTITY_TYPES as $entityTypeId) {
      $definition = $this->entityTypeManager->getDefinition($entityTypeId, FALSE);
      if ($definition !== NULL && $definition->entityClassImplements(ContentEntityInterface::class)) {
        $applicable[] = $entityTypeId;
      }
    }
    return $applicable;
  }

  /**
   * Fixable text field names for an entity type, with their bundles.
   *
   * @return array
   *   Field name => bundles array.
   */
  public function getTextFieldMap(string $entityTypeId): array {
    $map = $this->entityFieldManager->getFieldMap()[$entityTypeId] ?? [];
    $fields = [];
    foreach ($map as $fieldName => $info) {
      if (in_array($info['type'] ?? '', self::FIXABLE_FIELD_TYPES, TRUE)) {
        $fields[$fieldName] = array_keys($info['bundles'] ?? []);
      }
    }
    return $fields;
  }

  /**
   * oEmbed media source field names, which hold remote video URLs.
   *
   * @return array
   *   Field name => media bundles using it.
   */
  public function getMediaSourceFields(): array {
    if ($this->entityTypeManager->getDefinition('media_type', FALSE) === NULL) {
      return [];
    }
    $fields = [];
    foreach ($this->entityTypeManager->getStorage('media_type')->loadMultiple() as $mediaTypeId => $mediaType) {
      $source = $mediaType->getSource();
      $pluginId = $source->getPluginId();
      if (!str_starts_with($pluginId, 'oembed')) {
        continue;
      }
      $configuration = $source->getConfiguration();
      $sourceField = $configuration['source_field'] ?? NULL;
      if (is_string($sourceField) && $sourceField !== '') {
        $fields[$sourceField][] = $mediaTypeId;
      }
    }
    return $fields;
  }

  /**
   * Entity IDs that have any scannable field populated.
   *
   * @return int[]
   *   Sorted IDs.
   */
  public function collectIds(string $entityTypeId): array {
    $storage = $this->entityTypeManager->getStorage($entityTypeId);
    $query = $storage->getQuery()->accessCheck(FALSE);

    $conditions = $query->orConditionGroup();
    $found = FALSE;
    foreach (array_keys($this->getTextFieldMap($entityTypeId)) as $fieldName) {
      $conditions->exists($fieldName);
      $found = TRUE;
    }
    if ($entityTypeId === 'media') {
      foreach (array_keys($this->getMediaSourceFields()) as $fieldName) {
        $conditions->exists($fieldName);
        $found = TRUE;
      }
    }
    if ($found) {
      $query->condition($conditions);
    }
    $ids = $query->execute();
    sort($ids);
    return array_map('intval', $ids);
  }

  /**
   * Scans one entity and returns report rows.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to scan.
   * @param \Drupal\penn_onetrust\EmbedDetector\EmbedDetectorInterface[]|null $detectors
   *   Detectors to use; defaults to all.
   * @param bool $preview
   *   When TRUE, fixable rows also carry the exact changes that would be
   *   applied, without modifying anything.
   *
   * @return array[]
   *   Report rows (see storeResults() for the shape).
   */
  public function scanEntity(ContentEntityInterface $entity, ?array $detectors = NULL, bool $preview = FALSE): array {
    $detectors = $detectors ?? $this->detectorManager->getDetectors();
    $entityTypeId = $entity->getEntityTypeId();
    $textFields = array_keys($this->getTextFieldMap($entityTypeId));
    $mediaSourceFields = $entityTypeId === 'media' ? array_keys($this->getMediaSourceFields()) : [];
    $oembedGated = $mediaSourceFields !== [] && OEmbedGate::isEnabled($this->configFactory->get('penn_onetrust.settings'));

    $rows = [];
    foreach ($this->translationsOf($entity) as $langcode => $translation) {
      foreach ($textFields as $fieldName) {
        if (!$translation->hasField($fieldName)) {
          continue;
        }
        $value = $translation->get($fieldName)->value;
        if (!is_string($value) || $value === '') {
          continue;
        }
        $previewChanges = $preview ? $this->previewChanges($value, $detectors) : [];
        $attached = FALSE;
        foreach ($detectors as $detector) {
          foreach ($detector->detect($value) as $finding) {
            $rowChanges = (!$attached && $finding->isFixable()) ? $previewChanges : NULL;
            $row = $this->buildRow($entity, $translation, $langcode, $fieldName, 'text', $finding, $rowChanges);
            if ($rowChanges !== NULL) {
              $attached = TRUE;
            }
            $rows[] = $row;
          }
        }
      }

      foreach ($mediaSourceFields as $fieldName) {
        if (!$translation->hasField($fieldName)) {
          continue;
        }
        $value = $translation->get($fieldName)->value;
        if (!is_string($value) || $value === '') {
          continue;
        }
        foreach ($detectors as $detector) {
          foreach ($detector->detect($value) as $finding) {
            if ($finding->status === Finding::STATUS_MANUAL) {
              $finding = $this->mediaSourceFinding($finding, $oembedGated);
            }
            $rows[] = $this->buildRow($entity, $translation, $langcode, $fieldName, 'media_source', $finding, NULL);
          }
        }
      }
    }
    return $rows;
  }

  /**
   * Restates a manual finding in an oEmbed media source field.
   *
   * Source fields hold only a URL; core builds the player at render time, so
   * there is nothing in storage to fix. When oEmbed gating is on, the player
   * is consent-gated as it renders (see \Drupal\penn_onetrust\OEmbedGate).
   * YouTube and Vimeo always render as an iframe, so they are compliant.
   * Other providers are gated only when they return a video or rich embed,
   * not a photo or link, so they stay manual for a person to check.
   */
  protected function mediaSourceFinding(Finding $finding, bool $gated): Finding {
    if ($gated && in_array($finding->embedType, ['youtube', 'vimeo'], TRUE)) {
      return new Finding(
        $finding->embedType,
        Finding::STATUS_COMPLIANT,
        $finding->url,
        'oEmbed media: the player is gated behind OneTrust consent at render time.',
        NULL,
        $finding->severity
      );
    }
    $detail = $gated
      ? 'oEmbed media source URL. The player is gated behind OneTrust consent at render time if the provider returns a video or rich embed; check the page to confirm.'
      : 'oEmbed media source URL. Drupal builds the player at render time, so there is nothing in stored content to fix. Switch to auto-fix mode with "Gate oEmbed media behind OneTrust consent" turned on to gate it.';
    return new Finding(
      $finding->embedType,
      $finding->status,
      $finding->url,
      $detail,
      $finding->suggestion,
      $finding->severity
    );
  }

  /**
   * Computes the changes remediation would make to one field value.
   */
  protected function previewChanges(string $value, array $detectors): array {
    $handlers = [];
    $includePlaceholders = (bool) $this->configFactory->get('penn_onetrust.settings')->get('add_consent_placeholders');
    foreach ($detectors as $detector) {
      if (!$detector->supportsAutoFix() && !$includePlaceholders) {
        continue;
      }
      $handlers[$detector->getPluginId()] = $detector->getHandler();
    }
    return (new \Drupal\penn_onetrust\Embed\EmbedEngine($handlers))
      ->remediateHtml($value, $this->handlerOptions())
      ->getChanges();
  }

  /**
   * Handler options from configuration.
   */
  public function handlerOptions(): array {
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
   * Assembles one report row.
   */
  protected function buildRow(ContentEntityInterface $entity, ContentEntityInterface $translation, string $langcode, string $fieldName, string $fieldKind, Finding $finding, ?array $previewChanges): array {
    $row = [
      'entity_type' => $entity->getEntityTypeId(),
      'entity_id' => $entity->id(),
      'bundle' => $entity->bundle(),
      'title' => mb_substr((string) $translation->label(), 0, 128),
      'langcode' => $langcode,
      'field_name' => $fieldName,
      'field_kind' => $fieldKind,
    ] + $finding->toArray();
    if ($previewChanges !== NULL && $row['status'] === 'fixable') {
      $row['preview_changes'] = $previewChanges;
    }
    return $row;
  }

  /**
   * Stores scan results and totals in state.
   *
   * @param string $kind
   *   'scan' or 'preview'.
   * @param array $rows
   *   All findings rows.
   * @param array $meta
   *   Extra data: entities_scanned, entity_types, elapsed.
   */
  public function storeResults(string $kind, array $rows, array $meta = []): void {
    $totals = ['status' => [], 'embed_type' => [], 'severity' => []];
    foreach ($rows as $row) {
      $totals['status'][$row['status']] = ($totals['status'][$row['status']] ?? 0) + 1;
      $totals['embed_type'][$row['embed_type']] = ($totals['embed_type'][$row['embed_type']] ?? 0) + 1;
      if (!empty($row['severity'])) {
        $totals['severity'][$row['severity']] = ($totals['severity'][$row['severity']] ?? 0) + 1;
      }
    }
    ksort($totals['status']);
    ksort($totals['embed_type']);
    ksort($totals['severity']);

    $this->state->set(self::STATE_KEY, [
      'kind' => $kind,
      'created' => \time(),
      'totals' => $totals,
      'findings' => array_slice($rows, 0, self::MAX_STORED_ROWS),
      'truncated' => count($rows) > self::MAX_STORED_ROWS,
      'total_findings' => count($rows),
    ] + $meta);
  }

  /**
   * The most recent stored results, or an empty structure.
   */
  public function getStoredResults(): array {
    return $this->state->get(self::STATE_KEY, [
      'kind' => NULL,
      'created' => NULL,
      'totals' => ['status' => [], 'embed_type' => [], 'severity' => []],
      'findings' => [],
      'truncated' => FALSE,
      'total_findings' => 0,
    ]);
  }

  /**
   * All translations of an entity, keyed by langcode.
   */
  protected function translationsOf(ContentEntityInterface $entity): array {
    $translations = [];
    foreach ($entity->getTranslationLanguages() as $langcode => $language) {
      $translations[$langcode] = $entity->getTranslation($langcode);
    }
    return $translations ?: [$entity->language()->getId() => $entity];
  }

}
