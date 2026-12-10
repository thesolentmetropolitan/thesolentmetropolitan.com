<?php

namespace Drupal\customsolent_helpers\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\smart_date_recur\Entity\SmartDateRule;
use Symfony\Component\HttpFoundation\Request;

/**
 * The regular events report: every event that repeats, and what it is
 * doing between two dates.
 *
 * For editors, at admin/reports/regular-events. A regular event is a
 * published event with a repeat rule; radio programmes are left out (the
 * Local radio guide has its own report). A sub-event is listed under the
 * event that contains it, since that is the page a reader sees.
 *
 * The dates column answers "is it on over Christmas?": each date the rule
 * gives between From and To, with what the event itself says about that
 * date (not on, another venue, other times, a note). A date the event's
 * season leaves out is not listed. Nothing here changes anything: the
 * event's own "Date exceptions" rows are edited on the event.
 */
class RegularEventsController extends ControllerBase {

  /**
   * The report page.
   */
  public function report(Request $request): array {
    $tz_name = $this->config('system.date')->get('timezone.default') ?: 'Europe/London';
    $tz = new \DateTimeZone($tz_name);
    $today = new \DateTimeImmutable('today', $tz);
    $read = static function (?string $value, \DateTimeImmutable $default) use ($tz): \DateTimeImmutable {
      if ($value && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        try {
          return new \DateTimeImmutable($value, $tz);
        }
        catch (\Exception) {
        }
      }
      return $default;
    };
    $from = $read($request->query->get('from'), $today);
    $to = $read($request->query->get('to'), $from->modify('+27 days'));
    if ($to < $from) {
      $to = $from;
    }
    $only_dated = (bool) $request->query->get('dated');
    $window_start = $from->getTimestamp();
    $window_end = $to->modify('+1 day')->getTimestamp();

    $build = [
      '#cache' => ['max-age' => 0],
      '#attached' => ['library' => ['customsolent_helpers/regular-events']],
      '#prefix' => '<div class="slnt-regular-events">',
      '#suffix' => '</div>',
    ];
    $build['intro'] = ['#markup' => '<p>' . $this->t('Every published event that repeats, with its dates between the two days below and what the event says about each. Radio programmes are in the <a href=":guide">Local radio guide report</a>. To mark a date as not on, or at other times, edit the event and add a row to "Date exceptions". A date marked "to check" falls in a period such as the Christmas break, and readers are asked to check with the organiser; any row for that date, even one with only a note ("On as usual"), replaces that line.', [
      ':guide' => $this->moduleHandler()->moduleExists('epg') ? Url::fromRoute('epg.coverage')->toString() : '#',
    ]) . '</p>'];
    $build['filter'] = [
      '#type' => 'inline_template',
      '#template' => '<form method="get" class="slnt-regular-events__filter">
        <label>{{ "From"|t }} <input type="date" name="from" value="{{ from }}"></label>
        <label>{{ "To"|t }} <input type="date" name="to" value="{{ to }}"></label>
        <label><input type="checkbox" name="dated" value="1"{% if dated %} checked{% endif %}> {{ "Only events with a date in this period"|t }}</label>
        <button type="submit" class="button button--primary">{{ "Show"|t }}</button>
      </form>',
      '#context' => ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'dated' => $only_dated],
    ];

