/**
 * Chooza AI-Ready Catalog.
 *
 * A button that sends a POST request with the admin form key (for an action that changes
 * something, inside a page that is already a form).
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
/* global define, window -- Magento admin (RequireJS) */
define(['jquery'], function ($) {
  'use strict';

  return function (config, element) {
    $(element).on('click', function (event) {
      var form = $('<form>', { method: 'post', action: config.url });

      event.preventDefault();
      form.append($('<input>', { type: 'hidden', name: 'form_key', value: window.FORM_KEY }));
      $('body').append(form);
      form[0].submit();
    });
  };
});
