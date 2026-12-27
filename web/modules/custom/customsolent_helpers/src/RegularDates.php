<?php

declare(strict_types=1);

namespace Drupal\customsolent_helpers;

use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * A regular event's dates beyond the next few: what its page says so that
 * three dates after "Next:" are not read as all there is.
 *
 * A regular event is one people come back to (a tea dance, a repair
 * café), so its page leads with the pattern and the next dates, not with
 * a list as a run's does (EventRun). Two things follow from that:
 *
 * - words after the next dates that say it carries on: "then monthly
 *   until January 2028" when the rule has an end, "and every Monday
 *   after" when it has none;
 * - for a rule with an end, every coming date in order, to open on
 *   request, each with its note ("Music by …") and with the dates it is
 *   not on in their place ("not on, moved to Sat 24 Jul").
 *
 * Everything about what those say lives here; the theme gathers the
 * instances (it already does, for "Next:") and prints the result.
 */
final class RegularDates {

  use StringTranslationTrait;

  /**
   * The words after the next dates.
   *
   * @param string $freq
   *   The rule's frequency: DAILY, WEEKLY, MONTHLY, YEARLY.
   * @param string $phrase
   *   The rule in words ("Every Monday", "Monthly on the second Sunday").
   * @param bool $unlimited
   *   Whether the rule has no end.
   * @param int $more
   *   How many dates it is on after those shown.
   * @param int|null $last
   *   The start of the last date it is on.
   * @param \DateTimeZone $tz
   *   The event's timezone.
   *
   * @return string
   *   '' when nothing follows the dates shown.
   */
  public function tail(string $freq, string $phrase, bool $unlimited, int $more, ?int $last, \DateTimeZone $tz): string {
    if ($unlimited) {
      // "Monthly on the second Sunday" is already said on the line above:
      // "and monthly after" is enough.
      $again = $freq === 'MONTHLY' && !str_contains($phrase, (string) $this->t('months')) ? (string) $this->t('monthly') : mb_strtolower(mb_substr($phrase, 0, 1)) . mb_substr($phrase, 1);
      return $again === '' ? '' : (string) $this->t('and @again after', ['@again' => $again]);
    }
    if ($more < 1 || $last === NULL) {
      return '';
    }
    $words = ['DAILY' => $this->t('daily'), 'WEEKLY' => $this->t('weekly'), 'MONTHLY' => $this->t('monthly'), 'YEARLY' => $this->t('yearly')];
    $until = (new \DateTimeImmutable('@' . $last))->setTimezone($tz)->format('F Y');
    return isset($words[$freq])
      ? (string) $this->t('then @often until @month', ['@often' => $words[$freq], '@month' => $until])
      : (string) $this->t('then until @month', ['@month' => $until]);
  }

  /**
   * Every coming date in order, for the list that opens on request.
   *
   * @param array $coming
   *   The instances not yet over, as the theme holds them (start, tz),
   *   each with 'off' (it does not run: a closure or a "not on" date)
   *   and 'note' (the line by the date, '' for none).
   * @param array $not_on
   *   Dates marked not on that have no instance of their own (the usual
   *   day of a date that was moved): Y-m-d => note.
   * @param string $today
   *   Today, Y-m-d.
   * @param \DateTimeZone $tz
   *   The event's timezone.
   *
   * @return array{label: string, rows: array<int, array{date: string, note: string, off: bool}>}|null
   *   NULL when there is nothing to list.
   */
  public function allDates(array $coming, array $not_on, string $today, \DateTimeZone $tz): ?array {
    $by_day = [];
    foreach ($coming as $instance) {
      $day = (new \DateTimeImmutable('@' . $instance['start']))->setTimezone($tz)->format('Y-m-d');
      $by_day[$day] = ['off' => !empty($instance['off']), 'note' => (string) ($instance['note'] ?? '')];
    }
    $last_on = NULL;
    foreach ($by_day as $day => $row) {
      if (!$row['off']) {
        $last_on = max($last_on ?? $day, $day);
      }
    }
    if ($last_on === NULL) {
      return NULL;
    }
    foreach ($not_on as $day => $note) {
      // Nothing is said of a date after the last one it is on.
      if ($day >= $today && $day <= $last_on) {
        $by_day[$day] = ['off' => TRUE, 'note' => $note !== '' ? $note : ($by_day[$day]['note'] ?? '')];
      }
    }
    ksort($by_day);
    $rows = [];
    // The year is said when it changes, and at the top when it is not
    // this one: a list from December into the new year must not leave the
    // reader to work out which January.
    $year = substr($today, 0, 4);
    foreach ($by_day as $day => $row) {
      if ($day > $last_on) {
        continue;
      }
      $date = new \DateTimeImmutable($day, $tz);
      $text = $date->format('D j M');
      if ($date->format('Y') !== $year) {
        $year = $date->format('Y');
        $text .= ' ' . $year;
      }
      $note = $row['note'];
      if ($row['off']) {
        $note = (string) ($note !== '' ? $this->t('not on, @why', ['@why' => $note]) : $this->t('not on'));
      }
      $rows[] = ['date' => $text, 'note' => $note, 'off' => $row['off']];
    }
    return [
      'label' => (string) $this->t('All dates to @month', ['@month' => (new \DateTimeImmutable($last_on, $tz))->format('F Y')]),
      'rows' => $rows,
    ];
  }

}
