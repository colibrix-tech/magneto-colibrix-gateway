define([
    'uiComponent',
    'Magento_Checkout/js/model/payment/renderer-list'
], function (Component, rendererList) {
    'use strict';

    rendererList.push(
        {
            type: 'colibrix_card',
            component: 'Colibrix_Gateway/js/view/payment/method-renderer/card'
        },
        {
            type: 'colibrix_apm',
            component: 'Colibrix_Gateway/js/view/payment/method-renderer/apm'
        }
    );

    return Component.extend({});
});
