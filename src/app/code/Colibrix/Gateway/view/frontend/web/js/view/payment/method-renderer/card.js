define([
    'Colibrix_Gateway/js/view/payment/method-renderer/base'
], function (Component) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'Colibrix_Gateway/payment/redirect-method'
        },

        getCode: function () {
            return 'colibrix_card';
        }
    });
});
