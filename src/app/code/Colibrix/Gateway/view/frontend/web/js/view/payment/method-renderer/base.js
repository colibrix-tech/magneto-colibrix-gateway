define([
    'Magento_Checkout/js/view/payment/default',
    'Magento_Checkout/js/model/full-screen-loader'
], function (Component, fullScreenLoader) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'Colibrix_Gateway/payment/redirect-method'
        },

        redirectAfterPlaceOrder: false,

        getDescription: function () {
            return window.checkoutConfig.payment[this.getCode()].description || '';
        },

        afterPlaceOrder: function () {
            fullScreenLoader.startLoader();
            window.location.replace(window.checkoutConfig.payment[this.getCode()].startUrl);
        }
    });
});
