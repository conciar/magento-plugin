/**
 * Magento's own field takes one coupon and is closed after that. This one opens then, for a gift card.
 */
define([
    'ko',
    'uiComponent',
    'Magento_Checkout/js/model/quote',
    'Magento_Ui/js/model/messages',
    'Conciar_Connect/js/model/codes'
], function (ko, Component, quote, Messages, codes) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'Conciar_Connect/more-codes'
        },

        initialize: function () {
            this._super();
            this.code = ko.observable('');
            this.error = ko.observable('');
            this.messages = new Messages();
            this.messages.getErrorMessages().subscribe(function (list) {
                this.error(list.length ? list[0] : '');
            }, this);
            this.visible = ko.pureComputed(function () {
                var totals = quote.totals();

                return !!(totals && totals['coupon_code']);
            });

            return this;
        },

        apply: function () {
            var code = this.code().trim();

            this.error('');
            if (code) {
                codes.add(code, this.messages).done(this.code.bind(this, ''));
            }
        }
    });
});
