/**
 * @file
 * Topic groups (slnt-section-strip.html.twig): one open drawer per line.
 *
 * Opening a drawer closes any other whose button is on the same line, so the
 * box under the line is always the one joined to the coloured button. Drawers
 * on other lines are left alone: closing one above would pull the page up
 * under the reader's pointer. Without this script the drawers still work.
 */
(function (Drupal, once) {
  Drupal.behaviors.slntTopicGroups = {
    attach(context) {
      once('slnt-topic-groups', '.slnt-subtopics__groups', context).forEach((groups) => {
        groups.addEventListener('click', (event) => {
          const button = event.target.closest('summary');
          // Before the browser opens it: an open one is about to close.
          if (!button || button.parentElement.open) {
            return;
          }
          const top = button.getBoundingClientRect().top;
          groups.querySelectorAll('details[open] > summary').forEach((other) => {
            if (Math.abs(other.getBoundingClientRect().top - top) < 2) {
              other.parentElement.open = false;
            }
          });
        });
      });
    },
  };
})(Drupal, once);
