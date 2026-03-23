(function ($) {
    'use strict';

    function NACSFlashMiniLoader($target, duration) {
        if (!$target || !$target.length) {
            return;
        }
        var ms = parseInt(duration, 10);
        if (isNaN(ms) || ms < 120) {
            ms = 250;
        }

        var timer = $target.data('nacsLoaderTimer');
        if (timer) {
            clearTimeout(timer);
        }
        $target.addClass('is-loading');
        timer = setTimeout(function () {
            $target.removeClass('is-loading');
            $target.removeData('nacsLoaderTimer');
        }, ms);
        $target.data('nacsLoaderTimer', timer);
    }

    function NACSInitAdvancedSelects() {
        $('.nacs-filter-search-input').off('input.nacsfilter').on('input.nacsfilter', function () {
            var $input = $(this);
            var query = ($(this).val() || '').toLowerCase().trim();
            var targetId = ($(this).attr('data-target') || '').trim();
            if (!targetId) {
                return;
            }

            var $select = $('#' + targetId);
            if (!$select.length) {
                return;
            }

            $select.find('option').each(function () {
                var $option = $(this);
                var label = ($option.text() || '').toLowerCase();
                var selected = $option.is(':selected');
                var match = query === '' || label.indexOf(query) !== -1;
                this.hidden = !selected && !match;
            });

            NACSFlashMiniLoader($input.closest('.nacs-mini-loader-target'), 180);
        });

        $('.nacs-filter-native').off('mousedown.nacstoggle', 'option').on('mousedown.nacstoggle', 'option', function (event) {
            event.preventDefault();
            var $option = $(this);
            $option.prop('selected', !$option.prop('selected'));
            $option.closest('select').trigger('change');
        });

        $('.nacs-shipping-method-select').off('mousedown.nacstoggle', 'option').on('mousedown.nacstoggle', 'option', function (event) {
            event.preventDefault();
            var $option = $(this);
            $option.prop('selected', !$option.prop('selected'));
            $option.closest('select').trigger('change');
        });

        $('.nacs-shipping-zone-select').off('mousedown.nacstoggle', 'option').on('mousedown.nacstoggle', 'option', function (event) {
            event.preventDefault();
            var $option = $(this);
            $option.prop('selected', !$option.prop('selected'));
            $option.closest('select').trigger('change');
        });

        $('.nacs-order-status-select').off('mousedown.nacstoggle', 'option').on('mousedown.nacstoggle', 'option', function (event) {
            event.preventDefault();
            var $option = $(this);
            $option.prop('selected', !$option.prop('selected'));
            $option.closest('select').trigger('change');
        });
    }

    function NACSFormatDate(dateObj) {
        var y = dateObj.getFullYear();
        var m = ('0' + (dateObj.getMonth() + 1)).slice(-2);
        var d = ('0' + dateObj.getDate()).slice(-2);
        return y + '-' + m + '-' + d;
    }

    function NACSShowNotice(type, message) {
        var $notice = $('#nacs-ddts-save-notice');
        if (!$notice.length) {
            return;
        }

        $notice.removeClass('notice-success notice-error').addClass(type).show();
        $notice.find('p').text(message);
    }

    function NACSShowHelpNotice(type, message) {
        var $notice = $('#nacs-ddts-help-notice');
        if (!$notice.length) {
            return;
        }

        $notice.removeClass('notice-success notice-error').addClass(type).show();
        $notice.find('p').text(message);
    }

    function NACSInitHelpTips() {
        var $tips = $('.woocommerce-help-tip');
        if (!$tips.length) {
            return;
        }

        if (typeof $.fn.tipTip === 'function') {
            $tips.tipTip({
                attribute: 'data-tip',
                fadeIn: 50,
                fadeOut: 50,
                delay: 200
            });
            return;
        }

        $tips.each(function () {
            var $tip = $(this);
            var titleText = ($tip.attr('data-tip') || $tip.attr('aria-label') || '').trim();
            if (titleText) {
                $tip.attr('title', titleText);
            }
        });
    }

    function NACSNextSlotIndex($tbody) {
        return $tbody.find('tr').length;
    }

    function NACSBuildHolidayTag(dateValue, inputName) {
        var optionKey = 'nacs_ddts_settings';
        var displayValue = NACSISOToDisplayDate(dateValue);
        var $tag = $('<span>', {
            'class': 'nacs-holiday-tag',
            'data-date': dateValue
        });

        $tag.append(document.createTextNode(displayValue + ' '));
        $tag.append($('<button>', {
            type: 'button',
            'class': 'nacs-holiday-tag-remove',
            'aria-label': 'Remove holiday date',
            text: '×'
        }));
        $tag.append($('<input>', {
            type: 'hidden',
            name: optionKey + '[' + inputName + '][]',
            value: dateValue
        }));

        return $tag;
    }

    function NACSBuildBlackoutTag(storedValue, inputName, displayValue) {
        var optionKey = 'nacs_ddts_settings';
        var $tag = $('<span>', {
            'class': 'nacs-blackout-tag',
            'data-range': storedValue
        });

        $tag.append(document.createTextNode(displayValue + ' '));
        $tag.append($('<button>', {
            type: 'button',
            'class': 'nacs-blackout-tag-remove',
            'aria-label': 'Remove blackout range',
            text: '×'
        }));
        $tag.append($('<input>', {
            type: 'hidden',
            name: optionKey + '[' + inputName + '][]',
            value: storedValue
        }));

        return $tag;
    }

    function NACSDisplayToISODate(displayValue) {
        var parts = (displayValue || '').split('-');
        if (parts.length !== 3) {
            return '';
        }

        var d = parseInt(parts[0], 10);
        var m = parseInt(parts[1], 10);
        var y = parseInt(parts[2], 10);
        if (!d || !m || !y) {
            return '';
        }

        var dateObj = new Date(y, m - 1, d);
        if (isNaN(dateObj.getTime())) {
            return '';
        }

        if (dateObj.getFullYear() !== y || dateObj.getMonth() !== (m - 1) || dateObj.getDate() !== d) {
            return '';
        }

        return y + '-' + ('0' + m).slice(-2) + '-' + ('0' + d).slice(-2);
    }

    function NACSISOToDisplayDate(isoValue) {
        var parts = (isoValue || '').split('-');
        if (parts.length !== 3) {
            return isoValue || '';
        }

        return parts[2] + '-' + parts[1] + '-' + parts[0];
    }

    function NACSGetHolidayDatesSet($holidayTags) {
        var map = {};
        $holidayTags.find('.nacs-holiday-tag').each(function () {
            var value = ($(this).attr('data-date') || '').trim();
            if (value) {
                map[value] = true;
            }
        });
        return map;
    }

    function NACSInitHolidayDatePicker($holidayDatePicker, $holidayTags) {
        if (!$holidayDatePicker.length || typeof $.fn.datepicker !== 'function') {
            return;
        }

        $holidayDatePicker.datepicker({
            dateFormat: 'dd-mm-yy',
            minDate: 0,
            beforeShowDay: function (date) {
                var value = NACSFormatDate(date);
                var selectedMap = NACSGetHolidayDatesSet($holidayTags);
                if (selectedMap[value]) {
                    return [false, 'nacs-holiday-disabled-date', 'Already added'];
                }
                return [true, '', ''];
            }
        });
    }

    function NACSInitBlackoutDatePicker($picker) {
        if (!$picker.length || typeof $.fn.datepicker !== 'function') {
            return;
        }

        $picker.datepicker({
            dateFormat: 'dd-mm-yy',
            minDate: 0
        });
    }

    $(function () {
        var $form = $('#nacs-ddts-settings-form');
        var $tbody = $('#nacs-slot-rows');
        var $saveButton = $('#nacs-ddts-save-btn');
        var $spinner = $('#nacs-ddts-save-spinner');
        var $activeTab = $('#nacs_active_tab');
        var $holidayDatePickerDelivery = $('#nacs_holiday_date_picker_delivery');
        var $holidayDatePickerPickup = $('#nacs_holiday_date_picker_pickup');
        var $holidayTagsDelivery = $('#nacs-holiday-tags-delivery');
        var $holidayTagsPickup = $('#nacs-holiday-tags-pickup');
        var $blackoutDatePickers = $('.nacs-blackout-date-picker');
        var $helpSendButton = $('#nacs-help-send-btn');
        var $helpSpinner = $('#nacs-help-send-spinner');
        var $helpSubject = $('#nacs-help-subject');
        var $helpEmail = $('#nacs-help-email');
        var $helpMessage = $('#nacs-help-message');
        var $smsMethod = $('#nacs-sms-method');

        function NACSToggleSmsMethodRows() {
            if (!$smsMethod.length) {
                return;
            }
            var method = ($smsMethod.val() || 'post').toString().toLowerCase();
            if (method === 'get') {
                $('.nacs-sms-method-row-get').show();
                $('.nacs-sms-method-row-post').hide();
            } else {
                $('.nacs-sms-method-row-get').hide();
                $('.nacs-sms-method-row-post').show();
            }
        }

        NACSInitAdvancedSelects();
        NACSInitHelpTips();

        NACSInitHolidayDatePicker($holidayDatePickerDelivery, $holidayTagsDelivery);
        NACSInitHolidayDatePicker($holidayDatePickerPickup, $holidayTagsPickup);
        NACSInitBlackoutDatePicker($blackoutDatePickers);
        $('#ui-datepicker-div').hide();
        NACSToggleSmsMethodRows();
        $(document).on('change', '#nacs-sms-method', NACSToggleSmsMethodRows);

        $('#nacs-add-slot-row').on('click', function () {
            if (!$tbody.length || !window.NACSDDTSAdmin || !NACSDDTSAdmin.rowTemplate) {
                return;
            }

            var html = NACSDDTSAdmin.rowTemplate.replace(/__INDEX__/g, String(NACSNextSlotIndex($tbody)));
            $tbody.append(html);
        });

        $tbody.on('click', '.nacs-remove-slot-row', function () {
            $(this).closest('tr').remove();
        });

        $(document).on('click', '.nacs-add-holiday-date', function () {
            var target = ($(this).attr('data-target') || 'delivery').trim();
            var isPickup = target === 'pickup';
            var $holidayDatePicker = isPickup ? $holidayDatePickerPickup : $holidayDatePickerDelivery;
            var $holidayTags = isPickup ? $holidayTagsPickup : $holidayTagsDelivery;
            var inputName = isPickup ? 'pickup_holidays' : 'holidays';
            var displayValue = ($holidayDatePicker.val() || '').trim();
            var dateValue = NACSDisplayToISODate(displayValue);
            if (!dateValue || !$holidayTags.length) {
                return;
            }

            if ($holidayTags.find('.nacs-holiday-tag[data-date="' + dateValue + '"]').length) {
                return;
            }

            $holidayTags.append(NACSBuildHolidayTag(dateValue, inputName));
            $holidayDatePicker.val('');
            if (typeof $holidayDatePicker.datepicker === 'function') {
                $holidayDatePicker.datepicker('refresh');
            }
        });

        $(document).on('click', '.nacs-holiday-tag-remove', function () {
            var $tag = $(this).closest('.nacs-holiday-tag');
            var $container = $tag.closest('.nacs-holiday-tags');
            $tag.remove();
            if ($container.is('#nacs-holiday-tags-delivery') && typeof $holidayDatePickerDelivery.datepicker === 'function') {
                $holidayDatePickerDelivery.datepicker('refresh');
            }
            if ($container.is('#nacs-holiday-tags-pickup') && typeof $holidayDatePickerPickup.datepicker === 'function') {
                $holidayDatePickerPickup.datepicker('refresh');
            }
        });

        $(document).on('click', '.nacs-add-blackout-range', function () {
            var target = ($(this).attr('data-target') || 'delivery').trim();
            var fieldKey = ($(this).attr('data-field-key') || '').trim();
            if (!fieldKey) {
                return;
            }

            var $startInput = $('#nacs_blackout_start_' + target);
            var $endInput = $('#nacs_blackout_end_' + target);
            var $tags = $('#nacs-blackout-tags-' + target);
            var $loaderTarget = $tags.closest('.nacs-mini-loader-target');
            if (!$startInput.length || !$endInput.length || !$tags.length) {
                return;
            }

            var startIso = NACSDisplayToISODate(($startInput.val() || '').trim());
            var endIso = NACSDisplayToISODate(($endInput.val() || '').trim());
            if (!startIso) {
                return;
            }
            if (!endIso) {
                endIso = startIso;
            }
            if (startIso > endIso) {
                var temp = startIso;
                startIso = endIso;
                endIso = temp;
            }

            var storedValue = startIso === endIso ? startIso : (startIso + ' to ' + endIso);
            if ($tags.find('.nacs-blackout-tag[data-range="' + storedValue + '"]').length) {
                return;
            }

            var displayValue = NACSISOToDisplayDate(startIso);
            if (startIso !== endIso) {
                displayValue = displayValue + ' to ' + NACSISOToDisplayDate(endIso);
            }

            $tags.append(NACSBuildBlackoutTag(storedValue, fieldKey, displayValue));
            $startInput.val('');
            $endInput.val('');
            NACSFlashMiniLoader($loaderTarget, 220);
        });

        $(document).on('click', '.nacs-blackout-tag-remove', function () {
            var $tag = $(this).closest('.nacs-blackout-tag');
            var $loaderTarget = $tag.closest('.nacs-mini-loader-target');
            $tag.remove();
            NACSFlashMiniLoader($loaderTarget, 220);
        });

        function NACSBuildSettingsPayload() {
            var fields = $form.serializeArray().filter(function (field) {
                return field.name !== 'nacs_settings_payload';
            });
            var serialized = $.param(fields);
            try {
                return window.btoa(unescape(encodeURIComponent(serialized)));
            } catch (error) {
                return '';
            }
        }

        $form.on('submit', function (event) {
            $('#nacs_settings_payload').val(NACSBuildSettingsPayload());

            if (!window.NACSDDTSAdmin) {
                return;
            }
            if ($activeTab.val() === 'help' || $activeTab.val() === 'documentation') {
                return;
            }
            if (($form.attr('data-nacs-use-ajax') || '0') !== '1') {
                return;
            }
            event.preventDefault();

            $spinner.addClass('is-active');
            $saveButton.prop('disabled', true);
            NACSShowNotice('notice-info', NACSDDTSAdmin.messages.saving || 'Saving...');

            $.ajax({
                url: NACSDDTSAdmin.ajaxUrl,
                type: 'POST',
                dataType: 'json',
                data: {
                    action: 'nacs_save_delivery_settings',
                    nonce: NACSDDTSAdmin.nonce,
                    active_tab: $activeTab.val(),
                    nacs_settings_payload: $('#nacs_settings_payload').val()
                }
            }).done(function (response) {
                if (response && response.success) {
                    var message = response.data && response.data.message ? response.data.message : 'Settings saved successfully.';
                    NACSShowNotice('notice-success', message);
                    return;
                }

                var errorMessage = NACSDDTSAdmin.messages.error || 'Unable to save settings.';
                if (response && response.data && response.data.message) {
                    errorMessage = response.data.message;
                }
                NACSShowNotice('notice-error', errorMessage);
            }).fail(function () {
                NACSShowNotice('notice-error', NACSDDTSAdmin.messages.error || 'Unable to save settings.');
            }).always(function () {
                $spinner.removeClass('is-active');
                $saveButton.prop('disabled', false);
            });
        });

        $helpSendButton.on('click', function () {
            if (!window.NACSDDTSAdmin || !$helpSendButton.length) {
                return;
            }

            var subject = ($helpSubject.val() || '').trim();
            var email = ($helpEmail.val() || '').trim();
            var message = ($helpMessage.val() || '').trim();

            if (!subject || !email || !message) {
                NACSShowHelpNotice('notice-error', 'Subject, email, and message are required.');
                return;
            }

            $helpSpinner.addClass('is-active');
            $helpSendButton.prop('disabled', true);
            NACSShowHelpNotice('notice-info', NACSDDTSAdmin.helpMessages.sending || 'Sending...');

            $.ajax({
                url: NACSDDTSAdmin.ajaxUrl,
                type: 'POST',
                dataType: 'json',
                data: {
                    action: 'nacs_send_help_email',
                    nonce: NACSDDTSAdmin.helpNonce,
                    subject: subject,
                    email: email,
                    message: message
                }
            }).done(function (response) {
                if (response && response.success) {
                    var successMessage = response.data && response.data.message ? response.data.message : (NACSDDTSAdmin.helpMessages.success || 'Your message has been sent successfully.');
                    NACSShowHelpNotice('notice-success', successMessage);
                    $helpSubject.val('');
                    $helpEmail.val('');
                    $helpMessage.val('');
                    return;
                }

                var errorMessage = NACSDDTSAdmin.helpMessages.error || 'Unable to send your message right now.';
                if (response && response.data && response.data.message) {
                    errorMessage = response.data.message;
                }
                NACSShowHelpNotice('notice-error', errorMessage);
            }).fail(function (jqXHR) {
                var errorMessage = NACSDDTSAdmin.helpMessages.error || 'Unable to send your message right now.';
                if (jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.data && jqXHR.responseJSON.data.message) {
                    errorMessage = jqXHR.responseJSON.data.message;
                }
                NACSShowHelpNotice('notice-error', errorMessage);
            }).always(function () {
                $helpSpinner.removeClass('is-active');
                $helpSendButton.prop('disabled', false);
            });
        });

        function NACSOpenCalendarModal(payload) {
            var $modal = $('#nacs-calendar-order-modal');
            if (!$modal.length) {
                return;
            }

            var orderNumber = payload.orderNumber || '#0';
            var productLabel = payload.productLabel || '';
            var customer = payload.customer || '';
            var scheduleType = payload.scheduleType || '';
            var dateLabel = payload.dateLabel || '';
            var timeSlot = payload.timeSlot || '—';
            var instructions = payload.instructions || '—';
            var orderUrl = payload.orderUrl || '#';
            var imageUrl = payload.imageUrl || '';

            $('#nacs-calendar-modal-order-number').text(orderNumber);
            $('#nacs-calendar-modal-product').text(productLabel);
            $('#nacs-calendar-modal-customer').text(customer);
            $('#nacs-calendar-modal-type').text(scheduleType);
            $('#nacs-calendar-modal-date').text(dateLabel);
            $('#nacs-calendar-modal-time-slot').text(timeSlot);
            $('#nacs-calendar-modal-instructions').text(instructions);
            $('#nacs-calendar-modal-view-order').attr('href', orderUrl);
            if (imageUrl) {
                $('#nacs-calendar-modal-image').attr('src', imageUrl).show();
                $modal.removeClass('nacs-calendar-modal-no-image');
            } else {
                $('#nacs-calendar-modal-image').attr('src', '').hide();
                $modal.addClass('nacs-calendar-modal-no-image');
            }

            $modal.addClass('is-open').attr('aria-hidden', 'false');
        }

        function NACSCloseCalendarModal() {
            var $modal = $('#nacs-calendar-order-modal');
            if (!$modal.length) {
                return;
            }
            $modal.removeClass('is-open').attr('aria-hidden', 'true');
        }

        $(document).on('click', '.nacs-calendar-event', function () {
            var $event = $(this);
            NACSOpenCalendarModal({
                orderNumber: $event.attr('data-order-number') || '',
                productLabel: $event.attr('data-product-label') || '',
                customer: $event.attr('data-customer') || '',
                scheduleType: $event.attr('data-schedule-type') || '',
                dateLabel: $event.attr('data-date-label') || '',
                timeSlot: $event.attr('data-time-slot') || '—',
                instructions: $event.attr('data-instructions') || '—',
                orderUrl: $event.attr('data-order-url') || '#',
                imageUrl: $event.attr('data-image-url') || ''
            });
        });

        $(document).on('click', '.nacs-calendar-modal-close, .nacs-calendar-modal-backdrop', function () {
            NACSCloseCalendarModal();
        });

        $(document).on('keydown', function (event) {
            if (event.key === 'Escape') {
                NACSCloseCalendarModal();
            }
        });

        $(document).on('change', '#nacs-select-all-reminders', function () {
            $('.nacs-reminder-select-row').prop('checked', $(this).is(':checked'));
        });
    });
})(jQuery);
