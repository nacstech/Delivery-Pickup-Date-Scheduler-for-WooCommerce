(function ($) {
    'use strict';

    function toIso(dateObj) {
        var y = dateObj.getFullYear();
        var m = ('0' + (dateObj.getMonth() + 1)).slice(-2);
        var d = ('0' + dateObj.getDate()).slice(-2);
        return y + '-' + m + '-' + d;
    }

    function parseIso(isoDate) {
        var parts = (isoDate || '').split('-');
        if (parts.length !== 3) {
            return null;
        }
        var dateObj = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
        if (isNaN(dateObj.getTime())) {
            return null;
        }
        return dateObj;
    }

    function addDays(isoDate, days) {
        var dateObj = parseIso(isoDate);
        if (!dateObj) {
            return isoDate;
        }
        dateObj.setDate(dateObj.getDate() + parseInt(days || 0, 10));
        return toIso(dateObj);
    }

    function inBlackout(dateIso, ranges) {
        if (!Array.isArray(ranges)) {
            return false;
        }
        for (var i = 0; i < ranges.length; i += 1) {
            var item = ranges[i] || {};
            var start = (item.start || '').trim();
            var end = (item.end || '').trim();
            if (!start || !end) {
                continue;
            }
            if (dateIso >= start && dateIso <= end) {
                return true;
            }
        }
        return false;
    }

    function todayIso() {
        return toIso(new Date());
    }

    function shouldDisableDate(dateObj, type, config) {
        var dateIso = toIso(dateObj);
        var holidays = (config.holidays && config.holidays[type]) || [];
        if (Array.isArray(holidays) && holidays.indexOf(dateIso) !== -1) {
            return true;
        }

        var recurring = (config.recurringHolidays && config.recurringHolidays[type]) || [];
        if (Array.isArray(recurring) && recurring.indexOf(dateObj.getDay()) !== -1) {
            return true;
        }

        var blackout = (config.blackoutRanges && config.blackoutRanges[type]) || [];
        if (inBlackout(dateIso, blackout)) {
            return true;
        }

        if (config.advancedRulesEnabled === 'yes') {
            var leadDays = parseInt((config.leadDays && config.leadDays[type]) || 0, 10);
            var maxDays = parseInt((config.maxDays && config.maxDays[type]) || 30, 10);
            var minDate = addDays(todayIso(), leadDays);
            var maxDate = addDays(todayIso(), maxDays);
            if (dateIso < minDate || dateIso > maxDate) {
                return true;
            }
        }

        if (dateIso === todayIso()) {
            var dayKeys = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
            var dayKey = dayKeys[dateObj.getDay()];
            var cutoff = (((config.daywiseCutoff || {})[type] || {})[dayKey] || '').trim();
            if (/^\d{2}:\d{2}$/.test(cutoff)) {
                var now = new Date();
                var current = ('0' + now.getHours()).slice(-2) + ':' + ('0' + now.getMinutes()).slice(-2);
                if (current > cutoff) {
                    return true;
                }
            }
        }

        return false;
    }

    function updateSlots($form, selectedSlot) {
        var orderId = parseInt($form.attr('data-order-id') || '0', 10);
        var type = ($form.find('.nacs-reschedule-type').val() || '').trim();
        var date = ($form.find('.nacs-reschedule-date').val() || '').trim();
        var $slot = $form.find('.nacs-reschedule-slot');
        if (!orderId || !type || !date || !$slot.length) {
            return;
        }

        $slot.prop('disabled', true);
        $.post(
            NACSDDTSReschedule.ajaxUrl,
            {
                action: 'nacs_get_reschedule_slots',
                nonce: NACSDDTSReschedule.nonce,
                order_id: orderId,
                type: type,
                date: date
            }
        ).done(function (response) {
            $slot.empty();
            var placeholder = $('<option>', { value: '', text: 'Select a time slot' });
            $slot.append(placeholder);

            if (!response || !response.success || !response.data || !Array.isArray(response.data.slots)) {
                $slot.prop('disabled', false);
                return;
            }

            response.data.slots.forEach(function (slotLabel) {
                var $option = $('<option>', { value: slotLabel, text: slotLabel });
                if (selectedSlot && selectedSlot === slotLabel) {
                    $option.prop('selected', true);
                }
                $slot.append($option);
            });
            $slot.prop('disabled', false);
        }).fail(function () {
            $slot.prop('disabled', false);
        });
    }

    function initForm($form) {
        var rawConfig = $form.attr('data-config') || '{}';
        var config = {};
        try {
            config = JSON.parse(rawConfig);
        } catch (e) {
            config = {};
        }

        var $type = $form.find('.nacs-reschedule-type');
        var $dateDisplay = $form.find('.nacs-reschedule-date-display');
        var $dateHidden = $form.find('.nacs-reschedule-date');
        var $slot = $form.find('.nacs-reschedule-slot');

        if (typeof $.fn.datepicker === 'function' && $dateDisplay.length) {
            $dateDisplay.datepicker({
                dateFormat: (window.NACSDDTSReschedule && NACSDDTSReschedule.dateFormat) || 'yy-mm-dd',
                minDate: 0,
                beforeShowDay: function (date) {
                    var currentType = ($type.val() || 'delivery').trim();
                    if (shouldDisableDate(date, currentType, config)) {
                        return [false, 'nacs-holiday-disabled-date', 'Unavailable'];
                    }
                    return [true, '', ''];
                },
                onSelect: function () {
                    var current = $dateDisplay.datepicker('getDate');
                    if (!current) {
                        return;
                    }
                    $dateHidden.val(toIso(current));
                    updateSlots($form, '');
                }
            });
        }

        $type.on('change', function () {
            updateSlots($form, '');
            if (typeof $dateDisplay.datepicker === 'function') {
                $dateDisplay.datepicker('refresh');
            }
        });

        if ($slot.length) {
            updateSlots($form, ($slot.attr('data-selected-slot') || '').trim());
        }
    }

    $(function () {
        $('.nacs-reschedule-form').each(function () {
            initForm($(this));
        });
    });
})(jQuery);

