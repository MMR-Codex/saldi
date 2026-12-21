// --- javascript/dateRangeTyped.js --- ver 5.1.1 --- 2026-12-21 ---
// Copyright (c) 2026 Danosoft ApS
// 20261207 CL/MMR SST-1030 Created: a date range typed in the order list's date picker is read the way the server reads it.
//                 The picker only understands "dd-mm-yyyy : dd-mm-yyyy" and turned 01012026:17112026 into one day, so «Søg» searched one day while Enter (which sends the text to includes/orderFuncIncludes/dateRangeSearch.php) searched the whole range.
//                 An emptied field + «Søg» removes the filter, as Enter does.
// 20261208 CL/MMR SST-1030 Year 0 is not a date, as checkdate() on the server rejects it (Codex round 2).
// 20261221 CL/MMR SST-1030 A typed range is not replaced by the saved preference when the picker opens again (or its answer comes late); «Søg» takes the typed dates (Codex round 4).
(function () {
    'use strict';

    /**
     * One date as typed, read like ordrelisteParseDateTerm() in includes/orderFuncIncludes/dateRangeSearch.php:
     * ddmmyy, ddmmyyyy, dd-mm-yyyy, dd.mm.yyyy, dd/mm/yyyy, d-m-yyyy and yyyy-mm-dd; a two-digit year below 80 is 20xx.
     *
     * @param {string} value One date, or one end of an interval.
     * @returns {?Object} A moment at the start of that day, or null when the value is not a date.
     */
    function parseDateTerm(value) {
        var normalised = String(value).trim().replace(/[.\/ ]/g, '-');
        var parts;

        if (normalised === '') {
            return null;
        }
        if (normalised.indexOf('-') !== -1) {
            parts = normalised.split('-');
        } else if (/^[0-9]{6}$/.test(normalised)) {
            parts = [normalised.substr(0, 2), normalised.substr(2, 2), normalised.substr(4, 2)];
        } else if (/^[0-9]{8}$/.test(normalised)) {
            parts = [normalised.substr(0, 2), normalised.substr(2, 2), normalised.substr(4, 4)];
        } else {
            return null;
        }
        if (parts.length !== 3) {
            return null;
        }
        for (var i = 0; i < parts.length; i++) {
            if (!/^[0-9]{1,4}$/.test(parts[i])) {
                return null;
            }
        }

        var day, month, year;
        if (parts[0].length === 4) {
            year = parseInt(parts[0], 10);
            month = parseInt(parts[1], 10);
            day = parseInt(parts[2], 10);
        } else {
            day = parseInt(parts[0], 10);
            month = parseInt(parts[1], 10);
            year = parseInt(parts[2], 10);
            if (parts[2].length <= 2) {
                year = (year < 80) ? 2000 + year : 1900 + year;
            }
        }

        // checkdate() takes years 1-32767 only; moment() would accept year 0.
        if (year < 1) {
            return null;
        }
        // moment() refuses an impossible day (31-02) instead of rolling it over, like checkdate().
        var date = moment([year, month - 1, day]);
        return date.isValid() ? date : null;
    }

    /**
     * A date or an interval as typed, read like generateDateRangeSearch(): ':' or ';' with or without spaces,
     * or ' - ' with spaces, separates the two ends.
     *
     * @param {string} text The field's text.
     * @returns {?{start: Object, end: Object}} Both ends as moments (the same day for one date), or null when it is not a date.
     */
    function parseDateRange(text) {
        var normalised = String(text).replace(/^[\s']+|[\s']+$/g, '').replace(/;/g, ':').split(' - ').join(':');
        var separator = normalised.indexOf(':');

        if (separator === -1) {
            var single = parseDateTerm(normalised);
            return single ? { start: single, end: single.clone() } : null;
        }
        var start = parseDateTerm(normalised.substr(0, separator));
        var end = parseDateTerm(normalised.substr(separator + 1));
        return (start && end) ? { start: start, end: end } : null;
    }

    /**
     * Keep a daterangepicker in step with what is typed in its field, so «Søg» searches what the field says.
     *
     * Bind after $(input).daterangepicker(): the picker's own keyup handler runs first and this one corrects it.
     * A click in the calendars or the range list afterwards still wins, as it does today.
     *
     * @param {HTMLInputElement} input  The date field.
     * @param {Object}           picker $(input).data('daterangepicker').
     * @returns {{typedEmpty: function(): boolean, applyTyped: function(): boolean, startRestore: function(): function(): boolean}}
     *          typedEmpty() is true when the field was emptied by typing and nothing was clicked since.
     *          applyTyped() gives the picker the typed dates when typing was the last thing done and the text is a date; call it first in «Søg».
     *          startRestore() is called when a saved preference starts loading; the function it returns says whether that preference may
     *          still replace the picker's dates (nothing typed that is not searched yet, nothing typed or clicked since, no newer load).
     */
    function followTypedDateRange(input, picker) {
        var typed = false;
        var changes = 0;
        var restores = 0;

        /**
         * Give the picker the typed dates, when the text is a date or an interval.
         *
         * @returns {boolean} True when the picker now holds the typed dates.
         */
        function takeTypedDates() {
            var range = parseDateRange(input.value);
            if (!range) {
                return false;
            }
            picker.setStartDate(range.start);
            picker.setEndDate(range.end);
            picker.updateView();
            return true;
        }

        $(input).on('input.saldiTypedRange keyup.saldiTypedRange', function (event) {
            if (event.type === 'input') {
                typed = true;
                changes++;
            }
            if (!typed) {
                return;
            }
            takeTypedDates();
        });
        // Capture phase: the picker redraws the calendar on mousedown, so the clicked day is gone before a bubbling handler sees it.
        picker.container[0].addEventListener('mousedown', function (event) {
            if (event.target.closest('.drp-calendar td, .ranges li')) {
                typed = false;
                changes++;
            }
        }, true);

        return {
            typedEmpty: function () {
                return typed && input.value.trim() === '';
            },
            applyTyped: function () {
                return typed && takeTypedDates();
            },
            startRestore: function () {
                var mine = ++restores;
                var changesAtStart = changes;
                return function () {
                    return mine === restores && changesAtStart === changes && !typed;
                };
            }
        };
    }

    window.saldiDateRange = {
        parseDateTerm: parseDateTerm,
        parseDateRange: parseDateRange,
        followTypedDateRange: followTypedDateRange
    };
})();
