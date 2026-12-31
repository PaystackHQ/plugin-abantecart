<?php

if ( !defined ( 'DIR_CORE' )) {
    header ( 'Location: static_pages/' );
}

class ControllerResponsesExtensionPaystackPayments extends AController{

    // these texts in the order history identify used references, so they must not change
    const PAID_COMMENT = 'Payment was successful, Transaction ID : ';
    const REVIEW_COMMENT = 'Payment under review, Transaction ID : ';

    private $lock_name = '';
    public $data = array();
    public function generate_code($length = 4){
      $characters = 'RS01234ABCD6789KTUVWLMNOPQEFGHIJ5XYZ';
      $charactersLength = strlen($characters);
      $randomString = '';
      for ($i = 0; $i < $length; $i++) {
          $randomString .= $characters[rand(0, $charactersLength - 1)];
      }
      return $randomString;
    }
    public function main(){

        $this->data['button_confirm'] = $this->language->get('button_confirm');
        $this->data['button_back'] = $this->language->get('button_back');

        if ($this->config->get('paystack_sandbox') == 'test') {
            $this->data['key'] = $this->config->get('paystack_tpk');
        }
        else {
            $this->data['key'] = $this->config->get('paystack_lpk');
        }

        if($this->config->get('embed_mode')) {
            $this->data['target_parent'] = 'target="_parent"';
        }

        $this->load->model('checkout/order');

        $this->refresh_order();
        $order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);

        $this->data['amount'] = $this->currency->format($order_info['total'], $order_info['currency'], $order_info['value'], FALSE);
        $this->data['amount_minor'] = $this->minor_amount($order_info);
        $this->data['country'] = $order_info['shipping_iso_code_2'];
        $this->data['currency'] = $order_info['currency'];
        $this->data['phone'] = $order_info['telephone'];
        $this->data['email'] = $order_info['email'];
        $this->data['city'] = $order_info['shipping_city'];
        $this->data['postal_code'] = $order_info['shipping_postcode'];
        $this->data['address'] = $order_info['shipping_address_1'];
        $this->data['form_callback'] = $this->html->getSecureURL('extension/paystack_payments/callback');
        $this->data['payment_window_error'] = $this->text('error_payment_window',
            'The payment window could not be loaded. Please check your connection and try again.');

        $this->data['txn_code'] = $this->generate_code().$this->session->data['order_id'].$this->generate_code();

        if (!isset($this->request->get['rt']) || $this->request->get['rt'] != 'checkout/guest_step_3') {
            $this->data['back'] = $this->html->getSecureURL('checkout/payment');
        } else {
            $this->data['back'] = $this->html->getSecureURL('checkout/guest_step_2');
        }

        $back = (!isset($this->request->get[ 'rt' ]) || $this->request->get[ 'rt' ] != 'checkout/guest_step_3')
            ? $this->html->getSecureURL('checkout/payment')
            : $this->html->getSecureURL('checkout/guest_step_2');

        $this->data[ 'back' ] = HtmlElementFactory::create(array( 'type' => 'button',
            'name' => 'back',
            'text' => $this->language->get('button_back'),
            'style' => 'button',
            'href' => $back ));
        // fast checkout has no earlier page, but data it left in the session says nothing about the 1.3 step pages
        if (!empty($this->session->data['fc']) && !$this->is_step_page()) {
            unset($this->data['back']);
        }

