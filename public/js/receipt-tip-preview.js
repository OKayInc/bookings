(() => {
    function splitReceipt(raw, exponent, outstanding) {
        if (!/^\d+(?:\.\d+)?$/.test(raw)) return null;
        const [whole, fraction = ''] = raw.split('.');
        if (fraction.length > exponent) return null;
        const amount = BigInt(whole) * 10n ** BigInt(exponent) + BigInt(fraction.padEnd(exponent, '0') || '0');
        const balance = BigInt(outstanding);
        const appointment = amount < balance ? amount : balance;
        return { appointment, tip: amount - appointment };
    }

    if (typeof module !== 'undefined') module.exports = { splitReceipt };
    if (typeof document === 'undefined') return;
    document.querySelectorAll('[data-receipt-form]').forEach((form) => {
        const input = form.querySelector('[name="amount"]');
        const preview = form.querySelector('[data-tip-preview]');
        const breakdown = form.querySelector('[data-receipt-split]');
        const exponent = Number(form.dataset.exponent);
        const format = (minor) => {
            const digits = minor.toString().padStart(exponent + 1, '0');
            return form.dataset.currency + ' ' + (exponent ? digits.slice(0, -exponent) + '.' + digits.slice(-exponent) : digits);
        };
        const update = () => {
            const split = splitReceipt(input.value.trim(), exponent, form.dataset.outstanding);
            preview.value = split ? format(split.tip) : '—';
            breakdown.textContent = split
                ? 'Applied to appointment: ' + format(split.appointment) + ' · Tip: ' + format(split.tip)
                : 'Enter a valid amount in ' + form.dataset.currency + '.';
        };
        input.addEventListener('input', update);
        update();
    });
})();