    // Events with a repeat rule.
    $nids = array_map('intval', $this->database()->query("SELECT DISTINCT w.entity_id
      FROM {node__field_when} w
      JOIN {node_field_data} n ON n.nid = w.entity_id AND n.default_langcode = 1
      WHERE n.status = 1 AND n.type = 'event' AND w.deleted = 0 AND w.field_when_rrule IS NOT NULL")->fetchCol());
    if ($nids && function_exists('epg_programme_nids')) {
      $nids = array_values(array_diff($nids, array_keys(epg_programme_nids($nids))));
    }
    if (!$nids) {
      $build['empty'] = ['#markup' => '<p>' . $this->t('No regular events.') . '</p>'];
      return $build;
    }

    $sub_events = customsolent_helpers_sub_events();
    $storage = $this->entityTypeManager()->getStorage('node');
    $rows = [];
    $counts = ['events' => 0, 'dated' => 0, 'not_on' => 0, 'advisory' => 0];
    foreach ($storage->loadMultiple($nids) as $node) {
      $nid = (int) $node->id();
      // A sub-event is shown under the event that contains it; blank
      // fields are that event's.
      $container = $sub_events->container($node);
      $shown = $container ? $sub_events->effective($container, $node) : $node;
      $page = $container ?: $node;

      // The pattern: a line per rule, with its usual times.
      $patterns = [];
      $dates = [];
      $season_from = $node->hasField('field_season_from') ? (int) $node->get('field_season_from')->value : 0;
      $season_to = $node->hasField('field_season_to') ? (int) $node->get('field_season_to')->value : 0;
      $exceptions_on = $container ?: $node;
      foreach ($node->get('field_when') as $item) {
        $start = (int) $item->value;
        $end = (int) $item->end_value;
        $item_tz = $item->timezone ?: $tz_name;
        $rid = (int) $item->rrule;
        if ($rid && !isset($patterns[$rid]) && ($rule = SmartDateRule::load($rid))) {
          $times = customsolent_helpers_times_text($start, $end, $item_tz);
          $patterns[$rid] = customsolent_helpers_recurrence_phrase($rule, $start, new \DateTimeZone($item_tz)) . ($times !== '' ? ', ' . $times : '');
        }
        if ($start < $window_start || $start >= $window_end) {
          continue;
        }
        $day = (new \DateTimeImmutable('@' . $start))->setTimezone(new \DateTimeZone($item_tz));
        if (!customsolent_helpers_in_season((int) $day->format('n'), $season_from ?: NULL, $season_to ?: NULL)) {
          continue;
        }
        $x = customsolent_helpers_exception_for($exceptions_on, $start, $item_tz);
        $instance = customsolent_helpers_apply_exception(['start' => $start, 'end' => $end, 'end_entered' => $end, 'tz' => $item_tz], $x);
        $label = $day->format('D j M');
        if ($x && $x['not_on']) {
          $counts['not_on']++;
          $dates[$start] = '<span class="slnt-regular-events__off"><s>' . $label . '</s> ' . $this->t('not on') . ($x['note'] !== '' ? ' (' . htmlspecialchars($x['note'], ENT_QUOTES) . ')' : '') . '</span>';
        }
        elseif ($x && ($notice = customsolent_helpers_exception_notice($x, $instance)) !== '') {
          $dates[$start] = '<span class="slnt-regular-events__changed">' . $label . ': ' . htmlspecialchars($notice, ENT_QUOTES) . '</span>';
        }
        elseif (($break = customsolent_helpers_break_for((int) $node->id(), $start)) && $break['kind'] === 'advisory') {
          $counts['advisory']++;
          $dates[$start] = '<span class="slnt-regular-events__advisory">' . $label . ' <small>' . $this->t('to check: @period', ['@period' => $break['title']]) . '</small></span>';
        }
        else {
          $dates[$start] = $label;
        }
      }
      if ($only_dated && !$dates) {
        continue;
      }
      ksort($dates);
      $counts['events']++;
      $counts['dated'] += $dates ? 1 : 0;

      $names = static fn($entities) => implode(', ', array_map(static fn($e) => htmlspecialchars($e->label(), ENT_QUOTES), $entities));
      $title = Link::fromTextAndUrl($page->label(), $page->toUrl())->toString();
      if ($container) {
        $title .= '<br><small>' . $this->t('Dates and venues row: @title', ['@title' => $node->label()]) . '</small>';
      }
      $season = '';
      if ($season_from && $season_to) {
        $month = static fn(int $m) => \DateTimeImmutable::createFromFormat('!n', (string) $m)->format('M');
        $season = '<br><small>' . $this->t('Season: @from to @to', ['@from' => $month($season_from), '@to' => $month($season_to)]) . '</small>';
      }
      $rows[] = [
        'sort' => mb_strtolower($page->label() . ' ' . $node->label()),
        'data' => [
          ['data' => ['#markup' => $title]],
          ['data' => ['#markup' => $shown->hasField('field_organisers') ? $names($shown->get('field_organisers')->referencedEntities()) : '']],
          ['data' => ['#markup' => $shown->hasField('field_where') ? $names($shown->get('field_where')->referencedEntities()) : '']],
          ['data' => ['#markup' => implode('<br>', array_map(static fn($p) => htmlspecialchars($p, ENT_QUOTES), $patterns)) . $season]],
          ['data' => ['#markup' => $dates ? implode('<br>', $dates) : '<span class="slnt-regular-events__none">' . $this->t('None') . '</span>']],
          ['data' => ['#markup' => Link::fromTextAndUrl($this->t('Edit'), Url::fromRoute('entity.node.edit_form', ['node' => $page->id()], ['query' => ['destination' => $request->getRequestUri()]]))->toString()]],
        ],
      ];
    }
    usort($rows, static fn($a, $b) => $a['sort'] <=> $b['sort']);

    $build['summary'] = ['#markup' => '<p class="slnt-regular-events__summary">' . $this->t('@events regular events; @dated have a date from @from to @to; @off dates marked not on; @advisory dates still to check (readers are asked to check with the organiser).', [
      '@events' => $counts['events'],
      '@dated' => $counts['dated'],
      '@from' => $from->format('j M Y'),
      '@to' => $to->format('j M Y'),
      '@off' => $counts['not_on'],
      '@advisory' => $counts['advisory'],
    ]) . '</p>'];
    $build['table'] = [
      '#type' => 'table',
      '#header' => [$this->t('Event'), $this->t('Organiser'), $this->t('Where'), $this->t('Repeats'), $this->t('Dates in this period'), ''],
      '#rows' => array_column($rows, 'data'),
      '#empty' => $this->t('No regular events have a date in this period.'),
      '#attributes' => ['class' => ['slnt-regular-events__table']],
    ];
    return $build;
  }

  /**
   * The database connection.
   */
  protected function database() {
    return \Drupal::database();
  }

}
