/**
 * Invol: συμπλήρωση επωνυμίας και ΔΟΥ από τον ΑΦΜ στο checkout (blocks και κλασικό).
 * Η αναζήτηση γίνεται μέσω του καταστήματος (invol/v1/vat)· το API key δεν φτάνει ποτέ στον browser.
 * Γεμίζει μόνο κενά πεδία, ώστε να μη σβήνει ό,τι έγραψε ο πελάτης.
 */
(function () {
    var cfg = window.involVat;
    if (!cfg || !window.fetch) {
        return;
    }
    var cache = {};
    var clean = function (v) { return String(v || '').replace(/\s+/g, '').replace(/^EL/i, ''); };
    var valid = function (v) { return /^\d{9}$/.test(v); };

    function lookup(vat) {
        if (!cache[vat]) {
            cache[vat] = fetch(cfg.url + '?vat=' + encodeURIComponent(vat), { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .catch(function () { return null; });
        }
        return cache[vat];
    }

    // Checkout blocks: τα πεδία invol/* είναι additional fields του store wc/store/checkout
    if (window.wp && wp.data && wp.data.subscribe) {
        var last = '';
        wp.data.subscribe(function () {
            var store = wp.data.select('wc/store/checkout');
            if (!store || !store.getAdditionalFields) {
                return;
            }
            var vat = clean((store.getAdditionalFields() || {})['invol/vat']);
            if (!valid(vat) || vat === last) {
                return;
            }
            last = vat;
            lookup(vat).then(function (d) {
                if (!d) {
                    return;
                }
                var cur = wp.data.select('wc/store/checkout').getAdditionalFields() || {};
                var next = Object.assign({}, cur);
                if (!cur['invol/company'] && d.name) { next['invol/company'] = d.name; }
                if (!cur['invol/doy'] && d.doy) { next['invol/doy'] = d.doy; }
                wp.data.dispatch('wc/store/checkout').setAdditionalFields(next);
            });
        });
    }

    // Κλασικό checkout: πεδία billing_vat / billing_company / billing_doy
    document.addEventListener('change', function (e) {
        if (!e.target || e.target.id !== 'billing_vat') {
            return;
        }
        var vat = clean(e.target.value);
        if (!valid(vat)) {
            return;
        }
        lookup(vat).then(function (d) {
            if (!d) {
                return;
            }
            var company = document.getElementById('billing_company');
            var doy = document.getElementById('billing_doy');
            if (company && !company.value && d.name) { company.value = d.name; }
            if (doy && !doy.value && d.doy) { doy.value = d.doy; }
        });
    });
})();
