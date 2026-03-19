jQuery(function ($) {
    var settings = window.nacsDeactivationFeedback || {};
    var pluginBasename = settings.pluginBasename || '';
    var nonce = settings.nonce || '';
    var ajaxUrl = settings.ajaxUrl || '';
    var chooseReasonText = settings.chooseReasonText || 'Please choose a reason before deactivating.';
    var deactivateUrl = '';
    var $overlay = $('#nacs-deactivate-overlay');
    var $modal = $('#nacs-deactivate-modal');
    var $error = $('<p id="nacs-deactivate-error"></p>').text(chooseReasonText);

    $('.nacs-deactivate-reasons').after($error);

    function openModal(url) {
        deactivateUrl = url;
        $overlay.show();
        $modal.show();
    }

    function closeModal() {
        deactivateUrl = '';
        $overlay.hide();
        $modal.hide();
    }

    function proceedDeactivate() {
        if (deactivateUrl) {
            window.location.href = deactivateUrl;
        }
    }

    $('tr[data-plugin="' + pluginBasename + '"] .deactivate a').on('click', function (event) {
        event.preventDefault();
        openModal($(this).attr('href') || '');
    });

    $('#nacs-deactivate-cancel, #nacs-deactivate-overlay').on('click', function () {
        closeModal();
    });

    $(document).on('change', 'input[name="nacs_deactivate_reason"]', function () {
        $error.hide();
    });

    $('#nacs-deactivate-skip').on('click', function () {
        proceedDeactivate();
    });

    $('#nacs-deactivate-submit').on('click', function () {
        var reason = $('input[name="nacs_deactivate_reason"]:checked').val() || '';
        var details = ($('#nacs-deactivate-details').val() || '').trim();
        if (!reason) {
            $error.show();
            return;
        }

        $.post(ajaxUrl, {
            action: 'nacs_send_deactivation_feedback',
            nonce: nonce,
            reason: reason,
            details: details
        }).always(function () {
            proceedDeactivate();
        });
    });
});
