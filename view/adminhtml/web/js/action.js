/**
 * Buttons on the settings page. They post a form of their own: the settings form around them has unsaved changes.
 */
define(['jquery', 'Magento_Ui/js/modal/confirm', 'mage/dataPost'], function ($, confirm, dataPost) {
    'use strict';

    return function (config, button) {
        var url = $(button).data('conciar-action'),
            question = $(button).data('conciar-confirm'),
            go = function () {
                $(button).prop('disabled', true);
                dataPost().postData({action: url, data: {}});
            };

        $(button).on('click', function () {
            question ? confirm({content: question, actions: {confirm: go}}) : go();
        });
    };
});
