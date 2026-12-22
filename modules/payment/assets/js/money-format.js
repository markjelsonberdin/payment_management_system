(function (root) {
    'use strict';
    // Exact DECIMAL text presentation. Never converts financial text to a binary floating-point number.
    function formatDecimal(value) {
        const text = String(value ?? '');
        if (!/^-?\d+(\.\d{1,2})?$/.test(text)) return text;
        const [integer, fraction = ''] = text.split('.');
        return integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + fraction.padEnd(2, '0');
    }

    // The existing Cashier preview also adds/subtracts amounts; integer centavos keep that display exact.
    function toCentavos(value) {
        const text = String(value ?? '');
        if (!/^-?\d+(\.\d{1,2})?$/.test(text)) return null;
        const negative = text.startsWith('-');
        const [integer, fraction = ''] = (negative ? text.slice(1) : text).split('.');
        const cents = BigInt(integer) * 100n + BigInt(fraction.padEnd(2, '0'));
        return negative ? -cents : cents;
    }

    function formatCentavos(cents) {
        const negative = cents < 0n;
        const absolute = negative ? -cents : cents;
        return formatDecimal((negative ? '-' : '') + (absolute / 100n).toString() + '.' + (absolute % 100n).toString().padStart(2, '0'));
    }

    const api = { formatDecimal, toCentavos, formatCentavos };
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.SMS2MoneyFormat = api;
})(typeof globalThis !== 'undefined' ? globalThis : this);