        $this->view->batchAssign( $this->data );
        $this->processTemplate('responses/paystack_payments.tpl');
    }

    function callback(){

        include_once 'verify.php';

        if ($this->request->is_GET()) {
            redirect($this->html->getURL('index/home'));
        }

        $txn_code = isset($this->request->post['txn_code']) ? $this->request->post['txn_code'] : '';
        // what main() builds: 4 characters from generate_code(), the order id, 4 more
        if (!is_string($txn_code) || !preg_match('/^[A-Z0-9]{4}([1-9]\d{0,9})[A-Z0-9]{4}\z/', $txn_code, $match)) {
            return $this->back_to_checkout();
        }
        $order_id = (int)$match[1];

        if ($this->config->get('paystack_sandbox') == 'test') {
            $prk =  $this->config->get('paystack_tsk');
        }
        else {
            $prk =  $this->config->get('paystack_lsk');
        }

        list($http_status, $verification) = verify_txn($txn_code,$prk);

        // anyone can send an unknown reference or an unpaid one, so these are not reported
        if (($http_status === 400 || $http_status === 404)
            && isset($verification->status) && $verification->status === false) {
            return $this->back_to_checkout();
        }
        $answered = $http_status === 200
            && isset($verification->status, $verification->data->status)
            && $verification->status === true
            && is_string($verification->data->status);
        if ($answered && $verification->data->status !== 'success') {
            return $this->back_to_checkout();
        }
        if (!$answered || !isset($verification->data->reference) || $verification->data->reference !== $txn_code) {
            $this->report_unverified($order_id, $txn_code, $http_status);
            return $this->back_to_checkout($order_id);
        }

        $this->load->model('checkout/order');
        if ($this->lock($order_id)) {
            $result = $this->apply_payment($order_id, $txn_code, $verification->data);
            $this->unlock();
        } else {
            // another request is working on this order
            $order_info = $this->model_checkout_order->getOrder($order_id);
            $status = $order_info ? (int)$order_info['order_status_id'] : 0;
            $result = $this->replay_result($order_id, $txn_code, $status);
            if ($result === 'refused') {
                $this->report(
                    'Paystack payment to check: '.$txn_code,
                    'Paystack reports a successful payment with reference '.$txn_code.'. Order '.$order_id.' was being processed by another request when it arrived, so check that the order is paid, and by which reference.'
                );
            }
        }

        if ($result === 'success') {
            $this->restore_order($order_id);
            $this->redirect_paid($order_id);
        } elseif ($result === 'home') {
            redirect($this->html->getURL('index/home'));
        }
        return $this->back_to_checkout($order_id);

    }

    // returns 'success', 'home' or 'refused'
    private function apply_payment($order_id, $txn_code, $payment){
        // loaded after the Paystack request so a change made meanwhile is seen
        $order_info = $this->model_checkout_order->getOrder($order_id);
        $status = $order_info ? (int)$order_info['order_status_id'] : 0;

        // settled before the amount check, as a paid order may have been edited since
        $replay = $this->replay_result($order_id, $txn_code, $status);
        if ($replay !== 'refused') {
            return $replay;
        }

        $mismatch = $this->mismatch_reason($order_info, $payment);
        if ($mismatch) {
            $this->report_refused($txn_code, 'order '.$order_id.' was not marked as paid: '.$mismatch);
            return 'refused';
        }
        if ($status !== 0 && (!$this->is_payable($status)
            || $this->has_history($order_id, self::PAID_COMMENT.'%', 'LIKE'))) {
            $this->report_refused($txn_code, 'order '.$order_id.' was not changed because of its current status.');
            return 'refused';
        }

        $paid_status = (int)$this->config->get('paystack_order_status_id');
        $comment = self::PAID_COMMENT.$txn_code;
        if ($status === 0) {
            $this->model_checkout_order->confirm($order_id, $paid_status, $comment);
        } else {
            $this->model_checkout_order->update($order_id, $paid_status, $comment);
        }

        // core can replace an unplaced order while it is being paid for
        $order_info = $this->model_checkout_order->getOrder($order_id);
        if (!$order_info || (int)$order_info['order_status_id'] === 0 || !$this->has_history($order_id, $comment)) {
            $this->report_refused($txn_code, 'order '.$order_id.' could not be marked as paid.');
            return 'refused';
        }
        $mismatch = $this->mismatch_reason($order_info, $payment);
        if ($mismatch) {
            $this->model_checkout_order->update($order_id, $this->review_status(), self::REVIEW_COMMENT.$txn_code);
            $this->report_refused($txn_code, 'order '.$order_id.' changed during payment and needs review: '.$mismatch
                .'. A confirmation email may already have been sent and stock may already have been reduced.');
            return 'refused';
        }

        // first, so that a restored session counts as the owner of the order
        $this->restore_order($order_id);
        $this->check_store_credit($order_id);
        return 'success';
    }

    // 'refused' unless this reference has already paid the order
    private function replay_result($order_id, $txn_code, $status){
        if ($status === 0
            || !$this->has_history($order_id, self::PAID_COMMENT.$txn_code)
            || $this->has_history($order_id, self::REVIEW_COMMENT.$txn_code)) {
            return 'refused';
        }
        $known = array(
            (int)$this->config->get('paystack_order_status_id'),
            (int)$this->config->get('config_order_status_id')
        );
        return in_array($status, $known, true) ? 'success' : 'home';
    }

    private function is_payable($status){
        return $status === 0
            || ($status === (int)$this->config->get('config_order_status_id')
                && $status !== (int)$this->config->get('paystack_order_status_id'));
    }

    // an unpaid status: failed, else the store default, else pending
    private function review_status(){
        $paid_status = (int)$this->config->get('paystack_order_status_id');
        $candidates = array(
            $this->order_status->getStatusByTextId('failed'),
            $this->config->get('config_order_status_id'),
            $this->order_status->getStatusByTextId('pending')
        );
        foreach ($candidates as $status) {
            if ((int)$status && (int)$status !== $paid_status) {
                return (int)$status;
            }
        }
    }

    private function lock($order_id){
        // lock names are shared by all the databases on a server
        $name = 'pstk_ac_'.md5(DB_DATABASE.'|'.DB_PREFIX.'|'.$order_id);
        try {
            $query = $this->db->query("SELECT GET_LOCK('".$name."', 10) AS acquired", true);
        } catch (Exception $e) {
            return true;
        }
        // no result or NULL means named locks are not usable here
        if (!$query || !isset($query->row['acquired'])) {
            return true;
        }
        if (!(int)$query->row['acquired']) {
            return false;
        }
        $this->lock_name = $name;
        // in case core ends the request while the lock is held
        register_shutdown_function(function () {
            $this->unlock();
        });
        return true;
    }

    private function unlock(){
        if ($this->lock_name) {
            $name = $this->lock_name;
            $this->lock_name = '';
            $this->db->query("SELECT RELEASE_LOCK('".$name."')", true);
        }
    }

    private function has_history($order_id, $comment, $operator = '='){
        $query = $this->db->query(
            "SELECT order_history_id FROM ".$this->db->table("order_history")."
            WHERE order_id = '".(int)$order_id."' AND comment ".$operator." '".$this->db->escape($comment)."'"
        );
        return $query->num_rows > 0;
    }

    // store credit is deducted by the page the buyer returns to, from their checkout session
    private function check_store_credit($order_id){
        if (isset($this->session->data['order_id']) && (int)$this->session->data['order_id'] === $order_id) {
            return;
        }
        $this->load->model('account/order');
        foreach ($this->model_account_order->getOrderTotals($order_id) as $total) {
            if ($total['type'] === 'balance') {
                $this->report(
                    'Check store credit on order '.$order_id,
                    'Order '.$order_id.' was paid through Paystack, but the store credit used on it may not have been deducted from the customer balance.'
                );
                return;
            }
        }
    }

    private function report($title, $message){
        $msg = new AMessage();
        // messages with the same title overwrite each other
        $msg->saveError($title, $message);
    }

    private function report_refused($txn_code, $outcome){
        $this->report(
            'Paystack payment not applied: '.$txn_code,
            'Paystack reports a successful payment with reference '.$txn_code.', but '.$outcome
        );
    }

    private function report_unverified($order_id, $txn_code, $http_status){
        $this->load->model('checkout/order');
        $order_info = $this->model_checkout_order->getOrder($order_id);
        if (!$order_info || !$this->is_payable((int)$order_info['order_status_id'])) {
            return;
        }

        // titled by order so that retries update one message
        $this->report(
            'Paystack payment could not be checked: order '.$order_id,
            'Paystack gave no usable answer ('.($http_status ? 'HTTP '.$http_status : 'no response').') for reference '.$txn_code.' of order '.$order_id.'. The buyer may have been charged, so check the reference in your Paystack dashboard.'
        );
    }

    private function mismatch_reason($order_info, $payment){
        if (!$order_info) {
            return 'the order does not exist';
        }
        // a test payment costs nothing, so it must not settle an order due another way or in a live store
        if ($this->is_test_payment($payment)) {
            if ($order_info['payment_method_key'] !== 'paystack_payments') {
                return 'it is a test payment and the order uses another payment method';
            }
            $store_id = $this->config->get('current_store_id') ?? $this->config->get('config_store_id');
            if ((int)$order_info['store_id'] !== (int)$store_id) {
                return 'it is a test payment and the order belongs to another store';
            }
        }

        $currency = isset($payment->currency) ? $payment->currency : '';
        if (!is_string($currency) || $currency === '' || strcasecmp($currency, (string)$order_info['currency']) !== 0) {
            return 'the payment currency does not match the order currency '.$order_info['currency'];
        }

        $amount = isset($payment->amount) ? $this->to_int($payment->amount) : null;
        $requested = isset($payment->requested_amount) ? $this->to_int($payment->requested_amount) : null;
        // amount is higher than requested_amount when the buyer pays the fees
        if ($amount !== null && $requested > 0 && $amount >= $requested) {
            $amount = $requested;
        }

        $expected = $this->minor_amount($order_info);
        if ($amount !== $expected) {
            return 'paid '.var_export($amount, true).', expected '.$expected.' (in the smallest currency unit)';
        }

        return '';
    }

    // Paystack's own answer first, as test keys can sit in the live fields
    private function is_test_payment($payment){
        return isset($payment->domain)
            ? $payment->domain === 'test'
            : $this->config->get('paystack_sandbox') == 'test';
    }

    private function to_int($value){
        return (is_int($value) || (is_string($value) && preg_match('/^\d+\z/', $value))) ? (int)$value : null;
    }

    private function minor_amount($order_info){
        return (int)round($this->currency->format($order_info['total'], $order_info['currency'], $order_info['value'], FALSE) * 100);
    }

    // the route as core reads it
    private function route(){
        if (isset($this->request->get['rt'])) {
            return (string)$this->request->get['rt'];
        }
        return isset($this->request->post['rt']) ? (string)$this->request->post['rt'] : '';
    }

    // the checkout pages of 1.3 outside fast checkout
    private function is_step_page(){
        return (bool)preg_match('#(^|/)checkout/(confirm|guest_step_3)(/|$)#', $this->route());
    }

    // Fast checkout renders this form before it saves the current cart and fees to the order.
    // The 1.3 step pages save first, and fast checkout data left in the session must not replace their order.
    // A direct request for the form only shows the saved order.
    private function refresh_order(){
        if ($this->is_step_page() || preg_match('#(^|/)extension/paystack_payments(/|$)#', $this->route())
            || empty($this->session->data['fc']) || empty($this->session->data['order_id'])) {
            return;
        }

        $fc = $this->session->data['fc'];
        $cart_class = get_class($this->cart);
        $this->registry->set('cart', new $cart_class($this->registry, $this->session->data['fc']));
        // saving an empty cart, or one still waiting for a shipping method, would spoil the order
        if (!$this->cart->hasProducts() || ($this->cart->hasShipping() && empty($fc['shipping_method']))) {
            return;
        }

        $order = new AOrder($this->registry, $this->session->data['order_id']);
        $order->buildOrderData($this->session->data['fc']);
        $order->saveOrder();
    }

    private function has_finalize(){
        return is_file(DIR_ROOT.'/storefront/controller/pages/checkout/finalize.php');
    }

    private function redirect_paid($order_id){
        // the next page acts on the session's order, and finalize fails it if unpaid
        $session_order_id = isset($this->session->data['order_id']) ? (int)$this->session->data['order_id'] : 0;
        if ($session_order_id && $session_order_id !== $order_id) {
            redirect($this->html->getURL('index/home'));
        }

        redirect($this->html->getSecureURL($this->has_finalize() ? 'checkout/finalize' : 'checkout/success'));
    }

    // $charged_order_id: an order the buyer may have paid for, which a new checkout must not reuse
    private function back_to_checkout($charged_order_id = 0){
        if ($charged_order_id && isset($this->session->data['order_id'])
            && (int)$this->session->data['order_id'] === $charged_order_id) {
            unset($this->session->data['order_id']);
            $this->session->data['paystack_order_id'] = $charged_order_id;
        }

        $text = $this->unconfirmed_text();

        // a "Buy now" purchase has its own cart, and the main cart may be empty
        $fc = isset($this->session->data['fc']) ? $this->session->data['fc'] : array();
        if (!empty($fc['single_checkout'])) {
            $this->session->data['error_warning'] = $text;
            $params = array('fc' => 1);
            if (isset($fc['product_key'], $fc['cart'][$fc['product_key']]) && count($fc['cart']) === 1) {
                $params['product_key'] = $fc['product_key'];
            }
            redirect($this->html->getSecureURL('checkout/fast_checkout', '&'.http_build_query($params)));
        }

        $this->session->data['error'] = $text;
        redirect($this->html->getSecureURL('checkout/cart'));
    }

    // gives the session back an order that back_to_checkout() took from it, now that it is paid
    private function restore_order($order_id){
        if (!isset($this->session->data['paystack_order_id'])
            || (int)$this->session->data['paystack_order_id'] !== $order_id) {
            return;
        }
        unset($this->session->data['paystack_order_id']);
        if (empty($this->session->data['order_id'])) {
            $this->session->data['order_id'] = $order_id;
        }
        $text = $this->unconfirmed_text();
        foreach (array('error', 'error_warning') as $key) {
            if (isset($this->session->data[$key]) && $this->session->data[$key] === $text) {
                unset($this->session->data[$key]);
            }
        }
    }

    private function unconfirmed_text(){
        return $this->text('error_payment_unconfirmed',
            'We could not confirm your payment. If you were charged, please contact us before paying again.');
    }

    // a language cache from before an upgrade returns the key itself
    private function text($key, $fallback){
        $this->loadLanguage('paystack_payments/paystack_payments');
        $text = $this->language->get($key);
        return (!$text || $text === $key) ? $fallback : $text;
    }

}
