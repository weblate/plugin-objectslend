/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/* Thumbnails link to their full size picture; show it in a modal instead of
 * leaving the page.
 */
var _lendFullImage = function() {
    $(document).on('click', 'a.fullimage', function(e) {
        e.preventDefault();

        var $modal = $('<div class="ui modal fullimage"><i class="close icon" aria-hidden="true"></i><div class="center aligned image content"><img class="ui fluid image"/></div></div>');
        $modal.find('img')
            .attr('src', $(this).attr('href'))
            .attr('alt', $(this).find('img').attr('alt') || '');

        $('body').append($modal);
        $modal.css('width', 'auto').modal({
            onHidden: function() {
                $(this).modal('hide dimmer').remove();
            }
        }).modal('show');
    });
};

/* Borrow and return form: it can be submitted once a status, and a member when
 * borrowing on behalf of someone, has been chosen.
 */
var _lendTakeForm = function() {
    var $form = $('#form_take_object');
    if ($form.length === 0) {
        return;
    }

    var $submit = $form.find('button[name="valid"]');
    var _validate = function() {
        var valid = $('#status').val() !== '-1';
        if ($form.data('mode') === 'take' && $('#id_adh_input').val() === '') {
            valid = false;
        }
        $submit.toggleClass('disabled', !valid);
    };
    $form.on('change', _validate);
    _validate();

    if ($form.data('mode') !== 'take') {
        return;
    }

    /* Amount follows the rent days, from today to the expected return, both included.
     * A status with rent days sets the expected return; staff may still change the
     * amount, which is no longer computed once they did. */
    var $return = $('#expected_return');
    var $calendar = $return.closest('.ui.calendar');
    var $amount = $('#amount');
    var _amountChanged = false;
    var _rentPrice = parseFloat($form.data('rent-price')) || 0;
    var _perDay = $form.data('per-day') === 1;
    var _statusDays = $form.data('status-days') || {};
    var _formatter = new Intl.NumberFormat(String($form.data('locale')).replace('_', '-'), {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });

    var _today = function() {
        var today = new Date();
        today.setHours(0, 0, 0, 0);
        return today;
    };

    var _updateAmount = function() {
        var end = $calendar.calendar('get date');
        var days = 1;
        if (end instanceof Date) {
            end = new Date(end.getTime());
            end.setHours(0, 0, 0, 0);
            days = Math.max(1, Math.round((end - _today()) / 86400000) + 1);
        }
        var amount = _perDay ? Math.round(_rentPrice * days * 100) / 100 : _rentPrice;
        var $days = $('#rent_days_text');
        $days.text(String($days.data('template')).replace('%days', days));
        $('#amount_text').text(_formatter.format(amount));
        if ($amount.length && !_amountChanged) {
            $amount.val(amount.toFixed(2));
        }
    };

    $amount.on('input', function() {
        _amountChanged = true;
    });
    $return.on('change input', _updateAmount);
    $calendar.on('click', _updateAmount);
    $('#status').on('change', function() {
        var days = _statusDays[$(this).val()];
        if (days) {
            var end = _today();
            end.setDate(end.getDate() + days - 1);
            $calendar.calendar('set date', end);
            _updateAmount();
        }
    });
};

/* Preferences: contribution fields only matter when a contribution is generated */
var _lendPreferences = function() {
    $('#auto_generate_contribution').on('change', function() {
        var generate = $(this).is(':checked');
        $('#generated_contribution_fields').toggleClass('displaynone', !generate)
            .find('input[name="pref_objectslend_generated_contribution_type_id"], #contrib_text')
            .prop('required', generate);
    });
};

$(function() {
    _lendFullImage();
    _lendTakeForm();
    _lendPreferences();
});
