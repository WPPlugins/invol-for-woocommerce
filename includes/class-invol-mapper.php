<?php
/**
 * Μετατροπή παραγγελίας (κανονικοποιημένος πίνακας) σε σώμα POST /api/v1/documents του Invol.
 * Χωρίς εξαρτήσεις από WordPress, ώστε να ελέγχεται μόνο του (tests/mapper-test.php).
 */

defined('ABSPATH') || exit;

class Invol_Mapper
{
    /**
     * @param array $order {
     *   id, number, payment_method (gateway id), customer_note, invoice: bool,
     *   billing: {first_name,last_name,company,address_1,address_2,postcode,city,country,email,phone,vat,doy},
     *   items: list<{name, sku, quantity, total (χωρίς ΦΠΑ, μετά την έκπτωση), tax, kind: product|shipping|fee}>
     * }
     * @param array $settings { retail_series, invoice_series, payment_map: [gateway => code], default_payment }
     */
    public const EU = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    public static function document(array $order, array $settings): array
    {
        $invoice = ! empty($order['invoice']) && ! empty($order['billing']['vat']);
        $country = strtoupper((string) ($order['billing']['country'] ?? '')) ?: 'GR';
        // Τιμολόγιο σε εταιρεία εξωτερικού: 1.2 (ΕΕ, άρθρο 28) ή 1.3 (τρίτες χώρες, άρθρο 24)
        [$type, $zeroExemption] = match (true) {
            ! $invoice => ['11.1', $settings['zero_exemption'] ?? null],
            $country === 'GR' => ['1.1', $settings['zero_exemption'] ?? null],
            in_array($country, self::EU, true) => ['1.2', 14],
            default => ['1.3', 8],
        };
        // Παροχή υπηρεσιών αντί για πώληση αγαθών (ρύθμιση καταστήματος ή επιλογή στην παραγγελία)
        if (! empty($order['services'])) {
            $type = ['11.1' => '11.2', '1.1' => '2.1', '1.2' => '2.2', '1.3' => '2.3'][$type];
        }

        $rows = [];
        $discounts = []; // αρνητικές χρεώσεις (εκπτώσεις ως fee) ανά συντελεστή
        foreach ($order['items'] as $item) {
            $net = (float) $item['total'];
            $tax = (float) $item['tax'];
            if ($net < 0) {
                $rate = self::rate(-$net, -$tax);
                $discounts[$rate] = ($discounts[$rate] ?? 0) - $net;
            } elseif ($net > 0 || $tax > 0) { // δωρεάν γραμμές (π.χ. δωρεάν μεταφορικά) δεν μπαίνουν στο παραστατικό
                $rows[] = $item + ['net' => $net, 'rate' => self::rate($net, $tax)];
            }
        }
        $rows = self::spread($rows, $discounts);

        $lines = [];
        foreach ($rows as $item) {
            $qty = (float) ($item['quantity'] ?: 1);
            $net = $item['net'];
            $line = [
                'description' => mb_substr((string) $item['name'], 0, 255),
                'quantity' => round($qty, 4),
                // Τιμή μονάδας χωρίς ΦΠΑ ώστε ROUND(ποσ. x τιμή, 2) = καθαρή αξία της γραμμής
                'unit_price' => round($net / $qty, 6),
                'vat_rate' => $item['rate'],
            ];
            if ($item['rate'] === 0 && $zeroExemption) {
                $line['vat_exemption'] = (int) $zeroExemption;
            }
            if (! empty($item['sku'])) {
                $line['item_code'] = mb_substr((string) $item['sku'], 0, 50);
            }
            if (($item['kind'] ?? 'product') !== 'product') {
                $line['income_category'] = 'category1_3'; // μεταφορικά/χρεώσεις: παροχή υπηρεσιών
            }
            $lines[] = self::fixRounding($line, $net);
        }

        $payload = [
            'type' => $type,
            'payment_method' => (int) ($settings['payment_map'][$order['payment_method']] ?? $settings['default_payment'] ?? 3),
            'notes' => trim('Παραγγελία #'.$order['number'].(empty($order['customer_note']) ? '' : ' · '.mb_substr((string) $order['customer_note'], 0, 200))),
            'lines' => $lines,
        ];
        // Σειρά ανά τύπο από τις ρυθμίσεις (series[τύπος]); παλιές ρυθμίσεις retail/invoice για 11.1/1.1. Χωρίς σειρά: η πρώτη του τύπου στο Invol.
        $series = $settings['series'][$type] ?? match ($type) { '11.1' => $settings['retail_series'] ?? '', '1.1' => $settings['invoice_series'] ?? '', default => '' };
        if ($series !== '') {
            $payload['series'] = $series;
        }

        // Στοιχεία διακίνησης (παραστατικό και δελτίο αποστολής) για εγχώρια 1.1/11.1 με φυσικά προϊόντα
        $physical = array_filter($rows, fn ($r) => ($r['kind'] ?? 'product') === 'product');
        if (! empty($settings['shipping']['from']) && in_array($type, ['1.1', '11.1'], true) && $physical) {
            $payload['is_delivery_note'] = true;
            $payload['shipping'] = array_filter([
                'from' => $settings['shipping']['from'],
                'to' => self::address($order['shipping_address'] ?? $order['billing']),
                'purpose' => 1, // πώληση
                'vehicle' => $settings['shipping']['vehicle'] ?? '',
            ]);
        }

        $b = $order['billing'];
        if ($invoice) {
            $payload['counterpart'] = array_filter([
                // χωρίς πρόθεμα χώρας (EL/DE…): η χώρα πάει χωριστά
                'vat' => preg_replace('/^(EL|'.$country.')(?=[0-9A-Z]{2,12}$)/i', '', preg_replace('/\s+/', '', (string) $b['vat'])),
                'country' => $country,
                'name' => $b['company'] ?: trim($b['first_name'].' '.$b['last_name']),
                'doy' => $b['doy'] ?? null,
                'address' => trim(($b['address_1'] ?? '').' '.($b['address_2'] ?? '')),
                'postal' => $b['postcode'] ?? null,
                'city' => $b['city'] ?? null,
                'email' => $b['email'] ?? null,
                'phone' => $b['phone'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');
        }

        return $payload;
    }

    /** Πιστωτικό για επιστροφή: 11.4 στη λιανική, 5.1 συσχετισμένο με το MARK του τιμολογίου. */
    public static function credit(array $refund, array $original, array $settings): array
    {
        $doc = self::document(array_merge($original, ['items' => $refund['items']]), $settings);
        $doc['type'] = in_array($doc['type'], ['11.1', '11.2'], true) ? '11.4' : '5.1'; // αποδείξεις (αγαθών/υπηρεσιών) → 11.4, τιμολόγια → 5.1
        unset($doc['series'], $doc['is_delivery_note'], $doc['shipping']);
        if (! empty($settings['series'][$doc['type']] ?? $settings['credit_series'][$doc['type']] ?? '')) {
            $doc['series'] = $settings['series'][$doc['type']] ?? $settings['credit_series'][$doc['type']];
        }
        if ($doc['type'] === '5.1') {
            $doc['correlated'] = [(string) $original['mark']];
        }
        $doc['notes'] = 'Επιστροφή παραγγελίας #'.$original['number'].(empty($refund['reason']) ? '' : ' · '.mb_substr((string) $refund['reason'], 0, 200));

        return $doc;
    }

    /** Διεύθυνση Woo → διεύθυνση διακίνησης: «Ερμού 12Α» → οδός Ερμού, αριθμός 12Α (χωρίς αριθμό: 0). */
    public static function address(array $a): array
    {
        $line = trim((string) ($a['address_1'] ?? ''));
        preg_match('/^(.+?)[\s,]+(\d+\p{L}?(?:[-\/]\d+\p{L}?)?)$/u', $line, $m);

        return [
            'street' => mb_substr($m[1] ?? $line, 0, 100) ?: '-',
            'number' => $m[2] ?? '0',
            'postal_code' => mb_substr((string) ($a['postcode'] ?? ''), 0, 20) ?: '-',
            'city' => mb_substr((string) ($a['city'] ?? ''), 0, 60) ?: '-',
        ];
    }

    /** Συντελεστής ΦΠΑ από ποσά: ο πλησιέστερος ελληνικός (24, 13, 6, 17, 9, 4, 0). */
    /**
     * ΑΦΜ πελάτη για τιμολόγιο: ελληνικός 9 ψηφίων με σωστό ψηφίο ελέγχου (με ή χωρίς EL),
     * ή ΑΦΜ ΕΕ με πραγματικό πρόθεμα χώρας. Με $country = GR δεκτός μόνο ο ελληνικός.
     */
    public static function validVat(string $vat, string $country = ''): bool
    {
        $vat = strtoupper(preg_replace('/\s+/', '', $vat));
        $greek = preg_replace('/^EL/', '', $vat);
        if (preg_match('/^\d{9}$/', $greek) && $greek !== '000000000') {
            $sum = 0;
            for ($i = 0; $i < 8; $i++) {
                $sum += (int) $greek[$i] * (2 ** (8 - $i));
            }

            return ($sum % 11) % 10 === (int) $greek[8];
        }
        if (strtoupper($country) === 'GR') {
            return false;
        }
        $eu = 'AT|BE|BG|CY|CZ|DE|DK|EE|ES|FI|FR|HR|HU|IE|IT|LT|LU|LV|MT|NL|PL|PT|RO|SE|SI|SK|XI';

        return (bool) preg_match('/^('.$eu.')[0-9A-Z]{2,12}$/', $vat);
    }

    public static function rate(float $net, float $tax): int
    {
        if ($net <= 0 || $tax <= 0) {
            return 0;
        }
        $pct = $tax / $net * 100;
        $best = 24;
        foreach ([24, 13, 6, 17, 9, 4] as $r) {
            if (abs($pct - $r) < abs($pct - $best)) {
                $best = $r;
            }
        }

        return $best;
    }

    /**
     * Αφαιρεί τις εκπτώσεις (ανά συντελεστή) από τις γραμμές με τον ίδιο συντελεστή, αναλογικά με την αξία τους.
     * Χωρίς γραμμή ίδιου συντελεστή, μοιράζεται σε όλες. Η τελευταία γραμμή παίρνει τα υπόλοιπα λεπτά.
     */
    private static function spread(array $rows, array $discounts): array
    {
        foreach ($discounts as $rate => $amount) {
            $idx = array_keys(array_filter($rows, fn ($r) => $r['rate'] === $rate)) ?: array_keys($rows);
            $base = array_sum(array_map(fn ($i) => $rows[$i]['net'], $idx));
            if ($base <= 0) {
                continue;
            }
            $left = round($amount, 2);
            foreach ($idx as $n => $i) {
                $cut = $n === count($idx) - 1 ? $left : round($amount * $rows[$i]['net'] / $base, 2);
                $rows[$i]['net'] = round($rows[$i]['net'] - $cut, 2);
                $left = round($left - $cut, 2);
            }
        }

        return array_values(array_filter($rows, fn ($r) => $r['net'] > 0));
    }

    /** Αν ROUND(ποσ. x τιμή, 2) δεν βγάζει ακριβώς την καθαρή αξία: μία γραμμή με ποσότητα 1 και τη συνολική τιμή. */
    private static function fixRounding(array $line, float $net): array
    {
        if (abs(round($line['quantity'] * $line['unit_price'], 2) - round($net, 2)) < 0.005) {
            return $line;
        }
        $line['description'] .= ' ('.rtrim(rtrim(number_format($line['quantity'], 4, ',', ''), '0'), ',').' τεμ.)';
        $line['quantity'] = 1;
        $line['unit_price'] = round($net, 2);

        return $line;
    }
}
