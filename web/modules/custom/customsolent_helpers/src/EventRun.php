<?php

declare(strict_types=1);

namespace Drupal\customsolent_helpers;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\node\NodeInterface;

/**
 * A run: one event entered with several separate dates and no pattern.
 *
 * A pantomime with sixteen performances, a play on three nights, a
 * festival whose days start and finish at different times: each date is
 * its own row of the event's dates, with its own start and finish. The
 * page lists them all, one to a line. A card has room for one, so it says
 * which is next and how many follow: "Next: Wed 23 Dec, 2 - 4:30pm" and
 * "12 more dates until Fri 1 Jan 2027".
 *
 * Not a run: an event with one date, a regular event (its dates carry a
 * rule and say "Every Monday") and an event with sub-events (its dates are
 * copies of theirs). Those are described elsewhere.
 *
 * Everything about what a run says lives here; the theme only prints it.
 */
final class EventRun {

  public function __construct(
    private readonly TimeInterface $time,
    private readonly SubEvents $subEvents,
  ) {}

  /**
   * What a card says about a run, or NULL when the event is not one.
   *
   * @return array{next: string, more: string, total: int, coming: int, card_date: int, expires: ?int}|null
   *   - next: the date a card shows, with its times. The next date not yet
   *     over; once they all are, the last one.
   *   - more: "12 more dates until Fri 1 Jan 2027", '' when none follow.
   *   - total / coming: how many dates in all, and how many are not over.
   *   - card_date: the start of the date in 'next'.
   *   - expires: when 'next' is over and the card must be built again;
   *     NULL once every date is.
   */
  public function summary(NodeInterface $node): ?array {
    if ($node->bundle() !== 'event' || !$node->hasField('field_when') || $node->get('field_when')->count() < 2
      || $this->subEvents->has($node)) {
      return NULL;
    }
    $on_time = customsolent_helpers_event_on_time($node);
    $dates = [];
    foreach ($node->get('field_when') as $item) {
      if (!empty($item->rrule)) {
        return NULL;
      }
      $tz = $item->timezone ?: 'Europe/London';
      $dates[] = [
        'start' => (int) $item->value,
        'end_entered' => (int) $item->end_value,
        'end' => customsolent_helpers_item_end((int) $item->value, (int) $item->end_value, $tz, $on_time),
        'tz' => $tz,
      ];
    }
    usort($dates, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
    $now = $this->time->getRequestTime();
    $coming = array_values(array_filter($dates, static fn(array $d): bool => $d['end'] >= $now));
    $shown = $coming[0] ?? end($dates);
    $more = '';
    if (count($coming) > 1) {
      $last = end($coming);
      $more = (string) \Drupal::translation()->formatPlural(
        count($coming) - 1,
        '1 more date, @last',
        '@count more dates until @last',
        ['@last' => $this->day($last, $now)],
      );
    }
    return [
      'next' => $this->day($shown, $now, TRUE),
      'more' => $more,
      'total' => count($dates),
      'coming' => count($coming),
      'card_date' => $shown['start'],
      'expires' => $coming ? $coming[0]['end'] : NULL,
    ];
  }

  /**
   * "Wed 23 Dec, 2 - 4:30pm", as a one-off event's card words its date.
   *
   * The year is given only when the date is most of a year away, where
   * "Wed 8 Dec" could be taken for this December. Times that share am or
   * pm say it once ("2 - 4:30pm"), as the one-off cards beside it do.
   */
  private function day(array $date, int $now, bool $times = FALSE): string {
    $tz = new \DateTimeZone($date['tz']);
    $start = (new \DateTimeImmutable('@' . $date['start']))->setTimezone($tz);
    $text = $start->format($date['start'] - $now > 300 * 86400 ? 'D j M Y' : 'D j M');
    $hours = $times ? customsolent_helpers_times_text($date['start'], $date['end_entered'], $date['tz']) : '';
    if (preg_match('/^(\S+?)(am|pm) - (\S+?)\2$/', $hours, $m)) {
      $hours = $m[1] . ' - ' . $m[3] . $m[2];
    }
    return $hours !== '' ? $text . ', ' . $hours : $text;
  }

}
