<?php

namespace Drupal\epg\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;

/**
 * The coverage report: is the guide in good order?
 *
 * For editors, at admin/reports/local-radio-guide. What it shows is
 * epg_coverage()'s: for each station, how many of the next fourteen days
 * have programmes, which of the next seven have none, how many
 * programmes have no topic (a new show arrives untagged, and the
 * attention list names those that arrived in the latest update), and
 * the latest schedule update's own account of itself, kept in State by
 * whatever ran it (shown as given: a level, ok, warn or fail, a note and
 * counts). The attention list at the top gathers what needs an editor.
 * The same report goes by email (epg_coverage_notify()).
 */
class CoverageController extends ControllerBase {

  /**
   * The report page.
   */
  public function report(): array {
    $coverage = epg_coverage();
    $formatter = \Drupal::service('date.formatter');
    $build = ['#cache' => ['max-age' => 0], '#attached' => ['library' => ['epg/coverage']], '#prefix' => '<div class="epg-coverage">', '#suffix' => '</div>'];
    if (!$coverage['stations']) {
      $build['empty'] = ['#markup' => '<p>' . $this->t('No stations are in the guide yet.') . '</p>'];
      return $build;
    }
    $stations = epg_stations();
    $attention = [];
    foreach ($coverage['attention'] as $item) {
      $name = Link::fromTextAndUrl($item['station'], $stations[$item['nid']]['node']->toUrl())->toString();
      $text = htmlspecialchars($item['text'], ENT_QUOTES);
      // The new programmes to tag link to their edit forms.
      foreach ($coverage['stations'][$item['nid']]['fresh'] as $fresh) {
        $text = str_replace(htmlspecialchars($fresh['title'], ENT_QUOTES), Link::fromTextAndUrl($fresh['title'], Url::fromRoute('entity.node.edit_form', ['node' => $fresh['nid']]))->toString(), $text);
      }
      $attention[] = ['#markup' => $name . ': ' . $text];
    }
    $build['attention'] = [
      '#type' => 'container',
      '#attributes' => ['class' => $attention ? ['epg-coverage__attention'] : ['epg-coverage__attention', 'epg-coverage__attention--none']],
      'heading' => ['#markup' => '<strong>' . ($attention ? $this->formatPlural(count($attention), 'One thing needs attention', '@count things need attention') : $this->t('Nothing needs attention')) . '</strong>'],
    ];
    if ($attention) {
      $build['attention']['list'] = ['#theme' => 'item_list', '#items' => $attention];
    }
    $run = $coverage['run'];
    if ($run) {
      $build['run'] = ['#markup' => '<p class="epg-coverage__run">' . $this->t('Latest update run: started @started, took @took; @outcomes.', [
        '@started' => $formatter->format((int) $run['started'], 'custom', 'l j F H:i'),
        '@took' => $formatter->formatInterval(max(1, (int) $run['finished'] - (int) $run['started']), 2),
        '@outcomes' => implode(', ', array_map(static fn($code, $n) => $n . ' ' . $code, array_keys($run['outcomes'] ?? []), $run['outcomes'] ?? [])),
      ]) . '</p>'];
    }
    else {
      $build['run'] = ['#markup' => '<p class="epg-coverage__run">' . $this->t('No update run has been recorded yet.') . '</p>'];
    }

    $rows = [];
    foreach ($coverage['stations'] as $nid => $s) {
      $update = $s['update'];
      $changes = [];
      foreach (['new' => $this->t('New'), 'pruned' => $this->t('Dropped'), 'kept' => $this->t('Kept unread')] as $key => $label) {
        if (!empty($update[$key])) {
          $changes[] = $label . ': ' . implode(', ', array_slice($update[$key], 0, 8)) . (count($update[$key]) > 8 ? ' …' : '');
        }
      }
      $rows[] = [
        'data' => [
          ['data' => ['#markup' => Link::fromTextAndUrl($s['label'], $stations[$nid]['node']->toUrl())->toString()]],
          ['data' => ['#markup' => $s['ahead'] . ' / ' . $coverage['days_ahead']], 'class' => ['epg-coverage__days']],
          ['data' => ['#markup' => $s['empty'] ? '<span class="epg-coverage__empty">' . implode(', ', $s['empty']) . '</span>' : '—']],
          ['data' => ['#markup' => (string) $s['programmes']], 'class' => ['epg-coverage__days']],
          ['data' => ['#markup' => (string) $s['untagged']], 'class' => ['epg-coverage__days']],
          ['data' => ['#markup' => $update ? $formatter->format((int) $update['time'], 'custom', 'D j M H:i') . '<br><small>' . $this->t('@ago ago', ['@ago' => $formatter->formatTimeDiffSince((int) $update['time'], ['granularity' => 1])]) . '</small>' : '—']],
          ['data' => ['#markup' => '<span class="epg-coverage__level epg-coverage__level--' . $s['level'] . '">' . $this->levelLabel($s['level']) . '</span>' . ($update ? '<span class="epg-coverage__note">' . htmlspecialchars((string) $update['note'], ENT_QUOTES) . ($changes ? '<br>' . htmlspecialchars(implode('. ', $changes), ENT_QUOTES) : '') . '</span>' : '')]],
        ],
      ];
    }
    $build['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Station'),
        $this->t('Days ahead'),
        $this->t('Empty days (next @n)', ['@n' => $coverage['days_full']]),
        $this->t('Programmes'),
        $this->t('Untagged'),
        $this->t('Last update'),
        $this->t('Result'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No stations.'),
    ];
    $build['notes'] = ['#markup' => '<p><small>' . $this->t('Days ahead: of the next @n days, how many have at least one programme listed. Empty days: days in the coming week with nothing listed, which a reader sees as a gap. Programmes: shows with a date in the next @n days. Untagged: those with no primary topic (most are left so on purpose; the attention list names only the new arrivals). Result: the latest update\'s own account: ok, needs a look (what it read looked partial, so nothing was dropped), or failed. The same report goes by email when something new needs attention, and on Mondays.', ['@n' => $coverage['days_ahead']]) . '</small></p>'];
    return $build;
  }

  /**
   * The word for a level.
   */
  protected function levelLabel(string $level): string {
    return match ($level) {
      'ok' => (string) $this->t('OK'),
      'warn' => (string) $this->t('Needs a look'),
      'fail' => (string) $this->t('Failed'),
      default => (string) $this->t('No update recorded'),
    };
  }

}
