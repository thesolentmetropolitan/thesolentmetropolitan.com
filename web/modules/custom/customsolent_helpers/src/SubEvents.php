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
      $this->containers[$nid] = (int) $this->database->query(
        'SELECT entity_id FROM {' . self::TABLE . '} WHERE field_sub_events_target_id = :nid AND deleted = 0 ORDER BY entity_id LIMIT 1',
        [':nid' => $nid])->fetchField();
    }
    return $this->containers[$nid] ?: NULL;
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
