/**
 * @file
 * Topic groups (slnt-section-strip.html.twig): one open at a time.
 *
 * As in the main menu, opening a group closes the one that was open. The
 * drawers share a name, so the browser does that by itself; this script also
 * does it for browsers that do not know the name, and keeps the button that
 * was pressed where it is: a group closing above it would pull it up from
 * under the pointer, so the page is scrolled by as much, frame by frame
 * while the group closes. (Near the top of the page there may be less to
 * scroll than that; the button then moves by what is left.)
 */
(function (Drupal, once) {
  const HOLD_MS = 400;
  let holding = 0;

  function hold(button) {
    const top = button.getBoundingClientRect().top;
    const until = performance.now() + HOLD_MS;
    const mine = ++holding;
    const stop = () => {
      if (holding === mine) {
        holding++;
      }
    };
    // The reader's own scrolling comes first.
    ['wheel', 'touchmove', 'keydown'].forEach((type) => window.addEventListener(type, stop, { once: true, passive: true }));
    const step = () => {
      if (holding !== mine) {
        return;
      }
      const moved = button.getBoundingClientRect().top - top;
      if (Math.abs(moved) >= 1) {
        window.scrollBy({ top: moved, behavior: 'instant' });
      }
      if (performance.now() < until) {
        requestAnimationFrame(step);
      }
    };
    requestAnimationFrame(step);
  }

  Drupal.behaviors.slntTopicGroups = {
    attach(context) {
      once('slnt-topic-groups', '.slnt-subtopics__groups', context).forEach((groups) => {
        groups.addEventListener('click', (event) => {
          const button = event.target.closest('summary');
          // Before the browser opens it: an open one is about to close.
          if (!button || button.parentElement.open) {
            return;
          }
          const others = groups.querySelectorAll('details[open]');
          if (!others.length) {
            return;
          }
          hold(button);
          others.forEach((other) => {
            other.open = false;
          });
        });
      });
    },
  };
})(Drupal, once);
