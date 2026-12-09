<?php
/**
 * Λίστα παραγγελιών: στήλη «Invol» (παραστατικό, MARK, κατάσταση, PDF, πιστωτικά), μαζική έκδοση
 * παραστατικών/πιστωτικών στο παρασκήνιο και φίλτρο κατάστασης. Για HPOS και για τον παλιό πίνακα.
 */

defined('ABSPATH') || exit;

class Invol_Orders_List
{
    public static function register(): void
    {
        $self = new self;
        foreach (['manage_edit-shop_order_columns', 'manage_woocommerce_page_wc-orders_columns'] as $hook) {
            add_filter($hook, [$self, 'addColumn'], 20);
        }
        add_action('manage_shop_order_posts_custom_column', fn ($col, $postId) => $col === 'invol' && $self->render(wc_get_order($postId)), 10, 2);
        add_action('manage_woocommerce_page_wc-orders_custom_column', fn ($col, $order) => $col === 'invol' && $self->render($order), 10, 2);

        foreach (['edit-shop_order', 'woocommerce_page_wc-orders'] as $screen) {
            add_filter('bulk_actions-'.$screen, [$self, 'bulkActions']);
            add_filter('handle_bulk_actions-'.$screen, [$self, 'handleBulk'], 10, 3);
        }
        add_action('invol_credit_order', fn ($orderId) => Invol_Plugin::instance()->creditOrder((int) $orderId));
        add_action('admin_notices', [$self, 'bulkNotice']);

        add_action('woocommerce_order_list_table_restrict_manage_orders', [$self, 'filterDropdown']);
        add_action('restrict_manage_posts', fn ($type) => $type === 'shop_order' && $self->filterDropdown());
        add_filter('woocommerce_order_list_table_prepare_items_query_args', [$self, 'filterHpos']);
        add_action('pre_get_posts', [$self, 'filterLegacy']);
    }

    public function addColumn(array $columns): array
    {
        $out = [];
        foreach ($columns as $key => $label) {
            $out[$key] = $label;
            if ($key === 'order_status') {
                $out['invol'] = __('Document (Invol)', 'invol-for-woocommerce');
            }
        }

        return $out + ['invol' => __('Document (Invol)', 'invol-for-woocommerce')];
    }

