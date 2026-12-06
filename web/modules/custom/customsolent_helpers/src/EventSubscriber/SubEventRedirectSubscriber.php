<?php

declare(strict_types=1);

namespace Drupal\customsolent_helpers\EventSubscriber;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\customsolent_helpers\SubEvents;
use Drupal\node\NodeInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends a sub-event's own address to its containing event.
 *
 * A sub-event is never linked to, but it is a node and so has a page.
 * Anyone who reaches it (an old link, a guessed node id) is taken to the
 * event readers are meant to see. Editing is unaffected: only the view
 * page redirects.
 */
final class SubEventRedirectSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly SubEvents $subEvents,
    private readonly RouteMatchInterface $routeMatch,
  ) {}

  public static function getSubscribedEvents(): array {
    // After the router (32) has matched the route and loaded the node.
    return [KernelEvents::REQUEST => ['onRequest', 28]];
  }

  public function onRequest(RequestEvent $event): void {
    if (!$event->isMainRequest() || $this->routeMatch->getRouteName() !== 'entity.node.canonical') {
      return;
    }
    $node = $this->routeMatch->getParameter('node');
    if (!$node instanceof NodeInterface || $node->bundle() !== 'event') {
      return;
    }
    $container = $this->subEvents->container($node);
    if (!$container) {
      return;
    }
    $url = $container->toUrl()->toString(TRUE);
    $response = new LocalRedirectResponse($url->getGeneratedUrl(), 301);
    $response->addCacheableDependency($url);
    $response->addCacheableDependency($node);
    $response->addCacheableDependency($container);
    $response->addCacheableDependency((new CacheableMetadata())->addCacheTags(['node_list:event']));
    $event->setResponse($response);
  }

}
