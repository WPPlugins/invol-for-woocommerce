<?php
/**
 * Κλήσεις στο δημόσιο API v1 του Invol (Bearer API key, Idempotency-Key σε κάθε POST).
 */

defined('ABSPATH') || exit;

class Invol_Client
{
    public function __construct(private string $base, private string $key) {}

    /** @return array{status:int, body:array|null, error:string|null} */
    public function post(string $path, array $body, string $idempotencyKey): array
    {
        return $this->request('POST', $path, $body, ['Idempotency-Key' => $idempotencyKey]);
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    /** PDF παραστατικού (bytes) ή null. */
    public function pdf(string $documentId, string $lang = 'el'): ?string
    {
        $res = wp_remote_get($this->url('/documents/'.rawurlencode($documentId).'/pdf'.($lang === 'en' ? '?lang=en' : '')), ['timeout' => 30, 'headers' => ['Authorization' => 'Bearer '.$this->key]]);
        if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
            return null;
        }

        return wp_remote_retrieve_body($res);
    }

    private function request(string $method, string $path, ?array $body = null, array $headers = []): array
    {
        $res = wp_remote_request($this->url($path), [
            'method' => $method,
            'timeout' => 45, // η έκδοση περιλαμβάνει τη διαβίβαση στην ΑΑΔΕ
            'headers' => array_merge(['Authorization' => 'Bearer '.$this->key, 'Accept' => 'application/json', 'Content-Type' => 'application/json'], $headers),
            'body' => $body !== null ? wp_json_encode($body) : null,
        ]);
        if (is_wp_error($res)) {
            return ['status' => 0, 'body' => null, 'error' => $res->get_error_message()];
        }
        $json = json_decode(wp_remote_retrieve_body($res), true);

        return ['status' => (int) wp_remote_retrieve_response_code($res), 'body' => is_array($json) ? $json : null, 'error' => null];
    }

    private function url(string $path): string
    {
        return rtrim($this->base, '/').'/api/v1'.$path;
    }
}
