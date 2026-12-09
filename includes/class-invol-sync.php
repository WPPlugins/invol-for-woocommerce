<?php
/**
 * Συγχρονισμός προϊόντων/αποθέματος/παραγγελιών με το Invol.
 * Κανόνας: το απόθεμα το μετράει το Invol. Μετά την πρώτη σύνδεση το κατάστημα στέλνει μόνο παραγγελίες και διορθώσεις (+/−)
 * και γράφει την ποσότητα που στέλνει το Invol (webhook item.stock_changed, καθημερινός έλεγχος).
 * Αντιστοίχιση προϊόντων με το SKU (= κωδικός είδους στο Invol). Προϊόντα χωρίς SKU δεν συγχρονίζονται.
 */

defined('ABSPATH') || exit;

class Invol_Sync
{
    private const GROUP = 'invol';

    private const PAGE = 100;

    // vat_category του Invol => ποσοστό
    private const RATES = [1 => 24, 2 => 13, 3 => 6, 4 => 17, 5 => 9, 6 => 4, 7 => 0];

    public static function register(): void
    {
        add_action('admin_post_invol_sync_push', [self::class, 'startPush']);
        add_action('admin_post_invol_sync_pull', [self::class, 'startPull']);
        add_action('admin_post_invol_sync_off', [self::class, 'turnOff']);
        add_action('invol_sync_push', [self::class, 'pushPage']);
        add_action('invol_sync_pull', [self::class, 'pullPage']);
        add_action('invol_reconcile', [self::class, 'reconcilePage']);

        if (! self::on()) {
            return;
        }
        // Παραγγελίες: στο Invol μόλις γίνουν πραγματικές (πληρωμένες ή σε αναμονή), ακύρωση όταν ακυρωθούν
        add_action('woocommerce_order_status_changed', [self::class, 'onOrderStatus'], 20, 3);
        add_action('invol_push_order', [self::class, 'pushOrder'], 10, 2);
        // Αλλαγές από τον διαχειριστή στη σελίδα προϊόντος
        add_action('woocommerce_admin_process_product_object', [self::class, 'onAdminSave']);
        add_action('woocommerce_admin_process_variation_object', [self::class, 'onAdminSave']);
        add_action('invol_push_item', [self::class, 'pushItem'], 10, 3);
    }

    public static function on(): bool
    {
        return get_option('invol_sync') === 'on';
    }

