(function ($) {
    'use strict';

    function NACSGetSelectedType() {
        var value = ($('#nacs_schedule_type').val() || '').toLowerCase();
        if (value === 'pickup') {
            return 'pickup';
        }
        return 'delivery';
    }

    function NACSGetRecurringWeekdaysForType(type) {
        var recurring = NACSDDTS.recurringHolidays || {};
        var list = type === 'pickup' ? (recurring.pickup || []) : (recurring.delivery || []);
        if (!Array.isArray(list)) {
            return [];
        }

        return $.map(list, function (day) {
            var normalized = parseInt(day, 10);
            return isNaN(normalized) ? null : normalized;
        });
    }

    function NACSGetBlackoutRangesForType(type) {
        var allRanges = NACSDDTS.blackoutRanges || {};
        var ranges = type === 'pickup' ? (allRanges.pickup || []) : (allRanges.delivery || []);
        return Array.isArray(ranges) ? ranges : [];
    }

    function NACSIsEnabledFlag(value) {
        if (value === true || value === 1 || value === '1') {
            return true;
        }
        if (typeof value === 'string') {
            var normalized = value.toLowerCase();
            return normalized === 'yes' || normalized === 'true';
        }
        return false;
    }

    function NACSGetSlotsForDate(dateText) {
        if (!dateText || !Array.isArray(NACSDDTS.slotRows)) {
            return [];
        }
        var scheduleType = NACSGetSelectedType();

        var parts = dateText.split('-');
        if (parts.length !== 3) {
            return [];
        }

        var dateObj = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
        if (isNaN(dateObj.getTime())) {
            return [];
        }

        var weekday = dateObj.getDay();
        var map = {
            sunday: 0,
            monday: 1,
            tuesday: 2,
            wednesday: 3,
            thursday: 4,
            friday: 5,
            saturday: 6
        };

        var slots = [];
        $.each(NACSDDTS.slotRows, function (_, row) {
            if (!row || !row.label) {
                return;
            }

            var day = (row.day || 'all').toLowerCase();
            var appliesTo = (row.applies_to || 'all').toLowerCase();
            if ((appliesTo === 'all' || appliesTo === scheduleType) && (day === 'all' || map[day] === weekday)) {
                var amount = parseFloat(row.price_adjustment || 0);
                var text = row.label;
                if (!isNaN(amount) && Math.abs(amount) >= 0.01) {
                    var symbol = NACSDDTS.currencySymbol || '';
                    var formatted = Math.abs(amount).toFixed(2).replace(/\.00$/, '');
                    text += amount > 0 ? ' (+' + symbol + formatted + ')' : ' (-' + symbol + formatted + ')';
                }
                slots.push({
                    value: row.label,
                    text: text
                });
            }
        });

        var dedup = [];
        var seen = {};
        $.each(slots, function (_, item) {
            if (!item || !item.value || seen[item.value]) {
                return;
            }
            seen[item.value] = true;
            dedup.push(item);
        });
        return dedup;
    }

    function NACSIsPastCutoffToday(selectedDate, scheduleType) {
        var now = new Date();
        var year = now.getFullYear();
        var month = ('0' + (now.getMonth() + 1)).slice(-2);
        var day = ('0' + now.getDate()).slice(-2);
        var today = year + '-' + month + '-' + day;

        if (selectedDate !== today) {
            return false;
        }

        var effectiveCutoff = '';
        var allDaywise = NACSDDTS.daywiseCutoff || {};
        var daywise = scheduleType === 'pickup' ? (allDaywise.pickup || {}) : (allDaywise.delivery || {});
        var keys = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        var todayKey = keys[now.getDay()] || '';
        if (todayKey && daywise[todayKey]) {
            effectiveCutoff = daywise[todayKey];
        }

        var parts = String(effectiveCutoff).split(':');
        if (parts.length !== 2) {
            return false;
        }

        var cutoff = new Date(now);
        cutoff.setHours(parseInt(parts[0], 10), parseInt(parts[1], 10), 0, 0);

        return now > cutoff;
    }

    function NACSBeforeShowDay(date) {
        var y = date.getFullYear();
        var m = ('0' + (date.getMonth() + 1)).slice(-2);
        var d = ('0' + date.getDate()).slice(-2);
        var formatted = y + '-' + m + '-' + d;

        var scheduleType = NACSGetSelectedType();
        var holidays = scheduleType === 'pickup' ? NACSDDTS.pickupHolidays : NACSDDTS.deliveryHolidays;
        var recurringDays = NACSGetRecurringWeekdaysForType(scheduleType);
        var blackoutRanges = NACSGetBlackoutRangesForType(scheduleType);

        if (Array.isArray(holidays) && holidays.indexOf(formatted) !== -1) {
            return [false, 'nacs-holiday-date', NACSDDTS.holidayError || 'Holiday'];
        }

        if (Array.isArray(recurringDays) && recurringDays.indexOf(date.getDay()) !== -1) {
            return [false, 'nacs-holiday-date', NACSDDTS.holidayError || 'Holiday'];
        }

        if (NACSIsEnabledFlag(NACSDDTS.advancedRulesEnabled) && Array.isArray(blackoutRanges)) {
            var blocked = false;
            $.each(blackoutRanges, function (_, range) {
                if (!range || !range.start || !range.end) {
                    return;
                }
                if (formatted >= String(range.start) && formatted <= String(range.end)) {
                    blocked = true;
                    return false;
                }
            });
            if (blocked) {
                return [false, 'nacs-holiday-date', NACSDDTS.blackoutError || 'Blocked'];
            }
        }

        if (NACSIsPastCutoffToday(formatted, scheduleType)) {
            var cutoffMessage = scheduleType === 'pickup'
                ? (NACSDDTS.cutoffErrorPickup || 'Cut-off passed')
                : (NACSDDTS.cutoffErrorDelivery || 'Cut-off passed');
            return [false, 'nacs-cutoff-date', cutoffMessage];
        }

        return [true, '', ''];
    }

    function NACSRefreshSlotDropdown() {
        var $slotField = $('#nacs_delivery_slot');
        var $dateField = $('#nacs_delivery_date');

        if (!$slotField.length || !$dateField.length) {
            return;
        }

        var currentValue = $slotField.val() || $slotField.attr('data-selected-slot') || '';
        var slots = NACSGetSlotsForDate($dateField.val());
        var placeholder = NACSDDTS.slotPlaceholder || 'Select a time slot';
        var noSlotsMessage = NACSDDTS.noSlotsMessage || 'No slots available for selected date.';

        $slotField.empty();
        $slotField.append($('<option>', { value: '', text: placeholder }));

        if (!slots.length && $dateField.val()) {
            $slotField.append($('<option>', { value: '', text: noSlotsMessage, disabled: true }));
        }

        $.each(slots, function (_, slot) {
            $slotField.append($('<option>', { value: slot.value, text: slot.text }));
        });

        var hasCurrent = false;
        $.each(slots, function (_, slot) {
            if (slot.value === currentValue) {
                hasCurrent = true;
                return false;
            }
        });
        if (currentValue && hasCurrent) {
            $slotField.val(currentValue);
        } else {
            $slotField.val('');
        }
    }

    function NACSEnsureScheduleTypeChoice() {
        var $hidden = $('#nacs_schedule_type');
        var $choices = $('input[name="nacs_schedule_type_choice"]');
        var available = Array.isArray(NACSDDTS.availableTypes) ? NACSDDTS.availableTypes : [];

        if (!$hidden.length) {
            return;
        }

        var current = ($hidden.val() || '').toLowerCase();
        var $checked = $choices.filter(':checked').first();

        if (!current || (available.length && available.indexOf(current) === -1)) {
            if ($checked.length) {
                current = ($checked.val() || '').toLowerCase();
            } else if (available.length) {
                current = available[0];
            } else if ($choices.length) {
                current = ($choices.first().val() || '').toLowerCase();
            } else {
                current = 'delivery';
            }
            $hidden.val(current);
        }

        if ($choices.length) {
            $choices.prop('checked', false);
            $choices.filter('[value="' + current + '"]').prop('checked', true);
        }
    }

    function NACSEnsureScheduleTypeOptions() {
        var $type = $('#nacs_schedule_type');
        var available = Array.isArray(NACSDDTS.availableTypes) ? NACSDDTS.availableTypes : [];

        if (!$type.length || !$type.is('select') || !available.length) {
            NACSEnsureScheduleTypeChoice();
            return;
        }

        if (available.indexOf('delivery') !== -1 && $type.find('option[value="delivery"]').length === 0) {
            $type.append($('<option>', { value: 'delivery', text: 'Delivery' }));
        }
        if (available.indexOf('pickup') !== -1 && $type.find('option[value="pickup"]').length === 0) {
            $type.append($('<option>', { value: 'pickup', text: 'Pickup' }));
        }

        var current = ($type.val() || '').toLowerCase();
        if (!current || available.indexOf(current) === -1) {
            $type.val(available[0]);
        }
    }

    function NACSUpdateLabelsByType() {
        var type = NACSGetSelectedType();
        var labels = NACSDDTS.labels || {};
        var dateLabel = type === 'pickup' ? (labels.pickupDate || 'Pickup Date') : (labels.deliveryDate || 'Delivery Date');
        var timeLabel = type === 'pickup' ? (labels.pickupTime || 'Pickup Time') : (labels.deliveryTime || 'Delivery Time');

        $('#nacs_delivery_date_display_field > label').contents().filter(function () {
            return this.nodeType === 3;
        }).first().replaceWith(dateLabel);

        $('#nacs_delivery_slot_field > label').contents().filter(function () {
            return this.nodeType === 3;
        }).first().replaceWith(timeLabel);
    }

    function NACSSetFieldRequired($fieldWrap, required) {
        if (!$fieldWrap.length) {
            return;
        }

        $fieldWrap.toggleClass('validate-required', !!required);
        var $abbr = $fieldWrap.find('label abbr.required');
        if (required) {
            if (!$abbr.length) {
                $fieldWrap.find('label').append(' ').append($('<abbr>', {
                    'class': 'required',
                    title: 'required',
                    text: '*'
                }));
            }
        } else {
            $abbr.remove();
        }
    }

    function NACSUpdateInstructionsByType() {
        var type = NACSGetSelectedType();
        var labels = NACSDDTS.labels || {};
        var flags = NACSDDTS.instructions || {};
        var $field = $('#nacs_schedule_instructions_field');
        if (!$field.length) {
            return;
        }

        var show = type === 'pickup' ? NACSIsEnabledFlag(flags.pickupShow) : NACSIsEnabledFlag(flags.deliveryShow);
        var required = type === 'pickup' ? NACSIsEnabledFlag(flags.pickupRequired) : NACSIsEnabledFlag(flags.deliveryRequired);
        var labelText = type === 'pickup' ? (labels.pickupInstructions || 'Pickup Instructions') : (labels.deliveryInstructions || 'Delivery Instructions');

        $field.find('> label').contents().filter(function () {
            return this.nodeType === 3;
        }).first().replaceWith(labelText);
        NACSSetFieldRequired($field, required);

        if (show) {
            $field.show();
            $field.find('textarea').prop('required', required);
        } else {
            $field.hide();
            $field.find('textarea').prop('required', false);
        }
    }

    function NACSUpdateHeadingByType() {
        var type = NACSGetSelectedType();
        var headings = NACSDDTS.headings || {};
        var show = type === 'pickup' ? NACSIsEnabledFlag(headings.pickupShow) : NACSIsEnabledFlag(headings.deliveryShow);
        var text = type === 'pickup' ? (headings.pickupText || 'Pickup Schedule') : (headings.deliveryText || 'Delivery Schedule');
        var $title = $('#nacs-delivery-fields .nacs-schedule-title');

        if (!$title.length) {
            return;
        }

        $title.text(text);
        if (show) {
            $title.show();
        } else {
            $title.hide();
        }
    }

    function NACSInitDatePicker() {
        var $dateDisplayField = $('#nacs_delivery_date_display');
        if (!$dateDisplayField.length || $dateDisplayField.hasClass('hasDatepicker')) {
            return;
        }

        $dateDisplayField.datepicker({
            dateFormat: NACSDDTS.dateFormat || 'yy-mm-dd',
            minDate: parseInt(NACSDDTS.minDate, 10) || 0,
            maxDate: null,
            beforeShowDay: NACSBeforeShowDay,
            changeMonth: false,
            changeYear: false,
            altField: '#nacs_delivery_date',
            altFormat: 'yy-mm-dd',
            prevText: '‹',
            nextText: '›',
            onSelect: function () {
                NACSRefreshSlotDropdown();
            }
        });

        var hiddenValue = $('#nacs_delivery_date').val();
        if (hiddenValue) {
            $dateDisplayField.datepicker('setDate', hiddenValue);
        }

        NACSApplyDatepickerRange();
    }

    function NACSApplyDatepickerRange() {
        var $dateDisplayField = $('#nacs_delivery_date_display');
        if (!$dateDisplayField.length || !$dateDisplayField.hasClass('hasDatepicker')) {
            return;
        }

        var advancedEnabled = NACSIsEnabledFlag(NACSDDTS.advancedRulesEnabled);
        if (!advancedEnabled) {
            $dateDisplayField.datepicker('option', 'minDate', parseInt(NACSDDTS.minDate, 10) || 0);
            $dateDisplayField.datepicker('option', 'maxDate', null);
            return;
        }

        var type = NACSGetSelectedType();
        var leadDays = NACSDDTS.leadDays || {};
        var maxDays = NACSDDTS.maxDays || {};
        var minDate = parseInt(leadDays[type], 10);
        var maxDate = parseInt(maxDays[type], 10);

        if (isNaN(minDate) || minDate < 0) {
            minDate = 0;
        }
        if (isNaN(maxDate) || maxDate < 1) {
            maxDate = null;
        }

        $dateDisplayField.datepicker('option', 'minDate', minDate);
        $dateDisplayField.datepicker('option', 'maxDate', maxDate);

        var currentDate = $('#nacs_delivery_date').val();
        if (!currentDate) {
            return;
        }

        var parts = currentDate.split('-');
        if (parts.length !== 3) {
            return;
        }
        var selected = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
        if (isNaN(selected.getTime())) {
            return;
        }

        var minDateObj = $dateDisplayField.datepicker('option', 'minDate');
        var maxDateObj = $dateDisplayField.datepicker('option', 'maxDate');
        var blockedByDay = NACSBeforeShowDay(selected)[0] === false;
        var blockedByRange = false;

        if (minDateObj instanceof Date && selected < minDateObj) {
            blockedByRange = true;
        }
        if (maxDateObj instanceof Date && selected > maxDateObj) {
            blockedByRange = true;
        }

        if (blockedByDay || blockedByRange) {
            $('#nacs_delivery_date').val('');
            $dateDisplayField.val('');
        }
    }

    function NACSSaveCartSchedule() {
        if ((NACSDDTS.context || '') !== 'cart') {
            return;
        }

        if (!NACSDDTS.ajaxUrl || !NACSDDTS.cartNonce || !NACSDDTS.cartSaveAction) {
            return;
        }

        var payload = {
            action: NACSDDTS.cartSaveAction,
            nonce: NACSDDTS.cartNonce,
            nacs_schedule_type: $('#nacs_schedule_type').val() || '',
            nacs_delivery_date: $('#nacs_delivery_date').val() || '',
            nacs_delivery_date_display: $('#nacs_delivery_date_display').val() || '',
            nacs_delivery_slot: $('#nacs_delivery_slot').val() || '',
            nacs_schedule_instructions: $('#nacs_schedule_instructions').val() || ''
        };

        $.post(NACSDDTS.ajaxUrl, payload);
    }

    $(document.body).on('updated_checkout', function () {
        $('#ui-datepicker-div').hide();
        NACSEnsureScheduleTypeOptions();
        NACSInitDatePicker();
        NACSApplyDatepickerRange();
        NACSUpdateLabelsByType();
        NACSUpdateInstructionsByType();
        NACSUpdateHeadingByType();
        NACSRefreshSlotDropdown();
    });

    $(document).on('change', '#nacs_delivery_date_display, #nacs_delivery_date', function () {
        NACSRefreshSlotDropdown();
        $(document.body).trigger('update_checkout');
        NACSSaveCartSchedule();
    });

    $(document).on('change', '#nacs_delivery_slot', function () {
        $(document.body).trigger('update_checkout');
        NACSSaveCartSchedule();
    });

    $(document).on('change', 'input[name="nacs_schedule_type_choice"]', function () {
        var value = ($(this).val() || '').toLowerCase();
        if (value !== 'delivery' && value !== 'pickup') {
            return;
        }
        $('#nacs_schedule_type').val(value).trigger('change');
    });

    $(document).on('change', '#nacs_schedule_type', function () {
        var $display = $('#nacs_delivery_date_display');
        var $hidden = $('#nacs_delivery_date');
        if ($display.length) {
            $display.val('');
        }
        if ($hidden.length) {
            $hidden.val('');
        }
        NACSInitDatePicker();
        NACSApplyDatepickerRange();
        NACSUpdateLabelsByType();
        NACSUpdateInstructionsByType();
        NACSUpdateHeadingByType();
        NACSRefreshSlotDropdown();
        NACSSaveCartSchedule();
    });

    $(document).on('change', '#nacs_schedule_instructions', function () {
        NACSSaveCartSchedule();
    });

    $(function () {
        $('#ui-datepicker-div').hide();
        $(document.body).trigger('updated_checkout');
        NACSSaveCartSchedule();
    });
})(jQuery);
