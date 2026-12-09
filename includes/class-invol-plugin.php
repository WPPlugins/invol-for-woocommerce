<?php
/**
 * Η σύνδεση WooCommerce ↔ Invol: ρυθμίσεις, πεδία τιμολογίου στο checkout, έκδοση στο παρασκήνιο (Action Scheduler),
 * webhook για MARK/απόρριψη, πλαίσιο στην παραγγελία, PDF στα emails και πιστωτικά στις επιστροφές.
 * Τα κείμενα του περιβάλλοντος είναι μεταφράσιμα (text domain invol-for-woocommerce, μεταφράσεις από το translate.wordpress.org).
 * Τα κείμενα μέσα στα παραστατικά (Invol_Mapper) μένουν ελληνικά, γιατί είναι φορολογικά έγγραφα για την ΑΑΔΕ.
 */

defined('ABSPATH') || exit;

class Invol_Plugin
{
    private const GROUP = 'invol';

    private static ?self $instance = null;

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    private function __construct()
    {
        add_filter('woocommerce_settings_tabs_array', [$this, 'addSettingsTab'], 60);
        add_action('woocommerce_settings_tabs_invol', fn () => woocommerce_admin_fields($this->settingsFields()));
        add_action('woocommerce_update_options_invol', [$this, 'saveSettings']);

        // Πεδία τιμολογίου: κλασικό checkout και checkout blocks
        add_filter('woocommerce_billing_fields', [$this, 'billingFields']);
        add_action('woocommerce_after_checkout_validation', [$this, 'validateCheckout'], 10, 2);
        add_action('woocommerce_init', [$this, 'registerBlockFields']);

        // Έκδοση όταν η παραγγελία φτάσει στην κατάσταση των ρυθμίσεων
        add_action('woocommerce_order_status_changed', [$this, 'onStatusChanged'], 10, 3);
        add_action('invol_issue_order', [$this, 'issueOrder']);
        add_action('woocommerce_order_refunded', fn ($orderId, $refundId) => as_enqueue_async_action('invol_issue_refund', [$orderId, $refundId], self::GROUP), 10, 2);
        add_action('invol_issue_refund', [$this, 'issueRefund'], 10, 2);
        add_action('invol_record_payment', [$this, 'recordPayment']);
        add_action('invol_document_issued', fn ($target) => $target instanceof WC_Order && $target->has_status('completed') && as_enqueue_async_action('invol_record_payment', [$target->get_id()], self::GROUP));

        add_action('rest_api_init', function () {
            register_rest_route('invol/v1', '/webhook', ['methods' => 'POST', 'callback' => [$this, 'webhook'], 'permission_callback' => '__return_true']);
            // δημόσιο για το checkout· με όριο ανά IP και cache ανά ΑΦΜ
            register_rest_route('invol/v1', '/vat', ['methods' => 'GET', 'callback' => [$this, 'vatLookup'], 'permission_callback' => '__return_true']);
        });
        add_action('wp_enqueue_scripts', [$this, 'checkoutScript']);

        add_action('add_meta_boxes', [$this, 'addMetaBox']);
        add_action('admin_post_invol_issue', [$this, 'adminIssue']);
        add_action('admin_post_invol_credit', [$this, 'adminCredit']);
        add_action('admin_post_invol_email', [$this, 'adminEmail']);
        add_action('admin_post_invol_pdf', [$this, 'downloadPdf']);
        add_action('admin_post_nopriv_invol_pdf', [$this, 'downloadPdf']);

        add_filter('woocommerce_email_attachments', [$this, 'attachPdf'], 10, 3);
        add_action('woocommerce_order_details_after_order_table', [$this, 'customerOrderView']);
    }

    private function opt(string $key, string $default = ''): string
    {
        return (string) get_option('invol_'.$key, $default);
    }

    public function client(): ?Invol_Client
    {
        return $this->opt('api_url') && $this->opt('api_key') ? new Invol_Client($this->opt('api_url'), $this->opt('api_key')) : null;
    }

