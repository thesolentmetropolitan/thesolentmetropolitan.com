/**
 * @file
 * Photos page: a picture opens larger in a dialog on the page, with its
 * caption and credit. Without this script the link opens the larger copy
 * on its own, so nothing is lost.
 */
(function (Drupal, once) {
  'use strict';

  let dialog = null;

  function build() {
    dialog = document.createElement('dialog');
    dialog.className = 'slnt-photo-dialog';
    dialog.innerHTML = '<img class="slnt-photo-dialog__image" alt="">'
      + '<div class="slnt-photo-dialog__foot"><div class="slnt-photo-dialog__caption"></div>'
      + '<button type="button" class="slnt-photo-dialog__close"></button></div>';
    dialog.querySelector('.slnt-photo-dialog__close').textContent = Drupal.t('Close');
    dialog.querySelector('.slnt-photo-dialog__close').addEventListener('click', function () { dialog.close(); });
    // A click on the darkened surround closes it too.
    dialog.addEventListener('click', function (event) {
      if (event.target === dialog) { dialog.close(); }
    });
    document.body.appendChild(dialog);
  }

  Drupal.behaviors.slntPhotoGrid = {
    attach: function (context) {
      if (typeof HTMLDialogElement === 'undefined') { return; }
      once('slnt-photo', '[data-photo-large]', context).forEach(function (link) {
        link.addEventListener('click', function (event) {
          if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) { return; }
          event.preventDefault();
          if (!dialog) { build(); }
          const small = link.querySelector('img');
          const image = dialog.querySelector('.slnt-photo-dialog__image');
          image.src = link.href;
          image.alt = small ? small.alt : '';
          const caption = link.closest('figure').querySelector('figcaption');
          dialog.querySelector('.slnt-photo-dialog__caption').innerHTML = caption ? caption.innerHTML : '';
          dialog.showModal();
          dialog.querySelector('.slnt-photo-dialog__close').focus();
        });
      });
    }
  };
})(Drupal, once);
