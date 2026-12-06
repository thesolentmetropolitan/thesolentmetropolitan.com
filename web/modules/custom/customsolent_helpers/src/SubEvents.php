<?php

declare(strict_types=1);

namespace Drupal\customsolent_helpers;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Sub-events: one event that happens at different venues on different dates.
 *
 * A repair café that is at one church hall on the first Saturday of even
 * months and at another on the first Saturday of odd months is one thing
 * to a reader: "when and where is the next one?". It is entered as one
 * Event, the containing event, whose "Dates and venues" field
 * (field_sub_events) holds one sub-event per venue and date pattern. A
 * sub-event is itself an Event node, so anything an event can say (cost,
 * organiser, links) a sub-event can say differently; what it leaves blank
 * is the containing event's.
 *
 * Readers only ever meet the containing event. A sub-event is hidden from
 * every listing (see customsolent_helpers_query_node_access_alter() and
 * notInSql() for hand-written SQL) and its own address leads to the
 * containing event (SubEventRedirectSubscriber).
 *
 * Being referenced from an event's field_sub_events is what makes an event
 * a sub-event; there is no flag to forget.
 *
 * Everything about sub-events lives in this class; the module's hooks and
 * the theme only call it.
 */
final class SubEvents {

  public const FIELD = 'field_sub_events';

  private const TABLE = 'node__field_sub_events';

  /**
   * Whether the field exists (it does not before the release that adds it).
   */
  private ?bool $enabled = NULL;

