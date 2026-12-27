/**
 * @file
 * The programme guide: the view switch in page, the line for now, the
 * "on now" marks kept up to the minute, the scroll bar above the grid,
 * the shaded edges, the chevrons that page the day and lead on to the
 * next at its edge, Go to now, which brings the line back into view,
 * and the ringed cell a programme page led to (#voice-fm--the-show-1830)
 * or the ringed row a station page led to (#voice-fm). Without this
 * script the links still switch the view and the day by a full page, and
 * the grid scrolls with its own bar.
 */
(function (Drupal, once) {
  'use strict';
  Drupal.behaviors.epgGuide = {
    attach: function (context) {
      once('epg-guide', '.epg', context).forEach(function (root) {
        var windowStart = parseInt(root.getAttribute('data-window-start'), 10) || 0;
        var windowEnd = parseInt(root.getAttribute('data-window-end'), 10) || 0;
        var nowLine = root.querySelector('.epg__now');
        var grid = root.querySelector('.epg__grid');
        var scroller = root.querySelector('.epg__scroller');
        var frame = root.querySelector('.epg__frame');
        var bar = root.querySelector('.epg__scrollbar');
        var barInner = root.querySelector('.epg__scrollbar-inner');
        var nowButton = root.querySelector('.epg__scroll--now');
        var stickyBar = root.querySelector('.epg__bar');
        var headCopy = root.querySelector('.epg__head');

        // The bar over the grid stays at the top of the window (CSS). Under
        // it, once the grid's own head has scrolled away, hangs a copy of
        // that head: the hours (with the peg of the line for now) in the
        // timeline, the station names in the columns. A copy, as the real
        // head can only stick to the box that scrolls sideways. It is for
        // the eye and the pointer: hidden from assistive technology and
        // left out of the tab order, since the real one is still there.
        function fillHead() {
          if (!headCopy || !grid) {
            return;
          }
          headCopy.textContent = '';
          var view = root.getAttribute('data-view');
          if (view === 'list') {
            return;
          }
          var copy = grid.cloneNode(false);
          if (view === 'timeline') {
            copy.appendChild(grid.querySelector('.epg__hours').cloneNode(true));
            if (nowLine) {
              copy.appendChild(nowLine.cloneNode(true));
            }
          }
          else {
            copy.appendChild(grid.querySelector('.epg__corner').cloneNode(true));
            grid.querySelectorAll('.epg__station-name').forEach(function (name) {
              var n = name.cloneNode(true);
              n.removeAttribute('id');
              copy.appendChild(n);
            });
          }
          copy.querySelectorAll('a').forEach(function (a) {
            a.setAttribute('tabindex', '-1');
          });
          headCopy.appendChild(copy);
        }
        function placeHead() {
          if (!headCopy || !grid || !stickyBar || !scroller) {
            return;
          }
          // An editor's fixed toolbar pads the body by its height. (Drupal's
          // own displace offset also counts Gin's second toolbar, which
          // scrolls away, and left a gap.)
          root.style.setProperty('--epg-top', window.getComputedStyle(document.body).paddingTop);
          var view = root.getAttribute('data-view');
          var under = stickyBar.getBoundingClientRect().bottom;
          var box = grid.getBoundingClientRect();
          headCopy.hidden = view === 'list' || box.top >= under || box.bottom < under + 80;
          if (!headCopy.hidden) {
            headCopy.scrollLeft = scroller.scrollLeft;
            var line = headCopy.querySelector('.epg__now');
            if (line && nowLine) {
              line.hidden = nowLine.hidden;
            }
          }
        }
        // How much of the top of the window the bar and the copy cover, so
        // that what is scrolled to is not put beneath them.
        function covered() {
          if (!stickyBar) {
            return 0;
          }
          var top = parseFloat(window.getComputedStyle(stickyBar).top) || 0;
          return top + stickyBar.offsetHeight + (root.getAttribute('data-view') === 'vertical' ? 60 : 30);
        }
        window.addEventListener('scroll', placeHead, { passive: true });

        // The days either side of the one shown, from the day links: a
        // chevron at the edge of the day names the next one and leads there.
        var days = Array.prototype.slice.call(root.querySelectorAll('.epg__day'));
        var dayIndex = days.findIndex(function (d) { return d.hasAttribute('aria-current'); });
        // On a phone the days are one line, swiped: the one shown in view.
        if (dayIndex > 0) {
          days[dayIndex].parentNode.scrollLeft = days[dayIndex].offsetLeft - days[0].offsetLeft - 40;
        }
        function dayBeyond(dir) {
          return dayIndex < 0 ? null : (days[dayIndex + dir] || null);
        }
        function atEdge(dir) {
          if (!scroller) {
            return false;
          }
          var more = scroller.scrollWidth - scroller.clientWidth;
          return dir > 0 ? scroller.scrollLeft >= more - 2 : scroller.scrollLeft <= 2;
        }

        // The scroll bar above the grid mirrors the grid's own, and the
        // frame's edges are shaded on the side there is more.
        // The two scroll positions echo each other: each side remembers
        // the value it last set on the other and ignores that value coming
        // back, so a smooth scroll (a chevron's page) is not cut short by
        // its own echo from the bar.
        var barExpected = -1;
        var scrollerExpected = -1;

        // Go to now appears beside the day's name only when there is
        // somewhere to go: on another day it leads back to today; on
        // today, it shows while the line for now is out of view and says
        // which way the line lies (data-dir: the CSS draws the arrow).
        var isToday = root.getAttribute('data-today') === '1';
        function placeNowButton() {
          if (!nowButton || !nowLine || !grid || !scroller) {
            return;
          }
          if (!isToday) {
            nowButton.hidden = !days[0];
            nowButton.removeAttribute('data-dir');
            nowButton.setAttribute('title', Drupal.t("Back to today's guide"));
            return;
          }
          var dir = '';
          if (!nowLine.hidden) {
            var view = root.getAttribute('data-view');
            if (view === 'timeline') {
              var side = grid.querySelector('.epg__corner');
              var x = nowLine.offsetLeft;
              var from = scroller.scrollLeft + (side ? side.offsetWidth : 0);
              var to = scroller.scrollLeft + scroller.clientWidth;
              dir = x < from ? 'left' : (x > to ? 'right' : '');
            }
            else if (view === 'vertical') {
              var y = grid.getBoundingClientRect().top + nowLine.offsetTop;
              dir = y < covered() ? 'up' : (y > window.innerHeight ? 'down' : '');
            }
          }
          nowButton.hidden = !dir;
          if (dir) {
            nowButton.setAttribute('data-dir', dir);
            nowButton.setAttribute('title', Drupal.t('Scroll to the line for now'));
          }
          else {
            nowButton.removeAttribute('data-dir');
          }
        }
        window.addEventListener('scroll', placeNowButton, { passive: true });

        // A gap's note stays centred in the part of the gap that is in
        // view as the timeline scrolls (a gap can be wider than the
        // screen), kept inside the gap when the part in view is narrower
        // than the note. The note is in the flow in the middle of its gap
        // and slides from there (a transform), so the row is as tall as
        // the note needs.
        var gaps = Array.prototype.slice.call(root.querySelectorAll('.epg__gap'));
        function placeGaps() {
          if (!scroller || !gaps.length) {
            return;
          }
          if (root.getAttribute('data-view') !== 'timeline') {
            gaps.forEach(function (g) {
              var text = g.firstElementChild;
              if (text) {
                text.style.transform = '';
              }
            });
            return;
          }
          var side = grid.querySelector('.epg__corner');
          var viewFrom = scroller.scrollLeft + (side ? side.offsetWidth : 0);
          var viewTo = scroller.scrollLeft + scroller.clientWidth;
          gaps.forEach(function (g) {
            var text = g.firstElementChild;
            if (!text) {
              return;
            }
            var left = g.offsetLeft;
            var width = g.offsetWidth;
            var a = Math.max(left, viewFrom);
            var b = Math.min(left + width, viewTo);
            if (b <= a) {
              return;
            }
            var half = text.offsetWidth / 2;
            var centre = (a + b) / 2 - left;
            centre = Math.min(Math.max(centre, half), Math.max(half, width - half));
            // The note sits in the middle of its gap; slid from there.
            text.style.transform = 'translateX(' + (centre - width / 2) + 'px)';
          });
        }

        function measure() {
          if (!scroller || !frame) {
            return;
          }
          placeNowButton();
          placeGaps();
          placeHead();
          var more = scroller.scrollWidth - scroller.clientWidth;
          frame.classList.toggle('can-scroll-left', scroller.scrollLeft > 2);
          frame.classList.toggle('can-scroll-right', scroller.scrollLeft < more - 2);
          if (barInner) {
            barInner.style.width = scroller.scrollWidth + 'px';
          }
          root.querySelectorAll('.epg__scroll[data-scroll]').forEach(function (b) {
            var dir = parseInt(b.getAttribute('data-scroll'), 10) || 1;
            var beyond = atEdge(dir) ? dayBeyond(dir) : null;
            var label = b.querySelector('.epg__scroll-day');
            if (label) {
              label.textContent = beyond ? beyond.textContent : '';
            }
            if (beyond) {
              b.setAttribute('title', Drupal.t('Go to @day', { '@day': beyond.textContent }));
            }
            else {
              b.removeAttribute('title');
            }
          });
        }
        if (scroller && bar) {
          scroller.addEventListener('scroll', function () {
            if (Math.abs(scroller.scrollLeft - scrollerExpected) >= 1) {
              barExpected = scroller.scrollLeft;
              bar.scrollLeft = barExpected;
            }
            measure();
          }, { passive: true });
          bar.addEventListener('scroll', function () {
            if (Math.abs(bar.scrollLeft - barExpected) >= 1) {
              scrollerExpected = bar.scrollLeft;
              scroller.scrollLeft = scrollerExpected;
            }
          }, { passive: true });
          window.addEventListener('resize', measure, { passive: true });
        }

        // The day links and the gaps' links to a next programme keep the
        // view chosen (the timeline, the default, is left out of the
        // address as the server leaves it).
        function keepView(view) {
          root.querySelectorAll('.epg__day, .epg__gap-next-link').forEach(function (d) {
            var url = new URL(d.getAttribute('href'), window.location.href);
            if (view === 'timeline') {
              url.searchParams.delete('view');
            }
            else {
              url.searchParams.set('view', view);
            }
            d.setAttribute('href', url.pathname + url.search + url.hash);
          });
        }
        keepView(root.getAttribute('data-view'));

        // Switch the view in page; the address keeps the choice.
        root.querySelectorAll('.epg__view').forEach(function (a) {
          a.addEventListener('click', function (e) {
            if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) {
              return;
            }
            e.preventDefault();
            var view = a.getAttribute('data-view');
            root.setAttribute('data-view', view);
            root.querySelectorAll('.epg__view').forEach(function (b) {
              if (b === a) {
                b.setAttribute('aria-current', 'true');
              }
              else {
                b.removeAttribute('aria-current');
              }
            });
            if (window.history && window.history.replaceState) {
              window.history.replaceState(null, '', a.getAttribute('href'));
            }
            keepView(view);
            fillHead();
            update(true);
            measure();
          });
        });

        function update(scroll) {
          var now = Math.floor(Date.now() / 1000);
          var view = root.getAttribute('data-view');
          root.querySelectorAll('.epg__programme').forEach(function (li) {
            var s = parseInt(li.getAttribute('data-start'), 10);
            var e = parseInt(li.getAttribute('data-end'), 10);
            li.classList.toggle('is-now', s <= now && now < e);
          });
          if (!nowLine) {
            return;
          }
          if (now < windowStart || now >= windowEnd || view === 'list') {
            nowLine.hidden = true;
            placeNowButton();
            return;
          }
          var minutes = Math.floor((now - windowStart) / 60);
          root.style.setProperty('--now', String(minutes));
          var head = grid.querySelector('.epg__corner');
          if (head && view === 'vertical') {
            var name = grid.querySelector('.epg__station-name');
            root.style.setProperty('--head', (name ? name.offsetHeight : head.offsetHeight) + 'px');
          }
          nowLine.hidden = false;
          if (scroll && scroller && grid) {
            if (view === 'timeline') {
              // The line a third of the way across the part of the grid
              // past the station names (which stay put on the left): on a
              // phone a third of the whole width fell under the names.
              var corner = grid.querySelector('.epg__corner');
              var sideWidth = corner ? corner.offsetWidth : 0;
              var left = nowLine.offsetLeft - sideWidth - (scroller.clientWidth - sideWidth) / 3;
              scroller.scrollLeft = Math.max(0, left);
            }
            else if (view === 'vertical') {
              var top = nowLine.offsetTop - covered() - 40;
              if (top > 0) {
                window.scrollTo({ top: grid.getBoundingClientRect().top + window.scrollY + top, behavior: 'auto' });
              }
            }
          }
          placeNowButton();
        }
        // A programme page leads here with #epg-p-<station>-<programme>-
        // <start>: the cell of that programme nearest that start is ringed
        // and scrolled into view. A station page leads here with
        // #epg-s-<station>: the station's whole row (its column in the
        // columns view) is ringed, and the day still opens at now, since
        // the name stays put as the day scrolls. A programme whose cell is
        // not on the page falls back to its station's row. A click
        // anywhere else drops the ring and the hash, so the ring is not
        // there for good.
        var target = null;
        var targetIsStation = false;
        function stationRow(nid) {
          var heading = document.getElementById('epg-station-' + nid);
          return heading ? heading.closest('.epg__station') : null;
        }
        // The same two addresses in words: #voice-fm (the station) and
        // #voice-fm--the-technology-show-1830 (the station, the programme,
        // the time it starts). Any other hash names no station and is left
        // alone.
        function findNamed() {
          var hash = '';
          try {
            hash = decodeURIComponent(window.location.hash.slice(1));
          }
          catch (e) {
            return false;
          }
          var named = /^([a-z0-9-]+?)(?:--([a-z0-9-]+)-(\d{4}))?$/.exec(hash);
          if (!named) {
            return false;
          }
          var row = null;
          root.querySelectorAll('.epg__station').forEach(function (s) {
            if (s.getAttribute('data-slug') === named[1]) {
              row = s;
            }
          });
          if (!row) {
            return false;
          }
          if (target) {
            target.classList.remove('is-target');
          }
          target = null;
          targetIsStation = false;
          if (named[2]) {
            // The cell at that time, or the programme's first cell of the day.
            row.querySelectorAll('.epg__programme').forEach(function (li) {
              if (li.getAttribute('data-slug') !== named[2]) {
                return;
              }
              if (li.getAttribute('data-time') === named[3] || !target) {
                target = li;
              }
            });
          }
          if (!target) {
            target = row;
            targetIsStation = true;
          }
          target.classList.add('is-target');
          targetFromHash = true;
          return true;
        }
        var targetFromHash = false;
        function findTarget() {
          var m = /^#epg-p-(\d+)-(\d+)-(\d+)$/.exec(window.location.hash);
          var st = /^#epg-s-(\d+)$/.exec(window.location.hash);
          if (!m && !st) {
            findNamed();
            return;
          }
          if (target) {
            target.classList.remove('is-target');
          }
          target = null;
          targetIsStation = false;
          targetFromHash = true;
          if (m) {
            var at = parseInt(m[3], 10);
            var nearest = null;
            root.querySelectorAll('.epg__programme[data-nid="' + m[2] + '"]').forEach(function (li) {
              var gap = Math.abs((parseInt(li.getAttribute('data-start'), 10) || 0) - at);
              if (nearest === null || gap < nearest) {
                nearest = gap;
                target = li;
              }
            });
          }
          if (!target) {
            target = stationRow(m ? m[1] : st[1]);
            targetIsStation = !!target;
          }
          if (target) {
            target.classList.add('is-target');
          }
        }
        findTarget();
        function dropTarget() {
          if (!target) {
            return;
          }
          target.classList.remove('is-target');
          target = null;
          targetIsStation = false;
          if (window.history && window.history.replaceState && targetFromHash) {
            targetFromHash = false;
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
          }
        }
        function showTarget() {
          var el = target;
          if (!el || !grid) {
            return;
          }
          var view = root.getAttribute('data-view');
          if (view === 'list' && !targetIsStation) {
            el.scrollIntoView({ block: 'center' });
            return;
          }
          // Past what stays put on the left: the station names in the
          // timeline, the ruler in the columns.
          var side = grid.querySelector(view === 'timeline' ? '.epg__corner' : '.epg__hours');
          // A station's row in the timeline keeps its sideways scroll (at
          // now); its column in the columns view keeps its scroll down.
          if (scroller && view !== 'list' && !(targetIsStation && view === 'timeline')) {
            scroller.scrollLeft = Math.max(0, el.offsetLeft - (side ? side.offsetWidth : 0) - 16);
          }
          if (targetIsStation && view === 'vertical') {
            return;
          }
          var top = el.getBoundingClientRect().top + window.scrollY - covered() - 40;
          window.scrollTo({ top: Math.max(0, top), behavior: 'auto' });
        }
        document.addEventListener('click', function (e) {
          if (target && !target.contains(e.target)) {
            dropTarget();
          }
        });
        // A gap's link to the next programme on the same day changes only
        // the hash: ring that cell and bring it into view, as on arrival.
        window.addEventListener('hashchange', function () {
          findTarget();
          showTarget();
        });

        var fromBeyond = window.location.hash === '#late';
        fillHead();
        update(!fromBeyond && (!target || targetIsStation));
        if (fromBeyond && scroller) {
          scroller.scrollLeft = scroller.scrollWidth;
        }
        setInterval(function () { update(false); }, 60000);

        // The grid pages sideways by chevron (a mouse on a narrow window)
        // and drags with the pointer; a finger swipes it anyway. At the
        // edge of the day the chevron leads to the day beyond: forward to
        // its start, back to its end (#late).
        root.classList.add('has-script');
        measure();
        showTarget();
        root.querySelectorAll('.epg__scroll[data-scroll]').forEach(function (b) {
          b.addEventListener('click', function () {
            if (!scroller) {
              return;
            }
            var dir = parseInt(b.getAttribute('data-scroll'), 10) || 1;
            var beyond = atEdge(dir) ? dayBeyond(dir) : null;
            if (beyond) {
              window.location.href = beyond.getAttribute('href') + (dir < 0 ? '#late' : '');
              return;
            }
            scroller.scrollBy({ left: dir * scroller.clientWidth * 0.8, behavior: 'smooth' });
          });
        });
        if (nowButton) {
          nowButton.addEventListener('click', function () {
            if (!isToday && days[0]) {
              window.location.href = days[0].getAttribute('href');
              return;
            }
            update(true);
          });
        }
        if (scroller && window.PointerEvent) {
          scroller.classList.add('is-draggable');
          var drag = null;
          scroller.addEventListener('pointerdown', function (e) {
            if (e.pointerType !== 'mouse' || e.button !== 0 || root.getAttribute('data-view') === 'list') {
              return;
            }
            drag = { x: e.clientX, left: scroller.scrollLeft, moved: false };
            scroller.classList.add('is-dragging');
          });
          scroller.addEventListener('pointermove', function (e) {
            if (!drag) {
              return;
            }
            var dx = e.clientX - drag.x;
            if (Math.abs(dx) > 4) {
              drag.moved = true;
            }
            scroller.scrollLeft = drag.left - dx;
          });
          var end = function () {
            if (!drag) {
              return;
            }
            var moved = drag.moved;
            drag = null;
            scroller.classList.remove('is-dragging');
            if (moved) {
              // A drag is not a click on the block it ended over.
              var swallow = function (ev) { ev.preventDefault(); ev.stopPropagation(); scroller.removeEventListener('click', swallow, true); };
              scroller.addEventListener('click', swallow, true);
              setTimeout(function () { scroller.removeEventListener('click', swallow, true); }, 0);
            }
          };
          scroller.addEventListener('pointerup', end);
          scroller.addEventListener('pointerleave', end);
          scroller.addEventListener('pointercancel', end);
        }
      });
    }
  };
})(Drupal, once);
