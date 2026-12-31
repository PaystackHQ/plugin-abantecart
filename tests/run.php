<?php
// php tests/run.php

if (PHP_SAPI !== 'cli') {
    exit;
}

$mode = isset($argv[1]) ? $argv[1] : '';

// A keep-alive HTTP/1.1 server on the loopback interface, for one connection.
if ($mode === 'serve') {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    echo stream_socket_get_name($server, false), "\n";
    $client = stream_socket_accept($server, 10);
    stream_set_timeout($client, 2);
    $buffer = '';
    $requests = [];
    while ($client && ($chunk = fread($client, 8192)) !== false && $chunk !== '') {
        $buffer .= $chunk;
        while (($end = strpos($buffer, "\r\n\r\n")) !== false) {
            $request = substr($buffer, 0, $end);
            $buffer = substr($buffer, $end + 4);
            $requests[] = explode("\r\n", $request);
            $first = count($requests) === 1;
            $body = $first ? '{"status":false,"message":"Transaction reference not found"}' : '<html>400 Bad Request</html>';
            fwrite($client, 'HTTP/1.1 '.($first ? '404 Not Found' : '400 Bad Request')
                ."\r\nContent-Length: ".strlen($body)."\r\n\r\n".$body);
            if (stripos("\r\n".$request."\r\n", "\r\nConnection: close\r\n") !== false) {
                break 2;
            }
        }
    }
    fclose($client);
    echo json_encode($requests);
    exit;
}

