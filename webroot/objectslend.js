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

/* Borrow form: staff borrowing on behalf of someone must choose the member first.
 */
var _lendTakeForm = function() {
    var $form = $('#form_take_object');
    if ($form.length === 0) {
        return;
    }

    var $submit = $form.find('button[name="valid"]');
    var _validate = function() {
        var valid = $form.data('mode') !== 'take' || $('#id_adh_input').val() !== '';
        $submit.toggleClass('disabled', !valid);
    };
    $form.on('change', _validate);
    _validate();

    if ($form.data('mode') !== 'take') {
        return;
    }

    /* Amount follows the rent days, from the first day to the expected return, both included.
     * Staff may still change the amount, which is no longer computed once they did.
     * Starting another day than today, or while the object is not available, reserves it. */
    var $return = $('#expected_return');
    var $calendar = $return.closest('.ui.calendar');
    var $begin = $('#date_begin');
    var $beginCalendar = $begin.closest('.ui.calendar');
    var _available = $form.data('available') === 1;
    var $amount = $('#amount');
    var _amountChanged = false;
    var _rentPrice = parseFloat($form.data('rent-price')) || 0;
    var _perDay = $form.data('per-day') === 1;
    var _formatter = new Intl.NumberFormat(String($form.data('locale')).replace('_', '-'), {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });

    var _today = function() {
        var today = new Date();
        today.setHours(0, 0, 0, 0);
        return today;
    };

    var _day = function($cal) {
        var date = $cal.length ? $cal.calendar('get date') : null;
        if (!(date instanceof Date)) {
            return null;
        }
        date = new Date(date.getTime());
        date.setHours(0, 0, 0, 0);
        return date;
    };

    var _toggleReserve = function(later) {
        var reserve = !_available || later;
        $('#take_now_button').toggleClass('displaynone', reserve);
        $('#reserve_button').toggleClass('displaynone', !reserve);
        $('#take_now_fields').toggleClass('displaynone', reserve);
    };

    var _updateAmount = function() {
        var begin = _day($beginCalendar) || _today();
        var end = _day($calendar);
        var days = 1;
        if (end !== null) {
            days = Math.max(1, Math.round((end - begin) / 86400000) + 1);
        }

        _toggleReserve(begin.getTime() !== _today().getTime());

        var amount = _perDay ? Math.round(_rentPrice * days * 100) / 100 : _rentPrice;
        var $days = $('#rent_days_text');
        $days.text(String($days.data('template')).replace('%days', days));
        $('#amount_text').text(_formatter.format(amount));
        if ($amount.length && !_amountChanged) {
            $amount.val(amount.toFixed(2));
        }
    };

    /* Days already taken cannot be chosen; calendars are set up by the core, maybe later */
    var _busyDays = ($form.data('busy-days') || []).map(function(day) {
        var parts = String(day).split('-');
        return new Date(parts[0], parts[1] - 1, parts[2]);
    });
    var _disableBusyDays = function() {
        var $calendars = $calendar.add($beginCalendar);
        if (!$calendars.length || !$calendars.first().data('module-calendar')) {
            return false;
        }
        $calendars.calendar('setting', 'disabledDates', _busyDays).calendar('refresh');
        return true;
    };
    if (_busyDays.length && !_disableBusyDays()) {
        $(window).on('load', _disableBusyDays);
    }

    $amount.on('input', function() {
        _amountChanged = true;
    });
    $return.add($begin).on('change input', _updateAmount);
    $calendar.add($beginCalendar).on('click', _updateAmount);
    //calendars may not be set up yet: amount is already right, compare raw values
    _toggleReserve($begin.val() !== String($form.data('today')));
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
