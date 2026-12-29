var config = {
    config: {
        mixins: {
            'Magento_SalesRule/js/view/payment/discount': {
                'Conciar_Connect/js/mixin/discount': true
            },
            'Magento_Checkout/js/model/place-order': {
                'Conciar_Connect/js/mixin/place-order': true
            }
        }
    }
};
