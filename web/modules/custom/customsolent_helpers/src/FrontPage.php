<?php

declare(strict_types=1);

namespace Drupal\customsolent_helpers;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Url;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\views\Plugin\views\query\Sql;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;

/**
 * The front page's own components: the heroes and the article highlights.
 *
 * A hero ("Hero: artwork beside boxes", paragraph type hero_split) is a
 * full-width band: artwork with a caption on one side and, on the other, a
 * heading over boxes. The boxes are events from a listing display, or
 * links to organisations entered on the hero itself.
 *
 * Three listing displays split the coming events between heroes by
 * PRIMARY topic alone, so that no event is in two and every event is in
 * one: science and technology (in Culture and in Sectors), the rest of
 * Culture, and everything else (which includes an event with no primary
 * topic). The one exception: a display with too few of its own is made up
 * with events that have its topics as related ones (fill). Which topics those are is worked out here from the topic tree,
 * not written into the view.
 *
 * Everything about what these components show lives in this class; the
 * theme prints it.
 */
final class FrontPage implements TrustedCallbackInterface {

  /**
   * Hero designs whose event boxes are an at-a-glance list: dates without
   * the day of the week ("17 Oct - 31 Jan", "Next: 24 Dec, 12 - 2:30pm").
   * The boxes are the site's compact cards, whose own cached copies are
   * left as they are; the days are taken out of the hero's copy.
   */
  const BRIEF_DESIGNS = ['culture', 'formula'];

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks() {
    return ['briefDates'];
  }

  /**
   * Post-render callback: a day's short name before a day of the month
   * ("Thu 24 Dec") goes; "Every Thursday" and the like are not touched.
   */
  public static function briefDates($markup, array $element) {
    return \Drupal\Core\Render\Markup::create(preg_replace('/\b(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun) (?=\d{1,2} [A-Z][a-z]{2}\b)/', '', (string) $markup));
  }


  /**
   * The events displays made for a hero, and the rule each one follows.
   *
   * - topics: the topics, by full name, whose trees the display takes (in)
   *   or leaves out (not in).
   * - except: topics whose trees are left out of it as well.
   * - fill: when these are too few to fill the hero, the soonest events with
   *   one of the topics among their related topics make up the number.
   * - min: with fewer boxes than this the hero is not shown at all.
   * - empty: what the hero says when it is shown with no boxes.
   */
  private const HERO_DISPLAYS = [
    'view_display_hero_science_tech' => ['topics' => self::SCIENCE_TECHNOLOGY, 'in' => TRUE, 'fill' => TRUE, 'min' => 0, 'empty' => 'No science and technology events listed yet'],
    'view_display_hero_culture' => ['topics' => ['Culture'], 'except' => self::SCIENCE_TECHNOLOGY, 'in' => TRUE, 'min' => 0, 'empty' => 'No culture events listed yet'],
    'view_display_hero_everything' => ['topics' => ['Culture', ...self::SCIENCE_TECHNOLOGY], 'in' => FALSE, 'min' => 4, 'empty' => ''],
  ];

  /**
   * The topics of the science and technology hero.
   */
  private const SCIENCE_TECHNOLOGY = [
    'Culture / Science & Nature',
    'Culture / Technology',
    'Sectors / Engineering',
    'Sectors / Science',
    'Sectors / Technology',
  ];

  /**
   * Topic groups that a listing's address can name in place of one topic's
   * number: /explore/events?topic=science-technology.
   */
  private const TOPIC_GROUPS = [
    'science-technology' => ['label' => 'Science, technology, engineering and nature', 'topics' => self::SCIENCE_TECHNOLOGY],
  ];

  /**
   * A topic group by its name in the address, or NULL.
   *
   * @return array{label: string, tids: int[]}|null
   */
  public function topicGroup(mixed $name): ?array {
    $group = is_string($name) ? (self::TOPIC_GROUPS[$name] ?? NULL) : NULL;
    return $group ? ['label' => $group['label'], 'tids' => $this->treeTids($group['topics'])] : NULL;
  }

  /**
   * Displays that show the same thing whatever the address says.
   *
   * ?topic=, ?format=, ?place= and the like narrow the listing pages; the
   * front page's displays ignore them.
   */
  public const UNFILTERED_DISPLAYS = [
    'view_display_front_page',
    'view_display_hero_science_tech',
    'view_display_hero_culture',
    'view_display_hero_everything',
    'view_display_highlights',
  ];

  /**
   * How alterQuery() widens a display that is being filled: NULL (not at
   * all), 'related' (the related topics instead of the primary one), or the
   * ids of the events that make up the number.
   *
   * @var 'related'|int[]|null
   */
  private string|array|null $fill = NULL;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Whether a display ignores the address's filters.
   */
  public function isUnfiltered(?string $display_id): bool {
    return in_array($display_id, self::UNFILTERED_DISPLAYS, TRUE);
  }

