(function (registry, settings, element) {
    const data = settings.getSetting('paymay_data', {});
    const title = data.title || 'Paymay';
    const label = element.createElement('span', null, title);
    const description = element.createElement('p', null, data.description || '');

    registry.registerPaymentMethod({
        name: 'paymay',
        label,
        ariaLabel: title,
        content: description,
        edit: description,
        canMakePayment: function () { return true; },
        supports: { features: data.supports || ['products'] },
    });
})(window.wc.wcBlocksRegistry, window.wc.wcSettings, window.wp.element);
