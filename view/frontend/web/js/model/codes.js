/**
 * The Conciar coupons and gift cards on the cart. They come with the totals.
 */
define([
    'jquery',
    'ko',
    'mage/storage',
    'Magento_Checkout/js/model/quote',
    'Magento_Checkout/js/model/url-builder',
    'Magento_Checkout/js/model/error-processor',
    'Magento_Checkout/js/action/get-totals',
    'Magento_Checkout/js/action/get-payment-information',
    'Magento_Checkout/js/model/full-screen-loader',
    'Magento_Customer/js/model/customer'
], function ($, ko, storage, quote, urlBuilder, errorProcessor, getTotals, getPaymentInformation, loader, customer) {
    'use strict';

    var list = ko.pureComputed(function () {
        var totals = quote.totals();

        return totals && totals['extension_attributes'] && totals['extension_attributes']['conciar_codes'] || [];
    });

    function url(id) {
        var path = customer.isLoggedIn() ? '/carts/mine/conciar-codes' : '/guest-carts/:cartId/conciar-codes';

        return urlBuilder.createUrl(path + (id ? '/' + id : ''), {cartId: quote.getQuoteId()});
    }

    /**
     * Totals and, in the checkout, the ways to pay: with nothing left to pay there is only one.
     */
    function refresh() {
        var deferred = $.Deferred();

        if (window.checkoutConfig && $('#checkout').length) {
            getPaymentInformation(deferred);
        } else {
            getTotals([], deferred);
        }

        return deferred;
    }

    function run(request, messages) {
        loader.startLoader();

        return request.done(refresh).fail(function (response) {
            errorProcessor.process(response, messages);
        }).always(function () {
            loader.stopLoader();
        });
    }

    return {
        list: list,
        refresh: refresh,
        add: function (code, messages) {
            return run(storage.post(url(), JSON.stringify({code: code}), false), messages);
        },
        remove: function (id, messages) {
            return run(storage.delete(url(id), false), messages);
        }
    };
});
