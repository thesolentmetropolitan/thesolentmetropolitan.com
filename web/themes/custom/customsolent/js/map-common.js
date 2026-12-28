/**
 * @file
 * What every map on the site shares (location-map.js, venue-map.js).
 *
 * Drupal.slntMap.guard(map): a finger that lands on a map while scrolling
 * down the page scrolls the page. Two fingers move and zoom the map, and a
 * line over it says so when one finger tries. A mouse drags as ever, on a
 * laptop with a touch screen too: it goes by what is pressing, not by the
 * kind of device. Taps on pegs and the zoom buttons are not affected.
 *
 * Drupal.slntMap.home(map, options): a button on the map that goes back to
 * where it began. It shows only when the map is somewhere else.
 *   - label: the button's words
 *   - go: puts the map at its beginning, without animation
 *   - chosen: optional, TRUE while a place is chosen (the button then shows
 *     wherever the map is)
 *   - reset: optional, called before going, to let go of the chosen place
 * Returns {start, update}: start() goes to the beginning without the reset;
 * update() is for when what is chosen changes.
 */
(function (Drupal) {
  'use strict';

  const HINT_MS = 1200;
  // A finger's wobble during a tap is not an attempt to move the map.
  const TAP_PX = 10;

  function guard(map) {
    const box = map.getContainer();
    const hint = document.createElement('div');
    hint.className = 'slnt-map-hint';
    hint.setAttribute('aria-hidden', 'true');
    hint.textContent = Drupal.t('Use two fingers to move the map');
    box.appendChild(hint);
    box.classList.add('slnt-map-guarded');

    // Before Leaflet hears of the press.
    box.addEventListener('pointerdown', (event) => {
      map.dragging[event.pointerType === 'touch' ? 'disable' : 'enable']();
    }, true);

    let from = null;
    let timer = 0;
    const hide = () => hint.classList.remove('is-shown');
    box.addEventListener('touchstart', (event) => {
      from = event.touches.length === 1 ? event.touches[0] : null;
      if (!from) {
        hide();
      }
    }, { passive: true, capture: true });
    box.addEventListener('touchmove', (event) => {
      if (!from || event.touches.length !== 1) {
        return;
      }
      const now = event.touches[0];
      if (Math.hypot(now.clientX - from.clientX, now.clientY - from.clientY) > TAP_PX) {
        hint.classList.add('is-shown');
        clearTimeout(timer);
        timer = setTimeout(hide, HINT_MS);
      }
    }, { passive: true, capture: true });
  }

  function home(map, options) {
    const chosen = options.chosen || (() => false);
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'slnt-map-home';
    button.textContent = options.label;
    button.hidden = true;

    const control = L.control({ position: 'topright' });
    control.onAdd = () => {
      L.DomEvent.disableClickPropagation(button);
      return button;
    };
    control.addTo(map);

    let place = null;
    const away = () => !place
      || map.getZoom() !== place.zoom
      || map.latLngToContainerPoint(place.center).distanceTo(map.getSize().divideBy(2)) > 8;
    const update = () => {
      const show = chosen() || away();
      if (!show && document.activeElement === button) {
        // The button is about to go: the keyboard stays on the map.
        map.getContainer().focus({ preventScroll: true });
      }
      button.hidden = !show;
    };
    const start = () => {
      options.go();
      place = { center: map.getCenter(), zoom: map.getZoom() };
      update();
    };
    button.addEventListener('click', () => {
      if (options.reset) {
        options.reset();
      }
      start();
    });
    map.on('moveend', update);
    // A turned phone: a map nobody has moved fits its new shape.
    map.on('resize', () => {
      if (place && !chosen() && button.hidden) {
        start();
      }
    });
    return { start, update };
  }

  Drupal.slntMap = { guard, home };
})(Drupal);
