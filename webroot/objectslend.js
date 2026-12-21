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
    //decimals of the currency: amounts are rounded to what can be paid, as the server does
    var _digits = parseInt($form.data('digits'), 10);
    var _format = {
        minimumFractionDigits: _digits,
        maximumFractionDigits: _digits
    };
    var _currency = $form.data('currency');
    if (_currency) {
        _format.style = 'currency';
        _format.currency = _currency;
    }
    var _formatter = new Intl.NumberFormat(String($form.data('locale')).replace('_', '-'), _format);

    var _date = function(iso) {
        var parts = String(iso).split('-');
        return new Date(parts[0], parts[1] - 1, parts[2]);
    };

    //day of the server, which decides: the one of the browser may differ
    var _today = function() {
        return _date($form.data('day'));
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

        var precision = Math.pow(10, _digits);
        //toPrecision() drops the noise of decimals, such as 14.499999999999998 for 0.145 * 100
        var amount = Math.round((_rentPrice * (_perDay ? days : 1) * precision).toPrecision(15)) / precision;
        var $days = $('#rent_days_text');
        $days.text(String($days.data('template')).replace('%1$d', days));
        $('#amount_text').text(_formatter.format(amount));
        if ($amount.length && !_amountChanged) {
            $amount.val(amount);
        }
    };

    /* Days already taken cannot be chosen, raw dates with their state */
    var _busy = $form.data('busy-days') || {};
    var _iso = function(date) {
        if (date === null) {
            return null;
        }
        var month = String(date.getMonth() + 1).padStart(2, '0');
        var day = String(date.getDate()).padStart(2, '0');
        return date.getFullYear() + '-' + month + '-' + day;
    };

    /* Dates are chosen on an inline calendar, as on booking sites: a first click
     * sets the first day, then the range follows the mouse up to a second click
     * on the day of return. Taken days cannot be picked, and a range cannot hold
     * one: the click starts a new range instead. The date fields follow, and the calendar follows the date
     * fields. */
    var $range = $('#lend_range');
    var _colors = {borrowed: 'orange', reserved: 'blue', requested: 'yellow'};
    var _states = $range.data('states') || {};
    //taken days are shown with their state, and cannot be picked
    var _busyEvents = Object.keys(_busy).map(function(day) {
        return {date: _date(day), class: (_colors[_busy[day]] || 'grey') + ' lend-busy', message: _states[_busy[day]] || ''};
    });
    var _choosing = false;
    var _updating = false;

    var _crossesBusy = function(begin, end) {
        return Object.keys(_busy).some(function(day) {
            return day >= begin && day <= end;
        });
    };

    var _syncRange = function() {
        if (!$range.data('module-calendar')) {
            return;
        }
        var begin = _day($beginCalendar);
        var end = _choosing ? null : _day($calendar);
        $range.calendar('setting', 'eventDates', begin === null ? _busyEvents : _busyEvents.concat([{date: begin, class: 'lend-begin'}]));
        $range.calendar('set startDate', begin);
        if (end === null) {
            $range.calendar('clear');
        } else {
            $range.calendar('set date', end, false, false);
        }
        $range.calendar('refresh');
    };

    var _setDates = function(begin, end) {
        _updating = true;
        $beginCalendar.calendar('set date', begin);
        $calendar.calendar('set date', end);
        _updating = false;
        _updateAmount();
        _syncRange();
    };

    var _pick = function(date) {
        var day = _iso(date);
        if (_busy[day] !== undefined) {
            return;
        }
        var begin = _iso(_day($beginCalendar));
        if (_choosing && begin !== null && day >= begin && !_crossesBusy(begin, day)) {
            _choosing = false;
            _setDates(_date(begin), date);
        } else {
            _choosing = true;
            _setDates(date, date);
        }
    };

    /* Calendars are set up by the core, maybe later: reuse their texts */
    var _setupCalendars = function() {
        var $calendars = $calendar.add($beginCalendar);
        if (!$calendars.length || !$calendars.first().data('module-calendar')) {
            return false;
        }
        var busyDays = Object.keys(_busy).map(_date);
        if (busyDays.length) {
            $calendars.calendar('setting', 'disabledDates', busyDays).calendar('refresh');
        }

        if ($range.length) {
            //an object that is not available can only be reserved, from tomorrow
            var earliest = _today();
            if (!_available) {
                earliest.setDate(earliest.getDate() + 1);
            }
            $range.calendar({
                type: 'date',
                inline: true,
                firstDayOfWeek: $beginCalendar.calendar('setting', 'firstDayOfWeek'),
                text: $beginCalendar.calendar('setting', 'text'),
                multiMonth: $range.width() >= 520 ? 2 : 1,
                minDate: earliest,
                eventDates: _busyEvents,
                onSelect: function(date) {
                    _pick(date);
                    return false;
                }
            });
            _syncRange();
            //first day may be weeks away, show its month
            var first = _day($beginCalendar);
            if (first !== null) {
                $range.calendar('set focusDate', first);
            }
        }
        return true;
    };
    if (!_setupCalendars()) {
        $(window).on('load', _setupCalendars);
    }

    $return.add($begin).on('change input', function() {
        if (!_updating) {
            _choosing = false;
            _syncRange();
        }
    });

    $amount.on('input', function() {
        _amountChanged = true;
    });
    $return.add($begin).on('change input', _updateAmount);
    $calendar.add($beginCalendar).on('click', _updateAmount);
    //calendars may not be set up yet: amount is already right, compare raw values
    _toggleReserve($begin.val() !== String($form.data('today')));
};

/* Preferences: contribution fields only matter when a contribution is generated,
 * the reminders hour only when emails are sent to borrowers */
var _lendPreferences = function() {
    $('#notify_borrowers').on('change', function() {
        $('#reminders_hour_field').toggleClass('displaynone', !$(this).is(':checked'));
    });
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