    public function render($order): void
    {
        if (! $order instanceof WC_Order) {
            return;
        }
        $status = $order->get_meta('_invol_status');
        $colors = ['issued' => '#008a20', 'pending' => '#996800', 'retry' => '#996800', 'rejected' => '#b32d2e', 'error' => '#b32d2e'];
        if (! $status) {
            echo '<span style="color:#787c82">—</span>';
            if (current_user_can('edit_shop_orders')) {
                echo ' <a href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=invol_issue&order='.$order->get_id()), 'invol_issue_'.$order->get_id())).'">'.esc_html__('Issue', 'invol-for-woocommerce').'</a>';
            }

            return;
        }
        $label = $order->get_meta('_invol_label');
        $text = in_array($status, ['issued', 'pending'], true) && $label ? $label : ['retry' => __('Retrying soon', 'invol-for-woocommerce'), 'rejected' => __('Rejected', 'invol-for-woocommerce'), 'error' => __('Error', 'invol-for-woocommerce'), 'pending' => __('Waiting for MARK', 'invol-for-woocommerce')][$status] ?? $status;
        echo '<strong style="color:'.esc_attr($colors[$status] ?? '#1d2327').'" title="'.esc_attr((string) $order->get_meta('_invol_error')).'">'.esc_html($text).'</strong>';
        if ($mark = $order->get_meta('_invol_mark')) {
            echo '<br><small>MARK '.esc_html($mark).'</small>';
        }
        if ($order->get_meta('_invol_document_id') && in_array($status, ['issued', 'pending'], true)) {
            echo '<br><a target="_blank" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=invol_pdf&order='.$order->get_id()), 'invol_pdf_'.$order->get_id())).'">PDF</a>';
        }
        foreach ($order->get_refunds() as $refund) {
            if ($credit = $refund->get_meta('_invol_label')) {
                $pdf = wp_nonce_url(admin_url('admin-post.php?action=invol_pdf&order='.$order->get_id().'&refund='.$refund->get_id()), 'invol_pdf_'.$order->get_id());
                /* translators: %s: credit note series and number */
                echo '<br><small>'.esc_html(sprintf(__('Credit %s', 'invol-for-woocommerce'), $credit)).' · <a target="_blank" href="'.esc_url($pdf).'">PDF</a></small>';
            }
        }
    }

    public function bulkActions(array $actions): array
    {
        return $actions + ['invol_issue' => __('Issue document (Invol)', 'invol-for-woocommerce'), 'invol_credit' => __('Issue full credit note (Invol)', 'invol-for-woocommerce')];
    }

    /** Μαζικά στο παρασκήνιο (Action Scheduler): το idempotency του Invol εγγυάται ένα παραστατικό ανά παραγγελία. */
    public function handleBulk(string $redirect, string $action, array $ids): string
    {
        if (! in_array($action, ['invol_issue', 'invol_credit'], true) || ! current_user_can('edit_shop_orders')) {
            return $redirect;
        }
        $count = 0;
        foreach (array_map('absint', $ids) as $id) {
            $order = wc_get_order($id);
            $issued = $order && $order->get_meta('_invol_status') === 'issued';
            if ($action === 'invol_issue' && $order && ! in_array($order->get_meta('_invol_status'), ['issued', 'pending'], true)) {
                as_enqueue_async_action('invol_issue_order', [$id], 'invol');
                $count++;
            } elseif ($action === 'invol_credit' && $issued && (float) $order->get_remaining_refund_amount() > 0) {
                as_enqueue_async_action('invol_credit_order', [$id], 'invol');
                $count++;
            }
        }

        return add_query_arg(['invol_bulk' => $action, 'invol_count' => $count], $redirect);
    }

    public function bulkNotice(): void
    {
        $action = isset($_GET['invol_bulk']) ? sanitize_key(wp_unslash($_GET['invol_bulk'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- μόνο εμφάνιση μηνύματος
        if (! in_array($action, ['invol_issue', 'invol_credit'], true)) {
            return;
        }
        $count = absint($_GET['invol_count'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification
        $message = $action === 'invol_issue'
            /* translators: %d: number of orders */
            ? sprintf(_n('%d order queued for issuing in Invol.', '%d orders queued for issuing in Invol.', $count, 'invol-for-woocommerce'), $count)
            /* translators: %d: number of orders */
            : sprintf(_n('%d order queued for a credit note in Invol.', '%d orders queued for a credit note in Invol.', $count, 'invol-for-woocommerce'), $count);
        echo '<div class="notice notice-success is-dismissible"><p>'.esc_html($message).'</p></div>';
    }

    private static function filterValue(): string
    {
        $v = isset($_GET['invol_status']) ? sanitize_key(wp_unslash($_GET['invol_status'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- φίλτρο λίστας

        return in_array($v, ['none', 'issued', 'failed'], true) ? $v : '';
    }

    public function filterDropdown(): void
    {
        $v = self::filterValue();
        echo '<select name="invol_status"><option value="">'.esc_html__('All documents (Invol)', 'invol-for-woocommerce').'</option>';
        foreach (['none' => __('Without document', 'invol-for-woocommerce'), 'issued' => __('Issued', 'invol-for-woocommerce'), 'failed' => __('Rejected or error', 'invol-for-woocommerce')] as $key => $label) {
            echo '<option value="'.esc_attr($key).'"'.selected($v, $key, false).'>'.esc_html($label).'</option>';
        }
        echo '</select>';
    }

    private static function metaQuery(string $v): array
    {
        return match ($v) {
            'none' => [['key' => '_invol_status', 'compare' => 'NOT EXISTS']],
            'issued' => [['key' => '_invol_status', 'value' => ['issued', 'pending'], 'compare' => 'IN']],
            'failed' => [['key' => '_invol_status', 'value' => ['rejected', 'error', 'retry'], 'compare' => 'IN']],
        };
    }

    public function filterHpos(array $args): array
    {
        if ($v = self::filterValue()) {
            $args['meta_query'] = array_merge($args['meta_query'] ?? [], self::metaQuery($v)); // phpcs:ignore WordPress.DB.SlowDBQuery
        }

        return $args;
    }

    public function filterLegacy(WP_Query $query): void
    {
        if (is_admin() && $query->is_main_query() && $query->get('post_type') === 'shop_order' && ($v = self::filterValue())) {
            $query->set('meta_query', array_merge((array) $query->get('meta_query'), self::metaQuery($v))); // phpcs:ignore WordPress.DB.SlowDBQuery
        }
    }
}
