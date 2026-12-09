<?php
/**
 * Ανέβασμα του PDF του παραστατικού στην παραγγελία του Skroutz Marketplace (Smart Cart Merchants API).
 * Τιμολόγιο/απόδειξη → /invoices, πιστωτικό → /credit_invoices. Ένα αρχείο ανά παραγγελία· νέο ανέβασμα το αντικαθιστά.
 */

defined('ABSPATH') || exit;

class Invol_Skroutz
{
    private const API = 'https://api.skroutz.gr/merchants/ecommerce/orders/';

    private const GROUP = 'invol';

    public static function register(): void
    {
        add_action('invol_document_issued', [self::class, 'onIssued'], 10, 2);
        add_action('invol_skroutz_upload', [self::class, 'upload'], 10, 2);
    }

    public static function settingsFields(): array
    {
        return [
            ['type' => 'title', 'title' => __('Skroutz Marketplace', 'invol-for-woocommerce'), 'id' => 'invol_skroutz',
                'desc' => __('Uploads the document PDF to the Skroutz order once it is issued. Create the API token in the Skroutz merchant panel (Skroutz Marketplace settings).', 'invol-for-woocommerce')],
            ['type' => 'password', 'id' => 'invol_skroutz_token', 'title' => __('Skroutz API token', 'invol-for-woocommerce')],
            ['type' => 'text', 'id' => 'invol_skroutz_meta', 'title' => __('Order meta key with the Skroutz order code', 'invol-for-woocommerce'),
                'desc_tip' => __('Set by the plugin that imports Skroutz orders into WooCommerce, e.g. _skroutz_order_code. Orders without it are skipped.', 'invol-for-woocommerce')],
            ['type' => 'sectionend', 'id' => 'invol_skroutz'],
        ];
    }

    /** Κωδικός παραγγελίας Skroutz (από το meta key της ρύθμισης). */
    public static function code(WC_Order $order): string
    {
        $key = trim((string) get_option('invol_skroutz_meta', ''));

        return $key === '' ? '' : trim((string) $order->get_meta($key));
    }

    public static function onIssued($target, string $status): void
    {
        $order = $target instanceof WC_Order_Refund ? wc_get_order($target->get_parent_id()) : $target;
        // μόνο με MARK (τελικό PDF) και μία φορά ανά παραστατικό
        if ($status !== 'issued' || ! $order instanceof WC_Order || ! get_option('invol_skroutz_token') || self::code($order) === '' || $target->get_meta('_invol_skroutz')) {
            return;
        }
        as_enqueue_async_action('invol_skroutz_upload', [$order->get_id(), $target instanceof WC_Order_Refund ? $target->get_id() : 0], self::GROUP);
    }

    public static function upload(int $orderId, int $refundId = 0): void
    {
        $order = wc_get_order($orderId);
        $target = $refundId ? wc_get_order($refundId) : $order;
        $token = (string) get_option('invol_skroutz_token', '');
        if (! $order instanceof WC_Order || ! $target || $token === '' || ($code = self::code($order)) === '' || $target->get_meta('_invol_skroutz')
            || ! ($pdf = Invol_Plugin::instance()->client()?->pdf((string) $target->get_meta('_invol_document_id')))) {
            return;
        }
        $field = $refundId ? 'credit_invoice_file' : 'invoice_file';
        $boundary = wp_generate_password(24, false);
        $name = sanitize_file_name($target->get_meta('_invol_label') ?: 'invoice').'.pdf';
        $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$field}\"; filename=\"{$name}\"\r\nContent-Type: application/pdf\r\n\r\n{$pdf}\r\n--{$boundary}--\r\n";
        $res = wp_remote_post(self::API.rawurlencode($code).($refundId ? '/credit_invoices' : '/invoices'), [
            'timeout' => 30,
            'headers' => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/vnd.skroutz+json; version=3.0', 'Content-Type' => 'multipart/form-data; boundary='.$boundary],
            'body' => $body,
        ]);
        $http = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);

        if ($http >= 200 && $http < 300) {
            $target->update_meta_data('_invol_skroutz', 1);
            $target->save();
            /* translators: %s: Skroutz order code */
            $order->add_order_note(sprintf(__('Skroutz: document uploaded to order %s.', 'invol-for-woocommerce'), $code));

            return;
        }
        // Σφάλμα δικτύου/διακομιστή: έως 3 επαναλήψεις ανά 15'
        $tries = (int) $target->get_meta('_invol_skroutz_tries') + 1;
        $target->update_meta_data('_invol_skroutz_tries', $tries);
        $target->save();
        if (($http === 0 || $http >= 500 || $http === 429) && $tries < 4) {
            as_schedule_single_action(time() + 15 * MINUTE_IN_SECONDS, 'invol_skroutz_upload', [$orderId, $refundId], self::GROUP);

            return;
        }
        $err = is_wp_error($res) ? $res->get_error_message() : (json_decode((string) wp_remote_retrieve_body($res), true)['errors'][0]['messages'][0] ?? 'HTTP '.$http);
        /* translators: 1: Skroutz order code, 2: error message */
        $order->add_order_note(sprintf(__('Skroutz: document not uploaded to order %1$s. %2$s', 'invol-for-woocommerce'), $code, $err));
    }
}
