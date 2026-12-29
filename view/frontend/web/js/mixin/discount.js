/**
 * After a Conciar code, open Magento's discount field again: only a coupon of the shop itself fills it.
 */
define(['Magento_Checkout/js/model/quote', 'Magento_SalesRule/js/model/coupon'], function (quote, coupon) {
    'use strict';

    return function (Component) {
        return Component.extend({
            initialize: function () {
                this._super();
                quote.totals.subscribe(function (totals) {
                    if (totals && !totals['coupon_code'] && coupon.getIsApplied()()) {
                        coupon.setIsApplied(false);
                        coupon.setCouponCode('');
                    }
                });

                return this;
            }
        });
    };
});