  /**
   * Per-request memo: sub-event node id => containing event node id (0 none).
   *
   * @var array<int, int>
   */
  private array $containers = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
  ) {}

  /**
   * TRUE once the field is installed. Every other method is safe to call
   * before that; the SQL ones add nothing.
   */
  public function enabled(): bool {
    return $this->enabled ??= (bool) $this->entityTypeManager->getStorage('field_storage_config')->load('node.' . self::FIELD);
  }

  /**
   * The id of the event a sub-event belongs to, or NULL when the node is
   * not a sub-event.
   */
  public function containerId(int $nid): ?int {
    if (!$this->enabled() || $nid <= 0) {
      return NULL;
    }
    if (!isset($this->containers[$nid])) {
      // "None" is not remembered: a script may attach the node to an event
      // later in the same request.
      $found = (int) $this->database->query(
        'SELECT entity_id FROM {' . self::TABLE . '} WHERE field_sub_events_target_id = :nid AND deleted = 0 ORDER BY entity_id LIMIT 1',
        [':nid' => $nid])->fetchField();
      if (!$found) {
        return NULL;
      }
      $this->containers[$nid] = $found;
    }
    return $this->containers[$nid];
  }

  /**
   * The event a sub-event belongs to, or NULL.
   */
  public function container(NodeInterface $node): ?NodeInterface {
    $id = $node->isNew() ? NULL : $this->containerId((int) $node->id());
    $container = $id ? $this->entityTypeManager->getStorage('node')->load($id) : NULL;
    return $container instanceof NodeInterface ? $container : NULL;
  }

  /**
   * An event's sub-events, in the order entered. Empty for an ordinary
   * event.
   *
   * @return \Drupal\node\NodeInterface[]
   */
  public function subEvents(NodeInterface $node): array {
    if (!$node->hasField(self::FIELD) || $node->get(self::FIELD)->isEmpty()) {
      return [];
    }
    return array_values(array_filter(
      $node->get(self::FIELD)->referencedEntities(),
      static fn($sub) => $sub instanceof NodeInterface,
    ));
  }

  /**
   * Whether an event has sub-events (is a containing event).
   */
  public function has(NodeInterface $node): bool {
    return $node->hasField(self::FIELD) && !$node->get(self::FIELD)->isEmpty();
  }

  /**
   * SQL for "this node id column is a containing event", or '0' before
   * the field exists. For the events listings, which keep a containing
   * event to one row.
   */
  public function isContainerSql(string $column): string {
    if (!$this->enabled()) {
      return '0';
    }
    return "$column IN (SELECT slnt_has.entity_id FROM {" . self::TABLE . "} slnt_has WHERE slnt_has.deleted = 0)";
  }

  /**
   * Fills a containing event's own When and Where from its sub-events.
   *
   * Every listing, the place filter, the map and "has it ended?" read an
   * event's own field_when and field_where. So a containing event carries
   * a copy: every date of every sub-event, in date order, and every venue.
   * The copy is plain dates with no recurrence rule: a rule belongs to
   * one node only (two nodes sharing one corrupt each other, issue 462),
   * and the patterns stay with the sub-events, which is where the page
   * reads them from. Which sub-event a date belongs to is found again by
   * matching the date (subEventFor()).
   *
   * Called as the containing event is saved. Does nothing for an ordinary
   * event.
   */
  public function syncDatesAndVenues(NodeInterface $container): void {
    $subs = $this->subEvents($container);
    if (!$subs || !$container->hasField('field_when') || !$container->hasField('field_where')) {
      return;
    }
    $dates = [];
    $venues = [];
    foreach ($subs as $sub) {
      // A sub-event's season ("February to October") is its own: its
      // dates outside it are not dates of the containing event.
      $from = $sub->hasField('field_season_from') ? (int) $sub->get('field_season_from')->value : 0;
      $to = $sub->hasField('field_season_to') ? (int) $sub->get('field_season_to')->value : 0;
      foreach ($sub->get('field_when') as $item) {
        if ((int) $item->value <= 0) {
          continue;
        }
        if ($from && $to && !empty($item->rrule)) {
          $month = (int) (new \DateTimeImmutable('@' . (int) $item->value))
            ->setTimezone(new \DateTimeZone($item->timezone ?: date_default_timezone_get()))->format('n');
          if (!customsolent_helpers_in_season($month, $from, $to)) {
            continue;
          }
        }
        $dates[] = [
          'value' => (int) $item->value,
          'end_value' => (int) $item->end_value,
          'duration' => (int) $item->duration,
          'timezone' => (string) $item->timezone,
          'rrule' => NULL,
          'rrule_index' => NULL,
        ];
      }
      foreach ($sub->get('field_where') as $item) {
        if ($item->target_id) {
          $venues[(int) $item->target_id] = ['target_id' => (int) $item->target_id];
        }
      }
    }
    usort($dates, static fn(array $a, array $b) => [$a['value'], $a['end_value']] <=> [$b['value'], $b['end_value']]);
    $container->set('field_when', $dates);
    $container->set('field_where', array_values($venues));
  }

  /**
   * The sub-event a date of the containing event belongs to: the one with
   * a date starting at that moment (the first entered, should two share
   * it), or NULL.
   */
  public function subEventFor(NodeInterface $container, int $start): ?NodeInterface {
    return $this->subEventsFor($container, $start)[0] ?? NULL;
  }

  /**
   * Every sub-event with a date starting at that moment, in the order
   * entered: usually one, two when two venues are on the same morning.
   *
   * @return \Drupal\node\NodeInterface[]
   */
  public function subEventsFor(NodeInterface $container, int $start): array {
    $found = [];
    foreach ($this->subEvents($container) as $sub) {
      foreach ($sub->get('field_when') as $item) {
        if ((int) $item->value === $start) {
          $found[] = $sub;
          break;
        }
      }
    }
    return $found;
  }

  /**
   * Ids of the containing events with a sub-event organised by the given
   * organisation: an organiser of one venue's dates only (its own café
   * under a shared name) is named on the sub-event, not on the event.
   *
   * @return int[]
   */
  public function containersOrganisedBy(int $organisation_nid): array {
    if (!$this->enabled() || $organisation_nid <= 0) {
      return [];
    }
    return array_map('intval', $this->database->query(
      'SELECT DISTINCT s.entity_id FROM {' . self::TABLE . '} s
       JOIN {node__field_organisers} o ON o.entity_id = s.field_sub_events_target_id AND o.deleted = 0
       WHERE s.deleted = 0 AND o.field_organisers_target_id = :nid',
      [':nid' => $organisation_nid])->fetchCol());
  }

  /**
   * Fields a sub-event never speaks for: its dates and season are what
   * make it a row, and the containing event alone says what the event is
   * about, what it goes with and which dates change.
   */
  private const NOT_INHERITED = [
    'field_when', 'field_sub_events', 'field_exceptions', 'field_season_from', 'field_season_to',
    'field_primary_topic', 'field_related_topics', 'field_related_content',
  ];

  /**
   * The coming dates of a containing event, each with the sub-event it
   * belongs to: the rota. A list, earliest first, of the instance (start,
   * end, end_entered, duration, tz, with a changed date's new times
   * applied, as customsolent_helpers_apply_exception() returns it) plus
   * 'sub' (the sub-event node, or NULL). Dates that have ended, are "not
   * on", fall in a closure or outside the containing event's season are
   * left out: the same dates the listings and "Next:" count.
   *
   * @return array<int, array<string, mixed>>
   */
  public function rota(NodeInterface $container, ?int $limit = NULL, ?int $now = NULL): array {
    if (!$this->has($container) || $container->get('field_when')->isEmpty()) {
      return [];
    }
    $now ??= \Drupal::time()->getRequestTime();
    $on_time = customsolent_helpers_event_on_time($container);
    $from = $container->hasField('field_season_from') ? (int) $container->get('field_season_from')->value : 0;
    $to = $container->hasField('field_season_to') ? (int) $container->get('field_season_to')->value : 0;
    $default_tz = \Drupal::config('system.date')->get('timezone.default') ?: 'Europe/London';
    $nid = (int) $container->id();
    $rows = [];
    $taken = [];
    foreach ($container->get('field_when') as $item) {
      $start = (int) $item->value;
      if ($start <= 0) {
        continue;
      }
      $tz = $item->timezone ?: $default_tz;
      $instance = [
        'start' => $start,
        'end' => customsolent_helpers_item_end($start, (int) $item->end_value, $item->timezone ?: NULL, $on_time),
        'end_entered' => (int) $item->end_value,
        'duration' => (int) $item->duration,
        'tz' => $tz,
      ];
      $instance = customsolent_helpers_apply_exception($instance, customsolent_helpers_exception_for($container, $start, $tz), $on_time);
      if ($instance['end'] < $now) {
        continue;
      }
      $month = (int) (new \DateTimeImmutable('@' . $start))->setTimezone(new \DateTimeZone($tz))->format('n');
      if (!customsolent_helpers_in_season($month, $from ?: NULL, $to ?: NULL)) {
        continue;
      }
      $break = customsolent_helpers_break_for($nid, $start);
      if ($break && $break['kind'] === 'closure') {
        continue;
      }
      // Two sub-events on at the same moment (two venues the same
      // morning) are two dates in the copy: the first goes to the first
      // sub-event with that start, the second to the next.
      $taken[$start] = ($taken[$start] ?? -1) + 1;
      $owners = $this->subEventsFor($container, $start);
      $rows[] = $instance + ['sub' => $owners[$taken[$start]] ?? ($owners[0] ?? NULL)];
    }
    usort($rows, static fn(array $a, array $b) => $a['start'] <=> $b['start']);
    return $limit ? array_slice($rows, 0, $limit) : $rows;
  }

  /**
   * A containing event as it stands for one of its sub-events: a copy,
   * never saved, with whatever the sub-event says for itself (venue,
   * organiser, cost, links…) laid over the containing event's. A field
   * the sub-event leaves blank is the containing event's.
   */
  public function effective(NodeInterface $container, NodeInterface $sub): NodeInterface {
    $effective = clone $container;
    foreach ($sub->getFieldDefinitions() as $name => $definition) {
      if (!str_starts_with($name, 'field_') || in_array($name, self::NOT_INHERITED, TRUE)
        || !$effective->hasField($name) || $sub->get($name)->isEmpty()) {
        continue;
      }
      $effective->set($name, $sub->get($name)->getValue());
    }
    return $effective;
  }

  /**
   * The event as a card or page shows it now: for a containing event,
   * itself with the sub-event of its next date laid over (effective());
   * any other event, or a containing event with no date to come, as it
   * is.
   */
  public function displayed(NodeInterface $node, ?int $now = NULL): NodeInterface {
    $rota = $this->rota($node, 4, $now);
    $next = $rota[0] ?? NULL;
    if (!$next || !$next['sub']) {
      return $node;
    }
    $shown = $this->effective($node, $next['sub']);
    // Two sub-events on at the next moment: the card is for both, so it
    // names both venues and, where they differ, both organisers.
    foreach (array_slice($rota, 1) as $row) {
      if ($row['start'] !== $next['start'] || !$row['sub']) {
        continue;
      }
      $also = $this->effective($node, $row['sub']);
      foreach (['field_where', 'field_organisers'] as $name) {
        if (!$shown->hasField($name)) {
          continue;
        }
        $have = array_column($shown->get($name)->getValue(), 'target_id');
        foreach ($also->get($name)->getValue() as $value) {
          if (!in_array($value['target_id'], $have)) {
            $shown->get($name)->appendItem($value);
            $have[] = $value['target_id'];
          }
        }
      }
    }
    return $shown;
  }

  /**
   * Whether a sub-event save is this class's own doing (a title being
   * set as the containing event is saved), which must not save the
   * containing event again.
   */
  private bool $syncing = FALSE;

  /**
   * A sub-event was saved on its own (Smart Date adding next year's dates
   * on cron, a script, the sub-event's own edit form): its containing
   * event is saved too, so the copy of the dates and venues follows.
   */
  public function subEventSaved(NodeInterface $sub): void {
    if ($this->syncing || !($container = $this->container($sub))) {
      return;
    }
    $container->setNewRevision(FALSE);
    $container->save();
  }

  /**
   * SQL that leaves sub-events out of a hand-written query: " AND n.nid
   * NOT IN (…)" for the given node id column, or '' before the field
   * exists. For queries the node access tag does not reach.
   */
  public function notInSql(string $column): string {
    if (!$this->enabled()) {
      return '';
    }
    return " AND $column NOT IN (SELECT slnt_sub.field_sub_events_target_id FROM {" . self::TABLE . "} slnt_sub WHERE slnt_sub.deleted = 0)";
  }

  /**
   * Leaves sub-events out of a select query, by its node id column.
   */
  public function exclude(SelectInterface $query, string $column): void {
    if (!$this->enabled()) {
      return;
    }
    $subs = $this->database->select(self::TABLE, 'slnt_sub')
      ->fields('slnt_sub', ['field_sub_events_target_id'])
      ->condition('slnt_sub.deleted', 0);
    $query->condition($column, $subs, 'NOT IN');
  }

  /**
   * The title a sub-event is filed under: the containing event's, with the
   * venue ("Southampton Repair Café (Freemantle Baptist Church)"). Readers
   * never see it; editors do, in the content list.
   */
  public function subEventTitle(NodeInterface $container, NodeInterface $sub): string {
    $title = (string) $container->label();
    $venue = ($sub->hasField('field_where') && !$sub->get('field_where')->isEmpty())
      ? $sub->get('field_where')->entity?->label()
      : NULL;
    $title = $venue ? "$title ($venue)" : $title;
    return mb_substr($title, 0, 255);
  }

  /**
   * Gives each sub-event its filed title. Called as the containing event
   * is saved; saves only the sub-events whose title is out of date.
   */
  public function syncTitles(NodeInterface $container): void {
    $was = $this->syncing;
    $this->syncing = TRUE;
    try {
      foreach ($this->subEvents($container) as $sub) {
        $title = $this->subEventTitle($container, $sub);
        if ($sub->isNew() || (string) $sub->label() === $title) {
          continue;
        }
        $sub->setTitle($title);
        $sub->setNewRevision(FALSE);
        $sub->save();
      }
    }
    finally {
      $this->syncing = $was;
    }
  }

  /**
   * Deletes an event's sub-events with it. Left behind they would stop
   * being sub-events (nothing references them) and turn up in the
   * listings as events with no topic.
   */
  public function deleteWith(NodeInterface $container): void {
    $subs = array_filter($this->subEvents($container), static fn(NodeInterface $sub) => !$sub->isNew());
    if ($subs) {
      $this->entityTypeManager->getStorage('node')->delete($subs);
    }
  }

  /**
   * A sub-event's venue for its row on the containing event's form.
   */
  public function rowWhere(NodeInterface $sub): string {
    if (!$sub->hasField('field_where') || $sub->get('field_where')->isEmpty()) {
      return (string) t('(no venue yet)');
    }
    return implode(', ', array_map(static fn($term) => (string) $term->label(), $sub->get('field_where')->referencedEntities()));
  }

  /**
   * A sub-event's dates for its row on the containing event's form: the
   * pattern and the next date ("Monthly; next Sat 6 Feb, 10:30am"), or
   * the one date.
   */
  public function rowWhen(NodeInterface $sub): string {
    if (!$sub->hasField('field_when') || $sub->get('field_when')->isEmpty()) {
      return (string) t('(no dates yet)');
    }
    $first = $sub->get('field_when')->first();
    $tz = new \DateTimeZone($first->timezone ?: date_default_timezone_get());
    $phrase = '';
    if (!empty($first->rrule) && ($rule = $this->entityTypeManager->getStorage('smart_date_rule')->load($first->rrule))) {
      $phrase = customsolent_helpers_recurrence_phrase($rule, (int) $first->value, $tz);
    }
    $next = $sub->isNew() ? NULL : customsolent_helpers_event_next_instance($sub);
    $date = $next
      ? customsolent_helpers_short_when($next)
      : (new \DateTimeImmutable('@' . (int) $first->value))->setTimezone($tz)->format('D j M Y');
    if ($phrase !== '') {
      return $next ? (string) t('@phrase; next @date', ['@phrase' => $phrase, '@date' => $date]) : (string) t('@phrase; no dates to come', ['@phrase' => $phrase]);
    }
    return $next || $sub->isNew() ? $date : (string) t('@date (past)', ['@date' => $date]);
  }

}