    /** Γραμμή κατάστασης και κουμπιά για τη σελίδα ρυθμίσεων. */
    public static function settingsHtml(): string
    {
        $state = get_option('invol_sync_state', []);
        $html = '';
        if (! empty($state['running'])) {
            /* translators: %d: number of products */
            $html .= '<strong>'.esc_html(sprintf(__('Syncing… %d products so far.', 'invol-for-woocommerce'), $state['done'] ?? 0)).'</strong>';
        } elseif (self::on()) {
            $html .= '<strong style="color:#008a20">'.esc_html__('Sync is on: orders reduce stock in Invol and the shop follows the stock of Invol.', 'invol-for-woocommerce').'</strong>';
        } else {
            $html .= esc_html__('Sync is off. Choose once where the products start from; after that it runs by itself.', 'invol-for-woocommerce');
        }
        if (! empty($state['message'])) {
            $html .= '<br>'.esc_html($state['message']);
        }
        if (! empty($state['error'])) {
            $html .= '<br><span style="color:#b32d2e">'.esc_html($state['error']).'</span>';
        }
        $btn = fn (string $action, string $label, string $class = 'button') => '<a class="'.$class.'" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action='.$action), $action)).'">'.esc_html($label).'</a>';
        $html .= '<br><br>'.$btn('invol_sync_push', __('Send the shop products to Invol', 'invol-for-woocommerce'), 'button button-primary').' '
            .$btn('invol_sync_pull', __('Bring the products from Invol', 'invol-for-woocommerce'));
        if (self::on()) {
            $html .= ' '.$btn('invol_sync_off', __('Turn sync off', 'invol-for-woocommerce'), 'button-link');
        }

        return $html.'<p class="description">'.esc_html__('Send: the shop products and their stock become items in Invol. Bring: the Invol items update the stock of the products with the same SKU and missing ones are created as drafts. Products are matched by SKU. The API key needs the “Items & stock” permission.', 'invol-for-woocommerce').'</p>';
    }

    // ---------------------------------------------------------------- Αρχική σύνδεση

    public static function startPush(): void
    {
        self::start('invol_sync_push', ['page' => 1]);
    }

    public static function startPull(): void
    {
        self::start('invol_sync_pull', ['cursor' => '']);
    }

    private static function start(string $hook, array $args): void
    {
        check_admin_referer($hook);
        if (! current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Not allowed.', 'invol-for-woocommerce'));
        }
        // Το webhook πρέπει να ζητά και τα γεγονότα αποθέματος (κλειδιά/συνδέσεις πριν από αυτή την έκδοση δεν τα ζητούσαν)
        Invol_Plugin::instance()->registerWebhook();
        update_option('invol_sync_state', ['running' => true, 'done' => 0, 'skipped' => 0, 'created' => 0], false);
        as_unschedule_all_actions($hook, [], self::GROUP);
        as_enqueue_async_action($hook, [$args], self::GROUP);
        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=invol'));
        exit;
    }

    public static function turnOff(): void
    {
        check_admin_referer('invol_sync_off');
        if (current_user_can('manage_woocommerce')) {
            update_option('invol_sync', 'off');
            as_unschedule_all_actions('invol_reconcile', [], self::GROUP);
            update_option('invol_sync_state', [], false);
        }
        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=invol'));
        exit;
    }

    public static function pushPage(array $args): void
    {
        $client = Invol_Plugin::instance()->client();
        $page = (int) ($args['page'] ?? 1);
        $products = wc_get_products(['type' => ['simple', 'variation'], 'status' => ['publish', 'private', 'draft'], 'limit' => self::PAGE, 'page' => $page, 'orderby' => 'ID', 'order' => 'ASC']);
        $state = get_option('invol_sync_state', []);
        $items = [];
        foreach ($products as $p) {
            // μόνο δικό SKU: οι variations χωρίς SKU κληρονομούν του γονικού και θα έγραφαν όλες στο ίδιο είδος
            if ($p->get_sku('edit') === '') {
                $state['skipped'] = ($state['skipped'] ?? 0) + 1;

                continue;
            }
            $items[] = self::itemFrom($p, true);
        }
        if ($items && $client) {
            $res = $client->post('/items', ['items' => $items], 'sync-push-'.substr(md5(home_url()), 0, 8).'-'.$page.'-'.time());
            if ($res['status'] !== 200) {
                self::fail($res);

                return;
            }
            $state['done'] = ($state['done'] ?? 0) + count($items);
        }
        if (count($products) === self::PAGE) {
            update_option('invol_sync_state', $state, false);
            as_enqueue_async_action('invol_sync_push', [['page' => $page + 1]], self::GROUP);

            return;
        }
        /* translators: 1: products sent, 2: products without SKU */
        self::finish($state, sprintf(__('Sent %1$d products to Invol. %2$d without SKU were skipped.', 'invol-for-woocommerce'), $state['done'] ?? 0, $state['skipped'] ?? 0));
    }

    public static function pullPage(array $args): void
    {
        $client = Invol_Plugin::instance()->client();
        $res = $client ? $client->get('/items?per_page='.self::PAGE.(! empty($args['cursor']) ? '&cursor='.rawurlencode($args['cursor']) : '')) : ['status' => 0, 'body' => null, 'error' => 'no client'];
        if ($res['status'] !== 200) {
            self::fail($res);

            return;
        }
        $state = get_option('invol_sync_state', []);
        foreach ($res['body']['data'] ?? [] as $item) {
            if (($item['type'] ?? 'product') !== 'product') {
                continue;
            }
            $id = wc_get_product_id_by_sku($item['code']);
            $p = $id ? wc_get_product($id) : null;
            if (! $p) {
                $p = new WC_Product_Simple;
                $p->set_status('draft'); // ο διαχειριστής ελέγχει εικόνες/περιγραφή πριν μπουν στο κατάστημα
                $p->set_name($item['description']);
                $p->set_sku($item['code']);
                $state['created'] = ($state['created'] ?? 0) + 1;
            }
            self::applyItem($p, $item); // τιμή, ΦΠΑ, barcode, κατηγορία από το Invol
            if ($item['stock'] !== null) { // χωρίς απόθεμα στο Invol: το προϊόν μένει όπως είναι (όχι «εξαντλήθηκε»)
                self::writeStock($p, (float) $item['stock']);
            } elseif (! $p->get_id()) {
                $p->save();
            }
            $state['done'] = ($state['done'] ?? 0) + 1;
        }
        if (! empty($res['body']['next_cursor'])) {
            update_option('invol_sync_state', $state, false);
            as_enqueue_async_action('invol_sync_pull', [['cursor' => $res['body']['next_cursor']]], self::GROUP);

            return;
        }
        /* translators: 1: products updated, 2: products created as drafts */
        self::finish($state, sprintf(__('Brought %1$d items from Invol, %2$d new products created as drafts.', 'invol-for-woocommerce'), $state['done'] ?? 0, $state['created'] ?? 0));
    }

    private static function finish(array $state, string $message): void
    {
        update_option('invol_sync', 'on');
        update_option('invol_sync_state', ['message' => $message], false);
        if (! as_next_scheduled_action('invol_reconcile', null, self::GROUP)) {
            as_schedule_recurring_action(time() + DAY_IN_SECONDS, DAY_IN_SECONDS, 'invol_reconcile', [['cursor' => '']], self::GROUP);
        }
    }

    private static function fail(array $res): void
    {
        $msg = in_array($res['status'], [401, 403], true)
            ? __('Invol refused: the API key needs the “Items & stock” permission. Create a new key in Invol → Bridges & API.', 'invol-for-woocommerce')
            : ($res['body']['message'] ?? ($res['error'] ?: 'HTTP '.$res['status']));
        update_option('invol_sync_state', ['error' => __('Sync stopped:', 'invol-for-woocommerce').' '.$msg], false);
    }

    // ---------------------------------------------------------------- Καθημερινός έλεγχος

    /** Το απόθεμα του καταστήματος ξαναγράφεται από το Invol, για την περίπτωση που χάθηκε κάποιο webhook. */
    public static function reconcilePage(array $args): void
    {
        $client = Invol_Plugin::instance()->client();
        if (! self::on() || ! $client) {
            return;
        }
        $res = $client->get('/items?per_page='.self::PAGE.(! empty($args['cursor']) ? '&cursor='.rawurlencode($args['cursor']) : ''));
        if ($res['status'] !== 200) {
            return;
        }
        foreach ($res['body']['data'] ?? [] as $item) {
            self::applyStock($item['code'], $item['stock']);
        }
        if (! empty($res['body']['next_cursor'])) {
            as_enqueue_async_action('invol_reconcile', [['cursor' => $res['body']['next_cursor']]], self::GROUP);
        }
    }

    // ---------------------------------------------------------------- Από το Invol (webhook)

    /** item.stock_changed / item.updated. Επιστρέφει true αν το γεγονός ήταν δικό μας. */
    public static function handleEvent(string $event, array $data): bool
    {
        if ($event === 'item.stock_changed') {
            self::applyStock((string) ($data['code'] ?? ''), $data['stock'] ?? null, (int) ($data['seq'] ?? 0));

            return true;
        }
        if ($event === 'item.updated') {
            $id = ! empty($data['code']) ? wc_get_product_id_by_sku($data['code']) : 0;
            if ($id && ($p = wc_get_product($id))) {
                self::applyItem($p, $data);
                $p->save();
            }

            return true;
        }

        return false;
    }

    /** $seq: αύξων αριθμός κίνησης του Invol· παλαιότερο (επανάληψη webhook που άργησε) αγνοείται. 0 = καθημερινός έλεγχος. */
    private static function applyStock(string $sku, $stock, int $seq = 0): void
    {
        if (! self::on() || $sku === '' || $stock === null) {
            return;
        }
        $id = wc_get_product_id_by_sku($sku);
        if (! $id || ! ($p = wc_get_product($id))) {
            return;
        }
        if ($seq && $seq <= (int) $p->get_meta('_invol_stock_seq')) {
            return;
        }
        if ($seq) {
            $p->update_meta_data('_invol_stock_seq', $seq);
        }
        self::writeStock($p, (float) $stock);
    }

    private static function writeStock(WC_Product $p, float $stock): void
    {
        if (! $p->get_manage_stock()) {
            $p->set_manage_stock(true);
        }
        if ((float) $p->get_stock_quantity() !== $stock) {
            $p->set_stock_quantity(wc_stock_amount($stock));
        }
        $p->save(); // ενημερώνει και το stock_status (σε απόθεμα / εξαντλήθηκε)
    }

    // ---------------------------------------------------------------- Προς το Invol

    public static function onOrderStatus(int $orderId, string $from, string $to): void
    {
        $order = wc_get_order($orderId);
        if (! $order) {
            return;
        }
        $pushed = $order->get_meta('_invol_order');
        if (in_array($to, ['processing', 'on-hold', 'completed'], true) && $pushed !== 'open') {
            as_enqueue_async_action('invol_push_order', [$orderId, 'open'], self::GROUP);
        } elseif (in_array($to, ['cancelled', 'failed'], true) && $pushed === 'open') {
            as_enqueue_async_action('invol_push_order', [$orderId, 'cancelled'], self::GROUP);
        }
    }

    public static function pushOrder(int $orderId, string $status): void
    {
        $order = wc_get_order($orderId);
        $client = Invol_Plugin::instance()->client();
        if (! $order || ! $client || $order->get_meta('_invol_order') === $status) {
            return;
        }
        $body = [
            'external_id' => (string) $orderId,
            'number' => (string) $order->get_order_number(),
            'status' => $status,
            'customer' => trim($order->get_formatted_billing_full_name().' '.($order->get_billing_company() ? '· '.$order->get_billing_company() : '')),
            'total_gross' => (float) $order->get_total(),
            'placed_at' => $order->get_date_created()?->format('c'),
            'payload' => Invol_Plugin::instance()->documentPayload($order),
        ];
        $res = $client->post('/orders', $body, 'wc-'.substr(md5(home_url()), 0, 10).'-order-'.$orderId.'-'.$status);
        if (in_array($res['status'], [200, 201], true)) {
            $order->update_meta_data('_invol_order', $status);
            $order->save_meta_data();
        } elseif ($res['status'] === 0 || $res['status'] >= 500 || $res['status'] === 429) {
            as_schedule_single_action(time() + 300, 'invol_push_order', [$orderId, $status], self::GROUP);
        } else {
            /* translators: %s: error message */
            $order->add_order_note(sprintf(__('Invol: the order was not sent for stock. %s', 'invol-for-woocommerce'), $res['body']['message'] ?? 'HTTP '.$res['status']));
        }
    }

    /** Σελίδα προϊόντος: η αλλαγή αποθέματος πάει ως διόρθωση (+/−)· σε νέο προϊόν η διόρθωση είναι όλο το απόθεμά του. */
    public static function onAdminSave(WC_Product $p): void
    {
        if ($p->get_sku('edit') === '') {
            return;
        }
        $changes = $p->get_changes();
        $delta = array_key_exists('stock_quantity', $changes) ? (float) $changes['stock_quantity'] - (float) ($p->get_data()['stock_quantity'] ?? 0) : null;
        if ($delta === null && ! array_intersect(array_keys($changes), ['name', 'regular_price', 'sale_price', 'sku', 'tax_class', 'tax_status', 'status', 'global_unique_id', 'category_ids'])) {
            return;
        }
        $id = $p->get_id();
        // μετά την αποθήκευση, ώστε να σταλεί η τελική τιμή
        add_action('woocommerce_after_product_object_save', function ($saved) use ($id, $delta) {
            if ($saved->get_id() === $id) {
                as_enqueue_async_action('invol_push_item', [$id, 'edit', $delta], self::GROUP);
            }
        });
    }

    public static function pushItem(int $productId, string $mode, $delta = null): void
    {
        $p = wc_get_product($productId);
        $client = Invol_Plugin::instance()->client();
        if (! $p || ! $client || $p->get_sku('edit') === '') {
            return;
        }
        $item = self::itemFrom($p, false);
        if ($delta) {
            $item['stock_delta'] = (float) $delta;
            $item['note'] = __('Change in the shop admin', 'invol-for-woocommerce');
        }
        $res = $client->post('/items', ['items' => [$item]], 'wc-item-'.$productId.'-'.md5(wp_json_encode($item)).'-'.time());
        if ($res['status'] === 0 || $res['status'] >= 500 || $res['status'] === 429) {
            as_schedule_single_action(time() + 300, 'invol_push_item', [$productId, $mode, $delta], self::GROUP);
        }
    }

    /** Προϊόν → είδος Invol. Τιμή χωρίς ΦΠΑ· ΦΠΑ από την κλάση φόρου· barcode από το GTIN/EAN· κατηγορία η πρώτη του προϊόντος. */
    private static function itemFrom(WC_Product $p, bool $withStock): array
    {
        $price = (float) $p->get_regular_price() ?: (float) $p->get_price();
        $rate = self::rateOf($p);
        $net = $price > 0 ? (float) wc_get_price_excluding_tax($p, ['price' => $price]) : 0.0;
        $item = array_filter([
            'code' => mb_substr($p->get_sku('edit'), 0, 50),
            'description' => mb_substr(wp_strip_all_tags($p->get_name()), 0, 255),
            'type' => $p->is_virtual() ? 'service' : 'product',
            'unit_price' => round($net, 4),
            'vat_rate' => in_array($rate, self::RATES, true) ? $rate : null,
            'barcode' => method_exists($p, 'get_global_unique_id') ? (mb_substr((string) $p->get_global_unique_id(), 0, 50) ?: null) : null,
            'category' => self::categoryOf($p),
        ], fn ($v) => $v !== null);
        if ($withStock && $p->get_manage_stock()) {
            $item['stock'] = (float) $p->get_stock_quantity();
        }

        return $item;
    }

    /** Είδος Invol → προϊόν (χωρίς save): τιμή, κλάση φόρου, barcode, κατηγορία. Το όνομα μένει του καταστήματος. */
    private static function applyItem(WC_Product $p, array $item): void
    {
        $rate = self::RATES[(int) ($item['vat_category'] ?? 1)] ?? null;
        if ($rate !== null && ($class = self::taxClassFor($rate)) !== null) {
            $p->set_tax_status('taxable');
            $p->set_tax_class($class);
        }
        if (isset($item['unit_price'])) {
            $p->set_regular_price((string) self::shopPrice((float) $item['unit_price'], $rate ?? self::rateOf($p) ?? 24));
        }
        if (! empty($item['barcode']) && method_exists($p, 'set_global_unique_id')) {
            try {
                $p->set_global_unique_id($item['barcode']);
            } catch (WC_Data_Exception $e) {
                // το GTIN πρέπει να είναι μοναδικό στο κατάστημα· αν το έχει άλλο προϊόν, μένει το παλιό
            }
        }
        if (! empty($item['category'])) {
            self::setCategory($p, (string) $item['category']);
        }
    }

    /** Ποσοστό ΦΠΑ του προϊόντος από τους φόρους βάσης της κλάσης του (0 αν δεν φορολογείται ή η κλάση δεν έχει φόρο). */
    private static function rateOf(WC_Product $p): ?int
    {
        if (! wc_tax_enabled()) {
            return null;
        }
        if ($p->get_tax_status() === 'none') {
            return 0;
        }

        return (int) round(array_sum(array_column(WC_Tax::get_base_tax_rates($p->get_tax_class()), 'rate')));
    }

    /** Κλάση φόρου του καταστήματος με αυτό το ποσοστό (στη χώρα βάσης) ή null αν δεν υπάρχει. */
    private static function taxClassFor(int $rate): ?string
    {
        if (! wc_tax_enabled()) {
            return null;
        }
        foreach (array_merge([''], WC_Tax::get_tax_class_slugs()) as $class) {
            if ((int) round(array_sum(array_column(WC_Tax::get_base_tax_rates($class), 'rate'))) === $rate) {
                return $class;
            }
        }

        return null;
    }

    private static function categoryOf(WC_Product $p): ?string
    {
        $default = (int) get_option('default_product_cat');
        foreach ($p->get_category_ids() as $id) {
            if ((int) $id !== $default && ($term = get_term($id, 'product_cat')) && ! is_wp_error($term)) {
                return mb_substr(html_entity_decode($term->name), 0, 255);
            }
        }

        return null;
    }

    /** Βάζει την κατηγορία (τη δημιουργεί αν λείπει)· η προεπιλεγμένη «Uncategorized» φεύγει, οι άλλες μένουν. */
    private static function setCategory(WC_Product $p, string $name): void
    {
        $term = get_term_by('name', $name, 'product_cat');
        if (! $term) {
            $new = wp_insert_term($name, 'product_cat');
            if (is_wp_error($new)) {
                return;
            }
            $termId = (int) $new['term_id'];
        } else {
            $termId = (int) $term->term_id;
        }
        $ids = array_diff(array_map('intval', $p->get_category_ids()), [(int) get_option('default_product_cat')]);
        $p->set_category_ids(array_values(array_unique([...$ids, $termId])));
    }

    /** Καθαρή τιμή Invol → τιμή καταστήματος, ανάλογα με το αν οι τιμές του καταστήματος περιλαμβάνουν ΦΠΑ. */
    private static function shopPrice(float $net, int $rate): float
    {
        return wc_prices_include_tax() ? round($net * (1 + $rate / 100), 2) : round($net, 4);
    }
}
