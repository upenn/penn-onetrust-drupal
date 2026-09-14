<?php

/**
 * @file
 * Base class for embed detector plugins.
 */

namespace Drupal\penn_onetrust\EmbedDetector;

use Drupal\penn_onetrust\Embed\EmbedHandlerInterface;
use Drupal\penn_onetrust\Embed\RemediationResult;

/**
 * Delegates all embed logic to the pure-PHP handler named in the definition.
 */
abstract class EmbedDetectorBase implements EmbedDetectorInterface {

  /**
   * The wrapped pure-PHP handler.
   *
   * @var \Drupal\penn_onetrust\Embed\EmbedHandlerInterface
   */
  protected EmbedHandlerInterface $handler;

  /**
   * The translated plugin label.
   */
  protected string $label;

  public function __construct(
    protected readonly array $configuration,
    protected readonly string $pluginId,
    protected readonly array $pluginDefinition,
  ) {
    $handlerClass = $pluginDefinition['handler'];
    $this->handler = new $handlerClass();
    $this->label = (string) $pluginDefinition['label'];
  }

  /**
   * The wrapped handler, for callers that want engine semantics directly.
   */
  public function getHandler(): EmbedHandlerInterface {
    return $this->handler;
  }

  /**
   * {@inheritdoc}
   */
  public function getPluginId(): string {
    return $this->pluginId;
  }

  /**
   * {@inheritdoc}
   */
  public function getPluginDefinition(): array {
    return $this->pluginDefinition;
  }

  /**
   * {@inheritdoc}
   */
  public function getId(): string {
    return $this->pluginId;
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): string {
    return $this->label;
  }

  /**
   * {@inheritdoc}
   */
  public function supportsAutoFix(): bool {
    return $this->handler->supportsAutoFix();
  }

  /**
   * {@inheritdoc}
   */
  public function detect(string $html): array {
    return $this->handler->detect($html);
  }

  /**
   * {@inheritdoc}
   */
  public function remediateHtml(string $html, array $options = []): RemediationResult {
    return $this->handler->remediateHtml($html, $options);
  }

  /**
   * {@inheritdoc}
   */
  public function getManualGuidance(): string {
    return $this->handler->getManualGuidance();
  }

}