  /**
   * Narrows a hero's events display to its side of the topic tree.
   */
  public function alterQuery(ViewExecutable $view, Sql $query): void {
    $rule = $view->id() === 'events_listing' ? (self::HERO_DISPLAYS[$view->current_display] ?? NULL) : NULL;
    if (!$rule) {
      return;
    }
    $tids = array_values(array_diff($this->treeTids($rule['topics']), $this->treeTids($rule['except'] ?? [])));
    if (!$tids) {
      // No such topics: the "in" display has nothing, the other all.
      if ($rule['in']) {
        $query->setWhereGroup('AND', 'slnt_hero');
        $query->addWhereExpression('slnt_hero', '1 = 0');
      }
      return;
    }
    // Primary topic only, never the related topics: one event, one hero.
    // "Not in" a subquery keeps an event that has no primary topic.
    $with = \Drupal::database()->select('node__field_primary_topic', 'slnt_pt')->fields('slnt_pt', ['entity_id'])
      ->condition('slnt_pt.field_primary_topic_target_id', $tids, 'IN');
    if ($this->fill === 'related') {
      $related = \Drupal::database()->select('node__field_related_topics', 'slnt_rt')->fields('slnt_rt', ['entity_id'])
        ->condition('slnt_rt.field_related_topics_target_id', $tids, 'IN');
      $query->setWhereGroup('AND', 'slnt_hero');
      $query->addWhere('slnt_hero', 'node_field_data.nid', $related, 'IN');
      $query->addWhere('slnt_hero', 'node_field_data.nid', $with, 'NOT IN');
      return;
    }
    $query->setWhereGroup($this->fill ? 'OR' : 'AND', 'slnt_hero');
    $query->addWhere('slnt_hero', 'node_field_data.nid', $with, $rule['in'] ? 'IN' : 'NOT IN');
    if ($this->fill) {
      $query->addWhere('slnt_hero', 'node_field_data.nid', $this->fill, 'IN');
    }
  }

  /**
   * An events display, run; made up to its full number where its rule says.
   *
   * The events that make up the number are found first and the display is
   * then run again with them, so that all of them come in date order.
   */
  private function events(string $view_id, string $display_id): ?ViewExecutable {
    $run = function (string|array|null $fill) use ($view_id, $display_id): ?ViewExecutable {
      $view = Views::getView($view_id);
      if (!$view || !$view->access($display_id)) {
        return NULL;
      }
      $this->fill = $fill;
      try {
        $view->setDisplay($display_id);
        $view->preExecute();
        $view->execute();
      }
      finally {
        $this->fill = NULL;
      }
      return $view;
    };
    $view = $run(NULL);
    if ($view && $view_id === 'events_listing' && !empty(self::HERO_DISPLAYS[$display_id]['fill'])) {
      $missing = (int) $view->getItemsPerPage() - count($view->result);
      if ($missing > 0) {
        $nids = array_values(array_unique(array_map(static fn($row): int => (int) $row->nid, $run('related')->result)));
        if ($nids) {
          return $run(array_slice($nids, 0, $missing));
        }
      }
    }
    return $view;
  }

  /**
   * Topics, by full name, and everything beneath them.
   *
   * @param string[] $names
   *
   * @return int[]
   */
  public function treeTids(array $names): array {
    if (!$names) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $roots = $storage->getQuery()->accessCheck(FALSE)->condition('vid', 'topic')->condition('name', $names, 'IN')->execute();
    $tids = [];
    foreach ($roots as $root) {
      $tids[] = (int) $root;
      foreach ($storage->loadTree('topic', (int) $root, NULL, FALSE) as $child) {
        $tids[] = (int) $child->tid;
      }
    }
    return array_values(array_unique($tids));
  }