error_reporting(E_ALL);
set_error_handler(function ($level, $message, $file, $line) {
    // leaves @-suppressed warnings alone
    if (!(error_reporting() & $level)) {
        return false;
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

$extension = dirname(__DIR__).'/code/extensions/paystack_payments';

define('DIR_CORE', __DIR__);
define('DIR_ROOT', sys_get_temp_dir().'/paystack-test-'.getmypid());
define('DB_DATABASE', 'shop');
define('DB_PREFIX', 'ac_');
$finalize = DIR_ROOT.'/storefront/controller/pages/checkout/finalize.php';

const REF = 'ABCD5WXYZ';
const OTHER_REF = 'EFGH5STUV';
const PAID = 'Payment was successful, Transaction ID : ';
const REVIEW = 'Payment under review, Transaction ID : ';
const TEXT = 'We could not confirm your payment. If you were charged, please contact us before paying again.';

// order of the calls that matter
$events = [];
// named locks held on the pretend database server
$held = [];
$heldAtRedirect = 0;

class Redirected extends Exception
{
}

function redirect($url)
{
    global $events, $held, $heldAtRedirect;
    $events[] = 'redirect';
    $heldAtRedirect += count($held);
    throw new Redirected($url);
}

class FakeHttps implements IteratorAggregate
{
    public $context;
    public static $payments = [];
    public static $down = false;
    public static $requests = [];
    public static $during = null;
    // [status code, raw body] sent instead of the normal answer
    public static $answer = null;
    public static $statusLines = null;
    private $body = '';
    private $status = 200;

    public function stream_open($url)
    {
        $options = stream_context_get_options($this->context);
        self::$requests[] = [
            'url' => $url,
            'header' => implode("\n", $options['http']['header']),
            'http' => $options['http'],
            'ssl' => $options['ssl'],
        ];
        if (self::$down) {
            return false;
        }
        $reference = rawurldecode(basename($url));
        if (self::$answer) {
            list($this->status, $this->body) = self::$answer;
        } elseif (isset(self::$payments[$reference])) {
            $this->body = json_encode(['status' => true, 'data' => self::$payments[$reference]]);
        } else {
            $this->status = 404;
            $this->body = json_encode(['status' => false, 'message' => 'Transaction reference not found']);
        }
        return true;
    }

    // stands in for the response header list of the real http wrapper
    public function getIterator(): Traversable
    {
        $lines = self::$statusLines ?: ['HTTP/1.1 '.$this->status.' X'];
        return new ArrayIterator(array_merge($lines, ['Content-Type: application/json']));
    }

    public function stream_read($length)
    {
        $chunk = (string)substr($this->body, 0, $length);
        $this->body = (string)substr($this->body, strlen($chunk));
        return $chunk;
    }

    // runs once the answer has been read; PHP refuses the same URL while it is being opened
    public function stream_close()
    {
        if (self::$during) {
            $during = self::$during;
            self::$during = null;
            $during();
        }
    }

    public function stream_eof()
    {
        return $this->body === '';
    }

    public function stream_stat()
    {
        return [];
    }

    public function stream_set_option()
    {
        return false;
    }
}

class Registry
{
    private $items = [];

    public function get($key)
    {
        return $this->items[$key];
    }

    public function set($key, $value)
    {
        $this->items[$key] = $value;
    }
}

class AController
{
    protected $registry;

    public function __construct($registry)
    {
        $this->registry = $registry;
    }

    public function __get($key)
    {
        return $this->registry->get($key);
    }

    public function loadLanguage($rt)
    {
    }

    public function processTemplate($template)
    {
    }
}

class Config
{
    public $values = [
        'paystack_sandbox' => 'test',
        'paystack_tsk' => 'sk_test_x',
        'paystack_tpk' => 'pk_test_x',
        'paystack_lsk' => 'sk_live_x',
        'paystack_lpk' => 'pk_live_x',
        'paystack_order_status_id' => '2',
        'config_order_status_id' => '1',
    ];

    public function get($key)
    {
        return isset($this->values[$key]) ? $this->values[$key] : null;
    }
}

class Request
{
    public $get = [];
    public $post = [];
    public $method = 'POST';

    public function is_GET()
    {
        return $this->method === 'GET';
    }
}

class Session
{
    public $data = [];
}

class Loader
{
    public function model($route)
    {
    }

    public function library($name)
    {
    }
}

class Language
{
    public $texts = ['button_confirm' => 'Confirm Order'];

    public function get($key)
    {
        return isset($this->texts[$key]) ? $this->texts[$key] : $key;
    }
}

class Html
{
    public function getURL($route)
    {
        return $route;
    }

    public function getSecureURL($route, $params = '')
    {
        return $route.$params;
    }
}

class View
{
    public $data = [];

    public function batchAssign($data)
    {
        $this->data = $data;
    }
}

class Currency
{
    public function format($number, $currency, $value, $format)
    {
        return number_format(round(abs($number * ($value ?: 1)), 2), 2, '.', '');
    }
}

// ids that differ from core's, so that none can be assumed
class OrderStatus
{
    public $ids = ['pending' => 21, 'failed' => 20];

    public function getStatusByTextId($textId)
    {
        return isset($this->ids[$textId]) ? $this->ids[$textId] : null;
    }
}

class Db
{
    private $orders;
    // 'ok', or how GET_LOCK fails: 'null', 'false', 'throw'
    public $locks = 'ok';
    public $onLock = null;
    public $lockNames = [];

    public function __construct($orders)
    {
        $this->orders = $orders;
    }

    public function table($name)
    {
        return 'ac_'.$name;
    }

    public function escape($value)
    {
        return addslashes($value);
    }

    public function query($sql, $noexcept = false)
    {
        global $events, $held;
        if (preg_match("/^SELECT GET_LOCK\('([^']+)', 10\) AS acquired$/", $sql, $match)) {
            $this->lockNames[] = $match[1];
            if ($this->locks === 'throw') {
                throw new Exception('no GET_LOCK here');
            }
            if ($this->locks === 'false') {
                return false;
            }
            if ($this->locks === 'null') {
                return (object)['row' => ['acquired' => null]];
            }
            if (isset($held[$match[1]])) {
                return (object)['row' => ['acquired' => '0']];
            }
            if ($this->onLock) {
                $onLock = $this->onLock;
                $this->onLock = null;
                $onLock();
            }
            $held[$match[1]] = true;
            $events[] = 'lock';
            return (object)['row' => ['acquired' => '1']];
        }
        if (preg_match("/^SELECT RELEASE_LOCK\('([^']+)'\)$/", $sql, $match)) {
            unset($held[$match[1]]);
            $events[] = 'release';
            return (object)['row' => []];
        }

        $string = "'((?:[^'\\\\]|\\\\.)*)'";
        if (!preg_match("/FROM ac_order_history\s+WHERE order_id = '(\d+)' AND comment (=|LIKE) $string$/s", $sql, $match)) {
            throw new Exception('SQL error: '.$sql);
        }
        $comment = stripslashes($match[3]);
        $pattern = $match[2] === 'LIKE'
            ? '/^'.str_replace(['%', '_'], ['.*', '.'], preg_quote($comment, '/')).'$/s'
            : '/^'.preg_quote($comment, '/').'$/s';
        $rows = array_filter($this->orders->history, function ($row) use ($match, $pattern) {
            return $row[0] === (int)$match[1] && preg_match($pattern, $row[1]);
        });
        return (object)['num_rows' => count($rows)];
    }
}

class Orders
{
    public $rows = [];
    public $calls = [];
    public $history = [];
    public $totals = [];
    public $beforeConfirm = null;
    public $afterConfirm = null;
    public $confirmFails = false;

    public function add($id, $total, $status = 0, $currency = 'NGN', $value = 1)
    {
        $this->rows[$id] = [
            'order_id' => (string)$id,
            'total' => (string)$total,
            'currency' => $currency,
            'value' => (string)$value,
            'order_status_id' => (string)$status,
            'payment_method_key' => 'paystack_payments',
            'store_id' => '0',
            'shipping_iso_code_2' => 'NG',
            'telephone' => '0800',
            'email' => 'buyer@example.com',
            'shipping_city' => 'Lagos',
            'shipping_postcode' => '1000',
            'shipping_address_1' => '1 Street',
        ];
    }

    public function status($id)
    {
        return $this->rows[$id]['order_status_id'];
    }

    public function getOrder($id)
    {
        global $events;
        $events[] = 'getOrder';
        return isset($this->rows[(int)$id]) ? $this->rows[(int)$id] : false;
    }

    public function confirm($id, $status, $comment = '')
    {
        global $events;
        $events[] = 'confirm';
        $this->run('beforeConfirm');
        if (!$this->confirmFails && isset($this->rows[$id]) && (int)$this->rows[$id]['order_status_id'] === 0) {
            $this->rows[$id]['order_status_id'] = (string)$status;
            $this->calls[] = ['confirm', $id, $status, $comment];
            $this->history[] = [(int)$id, $comment];
        }
        $this->run('afterConfirm');
    }

    public function update($id, $status, $comment = '')
    {
        global $events;
        $events[] = 'update';
        if (isset($this->rows[$id]) && (int)$this->rows[$id]['order_status_id'] > 0) {
            $this->rows[$id]['order_status_id'] = (string)$status;
            $this->calls[] = ['update', $id, $status, $comment];
            $this->history[] = [(int)$id, $comment];
        }
    }

    public function getOrderTotals($id)
    {
        return isset($this->totals[$id]) ? $this->totals[$id] : [];
    }

    private function run($hook)
    {
        if ($this->$hook) {
            $callback = $this->$hook;
            $this->$hook = null;
            $callback();
        }
    }
}

class ACart
{
    private $data;

    public function __construct($registry, $data = [])
    {
        $this->data = $data;
    }

    public function hasProducts()
    {
        return !empty($this->data['cart']);
    }

    public function hasShipping()
    {
        return !empty($this->data['needs_shipping']);
    }
}

class AOrder
{
    public static $saved = [];
    private $registry;
    private $id;
    private $data;

    public function __construct($registry, $id)
    {
        $this->registry = $registry;
        $this->id = (int)$id;
    }

    public function buildOrderData($data)
    {
        $this->data = $data;
    }

    public function saveOrder()
    {
        self::$saved[] = $this->id;
        $this->registry->get('model_checkout_order')->rows[$this->id]['total'] = $this->data['total'];
        return $this->id;
    }
}

class AMessage
{
    public static $errors = [];

    public function saveError($title, $message)
    {
        // core keeps one message per title
        self::$errors[$title] = $title.' | '.$message;
    }
}

class HtmlElementFactory
{
    public static function create($data)
    {
        return (object)($data + ['text' => '', 'href' => '']);
    }
}

require $extension.'/storefront/controller/responses/extension/paystack_payments.php';
require_once $extension.'/storefront/controller/responses/extension/verify.php';

function store()
{
    global $events, $held, $heldAtRedirect;
    $events = [];
    $held = [];
    $heldAtRedirect = 0;
    FakeHttps::$payments = [];
    FakeHttps::$requests = [];
    FakeHttps::$down = false;
    FakeHttps::$during = null;
    FakeHttps::$answer = null;
    FakeHttps::$statusLines = null;
    AMessage::$errors = [];
    AOrder::$saved = [];

    $registry = new Registry();
    $orders = new Orders();
    foreach ([
        'config' => new Config(),
        'request' => new Request(),
        'session' => new Session(),
        'load' => new Loader(),
        'language' => new Language(),
        'html' => new Html(),
        'view' => new View(),
        'currency' => new Currency(),
        'order_status' => new OrderStatus(),
        'model_checkout_order' => $orders,
        'model_account_order' => $orders,
        'db' => new Db($orders),
        'cart' => new ACart($registry),
    ] as $key => $item) {
        $registry->set($key, $item);
    }
    return $registry;
}

// the same shop seen by another request
function another($registry)
{
    $other = clone $registry;
    $other->set('request', new Request());
    $other->set('session', new Session());
    return $other;
}

function orders($registry)
{
    return $registry->get('model_checkout_order');
}

function session($registry)
{
    return $registry->get('session')->data;
}

function paid($reference, $amount, $extra = [])
{
    FakeHttps::$payments[$reference] = $extra + [
        'status' => 'success',
        'reference' => $reference,
        'amount' => $amount,
        'currency' => 'NGN',
    ];
}

function send($registry, $post)
{
    $registry->get('request')->post = $post;
    try {
        (new ControllerResponsesExtensionPaystackPayments($registry))->callback();
    } catch (Redirected $e) {
        return $e->getMessage();
    }
    return null;
}

function pay($registry, $reference = REF)
{
    return send($registry, ['txn_code' => $reference]);
}

function same($expected, $actual, $label)
{
    global $failures, $checks;
    $checks++;
    if ($expected !== $actual) {
        $failures++;
        echo "FAIL $label: expected ".var_export($expected, true).', got '.var_export($actual, true)."\n";
    }
}

function untouched($registry, $label)
{
    same([], orders($registry)->calls, "$label: no order change");
}

function messages()
{
    return array_keys(AMessage::$errors);
}

// a shop with order 5 open in the buyer's checkout session
function shop($total = '50000.0000', $status = 0)
{
    $s = store();
    orders($s)->add(5, $total, $status);
    $s->get('session')->data['order_id'] = 5;
    return $s;
}

$failures = 0;
$checks = 0;

if ($mode === 'shutdown') {
    stream_wrapper_unregister('https');
    stream_wrapper_register('https', 'FakeHttps');
    $s = shop();
    paid(REF, 5000000);
    orders($s)->afterConfirm = function () {
        // registered after the controller's own handler, so it runs after it
        register_shutdown_function(function () {
            global $held;
            echo $held ? 'held' : 'released';
        });
        exit;
    };
    pay($s);
    exit;
}

mkdir(dirname($finalize), 0700, true);

// the request as PHP's own http wrapper sends it
$process = proc_open([PHP_BINARY, __FILE__, 'serve'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$address = trim(fgets($pipes[1]));
list($code, $body) = paystack_get('http://'.$address.'/transaction/verify/'.REF, 'sk_test_x');
$requests = json_decode(stream_get_contents($pipes[1]), true);
proc_terminate($process);
proc_close($process);
same(404, $code, 'real http: status');
same(false, isset($body->status) ? $body->status : null, 'real http: body is the JSON alone');
same(1, count($requests), 'real http: one request');
same('GET /transaction/verify/'.REF.' HTTP/1.1', $requests[0][0], 'real http: request line');
same(
    ['Authorization: Bearer sk_test_x', 'Connection: close', 'User-Agent: Paystack-AbanteCart'],
    array_values(preg_grep('/^Host:/i', array_slice($requests[0], 1), PREG_GREP_INVERT)),
    'real http: headers'
);

stream_wrapper_unregister('https');
stream_wrapper_register('https', 'FakeHttps');

foreach ([true, false] as $hasFinalize) {
    $hasFinalize ? touch($finalize) : @unlink($finalize);
    clearstatcache();
    $done = $hasFinalize ? 'checkout/finalize' : 'checkout/success';
    $on = $hasFinalize ? 'with finalize' : 'without finalize';

    $s = shop();
    paid(REF, 5000000);
    same($done, pay($s), "honest payment $on: target");
    same([['confirm', 5, 2, PAID.REF]], orders($s)->calls, "honest payment $on: confirmed");
    same([], messages(), "honest payment $on: no message");
    same(5, session($s)['order_id'], "honest payment $on: session kept");
    same(['lock', 'getOrder', 'confirm', 'getOrder', 'release', 'redirect'], $events, "honest payment $on: call order");
    same('https://api.paystack.co/transaction/verify/'.REF, FakeHttps::$requests[0]['url'], 'verify url');
    same(true, strpos(FakeHttps::$requests[0]['header'], 'Bearer sk_test_x') !== false, 'test secret key sent');
    same(true, FakeHttps::$requests[0]['ssl']['verify_peer'], 'certificate checked');
    same(false, isset(FakeHttps::$requests[0]['ssl']['verify_peer_name']), 'host name check left on');
    same('pstk_ac_'.md5(DB_DATABASE.'|'.DB_PREFIX.'|5'), $s->get('db')->lockNames[0], 'lock name');
    same(true, strlen($s->get('db')->lockNames[0]) <= 64, 'lock name length');

    same($done, pay($s), "replay $on: target");
    same(1, count(orders($s)->calls), "replay $on: paid order not changed again");
    same([], messages(), "replay $on: no message");
    same(0, $heldAtRedirect, "no lock held at a redirect $on");
}
touch($finalize);
clearstatcache();

$s = shop();
$s->get('config')->values['paystack_sandbox'] = 'live';
paid(REF, 5000000);
pay($s);
same(true, strpos(FakeHttps::$requests[0]['header'], 'Bearer sk_live_x') !== false, 'live secret key sent');

function refused($label, $amount, $extra = [], $total = '50000.0000')
{
    $s = shop($total);
    paid(REF, $amount, $extra);
    same('checkout/cart', pay($s), "$label: target");
    untouched($s, $label);
    same(['Paystack payment not applied: '.REF], messages(), "$label: merchant told");
    same(TEXT, session($s)['error'] ?? null, "$label: buyer gets fixed text");
    same(false, isset(session($s)['order_id']), "$label: order leaves the session");
}

refused('amount differs', 100);
refused('wrong currency', 5000000, ['currency' => 'GHS']);
refused('empty currency', 5000000, ['currency' => '']);
refused('missing currency', 5000000, ['currency' => null]);
refused('requested_amount above amount', 100, ['requested_amount' => 5000000]);
refused('requested_amount below order total', 5000000, ['requested_amount' => 100]);
refused('missing amount', null, ['requested_amount' => 0], '0.0000');
refused('amount not an integer', '5000000.5');

// a test payment only settles an order placed with Paystack; a live one is real money whatever the order says
foreach ([['bank_transfer', 0], ['bank_transfer', 1], ['', 1]] as [$method, $status]) {
    foreach (['test', 'live'] as $keys) {
        $label = "$keys payment, order method '$method', status $status";
        $s = shop('50000.0000', $status);
        orders($s)->rows[5]['payment_method_key'] = $method;
        $s->get('config')->values['paystack_sandbox'] = $keys;
        paid(REF, 5000000);
        $target = pay($s);
        if ($keys === 'live') {
            same('2', orders($s)->status(5), "$label: paid");
            continue;
        }
        same('checkout/cart', $target, "$label: target");
        untouched($s, $label);
        same(['Paystack payment not applied: '.REF], messages(), "$label: merchant told");
    }
}

// [mode, domain, order method, order store, current store, paid?]
foreach ([
    ['live', 'test', 'bank_transfer', 0, null, false],
    ['live', 'test', 'paystack_payments', 0, null, true],
    ['test', 'live', 'bank_transfer', 0, null, true],
    ['live', 'live', 'bank_transfer', 0, null, true],
    ['test', 'test', 'paystack_payments', 0, 1, false],
    ['test', 'test', 'paystack_payments', 1, 1, true],
    ['live', 'live', 'paystack_payments', 0, 1, true],
] as [$keys, $domain, $method, $orderStore, $store, $isPaid]) {
    $label = "$keys mode, $domain payment, method $method, order store $orderStore, current store ".var_export($store, true);
    $s = shop();
    orders($s)->rows[5]['payment_method_key'] = $method;
    orders($s)->rows[5]['store_id'] = (string)$orderStore;
    $s->get('config')->values['paystack_sandbox'] = $keys;
    $s->get('config')->values['current_store_id'] = $store;
    paid(REF, 5000000, ['domain' => $domain]);
    pay($s);
    same($isPaid ? '2' : '0', orders($s)->status(5), $label);
}

function accepted($label, $amount, $extra = [], $total = '50000.0000')
{
    $s = shop($total);
    paid(REF, $amount, $extra);
    pay($s);
    same('2', orders($s)->status(5), $label);
}

accepted('fees paid by the buyer', 5200000, ['requested_amount' => 5000000]);
accepted('numeric strings', '5200000', ['requested_amount' => '5000000']);
accepted('requested_amount of zero is ignored', 5000000, ['requested_amount' => 0]);
accepted('negative requested_amount is ignored', 5000000, ['requested_amount' => -1]);
accepted('currency case', 5000000, ['currency' => 'ngn']);
accepted('rounding 0.29', 29, [], '0.2900');

// order currency differs from the store currency
$s = store();
orders($s)->add(5, '100.0000', 0, 'NGN', '1500');
paid(REF, 15000000);
pay($s);
same(1, count(orders($s)->calls), 'converted total');

// the reference decides the order, whatever else is posted
$s = store();
orders($s)->add(5, '1.0000');
orders($s)->add(6, '1.0000');
paid(REF, 100);
send($s, ['txn_code' => REF, 'id' => '6']);
same(5, orders($s)->calls[0][1], 'extra posted fields: order of the reference');
same('0', orders($s)->status(6), 'extra posted fields: other order untouched');

// a reference for another order than the one being checked out
foreach ([[2, true], [0, true], [2, false], [0, false]] as [$status, $hasFinalize]) {
    $hasFinalize ? touch($finalize) : @unlink($finalize);
    clearstatcache();
    $label = "reference for another order, status $status".($hasFinalize ? '' : ', without finalize');
    $s = store();
    orders($s)->add(5, '1.0000', $status);
    if ($status) {
        orders($s)->history[] = [5, PAID.REF];
    }
    orders($s)->add(6, '70000.0000');
    $s->get('session')->data['order_id'] = 6;
    paid(REF, 100);
    same('index/home', pay($s), "$label: target");
    same('0', orders($s)->status(6), "$label: other order untouched");
    same(6, session($s)['order_id'], "$label: session kept");
}
touch($finalize);
clearstatcache();

$s = store();
paid(REF, 5000000);
same('checkout/cart', pay($s), 'order gone: target');
untouched($s, 'order gone');
same(1, count(AMessage::$errors), 'order gone: merchant told');

// $charged: the buyer may have paid, so the merchant is told and the order leaves the session
function unconfirmed($label, $charged, $payment, $answer = null, $status = 0)
{
    $s = shop('50000.0000', $status);
    if ($payment !== null) {
        FakeHttps::$payments[REF] = $payment;
    }
    FakeHttps::$answer = $answer;
    same('checkout/cart', pay($s), "$label: target");
    untouched($s, $label);
    $payable = $status < 2;
    same($charged && $payable ? 1 : 0, count(AMessage::$errors), "$label: messages");
    same(TEXT, session($s)['error'] ?? null, "$label: buyer gets fixed text");
    same(!$charged, isset(session($s)['order_id']), "$label: session order");
}

$good = ['status' => 'success', 'reference' => REF, 'amount' => 5000000, 'currency' => 'NGN'];
$unknown = '{"status":false,"message":"Transaction reference not found"}';

unconfirmed('unknown reference, 404', false, null);
unconfirmed('unknown reference, 400', false, null, [400, $unknown]);
unconfirmed('abandoned transaction', false, ['status' => 'abandoned'] + $good);
unconfirmed('failed transaction', false, ['status' => 'failed'] + $good);

unconfirmed('404 that is not JSON', true, null, [404, '<html>Not found</html>']);
unconfirmed('wrong key', true, null, [401, '{"status":false,"message":"Invalid key"}']);
unconfirmed('forbidden', true, null, [403, '<html></html>']);
unconfirmed('rate limited', true, null, [429, $unknown]);
unconfirmed('server error', true, null, [500, $unknown]);
unconfirmed('server error with a success body', true, null, [500, json_encode(['status' => true, 'data' => $good])]);
unconfirmed('invalid JSON', true, null, [200, '{"status":tr']);
unconfirmed('status false with 200', true, null, [200, $unknown]);
foreach (['false' => false, 'string' => 'true', 'number' => 1] as $label => $value) {
    unconfirmed("response status $label", true, null, [200, json_encode(['status' => $value, 'data' => $good])]);
}
unconfirmed('empty answer data', true, []);
unconfirmed('different reference in the answer', true, ['reference' => 'ABCD6WXYZ'] + $good);
unconfirmed('default status order, server error', true, null, [500, ''], 1);
unconfirmed('paid order, server error', true, null, [500, ''], 2);
unconfirmed('completed order, server error', true, null, [500, ''], 5);

$s = shop();
FakeHttps::$answer = [200, $unknown];
FakeHttps::$statusLines = ['HTTP/1.1 200 Connection established', 'HTTP/1.1 404 Not Found'];
pay($s);
same([], messages(), 'last status line wins: not found');

$s = shop();
paid(REF, 5000000);
FakeHttps::$statusLines = ['HTTP/1.1 301 Moved Permanently', 'HTTP/1.1 200 OK'];
same('checkout/finalize', pay($s), 'last status line wins: answered');

$s = store();
FakeHttps::$down = true;
pay($s);
same([], messages(), 'missing order, unreachable: no message');

$s = shop();
FakeHttps::$down = true;
pay($s);
pay($s, OTHER_REF);
same(['Paystack payment could not be checked: order 5'], messages(), 'retries share one message');
same(true, strpos(current(AMessage::$errors), OTHER_REF) !== false, 'message has the latest reference');
same(15, FakeHttps::$requests[0]['http']['timeout'], 'timeout set');
FakeHttps::$down = false;
paid(REF, 5000000);
same('checkout/finalize', pay($s), 'retry after an outage: target');
same('2', orders($s)->status(5), 'retry after an outage: paid');

// fails twice, then succeeds: the session gets its order back
function outage($hasFinalize = true, $fc = null)
{
    global $finalize;
    $hasFinalize ? touch($finalize) : @unlink($finalize);
    clearstatcache();
    $s = shop();
    if ($fc !== null) {
        $s->get('session')->data['fc'] = $fc;
    }
    orders($s)->totals[5] = [['type' => 'balance']];
    FakeHttps::$down = true;
    pay($s);
    pay($s);
    FakeHttps::$down = false;
    AMessage::$errors = [];
    paid(REF, 5000000);
    return $s;
}

$buyNowSession = ['single_checkout' => true, 'product_key' => '7', 'cart' => ['7' => []]];
foreach ([
    'with finalize' => [true, null, 'checkout/finalize', 'error'],
    'without finalize' => [false, null, 'checkout/success', 'error'],
    'buy now' => [true, $buyNowSession, 'checkout/finalize', 'error_warning'],
] as $label => [$hasFinalize, $fc, $target, $field]) {
    $s = outage($hasFinalize, $fc);
    same(false, isset(session($s)['order_id']), "retry $label: order was out of the session");
    same(5, session($s)['paystack_order_id'], "retry $label: order remembered");
    same(TEXT, session($s)[$field], "retry $label: buyer was told");
    same($target, pay($s), "retry $label: target");
    same(5, session($s)['order_id'] ?? null, "retry $label: order restored");
    same(false, isset(session($s)['paystack_order_id']), "retry $label: key dropped");
    same(false, isset(session($s)[$field]), "retry $label: error cleared");
    same([], messages(), "retry $label: no store credit message");
}
touch($finalize);
clearstatcache();

$s = outage();
$s->get('session')->data['order_id'] = 9;
same('index/home', pay($s), 'retry with a newer order: target');
same(9, session($s)['order_id'], 'retry with a newer order: kept');
same(false, isset(session($s)['paystack_order_id']), 'retry with a newer order: key dropped');
same(false, isset(session($s)['error']), 'retry with a newer order: error cleared');
same(['Check store credit on order 5'], messages(), 'retry with a newer order: store credit reported');

$s = outage();
$s->get('session')->data['error'] = 'Out of stock';
pay($s);
same('Out of stock', session($s)['error'], 'retry: unrelated error text kept');

// paid by the same reference from another request, then this buyer retries
$s = outage();
pay(another($s));
same('checkout/finalize', pay($s), 'retry after another request paid: target');
same(5, session($s)['order_id'] ?? null, 'retry after another request paid: order restored');
same(false, isset(session($s)['error']), 'retry after another request paid: error cleared');

$s = outage();
orders($s)->add(6, '1.0000');
paid('ABCD6WXYZ', 100);
pay($s, 'ABCD6WXYZ');
same(5, session($s)['paystack_order_id'] ?? null, 'another order paid: remembered order kept');
same(false, isset(session($s)['order_id']), 'another order paid: nothing restored');

$s = shop();
paid(REF, 5000000);
FakeHttps::$during = function () use ($s) {
    orders($s)->rows[5]['total'] = '70000.0000';
};
pay($s);
untouched($s, 'total changed during verify');

$s = shop('1.0000', 1);
paid(REF, 100);
same('checkout/finalize', pay($s), 'placed, unpaid order: target');
same([['update', 5, 2, PAID.REF]], orders($s)->calls, 'placed, unpaid order updated');

function placed($label, $status, $target, $told, $history = null, $default = '1')
{
    $s = shop('1.0000', $status);
    $s->get('config')->values['config_order_status_id'] = $default;
    if ($history !== null) {
        orders($s)->history[] = $history;
    }
    paid(REF, 100);
    same($target, pay($s), "$label: target");
    untouched($s, $label);
    same($told ? ['Paystack payment not applied: '.REF] : [], messages(), "$label: messages");
    same($target !== 'checkout/cart', isset(session($s)['order_id']), "$label: session order");
    if ($told) {
        same(true, strpos(current(AMessage::$errors), 'current status') !== false, "$label: message says why");
        same(TEXT, session($s)['error'] ?? null, "$label: buyer gets fixed text");
    }
}

$mine = [5, PAID.REF];
$theirs = [5, PAID.OTHER_REF];

placed('other status', 7, 'checkout/cart', true);
placed('other status, paid by another reference', 5, 'checkout/cart', true, $theirs);
placed('paid by another reference', 2, 'checkout/cart', true, $theirs);
placed('default status, paid by another reference', 1, 'checkout/cart', true, $theirs);
placed('paid without a Paystack record', 2, 'checkout/cart', true);
placed('reference recorded on another order', 2, 'checkout/cart', true, [6, PAID.REF]);
placed('replay in the paid status', 2, 'checkout/finalize', false, $mine);
placed('replay after a later status', 5, 'index/home', false, $mine);
placed('replay after a return to the default status', 1, 'checkout/finalize', false, $mine);
placed('default status is the paid status', 2, 'checkout/cart', true, null, '2');
placed('default status is the paid status, replay', 2, 'checkout/finalize', false, $mine, '2');

// paid, edited by the merchant, then the same return again
$s = shop('1.0000');
paid(REF, 100);
pay($s);
orders($s)->rows[5]['total'] = '9.0000';
same('checkout/finalize', pay($s), 'replay after the total was edited: target');
same(1, count(orders($s)->calls), 'replay after the total was edited: order not changed');
same([], messages(), 'replay after the total was edited: no message');
paid(OTHER_REF, 100);
same('checkout/cart', pay($s, OTHER_REF), 'other reference after the total was edited: target');
same(['Paystack payment not applied: '.OTHER_REF], messages(), 'other reference after the total was edited: reported');

// core replaces the unplaced order between the amount check and confirm()
$replaced = function ($label, $default, $paidStatus, $expected, $ids = null) {
    $s = shop('1.0000');
    $s->get('config')->values['config_order_status_id'] = $default;
    $s->get('config')->values['paystack_order_status_id'] = $paidStatus;
    if ($ids !== null) {
        $s->get('order_status')->ids = $ids;
    }
    paid(REF, 100);
    orders($s)->beforeConfirm = function () use ($s) {
        orders($s)->rows[5]['total'] = '9.0000';
    };
    same('checkout/cart', pay($s), "$label: target");
    same(['update', 5, $expected, REVIEW.REF], orders($s)->calls[1] ?? null, "$label: moved to an unpaid status");
    same(['Paystack payment not applied: '.REF], messages(), "$label: merchant told");
    same(true, strpos(current(AMessage::$errors), 'stock may already have been reduced') !== false, "$label: stock noted");
    same(TEXT, session($s)['error'] ?? null, "$label: buyer gets fixed text");
    same(false, isset(session($s)['order_id']), "$label: order leaves the session");
    return $s;
};
$replaced('replaced order, no failed status', '1', '2', 1, ['pending' => 21]);
$replaced('replaced order, no failed status and default is the paid status', '2', '2', 21, ['pending' => 21]);
$replaced('replaced order, failed is the paid status', '1', '20', 1);
$s = $replaced('replaced order', '1', '2', 20);

same('checkout/cart', pay($s), 'replay of a reverted payment: target');
same(2, count(orders($s)->calls), 'replay of a reverted payment: order not changed');
orders($s)->rows[5]['total'] = '1.0000';
same('checkout/cart', pay($s), 'reverted payment, total restored: not marked paid again');
same(2, count(orders($s)->calls), 'reverted payment, total restored: order not changed');
paid(OTHER_REF, 100);
same('checkout/cart', pay($s, OTHER_REF), 'another reference on a reverted order');
same(2, count(orders($s)->calls), 'another reference on a reverted order: not changed');

$s = shop('1.0000', 1);
paid(REF, 100);
$s->set('model_checkout_order', $flaky = new class extends Orders {
    public function update($id, $status, $comment = '')
    {
        if (!$this->calls) {
            $this->rows[$id]['total'] = '9.0000';
        }
        parent::update($id, $status, $comment);
    }
});
$flaky->add(5, '1.0000', 1);
$s->set('db', new Db($flaky));
same('checkout/cart', pay($s), 'changed during update(): target');
same(['update', 5, 20, REVIEW.REF], $flaky->calls[1] ?? null, 'changed during update(): moved back');

foreach (['confirm does nothing' => false, 'order disappears' => true] as $label => $gone) {
    $s = shop('1.0000');
    paid(REF, 100);
    orders($s)->confirmFails = true;
    if ($gone) {
        orders($s)->beforeConfirm = function () use ($s) {
            unset(orders($s)->rows[5]);
        };
    }
    same('checkout/cart', pay($s), "$label: target");
    untouched($s, $label);
    same(true, strpos(current(AMessage::$errors), 'could not be marked as paid') !== false, "$label: merchant told");
}

// locks that cannot be used do not stop a payment
foreach (['null', 'false', 'throw'] as $locks) {
    $s = shop();
    $s->get('db')->locks = $locks;
    paid(REF, 5000000);
    same('checkout/finalize', pay($s), "lock $locks: target");
    same('2', orders($s)->status(5), "lock $locks: paid");
    same(false, in_array('release', $events, true), "lock $locks: nothing to release");
}

// a second request while the first holds the lock
$parallel = function ($label, $hook, $reference, $target, $told) {
    global $heldAtRedirect;
    $s = shop();
    paid(REF, 5000000);
    paid(OTHER_REF, 5000000);
    $second = another($s);
    $second->get('session')->data['order_id'] = 5;
    $result = null;
    orders($s)->$hook = function () use ($second, $reference, &$result) {
        $result = pay($second, $reference);
    };
    same('checkout/finalize', pay($s), "$label: first request");
    same($target, $result, "$label: second request");
    same(1, count(orders($s)->calls), "$label: order changed once");
    same($told ? ['Paystack payment to check: '.$reference] : [], messages(), "$label: messages");
    same($target !== 'checkout/cart', isset(session($second)['order_id']), "$label: second session");
};
$parallel('same reference before the history is written', 'beforeConfirm', REF, 'checkout/cart', true);
$parallel('same reference after the history is written', 'afterConfirm', REF, 'checkout/finalize', false);
$parallel('different reference', 'afterConfirm', OTHER_REF, 'checkout/cart', true);

// a second request that finishes while the first waits for Paystack or for the lock
foreach (['during verify' => false, 'before the lock' => true] as $when => $atLock) {
    foreach ([REF => 'checkout/finalize', OTHER_REF => 'checkout/cart'] as $reference => $target) {
        $label = ($reference === REF ? 'same' : 'different')." reference $when";
        $s = shop();
        paid(REF, 5000000);
        paid(OTHER_REF, 5000000);
        $second = another($s);
        $other = function () use ($second) {
            pay($second, REF);
        };
        if ($atLock) {
            $s->get('db')->onLock = $other;
        } else {
            FakeHttps::$during = $other;
        }
        same($target, pay($s, $reference), "$label: target");
        same(1, count(orders($s)->calls), "$label: order changed once");
        same($reference === REF ? 0 : 1, count(AMessage::$errors), "$label: messages");
    }
}

$run = proc_open([PHP_BINARY, __FILE__, 'shutdown'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
same('released', stream_get_contents($pipes[1]), 'lock released when the request ends early');
proc_close($run);

// store credit is only deducted from the session that placed the order
$credit = function ($label, $sessionOrder, $type, $told) {
    $s = shop('1.0000');
    if ($sessionOrder === null) {
        unset($s->get('session')->data['order_id']);
    } else {
        $s->get('session')->data['order_id'] = $sessionOrder;
    }
    orders($s)->totals[5] = [['type' => 'sub_total'], ['type' => $type]];
    paid(REF, 100);
    pay($s);
    same($told ? ['Check store credit on order 5'] : [], messages(), $label);
    same('2', orders($s)->status(5), "$label: paid");
    pay($s);
    same($told ? 1 : 0, count(AMessage::$errors), "$label: replay adds nothing");
};
$credit('store credit, own session', 5, 'balance', false);
$credit('store credit, no session order', null, 'balance', true);
$credit('store credit, another session order', 6, 'balance', true);
$credit('no store credit', null, 'total', false);

// "Buy now" purchases go back to their own checkout
$buyNow = function ($label, $fc, $target, $field) {
    $s = shop();
    $s->get('session')->data['fc'] = $fc;
    paid(REF, 100);
    same($target, pay($s), "$label: target");
    same(TEXT, session($s)[$field] ?? null, "$label: text");
};
$single = ['single_checkout' => true, 'product_key' => '7', 'cart' => ['7' => ['qty' => 1]]];
$buyNow('buy now', $single, 'checkout/fast_checkout&fc=1&product_key=7', 'error_warning');
$buyNow('buy now, product gone', ['cart' => ['8' => []]] + $single, 'checkout/fast_checkout&fc=1', 'error_warning');
$buyNow('buy now flag left on a cart', ['cart' => ['7' => [], '8' => []]] + $single, 'checkout/fast_checkout&fc=1', 'error_warning');
$buyNow('cart checkout', ['single_checkout' => false] + $single, 'checkout/cart', 'error');

$s = shop();
$s->get('language')->texts['error_payment_unconfirmed'] = 'Translated';
pay($s);
same('Translated', session($s)['error'], 'text from the language file');

foreach ([
    'array' => [REF],
    'missing' => null,
    'empty' => '',
    'short' => 'ABCD',
    'no id' => 'ABCDWXYZ',
    'zero' => 'ABCD0WXYZ',
    'leading zero' => 'ABCD05WXYZ',
    'not digits' => 'ABCD5aWXYZ',
    'id too long' => 'ABCD12345678901WXYZ',
    'lower case' => 'abcd5wxyz',
    'punctuation' => "AB'D5WXYZ",
    'trailing newline' => REF."\n",
    'newline' => "ABCD5\nWXYZ",
] as $label => $reference) {
    $s = shop('1.0000');
    same('checkout/cart', send($s, $reference === null ? [] : ['txn_code' => $reference]), "bad reference ($label): target");
    same([], FakeHttps::$requests, "bad reference ($label): not sent to Paystack");
    untouched($s, "bad reference ($label)");
    same(5, session($s)['order_id'], "bad reference ($label): session kept");
}

store();
$odd = 'a/?#5 c&d';
verify_txn($odd, 'sk');
same('https://api.paystack.co/transaction/verify/'.rawurlencode($odd), FakeHttps::$requests[0]['url'], 'reference encoded');

$s = store();
$s->get('request')->method = 'GET';
same('index/home', send($s, []), 'GET request');

$s = store();
orders($s)->history[] = [5, "it's here"];
$method = new ReflectionMethod('ControllerResponsesExtensionPaystackPayments', 'has_history');
if (PHP_VERSION_ID < 80100) {
    $method->setAccessible(true);
}
$controller = new ControllerResponsesExtensionPaystackPayments($s);
same(true, $method->invoke($controller, 5, "it's here"), 'history: quote in the comment');
same(false, $method->invoke($controller, 5, "x' OR '1'='1"), 'history: comment cannot alter the query');

function form($registry)
{
    global $extension;
    (new ControllerResponsesExtensionPaystackPayments($registry))->main();
    extract($registry->get('view')->data);
    ob_start();
    include $extension.'/storefront/view/default/template/responses/paystack_payments.tpl';
    return ob_get_clean();
}

function options($html)
{
    preg_match('/var payment = (\{.*\});/', $html, $match);
    return json_decode($match[1], true);
}

$s = shop('0.2900');
$html = form($s);
$payment = options($html);
same(29, $payment['amount'], 'form amount in the smallest unit');
same('pk_test_x', $payment['key'], 'form test key');
same('NGN', $payment['currency'], 'form currency');
same(1, preg_match('/^[A-Z0-9]{4}5[A-Z0-9]{4}$/', $payment['ref']), 'form reference');
same(1, substr_count($html, '<input '), 'form posts the reference only');
same(true, strpos($html, 'name="txn_code" value="'.$payment['ref'].'"') !== false, 'form reference field');
same(true, strpos($html, '<button type="button" class="btn btn-orange') !== false, 'form has a button');
same(true, strpos($html, 'Confirm Order') !== false, 'form button text');
same(false, strpos($html, 'src="https://js.paystack.co'), 'script loaded from code');
paid($payment['ref'], 29);
pay($s, $payment['ref']);
same('2', orders($s)->status(5), 'the form reference and amount are accepted');

$s = shop('1.0000');
$s->get('config')->values['paystack_sandbox'] = 'live';
orders($s)->rows[5]['email'] = 'a&amp;b</script>"\'@example.com';
$html = form($s);
same('pk_live_x', options($html)['key'], 'form live key');
same('a&b</script>"\'@example.com', options($html)['email'], 'email decoded once');
same(1, substr_count($html, '</script>'), 'values cannot close the script');

// the rendered form, for a checkout session holding $fc
function rendered($route, $fc, $hasFinalize = true, $method = 'get')
{
    global $finalize;
    $hasFinalize ? touch($finalize) : @unlink($finalize);
    clearstatcache();
    $s = shop('50000.0000');
    if ($route !== null) {
        $s->get('request')->$method = ['rt' => $route];
    }
    if ($fc !== null) {
        $s->get('session')->data['fc'] = $fc;
    }
    return form($s);
}

function amount($route, $fc, $hasFinalize = true, $method = 'get')
{
    return options(rendered($route, $fc, $hasFinalize, $method))['amount'];
}

function hasBack($route, $fc)
{
    return strpos(rendered($route, $fc), 'id="back"') !== false;
}

$fc = ['cart' => ['1' => ['qty' => 2]], 'total' => '70000.0000', 'tax_country_id' => 156, 'tax_zone_id' => 12];
same(7000000, amount('r/checkout/pay/main', $fc), 'fast checkout: order rebuilt before the amount is read');
same(7000000, amount('r/checkout/pay', $fc, false), 'fast checkout without finalize: rebuilt');
foreach (['checkout/confirm', 'r/checkout/confirm', 'checkout/guest_step_3', 'r/checkout/guest_step_3'] as $route) {
    same(5000000, amount($route, $fc, false), "$route: saved order kept");
    same(true, hasBack($route, $fc), "$route: back link with leftover checkout data");
    same(true, hasBack($route, null), "$route: back link");
}
foreach (['r/extension/paystack_payments', 'responses/extension/paystack_payments', 'extension/paystack_payments/main'] as $route) {
    same(5000000, amount($route, $fc), "$route: requested directly, saved order shown");
    same(5000000, amount($route, $fc, true, 'post'), "$route: route posted, saved order shown");
}
same(false, hasBack('r/checkout/pay/main', $fc), 'fast checkout: no back link');
same(true, hasBack(null, null), 'no checkout session: back link');
same(5000000, amount('r/checkout/pay', null), 'no checkout session: not rebuilt');
same(5000000, amount('r/checkout/pay', ['cart' => []] + $fc), 'empty cart: not rebuilt');
same(5000000, amount('r/checkout/pay', ['needs_shipping' => true] + $fc), 'no shipping method yet: not rebuilt');
same(7000000, amount('r/checkout/pay', ['needs_shipping' => true, 'shipping_method' => ['id' => 'x']] + $fc), 'shipping chosen: rebuilt');

$s = shop('1.0000');
orders($s)->rows[5]['email'] = "a\xC3@example.com";
same("a\u{FFFD}@example.com", options(form($s))['email'] ?? null, 'email that is not UTF-8');

@unlink($finalize);
rmdir(DIR_ROOT.'/storefront/controller/pages/checkout');
rmdir(DIR_ROOT.'/storefront/controller/pages');
rmdir(DIR_ROOT.'/storefront/controller');
rmdir(DIR_ROOT.'/storefront');
rmdir(DIR_ROOT);

echo $failures ? "$failures of $checks checks failed\n" : "OK, $checks checks\n";
exit($failures ? 1 : 0);