    /** Παράμετρος GET ως καθαρό κείμενο. */
    private static function query(string $key): string
    {
        return isset($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- ο έλεγχος nonce/κλειδιού γίνεται από τον καλούντα
    }

    // ---------------------------------------------------------------- Ρυθμίσεις

    public function addSettingsTab(array $tabs): array
    {
        $tabs['invol'] = 'Invol (myDATA)';

        return $tabs;
    }

    /** Στοιχεία εταιρείας και σειρές από το Invol (10′ cache)· null χωρίς σύνδεση. */
    public function company(bool $fresh = false): ?array
    {
        $client = $this->client();
        if (! $client) {
            return null;
        }
        $cached = $fresh ? false : get_transient('invol_company');
        if (is_array($cached)) {
            return $cached;
        }
        $res = $client->get('/company');
        $data = $res['status'] === 200 ? ($res['body']['data'] ?? null) : null;
        set_transient('invol_company', $data ?: ['error' => $res['status'] ? 'HTTP '.$res['status'] : (string) $res['error']], $data ? 600 : 60);

        return $data ?: get_transient('invol_company');
    }

    /** Τρόποι πληρωμής myDATA (κωδικός => ετικέτα). */
    private static function paymentCodes(): array
    {
        return ['' => __('— Default —', 'invol-for-woocommerce'), '3' => __('Cash (3)', 'invol-for-woocommerce'), '1' => __('Bank deposit (1)', 'invol-for-woocommerce'), '7' => __('Card (7)', 'invol-for-woocommerce'),
            '8' => __('IRIS (8)', 'invol-for-woocommerce'), '5' => __('On credit (5)', 'invol-for-woocommerce')];
    }

    /** Ετικέτες τύπων παραστατικών. */
    private static function typeLabels(): array
    {
        return [
            '11.1' => __('Retail receipt (11.1)', 'invol-for-woocommerce'), '11.2' => __('Services receipt (11.2)', 'invol-for-woocommerce'),
            '1.1' => __('Sales invoice (1.1)', 'invol-for-woocommerce'), '2.1' => __('Services invoice (2.1)', 'invol-for-woocommerce'),
            '1.2' => __('Sales invoice to EU (1.2)', 'invol-for-woocommerce'), '1.3' => __('Sales invoice to non-EU (1.3)', 'invol-for-woocommerce'),
            '2.2' => __('Services invoice to EU (2.2)', 'invol-for-woocommerce'), '2.3' => __('Services invoice to non-EU (2.3)', 'invol-for-woocommerce'),
            '11.4' => __('Retail credit note (11.4)', 'invol-for-woocommerce'), '5.1' => __('Invoice credit note (5.1)', 'invol-for-woocommerce'),
        ];
    }

    /** Τύποι που εκδίδει το κατάστημα με τις τρέχουσες ρυθμίσεις: τύπος => υποχρεωτική επιλογή σειράς. */
    private function seriesTypes(): array
    {
        $services = $this->opt('services', 'no') === 'yes';
        $invoices = $this->opt('invoice_fields', 'yes') === 'yes';
        $refunds = $this->opt('refunds', 'yes') === 'yes';
        $types = [$services ? '11.2' : '11.1' => true];
        if ($invoices) {
            $types += $services ? ['2.1' => true, '2.2' => false, '2.3' => false] : ['1.1' => true, '1.2' => false, '1.3' => false];
        }
        if ($refunds) {
            $types += ['11.4' => true] + ($invoices ? ['5.1' => true] : []);
        }

        return $types;
    }

    /** Επιλεγμένη σειρά για τύπο (με τις παλιές ρυθμίσεις retail/invoice/credit ως εφεδρικές). */
    private function seriesFor(string $type): string
    {
        $legacy = ['11.1' => 'retail_series', '1.1' => 'invoice_series', '11.4' => 'credit_series_retail', '5.1' => 'credit_series_invoice'];

        $chosen = $this->opt('series_'.str_replace('.', '_', $type)) ?: (isset($legacy[$type]) ? $this->opt($legacy[$type]) : '');
        if ($chosen !== '') {
            return $chosen;
        }
        // Χωρίς επιλογή και μία μόνο σειρά του τύπου στο Invol: αυτή (όπως τη δείχνει ήδη επιλεγμένη η σελίδα ρυθμίσεων)
        $only = array_values(array_filter($this->company()['series'] ?? [], fn ($s) => $s['doc_type'] === $type));

        return count($only) === 1 ? $only[0]['code'] : '';
    }

    /** Σειρά ως λίστα με τις σειρές της εταιρείας στο Invol για τον τύπο. Χωρίς σύνδεση δεν εμφανίζεται. */
    private function seriesField(string $type, bool $required, array $company): array
    {
        $series = array_values(array_filter($company['series'] ?? [], fn ($s) => $s['doc_type'] === $type));
        $options = ['' => $required ? __('— Choose a series —', 'invol-for-woocommerce') : __('— First series of this type —', 'invol-for-woocommerce')];
        foreach ($series as $s) {
            $options[$s['code']] = $s['code'].' · '.$s['label'];
        }
        $current = $this->seriesFor($type);

        return ['type' => 'select', 'id' => 'invol_series_'.str_replace('.', '_', $type), 'title' => self::typeLabels()[$type].($required ? ' *' : ''), 'options' => $options,
            'default' => $current ?: ($required && count($series) === 1 ? $series[0]['code'] : ''), 'value' => $current ?: null,
            'desc' => $series ? '' : '<span style="color:#b32d2e">'.esc_html__('There is no series of this type in Invol yet. Create one in Invol → Company settings → Series.', 'invol-for-woocommerce').'</span>'];
    }

    /**
     * Τι λείπει για να εκδοθεί παραστατικό: σύνδεση, πάροχος στο Invol, σειρά για κάθε τύπο που εκδίδει το κατάστημα.
     * Όσο λείπει κάτι, το plugin δεν στέλνει τίποτα στο Invol.
     */
    public function setupProblems(): array
    {
        if (! $this->opt('api_key')) {
            return [__('The Invol API key is missing.', 'invol-for-woocommerce')];
        }
        $company = $this->company();
        if (empty($company['name'])) {
            /* translators: %s: error, e.g. HTTP 401 */
            return [sprintf(__('There is no connection with Invol (%s).', 'invol-for-woocommerce'), $company['error'] ?? '')];
        }
        $problems = [];
        if (empty($company['provider']['connected'])) {
            $problems[] = __('The company in Invol is not connected to the e-invoicing provider yet.', 'invol-for-woocommerce');
        }
        foreach ($this->seriesTypes() as $type => $required) {
            $code = $this->seriesFor($type);
            $exists = $code !== '' && in_array($code, array_column(array_filter($company['series'] ?? [], fn ($s) => $s['doc_type'] === $type), 'code'), true);
            if ($required && ! $exists) {
                /* translators: %s: document type, e.g. Retail receipt (11.1) */
                $problems[] = sprintf(__('No series chosen for %s.', 'invol-for-woocommerce'), self::typeLabels()[$type]);
            }
        }

        return $problems;
    }

    private function problemsHtml(array $problems): string
    {
        return $problems ? '<div style="color:#b32d2e"><strong>'.esc_html__('Issuing is stopped until these are fixed:', 'invol-for-woocommerce').'</strong><br>• '.implode('<br>• ', array_map('esc_html', $problems)).'</div>' : '';
    }

    private function connectionStatus(?array $company): string
    {
        if (! $this->opt('api_key')) {
            return esc_html__('Not connected: add the API key and save.', 'invol-for-woocommerce');
        }
        if (empty($company['name'])) {
            /* translators: %s: error, e.g. HTTP 401 */
            return '<span style="color:#b32d2e">'.esc_html(sprintf(__('Invol did not accept the connection (%s). Check the URL and the API key.', 'invol-for-woocommerce'), $company['error'] ?? '')).'</span>';
        }
        $env = ($company['provider']['env'] ?? '') === 'production' ? __('Production', 'invol-for-woocommerce') : __('Test (sandbox)', 'invol-for-woocommerce');
        $hook = $this->opt('webhook_secret') ? __('Webhook: active', 'invol-for-woocommerce') : __('Webhook: not created', 'invol-for-woocommerce');

        /* translators: 1: company name, 2: VAT number, 3: environment, 4: webhook status */
        return '<strong style="color:#008a20">'.esc_html(sprintf(__('Connected: %1$s · VAT %2$s · %3$s · %4$s', 'invol-for-woocommerce'), $company['name'], $company['vat'], $env, $hook)).'</strong>';
    }

    /** Αποθήκευση· μετά, ανανέωση στοιχείων και αυτόματο webhook προς αυτό το κατάστημα. */
    public function saveSettings(): void
    {
        $oldKey = $this->opt('api_key');
        woocommerce_update_options($this->settingsFields());
        delete_transient('invol_company');
        if (! $this->client() || ! $this->company(true) || empty($this->company()['name'])) {
            return;
        }
        if ($oldKey !== $this->opt('api_key') || ! $this->opt('webhook_secret')) {
            $this->registerWebhook();
        }
    }

    /** Webhook στο Invol (ένα ανά URL· κάθε κλήση δίνει νέο μυστικό): παραστατικά και, για τον συγχρονισμό, απόθεμα/είδη. */
    public function registerWebhook(): void
    {
        $events = ['document.issued', 'document.pending', 'document.rejected', 'document.cancelled', 'item.stock_changed', 'item.updated'];
        $res = $this->client()->post('/webhooks', ['url' => rest_url('invol/v1/webhook'), 'events' => $events], 'wh-'.wp_generate_password(16, false));
        if ($res['status'] === 201 && ! empty($res['body']['data']['secret'])) {
            update_option('invol_webhook_secret', $res['body']['data']['secret']);
        } elseif (class_exists('WC_Admin_Settings')) {
            WC_Admin_Settings::add_error(sprintf(
                /* translators: %s: error message */
                __('The webhook was not created automatically: %s', 'invol-for-woocommerce'),
                $res['body']['message'] ?? ($res['error'] ?: 'HTTP '.$res['status'])
            ));
        }
    }

    private function settingsFields(): array
    {
        $company = $this->company();
        $gateways = function_exists('WC') && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        $suggest = ['cod' => '3', 'bacs' => '1', 'cheque' => '4'];
        $paymentFields = [];
        foreach ($gateways as $id => $gateway) {
            if ($gateway->enabled !== 'yes') {
                continue;
            }
            $paymentFields[] = ['type' => 'select', 'id' => 'invol_pm_'.$id, 'title' => wp_strip_all_tags($gateway->get_title()), 'options' => self::paymentCodes(),
                'default' => $suggest[$id] ?? (preg_match('/stripe|card|viva|everypay|paypal|revolut/i', $id) ? '7' : '')];
        }

        return [
            ['type' => 'title', 'title' => __('Invol connection', 'invol-for-woocommerce'), 'desc' => __('Create the API key in Invol → Bridges & API, with the “Issue documents” and “Read documents” permissions.', 'invol-for-woocommerce').'<br><br>'.$this->connectionStatus($company).'<br><br>'.$this->problemsHtml($this->setupProblems()), 'id' => 'invol_conn'],
            ['type' => 'text', 'id' => 'invol_api_url', 'title' => __('Invol URL', 'invol-for-woocommerce'), 'default' => 'https://app.invol.gr', 'desc_tip' => __('Without /api/v1 at the end', 'invol-for-woocommerce')],
            ['type' => 'password', 'id' => 'invol_api_key', 'title' => __('API key', 'invol-for-woocommerce')],
            ['type' => 'sectionend', 'id' => 'invol_conn'],

            ...(! empty($company['name']) ? [
                ['type' => 'title', 'title' => __('Products & stock sync', 'invol-for-woocommerce'), 'desc' => Invol_Sync::settingsHtml(), 'id' => 'invol_sync_sec'],
                ['type' => 'sectionend', 'id' => 'invol_sync_sec'],
            ] : []),

            ['type' => 'title', 'title' => __('Issuing', 'invol-for-woocommerce'), 'id' => 'invol_issue'],
            ['type' => 'select', 'id' => 'invol_trigger_status', 'title' => __('Issue when the order becomes', 'invol-for-woocommerce'), 'default' => 'completed', 'options' => ['processing' => __('Processing', 'invol-for-woocommerce'), 'completed' => __('Completed', 'invol-for-woocommerce'), 'manual' => __('Manually only', 'invol-for-woocommerce')]],
            ['type' => 'select', 'id' => 'invol_services', 'title' => __('What the shop sells', 'invol-for-woocommerce'), 'default' => 'no',
                'options' => ['no' => __('Goods (receipt 11.1 / invoice 1.1)', 'invol-for-woocommerce'), 'yes' => __('Services (receipt 11.2 / invoice 2.1)', 'invol-for-woocommerce')],
                'desc' => __('You can change it per order before issuing.', 'invol-for-woocommerce')],
            ['type' => 'sectionend', 'id' => 'invol_issue'],

            ['type' => 'title', 'title' => __('Series', 'invol-for-woocommerce'), 'id' => 'invol_series',
                'desc' => isset($company['series']) ? __('From your company’s series in Invol. The ones marked * are needed to issue.', 'invol-for-woocommerce') : __('Connect Invol first (API key above) to choose the series.', 'invol-for-woocommerce')],
            ...(isset($company['series']) ? array_map(fn ($type, $required) => $this->seriesField($type, $required, $company), array_keys($this->seriesTypes()), $this->seriesTypes()) : []),
            ['type' => 'sectionend', 'id' => 'invol_series'],

            ['type' => 'title', 'title' => __('Payment methods', 'invol-for-woocommerce'), 'id' => 'invol_payments',
                'desc' => __('How each payment method of the shop is reported to myDATA.', 'invol-for-woocommerce')],
            ...$paymentFields,
            ['type' => 'select', 'id' => 'invol_default_payment', 'title' => __('Default payment method', 'invol-for-woocommerce'), 'default' => '7', 'options' => array_slice(self::paymentCodes(), 1, null, true)],
            ['type' => 'select', 'id' => 'invol_collect_method', 'title' => __('Collection of on-credit orders', 'invol-for-woocommerce'), 'default' => '',
                'desc' => __('Map e.g. cash on delivery to “On credit (5)” above: the invoice stays unpaid in Invol and the collection is recorded when the order becomes Completed. Invoices only; receipts have no customer account.', 'invol-for-woocommerce'),
                'options' => ['' => __('Do not record', 'invol-for-woocommerce'), '3' => __('Record as cash', 'invol-for-woocommerce'), '1' => __('Record as bank deposit', 'invol-for-woocommerce')]],
            ['type' => 'sectionend', 'id' => 'invol_payments'],

            ['type' => 'title', 'title' => __('Shipping data (delivery note)', 'invol-for-woocommerce'), 'id' => 'invol_ship_sec',
                'desc' => __('Domestic invoices and receipts with physical products also serve as delivery notes: loading place below, delivery place from the order shipping address.', 'invol-for-woocommerce')],
            ['type' => 'checkbox', 'id' => 'invol_ship', 'title' => __('Send shipping data', 'invol-for-woocommerce'), 'default' => 'no'],
            ['type' => 'text', 'id' => 'invol_ship_street', 'title' => __('Loading street', 'invol-for-woocommerce')],
            ['type' => 'text', 'id' => 'invol_ship_number', 'title' => __('Number', 'invol-for-woocommerce')],
            ['type' => 'text', 'id' => 'invol_ship_postal', 'title' => __('Postcode', 'invol-for-woocommerce')],
            ['type' => 'text', 'id' => 'invol_ship_city', 'title' => __('City', 'invol-for-woocommerce')],
            ['type' => 'text', 'id' => 'invol_ship_vehicle', 'title' => __('Vehicle plate (optional)', 'invol-for-woocommerce')],
            ['type' => 'sectionend', 'id' => 'invol_ship_sec'],

            ['type' => 'title', 'title' => __('Other', 'invol-for-woocommerce'), 'id' => 'invol_other'],
            ['type' => 'select', 'id' => 'invol_zero_exemption', 'title' => __('VAT exemption reason for 0% VAT items', 'invol-for-woocommerce'), 'default' => '',
                'desc' => __('For items without VAT on domestic receipts and invoices. Confirm it with your accountant. EU and non-EU invoices get article 28/24 automatically.', 'invol-for-woocommerce'), 'options' => [
                    '' => __('— I do not sell 0% VAT items —', 'invol-for-woocommerce'), '1' => __('Articles 2 & 3 VAT Code (out of scope)', 'invol-for-woocommerce'), '3' => __('Article 13 VAT Code', 'invol-for-woocommerce'),
                    '6' => __('Article 19 VAT Code', 'invol-for-woocommerce'), '7' => __('Article 22 VAT Code (exempt services)', 'invol-for-woocommerce'),
                    '8' => __('Article 24 VAT Code (exports)', 'invol-for-woocommerce'), '22' => __('Other exemptions', 'invol-for-woocommerce'), '27' => __('No VAT – other cases', 'invol-for-woocommerce'),
                ]],
            ['type' => 'checkbox', 'id' => 'invol_invoice_fields', 'title' => __('Invoice fields at checkout', 'invol-for-woocommerce'), 'default' => 'yes', 'desc' => __('The customer can request an invoice with VAT number, tax office and company name', 'invol-for-woocommerce')],
            ['type' => 'text', 'id' => 'invol_meta_invoice', 'title' => __('Existing field: invoice choice', 'invol-for-woocommerce'), 'desc_tip' => __('If another plugin already adds invoice fields, enter its order meta key (e.g. billing_invoice) and turn off our invoice fields above. Values no/0 mean receipt.', 'invol-for-woocommerce')],
            ['type' => 'text', 'id' => 'invol_meta_vat', 'title' => __('Existing field: VAT number', 'invol-for-woocommerce'), 'desc_tip' => __('Order meta key, e.g. billing_vat', 'invol-for-woocommerce')],
            ['type' => 'text', 'id' => 'invol_meta_doy', 'title' => __('Existing field: tax office', 'invol-for-woocommerce'), 'desc_tip' => __('Order meta key, e.g. billing_doy', 'invol-for-woocommerce')],
            ['type' => 'checkbox', 'id' => 'invol_attach_pdf', 'title' => __('PDF in the customer email', 'invol-for-woocommerce'), 'default' => 'yes', 'desc' => __('Attach to the order completed email', 'invol-for-woocommerce')],
            ['type' => 'select', 'id' => 'invol_pdf_lang', 'title' => __('PDF language', 'invol-for-woocommerce'), 'default' => 'auto', 'options' => [
                'auto' => __('Greek; bilingual (Greek / English) for customers abroad', 'invol-for-woocommerce'), 'el' => __('Always Greek', 'invol-for-woocommerce'), 'en' => __('Always bilingual', 'invol-for-woocommerce')]],
            ['type' => 'checkbox', 'id' => 'invol_refunds', 'title' => __('Credit note on refunds', 'invol-for-woocommerce'), 'default' => 'yes'],
            ['type' => 'sectionend', 'id' => 'invol_other'],
            ...Invol_Skroutz::settingsFields(),
        ];
    }

    private function settings(): array
    {
        // Παλιά ρύθμιση (κείμενο gateway=κωδικός) ως βάση· από πάνω οι επιλογές ανά τρόπο πληρωμής
        $map = [];
        foreach (preg_split('/\R/', $this->opt('payment_map', "cod=3\nbacs=1")) as $row) {
            if (str_contains($row, '=')) {
                [$k, $v] = array_map('trim', explode('=', $row, 2));
                $map[$k] = (int) $v;
            }
        }
        foreach (wp_load_alloptions() as $name => $value) {
            if (str_starts_with($name, 'invol_pm_') && $value !== '') {
                $map[substr($name, 9)] = (int) $value;
            }
        }

        return [
            'series' => array_filter(array_combine(array_keys(self::typeLabels()), array_map(fn ($t) => $this->seriesFor($t), array_keys(self::typeLabels())))),
            'payment_map' => $map,
            'default_payment' => (int) $this->opt('default_payment', '7'),
            'zero_exemption' => (int) $this->opt('zero_exemption') ?: null,
            'shipping' => $this->shippingFrom(),
        ];
    }

    /** Τόπος φόρτωσης από τις ρυθμίσεις (null αν η διακίνηση είναι κλειστή ή λείπει στοιχείο). */
    private function shippingFrom(): ?array
    {
        $from = ['street' => $this->opt('ship_street'), 'number' => $this->opt('ship_number'), 'postal_code' => $this->opt('ship_postal'), 'city' => $this->opt('ship_city')];

        return $this->opt('ship', 'no') === 'yes' && ! in_array('', $from, true) ? ['from' => $from, 'vehicle' => $this->opt('ship_vehicle')] : null;
    }

    /** Γλώσσα PDF: δίγλωσσο (en) για πελάτες εκτός Ελλάδας με την προεπιλογή. */
    public function pdfLang(WC_Order $order): string
    {
        $mode = $this->opt('pdf_lang', 'auto');

        return $mode === 'auto' ? (in_array(strtoupper($order->get_billing_country()), ['', 'GR'], true) ? 'el' : 'en') : ($mode === 'en' ? 'en' : 'el');
    }

    /** Είσπραξη στο Invol για τιμολόγιο «επί πιστώσει» (π.χ. αντικαταβολή) όταν η παραγγελία ολοκληρωθεί. */
    public function recordPayment(int $orderId): void
    {
        $order = wc_get_order($orderId);
        $method = $this->opt('collect_method');
        if (! $order || $method === '' || $order->get_meta('_invol_paid') || ! ($docId = (string) $order->get_meta('_invol_document_id'))
            || ! in_array($order->get_meta('_invol_status'), ['issued', 'pending'], true) || ! $order->has_status('completed') || ! ($client = $this->client())) {
            return;
        }
        $s = $this->settings();
        if ((int) ($s['payment_map'][$order->get_payment_method()] ?? $s['default_payment']) !== 5) {
            return; // εξοφλήθηκε με την έκδοση
        }
        $res = $client->post('/documents/'.rawurlencode($docId).'/payments', [
            'amount' => round((float) $order->get_total() - (float) $order->get_total_refunded(), 2),
            'method' => (int) $method,
            'reference' => 'Παραγγελία #'.$order->get_order_number(),
        ], $this->idem('pay', $order));
        if ($res['status'] === 0 || $res['status'] >= 500 || $res['status'] === 429) {
            as_schedule_single_action(time() + 15 * MINUTE_IN_SECONDS, 'invol_record_payment', [$orderId], self::GROUP);

            return;
        }
        if ($res['status'] === 201) {
            $order->update_meta_data('_invol_paid', 1);
            $order->save();
            $order->add_order_note(__('Invol: collection recorded.', 'invol-for-woocommerce'));
        } else {
            /* translators: %s: error message */
            $order->add_order_note(sprintf(__('Invol: collection not recorded. %s', 'invol-for-woocommerce'), $res['body']['message'] ?? 'HTTP '.$res['status']));
        }
    }

    // ---------------------------------------------------------------- Checkout

    public function billingFields(array $fields): array
    {
        if ($this->opt('invoice_fields', 'yes') !== 'yes') {
            return $fields;
        }
        $fields['billing_invol_invoice'] = ['type' => 'checkbox', 'label' => __('I want an invoice', 'invol-for-woocommerce'), 'required' => false, 'priority' => 25, 'class' => ['form-row-wide']];
        $fields['billing_vat'] = ['type' => 'text', 'label' => __('VAT number', 'invol-for-woocommerce'), 'required' => false, 'priority' => 26, 'class' => ['form-row-first']];
        $fields['billing_doy'] = ['type' => 'text', 'label' => __('Tax office', 'invol-for-woocommerce'), 'required' => false, 'priority' => 27, 'class' => ['form-row-last']];

        return $fields;
    }

    public function validateCheckout(array $data, WP_Error $errors): void
    {
        if (empty($data['billing_invol_invoice'])) {
            return;
        }
        $country = (string) ($data['billing_country'] ?? 'GR');
        if ($country === 'GR' && ! Invol_Mapper::validVat((string) ($data['billing_vat'] ?? ''), 'GR')) {
            $errors->add('billing_vat', __('An invoice requires a 9-digit VAT number.', 'invol-for-woocommerce'));
        }
        if (empty($data['billing_company'])) {
            $errors->add('billing_company', __('An invoice requires the company name.', 'invol-for-woocommerce'));
        }
    }

    /** Checkout blocks (WooCommerce 8.9+): τα ίδια πεδία ως additional fields. */
    public function registerBlockFields(): void
    {
        if (! function_exists('woocommerce_register_additional_checkout_field') || $this->opt('invoice_fields', 'yes') !== 'yes') {
            return;
        }
        // Στα «Στοιχεία επικοινωνίας» (ίδια meta _wc_other/ με πριν). Επωνυμία/ΑΦΜ/ΔΟΥ φαίνονται και είναι υποχρεωτικά
        // μόνο όταν είναι τσεκαρισμένο το «Θέλω τιμολόγιο» (κανόνες JSON Schema του WooCommerce 9.9+· παλαιότερα: πάντα ορατά, προαιρετικά).
        $invoiceOn = ['type' => 'object', 'properties' => ['customer' => ['type' => 'object', 'properties' => ['additional_fields' => ['type' => 'object',
            'properties' => ['invol/invoice' => ['const' => true]], 'required' => ['invol/invoice']]]]]];
        $invoiceOff = ['type' => 'object', 'properties' => ['customer' => ['type' => 'object', 'properties' => ['additional_fields' => ['type' => 'object',
            'properties' => ['invol/invoice' => ['not' => ['const' => true]]]]]]]];
        woocommerce_register_additional_checkout_field(['id' => 'invol/invoice', 'label' => __('I want an invoice', 'invol-for-woocommerce'), 'location' => 'contact', 'type' => 'checkbox']);
        foreach (['company' => __('Company name', 'invol-for-woocommerce'), 'vat' => __('VAT number', 'invol-for-woocommerce'), 'doy' => __('Tax office', 'invol-for-woocommerce')] as $key => $label) {
            woocommerce_register_additional_checkout_field(['id' => 'invol/'.$key, 'label' => $label, 'location' => 'contact', 'type' => 'text', 'required' => $invoiceOn, 'hidden' => $invoiceOff]);
        }
        add_action('woocommerce_blocks_validate_location_contact_fields', [$this, 'validateBlockFields'], 10, 2);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [$this, 'validateBlockCountry'], 10, 2);
    }