  /**
   * What a hero shows.
   *
   * @return array
   *   - hidden: TRUE when the hero is not to be shown (too few boxes); the
   *     cache metadata must still be rendered so that it returns.
   *   - design, year_from, year_to, caption (lines), heading.
   *   - link, link_below: {title, url, external} or NULL.
   *   - events: the listing's render array, or NULL.
   *   - empty: the words in place of the boxes, or ''.
   *   - boxes: links to organisations, each {title, url, external, area,
   *     icon}.
   *   - page_title: the site's name when this hero opens the front page,
   *     with nothing but a line of text above it (the page's one h1,
   *     printed for screen readers), else ''.
   *   - cache: tags and max-age for the whole component.
   */
  public function hero(ParagraphInterface $paragraph): array {
    $text = static fn(string $field): string => $paragraph->hasField($field) ? trim((string) $paragraph->get($field)->value) : '';
    $hero = [
      'hidden' => FALSE,
      'design' => $text('field_hero_design') ?: 'culture',
      'year_from' => $text('field_year_from'),
      'year_to' => $text('field_year_to'),
      'caption' => array_values(array_filter([$text('field_caption_line_1'), $text('field_caption_line_2')], 'strlen')),
      'heading' => $text('field_heading'),
      'link' => $this->link($paragraph, 'field_link'),
      'link_below' => $this->link($paragraph, 'field_link_below'),
      'events' => NULL,
      'empty' => '',
      'boxes' => [],
      'page_title' => '',
      'cache' => ['tags' => $paragraph->getCacheTags(), 'max-age' => Cache::PERMANENT],
    ];
    $host = $paragraph->getParentEntity();
    if ($host && $host->getEntityTypeId() === 'node') {
      $front = (string) $this->configFactory->get('system.site')->get('page.front');
      $items = $host->get((string) $paragraph->get('parent_field_name')->value);
      // Words above the hero are fine; a Heading above it is the h1 itself.
      $opens = FALSE;
      foreach ($front === '/node/' . $host->id() ? $items->referencedEntities() : [] as $slice) {
        if ($slice->bundle() !== 'text') {
          $opens = (int) $slice->id() === (int) $paragraph->id();
          break;
        }
      }
      if ($opens) {
        $hero['page_title'] = (string) $this->configFactory->get('system.site')->get('name');
        $hero['cache']['tags'][] = 'config:system.site';
      }
    }

    if ($paragraph->hasField('field_view') && !$paragraph->get('field_view')->isEmpty()) {
      $view_id = (string) $paragraph->get('field_view')->target_id;
      $display_id = (string) $paragraph->get('field_view')->display_id;
      $rule = self::HERO_DISPLAYS[$display_id] ?? ['min' => 0, 'empty' => ''];
      $view = $this->events($view_id, $display_id);
      $count = 0;
      if ($view) {
        $count = count($view->result);
        $hero['cache']['tags'] = Cache::mergeTags($hero['cache']['tags'], $view->getCacheTags(), ['node_list:event']);
        if ($count && $count >= $rule['min']) {
          $hero['events'] = $view->render();
          if ($hero['events'] && in_array($hero['design'], self::BRIEF_DESIGNS, TRUE)) {
            $hero['events']['#post_render'][] = [static::class, 'briefDates'];
          }
        }
      }
      if ($count < $rule['min']) {
        $hero['hidden'] = TRUE;
      }
      elseif (!$count) {
        $hero['empty'] = $rule['empty'];
      }
      // Nothing listed can come back by the clock, only by an event being
      // saved (the tags); the day's turn is a backstop, as for listings.
      $now = $this->time->getRequestTime();
      $midnight = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->modify('tomorrow')->getTimestamp();
      $hero['cache']['max-age'] = max(60, $midnight - $now);
    }
    elseif ($paragraph->hasField('field_hero_boxes')) {
      foreach ($paragraph->get('field_hero_boxes')->referencedEntities() as $box) {
        $link = $this->link($box, 'field_link');
        if ($link) {
          $hero['boxes'][] = $link + [
            'area' => trim((string) $box->get('field_box_area')->value),
            'icon' => (string) $box->get('field_hero_icon')->value,
          ];
        }
        $hero['cache']['tags'] = Cache::mergeTags($hero['cache']['tags'], $box->getCacheTags());
      }
    }
    return $hero;
  }

  /**
   * The articles a highlights row shows, newest first, Sticky before all.
   *
   * @return array{nodes: \Drupal\node\NodeInterface[], tags: string[]}
   */
  public function highlights(): array {
    $out = ['nodes' => [], 'tags' => ['node_list:article']];
    $view = Views::getView('articles_listing');
    if (!$view || !$view->access('view_display_highlights')) {
      return $out;
    }
    $view->setDisplay('view_display_highlights');
    $view->preExecute();
    $view->execute();
    $out['tags'] = Cache::mergeTags($out['tags'], $view->getCacheTags());
    foreach ($view->result as $row) {
      if (!empty($row->_entity)) {
        $out['nodes'][] = $row->_entity;
      }
    }
    return $out;
  }

  /**
   * A link field's one value as {title, url, external}, or NULL.
   */
  public function link(ParagraphInterface $paragraph, string $field): ?array {
    if (!$paragraph->hasField($field) || $paragraph->get($field)->isEmpty()) {
      return NULL;
    }
    $item = $paragraph->get($field)->first();
    try {
      $url = $item->getUrl();
    }
    catch (\Exception) {
      return NULL;
    }
    $title = trim((string) $item->title);
    return $title === '' ? NULL : ['title' => $title, 'url' => $url->toString(), 'external' => $url->isExternal()];
  }

}
