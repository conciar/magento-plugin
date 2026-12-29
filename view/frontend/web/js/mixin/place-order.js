/**
 * An order can be stopped because a gift card is worth something else now. Show the new total then, and
 * say why in a dialog: the payment method with the message in it may not be there any more.
 */
define([
    'mage/utils/wrapper',
    'Magento_Checkout/js/model/quote',
    'Magento_Ui/js/modal/alert',
    'Conciar_Connect/js/model/codes'
], function (wrapper, quote, alert, codes) {
    'use strict';

    function total() {
        return quote.totals() && Number(quote.totals()['grand_total']);
    }

    function reason(response) {
        var error = response.responseJSON || {},
            values = error.parameters || [];

        return String(error.message || '').replace(/%(\d+)/g, function (match, number) {
            return values[number - 1] === undefined ? match : values[number - 1];
        });
    }

    return function (placeOrder) {
        return wrapper.wrap(placeOrder, function (original) {
            return original.apply(this, Array.prototype.slice.call(arguments, 1)).fail(function (response) {
                var before = total();

                if (codes.list().length) {
                    codes.refresh().done(function () {
                        if (total() !== before && reason(response)) {
                            alert({content: document.createTextNode(reason(response))});
                        }
                    });
                }
            });
        });
    };
});
