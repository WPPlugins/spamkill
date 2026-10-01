jQuery(function ($) {
    $('#run_troubleshooting').on('click', run_troubleshooting);

    function run_troubleshooting(e) {
        e.preventDefault();
        spamkill_loading(true);
        $('#troubleshooting-results').html('Please wait...');

        var data = {
            spamkill_secure_id: spamkill_troubleshoot.nonce_for_troubleshoot,
            action: 'spamkill_troubleshoot'
        };

        $.post(ajaxurl, data).then(function (response) {
            $('#troubleshooting-results').html(response);
        }).always(function () {
            spamkill_loading(false);
        });
    }

    function spamkill_loading(loading) {
        if (loading) {
            $('#run_troubleshooting').html('<span class="spinner is-active spamkill-troubleshooting-spinner"></span> Loading...');
        } else {
            $('#run_troubleshooting').html('Run Troubleshooting Again');
        }
    }
});
