<?php

/**
 * @file
 * Cache context separating admin and editor-preview renders from the site.
 */

namespace Drupal\penn_onetrust\Cache;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextInterface;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\Routing\RouteMatchInterface;

/**
 * Varies by whether the current route shows content to editors.
 *
 * Gated oEmbed media must not be served to editors, and the CKEditor media
 * preview route (media.filter.preview) is not flagged as an admin route, so
 * it is listed explicitly. Without this context a gated render cached on the
 * public site could be reused in the editor preview, or vice versa.
 *
 * Cache context ID: penn_onetrust_admin_route.
 */
final class AdminRouteCacheContext implements CacheContextInterface {

  public const ID = 'penn_onetrust_admin_route';

  /**
   * Routes that render content for editors but are not admin routes.
   */
  private const EDITOR_ROUTES = ['media.filter.preview'];

  public function __construct(
    private readonly AdminContext $adminContext,
    private readonly RouteMatchInterface $routeMatch,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getLabel() {
    return t('Penn OneTrust: admin or editor route');
  }

  /**
   * {@inheritdoc}
   */
  public function getContext() {
    return $this->isEditorRoute() ? 'admin' : 'site';
  }

  /**
   * Whether the current route is an admin or editor-preview route.
   */
  public function isEditorRoute(): bool {
    return $this->adminContext->isAdminRoute()
      || in_array($this->routeMatch->getRouteName(), self::EDITOR_ROUTES, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata() {
    return new CacheableMetadata();
  }

}
