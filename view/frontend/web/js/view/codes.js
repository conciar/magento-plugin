/**
 * Conciar codes in the totals, each with a way to take it off.
 */
define([
    'Magento_Checkout/js/view/summary/abstract-total',
    'Conciar_Connect/js/model/codes'
], function (Component, codes) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'Conciar_Connect/codes'
        },
        codes: codes.list,

        remove: function (code) {
            codes.remove(code.id);
        },

        /**
         * A coupon is part of the discount line above; only its name is shown here.
         */
        getValue: function (code) {
            return code.kind === 'coupon' ? '' : this.getFormattedPrice(-code.amount);
        }
    });
});
