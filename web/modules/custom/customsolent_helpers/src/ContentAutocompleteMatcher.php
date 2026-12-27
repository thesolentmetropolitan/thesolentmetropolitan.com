<?php

declare(strict_types=1);

namespace Drupal\customsolent_helpers;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityAutocompleteMatcherInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Suggestions that tell content of the same name apart.
 *
 * An event and the organisation that runs it often share a title, and
 * there are several Repair Cafés; the core autocomplete shows the title
 * alone. Here each suggestion for content reads "Repair Café" with, under
 * it, "Event 2142 · next 9 Jan, 10am · Eastleigh". The number is the one in
 * the content's edit address (/node/2142/edit). What goes in the field
 * when one is picked is unchanged: "Repair Café (2142)".
 *
 * A decorator of core's matcher, so it covers every field that chooses
 * content (series items, organisers, collaborations, sub-events …) with
 * nothing to set field by field; a View per field would have had to be
 * chosen on each, and again on every field added later.
 */
final class ContentAutocompleteMatcher implements EntityAutocompleteMatcherInterface {

  public function __construct(
    private readonly EntityAutocompleteMatcherInterface $inner,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getMatches($target_type, $selection_handler, $selection_settings, $string = '') {
    $matches = $this->inner->getMatches($target_type, $selection_handler, $selection_settings, $string);
    if ($target_type !== 'node' || !$matches) {
      return $matches;
    }
    $ids = [];
    foreach ($matches as $i => $match) {
      // The value is "Title (123)", in quotes when the title has a comma.
      if (preg_match('/\((\d+)\)"?$/', (string) $match['value'], $m)) {
        $ids[$i] = (int) $m[1];
      }
    }
    $nodes = $ids ? $this->entityTypeManager->getStorage('node')->loadMultiple(array_unique($ids)) : [];
    foreach ($ids as $i => $id) {
      if (($node = $nodes[$id] ?? NULL) instanceof NodeInterface) {
        // The label is markup, already escaped by the selection handler.
        $matches[$i]['label'] = $matches[$i]['label'] . '<br><small>' . Html::escape($this->describe($node)) . '</small>';
      }
    }
    return $matches;
  }

  /**
   * "Event 2142 · next 9 Jan, 10am · Eastleigh · unpublished".
   */
  public function describe(NodeInterface $node): string {
    $type = $this->entityTypeManager->getStorage('node_type')->load($node->bundle());
    $parts = [($type ? $type->label() : $node->bundle()) . ' ' . $node->id()];
    if ($node->bundle() === 'event') {
      $next = customsolent_helpers_event_next_instance($node);
      if ($next) {
        $parts[] = t('next @date', ['@date' => customsolent_helpers_short_when($next)]);
      }
      elseif ($node->hasField('field_when') && !$node->get('field_when')->isEmpty()) {
        $last = 0;
        foreach ($node->get('field_when') as $item) {
          $last = max($last, (int) $item->value);
        }
        $parts[] = t('past, last @date', ['@date' => \Drupal::service('date.formatter')->format($last, 'custom', 'j M Y')]);
      }
    }
    if ($node->hasField('field_where') && ($places = $node->get('field_where')->referencedEntities())) {
      $parts[] = $places[0]->label() . (count($places) > 1 ? ' +' . (count($places) - 1) : '');
    }
    if (!$node->isPublished()) {
      $parts[] = t('unpublished');
    }
    return implode(' · ', array_map('strval', $parts));
  }

}
