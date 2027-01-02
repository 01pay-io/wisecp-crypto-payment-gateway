<?php
/**
 * 01Pay for WISECP: crypto payments.
 *
 * area() opens a checkout and gives the client the "Pay" button. callback() answers two callers: the signed webhook
 * and the client coming back. Both only make the module read the checkout from the 01Pay API; "successful" is
 * reported only when 01Pay itself says it is paid, for this WISECP checkout and its full amount.
 */
require_once __DIR__ . '/lib/OnePayLite.php';
require_once __DIR__ . '/lib/OnePayOrder.php';

class OnePay extends PaymentGatewayModule
{
    public function __construct()
    {
        $this->name = __CLASS__;
        parent::__construct();
    }

    private function opt($k, $default = '')
    {
        $v = trim((string) ($this->config['settings'][$k] ?? ''));

        return $v === '' ? $default : $v;
    }

    private function text($k) { return (string) ($this->lang[$k] ?? $k); }
    private function api() { return new OnePay_Lite($this->opt('base_url', OnePay_Order::URL), $this->opt('api_key')); }

    /** WISECP hands over the currency as its own number, its code or its row, depending on the version. */
    private function code($c)
    {
        if (is_numeric($c)) {
            $c = $this->currency($c);
        }

        return strtoupper((string) (is_array($c) ? ($c['code'] ?? '') : $c));
    }

    private function note($what, $id, $message)
    {
        if (is_callable(['Modules', 'save_log'])) {
            Modules::save_log('Payment', $this->name, $what, ['checkout' => $id], $message);
        }
    }

    public function config_fields()
    {
        // A new installation gets a prefix of its own: a reinstalled system, or another one on the same account, repeats the numbers.
        $prefix = $this->opt('order_prefix', 'wise-');
        if ($prefix === 'wise-' && $this->opt('api_key') === '') {
            $prefix = 'wise-' . bin2hex(random_bytes(3)) . '-';
        }
        $out = [];
        foreach (['base_url' => ['text', OnePay_Order::URL], 'api_key' => ['password', ''], 'webhook_secret' => ['password', ''], 'usd_rate' => ['text', ''], 'order_prefix' => ['text', 'wise-']] as $k => $d) {
            $t = str_replace('_', '-', $k);
            $out[$k] = ['name' => $this->text($t), 'description' => $this->text($t . '-desc'), 'type' => $d[0], 'value' => $k === 'order_prefix' ? $prefix : $this->opt($k, $d[1])];
        }

        return $out;
    }

    public function area($params = [])
    {
        $id = (int) ($params['checkout_id'] ?? $this->checkout_id);
        $total = round((float) ($params['amount'] ?? 0), 2);
        $currency = $this->code($params['currency'] ?? '');
        try {
            $c = $this->checkout($id, $total, $currency);
        } catch (Exception $e) {
            $this->note('area', $id, $e->getMessage());

            return '<div class="red-info">' . htmlspecialchars($this->text('start-failed'), ENT_QUOTES, 'UTF-8') . '</div>';
        }

        return '<a class="btn lbtn green" href="' . htmlspecialchars($c['pay_url'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($this->text('pay-button'), ENT_QUOTES, 'UTF-8') . '</a>';
    }

    /** The checkout of this payment. The API returns the same one for the same order id, with its present status. */
    private function checkout($id, $total, $currency)
    {
        $price = OnePay_Order::price($total, $currency, $this->opt('usd_rate'));
        if ($price === null) {
            throw new RuntimeException('No rate for ' . $currency . '.');
        }
        // The callback runs without a session: the checkout, its amount and currency travel in the address, signed.
        $q = $this->sealed($id, $total, $currency);

        return OnePay_Order::open($this->api(), $this->opt('order_prefix', 'wise-'), $id, $total, $price, [
            'description' => 'Payment #' . $id,
            'success_url' => $this->link($this->links['callback'], $q + ['back' => 1]),
            'cancel_url' => $this->link($this->links['callback'], $q + ['back' => 1]),
            'callback_url' => $this->link($this->links['callback'], $q),
        ]);
    }

    private function link($url, array $q)
    {
        return $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($q);
    }

    private function seal($id, $cents, $currency)
    {
        return hash_hmac('sha256', 'wisecp:' . $id . ':' . $cents . ':' . $currency, $this->opt('api_key'));
    }

    private function sealed($id, $total, $currency)
    {
        $cents = (int) round($total * 100);

        return ['op_id' => $id, 'op_sum' => $cents, 'op_cur' => $currency, 'op_sig' => $this->seal($id, $cents, $currency)];
    }

    public function callback()
    {
        $id = (int) ($_GET['op_id'] ?? 0);
        $cents = (int) ($_GET['op_sum'] ?? 0);
        $currency = (string) ($_GET['op_cur'] ?? '');
        if ($id < 1 || !hash_equals($this->seal($id, $cents, $currency), (string) ($_GET['op_sig'] ?? ''))) {
            return $this->refuse(400, 'Bad address');
        }
        $checkout = $this->get_checkout($id);
        if (!$checkout) {
            return $this->refuse(200, 'No such checkout');
        }
        $this->set_checkout($checkout);
        $back = !empty($_GET['back']);
        if (!$back && ($checkout['status'] ?? '') === 'paid') {
            return $this->refuse(200, 'Already paid'); // a repeated webhook
        }
        try {
            if ($back) {
                $c = $this->checkout($id, $cents / 100, $currency);
            } else {
                list($ev, $code) = OnePay_Order::webhook($this->opt('webhook_secret'));
                if (!$ev) {
                    return $this->refuse($code, 'Bad signature');
                }
                $chk = (string) ($ev['data']['checkout_id'] ?? '');
                $c = $chk === '' || $ev['type'] !== 'invoice.paid' ? null : $this->api()->getCheckout($chk); // never trust the webhook body alone
            }
        } catch (Exception $e) {
            $this->note('callback', $id, $e->getMessage());

            return $back ? $this->waiting($id) : $this->refuse($e->getCode() === 404 ? 200 : 502, 'Retry');
        }
        if (!$c || !OnePay_Order::pays($c, $this->opt('order_prefix', 'wise-'), $id, $cents / 100, $currency, $this->opt('usd_rate'))) {
            return $back ? $this->waiting($id) : $this->refuse(200, 'Not paid');
        }
        $r = [
            'status' => 'successful',
            'checkout_id' => $id,
            'paid' => ['amount' => $cents / 100, 'currency' => $currency],
            'message' => ['Transaction ID' => OnePay_Order::txid($c), 'Payment' => OnePay_Order::summary($c)],
        ];
        if (!$back) {
            $r['callback_message'] = 'OK';
        }

        return $r;
    }

    private function waiting($id)
    {
        return ['status' => 'pending', 'checkout_id' => $id, 'message' => ['01Pay' => $this->text('waiting')]];
    }

    private function refuse($code, $why)
    {
        http_response_code($code);
        $this->error = $why;

        return ['status' => 'error', 'message' => $why, 'callback_message' => $why];
    }
}