    /** Checkout blocks: ΑΦΜ ως προς τη χώρα χρέωσης του ίδιου αιτήματος (όχι της αποθηκευμένης session). */
    public function validateBlockCountry(WC_Order $order, WP_REST_Request $request): void
    {
        $extra = (array) $request->get_param('additional_fields');
        if (empty($extra['invol/invoice'])) {
            return;
        }
        $country = (string) (((array) $request->get_param('billing_address'))['country'] ?? $order->get_billing_country());
        if (! Invol_Mapper::validVat((string) ($extra['invol/vat'] ?? ''), $country)) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('invol_vat', esc_html__('An invoice requires a 9-digit VAT number.', 'invol-for-woocommerce'), 400);
        }
    }

    public function validateBlockFields(WP_Error $errors, array $fields): void
    {
        // Το «υποχρεωτικό» το ελέγχει το WooCommerce (κανόνες των πεδίων)· εδώ μόνο αν ο ΑΦΜ που γράφτηκε είναι έγκυρος.
        // Η χώρα του ίδιου αιτήματος δεν είναι διαθέσιμη εδώ: ο έλεγχος ως προς τη χώρα στο validateBlockCountry.
        $vat = trim((string) ($fields['invol/vat'] ?? ''));
        if (! empty($fields['invol/invoice']) && $vat !== '' && ! Invol_Mapper::validVat($vat)) {
            $errors->add('invol_vat', __('An invoice requires a 9-digit VAT number.', 'invol-for-woocommerce'));
        }
    }

    /** Script αυτόματης συμπλήρωσης από τον ΑΦΜ, μόνο στη σελίδα checkout και μόνο αν υπάρχουν τα πεδία τιμολογίου. */
    public function checkoutScript(): void
    {
        if (! function_exists('is_checkout') || ! is_checkout() || $this->opt('invoice_fields', 'yes') !== 'yes' || ! $this->client()) {
            return;
        }
        wp_enqueue_script('invol-checkout-vat', plugins_url('assets/checkout-vat.js', INVOL_WC_FILE), ['wp-data'], INVOL_WC_VERSION, true);
        wp_localize_script('invol-checkout-vat', 'involVat', ['url' => rest_url('invol/v1/vat')]);
    }

    /** Αναζήτηση ελληνικού ΑΦΜ μέσω του Invol (επωνυμία, ΔΟΥ). */
    public function vatLookup(WP_REST_Request $request): WP_REST_Response
    {
        $vat = preg_replace('/\D/', '', (string) $request->get_param('vat'));
        if (! Invol_Mapper::validVat($vat, 'GR') || ! ($client = $this->client())) {
            return new WP_REST_Response(['message' => 'invalid vat'], 422);
        }
        if (is_array($hit = get_transient('invol_vat_'.$vat))) {
            return new WP_REST_Response($hit);
        }
        // shortcut: όριο 30 αναζητήσεις/ώρα ανά IP (όχι για αμφίδρομο spam από botnet), αρκεί για checkout
        $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $key = 'invol_vat_rl_'.md5($ip);
        $count = (int) get_transient($key);
        if ($count >= 30) {
            return new WP_REST_Response(['message' => 'too many requests'], 429);
        }
        set_transient($key, $count + 1, HOUR_IN_SECONDS);

        $res = $client->get('/vat-lookup?vat='.rawurlencode($vat));
        if ($res['status'] !== 200 || empty($res['body']['name'])) {
            return new WP_REST_Response(['message' => 'not found'], 404);
        }
        $data = ['name' => (string) $res['body']['name'], 'doy' => (string) ($res['body']['doy'] ?? ''), 'activity' => (string) ($res['body']['activity'] ?? '')];
        set_transient('invol_vat_'.$vat, $data, DAY_IN_SECONDS);

        return new WP_REST_Response($data);
    }

    // ---------------------------------------------------------------- Έκδοση

    public function onStatusChanged(int $orderId, string $from, string $to): void
    {
        if ($to === $this->opt('trigger_status', 'completed')) {
            as_enqueue_async_action('invol_issue_order', [$orderId], self::GROUP);
        }
        if ($to === 'completed') {
            as_enqueue_async_action('invol_record_payment', [$orderId], self::GROUP);
        }
    }

    /** Κανονικοποίηση παραγγελίας για τον Invol_Mapper. */
    private function normalize(WC_Order $order): array
    {
        $meta = fn (string ...$keys) => array_reduce(array_filter($keys), fn ($carry, $k) => $carry ?: (string) $order->get_meta($k), '');
        // Πεδία άλλου plugin τιμολογίου (meta key από τις ρυθμίσεις) έχουν προτεραιότητα· «no»/«0» = απόδειξη
        $custom = fn (string $opt) => ($k = trim($this->opt($opt))) === '' ? '' : (str_starts_with($k, '_') ? $k : '_'.$k);
        $invoiceFlag = strtolower($meta($custom('meta_invoice'), '_billing_invol_invoice', '_wc_other/invol/invoice'));
        $items = [];
        foreach ($order->get_items(['line_item', 'shipping', 'fee']) as $item) {
            $product = $item->is_type('line_item') ? $item->get_product() : null;
            $items[] = [
                'name' => $item->get_name(),
                'sku' => $product ? $product->get_sku() : '',
                'quantity' => $item->is_type('line_item') ? $item->get_quantity() : 1,
                'total' => (float) $item->get_total(),
                'tax' => (float) $item->get_total_tax(),
                // virtual προϊόν = υπηρεσία (χαρακτηρισμός category1_3)
                'kind' => $item->is_type('line_item') ? ($product && $product->is_virtual() ? 'service' : 'product') : ($item->is_type('shipping') ? 'shipping' : 'fee'),
            ];
        }

        return [
            'id' => $order->get_id(),
            'number' => $order->get_order_number(),
            'payment_method' => $order->get_payment_method(),
            'customer_note' => $order->get_customer_note(),
            'invoice' => ! in_array($invoiceFlag, ['', '0', 'no', 'false', 'off'], true),
            'services' => ($order->get_meta('_invol_services') ?: $this->opt('services', 'no')) === 'yes',
            'mark' => $order->get_meta('_invol_mark'),
            'billing' => [
                'first_name' => $order->get_billing_first_name(), 'last_name' => $order->get_billing_last_name(), 'company' => $order->get_billing_company() ?: $meta('_wc_other/invol/company'),
                'address_1' => $order->get_billing_address_1(), 'address_2' => $order->get_billing_address_2(), 'postcode' => $order->get_billing_postcode(),
                'city' => $order->get_billing_city(), 'country' => $order->get_billing_country(), 'email' => $order->get_billing_email(), 'phone' => $order->get_billing_phone(),
                'vat' => preg_replace('/^EL/i', '', $meta($custom('meta_vat'), '_billing_vat', '_wc_other/invol/vat')), 'doy' => $meta($custom('meta_doy'), '_billing_doy', '_wc_other/invol/doy'),
            ],
            'shipping_address' => $order->has_shipping_address()
                ? ['address_1' => $order->get_shipping_address_1(), 'postcode' => $order->get_shipping_postcode(), 'city' => $order->get_shipping_city()]
                : ['address_1' => $order->get_billing_address_1(), 'postcode' => $order->get_billing_postcode(), 'city' => $order->get_billing_city()],
            'items' => $items,
        ];
    }

    /**
     * Σταθερό Idempotency-Key ανά site και παραγγελία: ένα retry δεν κόβει ποτέ δεύτερο παραστατικό.
     * Μετά από οριστική απόρριψη (διορθωμένα στοιχεία) αλλάζει, αλλιώς το Invol θα επέστρεφε πάντα την παλιά απάντηση.
     */
    private function idem(string $suffix, WC_Order|WC_Order_Refund $target): string
    {
        $gen = (int) $target->get_meta('_invol_rejections');

        return 'wc-'.substr(md5(home_url()), 0, 10).'-'.$suffix.($gen ? '-r'.$gen : '');
    }

    public function issueOrder(int $orderId): void
    {
        $order = wc_get_order($orderId);
        $client = $this->client();
        if (! $order || ! $client || in_array($order->get_meta('_invol_status'), ['issued', 'pending'], true) || $this->blockedBySetup($order)) {
            return;
        }
        $payload = $this->documentPayload($order);
        if (Invol_Sync::on()) {
            // Η παραγγελία πρέπει να υπάρχει στο Invol πριν το παραστατικό, αλλιώς η πώληση θα αφαιρούνταν δύο φορές
            Invol_Sync::pushOrder($orderId, 'open');
            $payload['order'] = (string) $orderId; // το Invol ξέρει την παραγγελία: η πώληση δεν αφαιρείται δεύτερη φορά από την αποθήκη
        }
        $res = $client->post('/documents', $payload, $this->idem((string) $orderId, $order));
        $this->applyResult($order, $res, fn () => as_schedule_single_action(time() + 300 * $this->bumpAttempts($order), 'invol_issue_order', [$orderId], self::GROUP));
    }

    /** Το σώμα του POST /documents για την παραγγελία (χρησιμοποιείται και για την αποστολή της παραγγελίας στο Invol). */
    public function documentPayload(WC_Order $order): array
    {
        return Invol_Mapper::document($this->normalize($order), $this->settings());
    }

    public function issueRefund(int $orderId, int $refundId): void
    {
        $order = wc_get_order($orderId);
        $refund = wc_get_order($refundId);
        $client = $this->client();
        if (! $order || ! $refund || ! $client || $this->opt('refunds', 'yes') !== 'yes' || $order->get_meta('_invol_status') !== 'issued' || $refund->get_meta('_invol_document_id') || $this->blockedBySetup($order)) {
            return;
        }
        $items = [];
        foreach ($refund->get_items(['line_item', 'shipping', 'fee']) as $item) {
            $product = $item->is_type('line_item') ? $item->get_product() : null; // με SKU το πιστωτικό επιστρέφει το είδος στην αποθήκη του Invol
            $items[] = ['name' => $item->get_name(), 'sku' => $product ? $product->get_sku() : '', 'quantity' => abs($item->get_quantity()) ?: 1, 'total' => abs((float) $item->get_total()), 'tax' => abs((float) $item->get_total_tax()), 'kind' => $item->is_type('line_item') ? 'product' : 'fee'];
        }
        if (! $items) {
            $items = self::amountRefundItems(abs((float) $refund->get_amount()), $order);
        }
        $payload = Invol_Mapper::credit(['items' => $items, 'reason' => $refund->get_reason()], $this->normalize($order), $this->settings());
        $res = $client->post('/documents', $payload, $this->idem('refund-'.$refundId, $refund));
        $this->applyResult($refund, $res, fn () => as_schedule_single_action(time() + 600, 'invol_issue_refund', [$orderId, $refundId], self::GROUP), $order);
    }

    /**
     * Επιστροφή μόνο ποσού (χωρίς είδη): μοιράζεται αναλογικά στους συντελεστές ΦΠΑ της παραγγελίας,
     * ώστε σε παραγγελία 13% ή 6% το πιστωτικό να μην βγει με 24%.
     */
    private static function amountRefundItems(float $gross, WC_Order $order): array
    {
        $byRate = [];
        foreach ($order->get_items(['line_item', 'shipping', 'fee']) as $item) {
            $net = (float) $item->get_total();
            $tax = (float) $item->get_total_tax();
            if ($net + $tax > 0) {
                $rate = $net > 0 ? (string) round($tax / $net, 2) : '0';
                $byRate[$rate] = ($byRate[$rate] ?? 0) + $net + $tax;
            }
        }
        $byRate = $byRate ?: ['0.24' => 1.0];
        $sum = array_sum($byRate);
        $items = [];
        $left = $gross;
        $last = array_key_last($byRate);
        foreach ($byRate as $rate => $orderGross) {
            $part = $rate === $last ? round($left, 2) : round($gross * $orderGross / $sum, 2); // το υπόλοιπο στρογγυλοποίησης στο τελευταίο
            $left -= $part;
            $net = round($part / (1 + (float) $rate), 2);
            $items[] = ['name' => 'Επιστροφή ποσού', 'sku' => '', 'quantity' => 1, 'total' => $net, 'tax' => round($part - $net, 2), 'kind' => 'product'];
        }

        return $items;
    }

    /** Αν οι ρυθμίσεις δεν είναι πλήρεις: τίποτα δεν στέλνεται, η παραγγελία γράφει τι λείπει (μία σημείωση, όχι σε κάθε προσπάθεια). */
    private function blockedBySetup(WC_Order $order): bool
    {
        if (! $problems = $this->setupProblems()) {
            return false;
        }
        $message = __('Not issued: the Invol settings are incomplete.', 'invol-for-woocommerce').' '.implode(' ', $problems);
        if ($order->get_meta('_invol_error') !== $message) {
            $order->update_meta_data('_invol_status', 'error');
            $order->update_meta_data('_invol_error', $message);
            $order->save();
            $order->add_order_note('Invol: '.$message);
        }

        return true;
    }

    /** Αποθήκευση αποτελέσματος στην παραγγελία (ή στην επιστροφή) και σημείωση. */
    private function applyResult(WC_Order|WC_Order_Refund $target, array $res, callable $retry, ?WC_Order $noteOn = null): void
    {
        $noteOn ??= $target;
        $doc = $res['body'] ?? [];
        if ($res['status'] === 0 || $res['status'] >= 500 || $res['status'] === 409 || $res['status'] === 429) {
            $target->update_meta_data('_invol_status', 'retry');
            $target->update_meta_data('_invol_error', $res['error'] ?? ($doc['message'] ?? 'HTTP '.$res['status']));
            $target->save();
            $retry();

            return;
        }
        if (! empty($doc['id'])) {
            $target->update_meta_data('_invol_document_id', $doc['id']);
        }
        $status = $doc['status'] ?? ($res['status'] === 422 ? 'rejected' : 'error');
        $target->update_meta_data('_invol_status', $status);
        $target->update_meta_data('_invol_label', trim(($doc['series'] ?? '').' '.($doc['number'] ?? '')));
        $target->update_meta_data('_invol_mark', $doc['mark'] ?? '');
        $target->update_meta_data('_invol_qr_url', $doc['qr_url'] ?? '');
        $target->update_meta_data('_invol_error', match (true) {
            in_array($status, ['issued', 'pending'], true) => '',
            /* translators: %d: HTTP status code */
            $res['status'] === 401 || $res['status'] === 403 => sprintf(__('Invol did not accept the API key (HTTP %d). Check the key and its permissions in the settings.', 'invol-for-woocommerce'), $res['status']),
            default => $doc['error']['message'] ?? $doc['message'] ?? 'HTTP '.$res['status'],
        });
        if (! in_array($status, ['issued', 'pending'], true)) {
            $target->update_meta_data('_invol_rejections', (int) $target->get_meta('_invol_rejections') + 1);
        }
        $target->save();

        if (in_array($status, ['issued', 'pending'], true)) {
            do_action('invol_document_issued', $target, $status);
        }

        $label = $target->get_meta('_invol_label');
        $noteOn->add_order_note(match ($status) {
            /* translators: 1: document series and number, 2: MARK */
            'issued' => sprintf(__('Invol: issued %1$s · MARK %2$s', 'invol-for-woocommerce'), $label, $doc['mark'] ?? ''),
            /* translators: %s: document series and number */
            'pending' => sprintf(__('Invol: issued %s, waiting for MARK from AADE.', 'invol-for-woocommerce'), $label),
            /* translators: %s: error message */
            default => sprintf(__('Invol: not issued. %s', 'invol-for-woocommerce'), $target->get_meta('_invol_error') ?: ($doc['message'] ?? 'HTTP '.$res['status'])),
        });

        // Το email ολοκλήρωσης έχει ήδη φύγει χωρίς PDF (η έκδοση τρέχει μετά): στέλνουμε μία φορά τα στοιχεία παραγγελίας με το PDF.
        if ($status === 'issued' && $target instanceof WC_Order && $target->has_status('completed') && $this->opt('attach_pdf', 'yes') === 'yes' && ! $target->get_meta('_invol_emailed')) {
            WC()->mailer()->get_emails()['WC_Email_Customer_Invoice']?->trigger($target->get_id(), $target);
        }
    }

    private function bumpAttempts(WC_Order $order): int
    {
        $n = (int) $order->get_meta('_invol_attempts') + 1;
        $order->update_meta_data('_invol_attempts', $n);
        $order->save();

        return min($n, 12);
    }

    // ---------------------------------------------------------------- Webhook

    public function webhook(WP_REST_Request $request): WP_REST_Response
    {
        $secret = $this->opt('webhook_secret');
        $body = $request->get_body();
        if (! $secret || ! preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', (string) $request->get_header('x_invol_signature'), $m)
            || abs(time() - (int) $m[1]) > 600 || ! hash_equals(hash_hmac('sha256', $m[1].'.'.$body, $secret), $m[2])) {
            return new WP_REST_Response(['message' => 'invalid signature'], 401);
        }
        $event = json_decode($body, true);
        if (Invol_Sync::handleEvent((string) ($event['event'] ?? ''), (array) ($event['data'] ?? []))) {
            return new WP_REST_Response(['ok' => true]);
        }
        $doc = $event['data'] ?? [];
        if (empty($doc['id'])) {
            return new WP_REST_Response(['ok' => true]); // ping κ.λπ.
        }
        $orders = wc_get_orders(['limit' => 1, 'type' => ['shop_order', 'shop_order_refund'], 'meta_key' => '_invol_document_id', 'meta_value' => $doc['id']]); // phpcs:ignore WordPress.DB.SlowDBQuery
        // Παραστατικό που εκδόθηκε από την καρτέλα «Παραγγελίες» του Invol: το βρίσκουμε από την παραγγελία
        if (! $orders && ($doc['order']['source'] ?? '') === 'woocommerce' && ($o = wc_get_order((int) ($doc['order']['external_id'] ?? 0))) && ! $o->get_meta('_invol_document_id')) {
            $orders = [$o];
        }
        if ($target = $orders[0] ?? null) {
            $parent = $target instanceof WC_Order_Refund ? wc_get_order($target->get_parent_id()) : null;
            $this->applyResult($target, ['status' => 200, 'body' => $doc, 'error' => null], fn () => null, $parent ?: null);
        }

        return new WP_REST_Response(['ok' => true]);
    }

    // ---------------------------------------------------------------- Διαχείριση παραγγελίας

    public function addMetaBox(): void
    {
        foreach (['shop_order', 'woocommerce_page_wc-orders'] as $screen) {
            add_meta_box('invol-box', __('Document (Invol)', 'invol-for-woocommerce'), [$this, 'renderMetaBox'], $screen, 'side', 'high');
        }
    }

    public function renderMetaBox($postOrOrder): void
    {
        $order = $postOrOrder instanceof WC_Order ? $postOrOrder : wc_get_order($postOrOrder->ID);
        $status = $order->get_meta('_invol_status');
        $labels = [
            'issued' => __('Issued', 'invol-for-woocommerce'), 'pending' => __('Waiting for MARK', 'invol-for-woocommerce'), 'rejected' => __('Rejected', 'invol-for-woocommerce'),
            'retry' => __('Retrying soon', 'invol-for-woocommerce'), 'error' => __('Error', 'invol-for-woocommerce'),
        ];
        echo '<p><strong>'.esc_html($labels[$status] ?? __('Not issued', 'invol-for-woocommerce')).'</strong>';
        if ($label = $order->get_meta('_invol_label')) {
            echo '<br>'.esc_html($label);
        }
        if ($mark = $order->get_meta('_invol_mark')) {
            echo '<br>MARK '.esc_html($mark);
        }
        if ($err = $order->get_meta('_invol_error')) {
            echo '<br><span style="color:#b32d2e">'.esc_html($err).'</span>';
        }
        echo '</p>';
        $id = $order->get_id();
        $can = current_user_can('edit_shop_orders');
        if ($order->get_meta('_invol_document_id') && in_array($status, ['issued', 'pending'], true)) {
            echo '<p><a class="button" target="_blank" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=invol_pdf&order='.$id), 'invol_pdf_'.$id)).'">'.esc_html__('Document PDF', 'invol-for-woocommerce').'</a> ';
            if ($can && $status === 'issued') {
                echo '<a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=invol_email&order='.$id), 'invol_email_'.$id)).'">'.esc_html__('Email to customer', 'invol-for-woocommerce').'</a>';
            }
            echo '</p>';
            if ($can && $status === 'issued' && (float) $order->get_remaining_refund_amount() > 0) {
                echo '<p><a class="button" onclick="return confirm(\''.esc_js(__('Issue a credit note for the whole remaining amount? The order will be marked as refunded (no money is returned through the payment gateway).', 'invol-for-woocommerce')).'\')" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=invol_credit&order='.$id), 'invol_credit_'.$id)).'">'.esc_html__('Credit note (full)', 'invol-for-woocommerce').'</a><br><span class="description">'.esc_html__('For a partial credit note use “Refund” on the order items.', 'invol-for-woocommerce').'</span></p>';
            }
        } elseif ($can && ($problems = $this->setupProblems())) {
            echo $this->problemsHtml($problems).'<p><a href="'.esc_url(admin_url('admin.php?page=wc-settings&tab=invol')).'">'.esc_html__('Open the Invol settings', 'invol-for-woocommerce').'</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- problemsHtml κάνει escape
        } elseif ($can) {
            $services = $order->get_meta('_invol_services') ?: $this->opt('services', 'no');
            $base = wp_nonce_url(admin_url('admin-post.php?action=invol_issue&order='.$id), 'invol_issue_'.$id);
            echo '<p><select id="invol-services" style="width:100%"><option value="no"'.selected($services, 'no', false).'>'.esc_html__('Sale of goods', 'invol-for-woocommerce').'</option><option value="yes"'.selected($services, 'yes', false).'>'.esc_html__('Provision of services', 'invol-for-woocommerce').'</option></select></p>';
            echo '<p><a class="button button-primary" href="'.esc_url($base).'" onclick="this.href=this.href+\'&services=\'+document.getElementById(\'invol-services\').value">'.esc_html__('Issue now', 'invol-for-woocommerce').'</a></p>';
        }
        // Πιστωτικά που έχουν εκδοθεί από επιστροφές της παραγγελίας
        foreach ($order->get_refunds() as $refund) {
            if ($label = $refund->get_meta('_invol_label')) {
                $pdf = wp_nonce_url(admin_url('admin-post.php?action=invol_pdf&order='.$id.'&refund='.$refund->get_id()), 'invol_pdf_'.$id);
                /* translators: 1: credit note series and number, 2: MARK */
                echo '<p class="description">'.esc_html(sprintf(__('Credit note %1$s · MARK %2$s', 'invol-for-woocommerce'), $label, $refund->get_meta('_invol_mark') ?: '—')).' · <a target="_blank" href="'.esc_url($pdf).'">PDF</a></p>';
            }
        }
    }

    public function adminIssue(): void
    {
        $id = absint(self::query('order'));
        check_admin_referer('invol_issue_'.$id);
        if (! current_user_can('edit_shop_orders')) {
            wp_die(esc_html__('Not allowed.', 'invol-for-woocommerce'));
        }
        if (in_array($kind = self::query('services'), ['yes', 'no'], true) && ($order = wc_get_order($id))) {
            $order->update_meta_data('_invol_services', $kind); // επιλογή αγαθά/υπηρεσίες για αυτή την παραγγελία
            $order->save_meta_data();
        }
        $this->issueOrder($id);
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=wc-orders'));
        exit;
    }

    /**
     * Πλήρες πιστωτικό: επιστροφή όλου του υπολοίπου στο WooCommerce (χωρίς επιστροφή χρημάτων στην πύλη,
     * χωρίς επαναφορά αποθέματος) και άμεση έκδοση 11.4 / 5.1 από τη ροή επιστροφών.
     */
    public function creditOrder(int $orderId): ?string
    {
        $order = wc_get_order($orderId);
        if (! $order || $order->get_meta('_invol_status') !== 'issued') {
            return __('A credit note needs an issued document first.', 'invol-for-woocommerce');
        }
        $remaining = (float) $order->get_remaining_refund_amount();
        if ($remaining <= 0) {
            return __('The order is already fully refunded.', 'invol-for-woocommerce');
        }
        $lines = [];
        foreach ($order->get_items(['line_item', 'shipping', 'fee']) as $itemId => $item) {
            $qty = $item->is_type('line_item') ? $item->get_quantity() + $order->get_qty_refunded_for_item($itemId) : 0;
            // ό,τι δεν έχει ήδη επιστραφεί (τα επιστραμμένα ποσά είναι θετικά, οι ποσότητες αρνητικές)
            $total = round((float) $item->get_total() - (float) $order->get_total_refunded_for_item($itemId, $item->get_type()), 2);
            $tax = [];
            foreach ((array) ($item->get_taxes()['total'] ?? []) as $rateId => $amount) {
                $tax[$rateId] = round((float) $amount - (float) $order->get_tax_refunded_for_item($itemId, $rateId, $item->get_type()), 2);
            }
            if ($total > 0 || array_sum($tax) > 0) {
                $lines[$itemId] = ['qty' => $qty, 'refund_total' => $total, 'refund_tax' => $tax];
            }
        }
        $refund = wc_create_refund(['order_id' => $orderId, 'amount' => $remaining, 'reason' => __('Credit note (Invol)', 'invol-for-woocommerce'), 'line_items' => $lines, 'refund_payment' => false, 'restock_items' => false]);
        if (is_wp_error($refund)) {
            return $refund->get_error_message();
        }
        $this->issueRefund($orderId, $refund->get_id()); // άμεσα· η ουρά (woocommerce_order_refunded) βλέπει μετά ότι εκδόθηκε και σταματά

        return null;
    }

    public function adminCredit(): void
    {
        $id = absint(self::query('order'));
        check_admin_referer('invol_credit_'.$id);
        if (! current_user_can('edit_shop_orders')) {
            wp_die(esc_html__('Not allowed.', 'invol-for-woocommerce'));
        }
        if ($error = $this->creditOrder($id)) {
            wc_get_order($id)?->add_order_note('Invol: '.$error);
        }
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=wc-orders'));
        exit;
    }

    /** Ξανά στον πελάτη το email με τα στοιχεία της παραγγελίας και το PDF του παραστατικού. */
    public function adminEmail(): void
    {
        $id = absint(self::query('order'));
        check_admin_referer('invol_email_'.$id);
        if (! current_user_can('edit_shop_orders') || ! ($order = wc_get_order($id))) {
            wp_die(esc_html__('Not allowed.', 'invol-for-woocommerce'));
        }
        WC()->mailer()->get_emails()['WC_Email_Customer_Invoice']?->trigger($order->get_id(), $order);
        $order->add_order_note(__('Invol: the document was emailed to the customer.', 'invol-for-woocommerce'));
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=wc-orders'));
        exit;
    }

    /** PDF μέσω του API: για διαχειριστή (nonce) ή για τον πελάτη (κλειδί παραγγελίας). */
    public function downloadPdf(): void
    {
        $order = wc_get_order(absint(self::query('order')));
        $key = self::query('key');
        $allowed = $order && (
            (current_user_can('edit_shop_orders') && wp_verify_nonce(self::query('_wpnonce'), 'invol_pdf_'.$order->get_id()))
            || ($key !== '' && hash_equals($order->get_order_key(), $key))
        );
        // Πιστωτικό: refund της ίδιας παραγγελίας (ίδιος έλεγχος δικαιωμάτων με το παραστατικό)
        $doc = $order;
        if ($allowed && ($refundId = absint(self::query('refund')))) {
            $refund = wc_get_order($refundId);
            $doc = $refund instanceof WC_Order_Refund && $refund->get_parent_id() === $order->get_id() ? $refund : null;
        }
        if (! $allowed || ! $doc || ! ($id = $doc->get_meta('_invol_document_id')) || ! ($pdf = $this->client()?->pdf($id, $this->pdfLang($order)))) {
            wp_die(esc_html__('The document is not available.', 'invol-for-woocommerce'), '', ['response' => 404]);
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="'.sanitize_file_name($doc->get_meta('_invol_label') ?: 'parastatiko').'.pdf"');
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput -- δυαδικό PDF
        exit;
    }

    // ---------------------------------------------------------------- Πελάτης

    public function attachPdf(array $attachments, string $emailId, $order): array
    {
        if (! $order instanceof WC_Order || $this->opt('attach_pdf', 'yes') !== 'yes' || ! in_array($emailId, ['customer_completed_order', 'customer_invoice'], true)
            || $order->get_meta('_invol_status') !== 'issued' || ! ($pdf = $this->client()?->pdf($order->get_meta('_invol_document_id'), $this->pdfLang($order)))) {
            return $attachments;
        }
        // Το PDF έχει στοιχεία πελάτη: φάκελος του plugin στα uploads, κλειστός σε άμεση πρόσβαση,
        // με τυχαίο υποφάκελο ώστε το συνημμένο να έχει καθαρό όνομα (π.χ. ΑΛ-11.pdf)
        $base = trailingslashit(wp_upload_dir()['basedir']).'invol-for-woocommerce';
        if (! file_exists($base.'/.htaccess')) {
            wp_mkdir_p($base);
            file_put_contents($base.'/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions
            file_put_contents($base.'/index.php', "<?php\n// Silence is golden.\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions
        }
        $dir = $base.'/'.wp_generate_password(24, false);
        wp_mkdir_p($dir);
        $file = $dir.'/'.sanitize_file_name($order->get_meta('_invol_label') ?: 'parastatiko').'.pdf';
        file_put_contents($file, $pdf); // phpcs:ignore WordPress.WP.AlternativeFunctions
        register_shutdown_function(function () use ($file, $dir) {
            wp_delete_file($file);
            @rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions
        });
        $attachments[] = $file;
        $order->update_meta_data('_invol_emailed', 1);
        $order->save_meta_data();

        return $attachments;
    }

    public function customerOrderView(WC_Order $order): void
    {
        if (! in_array($order->get_meta('_invol_status'), ['issued', 'pending'], true)) {
            return;
        }
        $url = add_query_arg(['action' => 'invol_pdf', 'order' => $order->get_id(), 'key' => $order->get_order_key()], admin_url('admin-post.php'));
        echo '<section class="invol-document"><h2>'.esc_html__('Document', 'invol-for-woocommerce').'</h2><p>'.esc_html($order->get_meta('_invol_label'));
        if ($mark = $order->get_meta('_invol_mark')) {
            echo ' · MARK '.esc_html($mark);
        }
        echo '</p><p><a class="button" target="_blank" href="'.esc_url($url).'">'.esc_html__('Download PDF', 'invol-for-woocommerce').'</a></p></section>';
    }
}
