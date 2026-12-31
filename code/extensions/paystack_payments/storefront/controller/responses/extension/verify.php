<?php

function paystack_context_options($key){
  return array(
      'ssl' => array(
          'verify_peer' => true,
          'ciphers' => 'HIGH:!SSLv2:!SSLv3',
      ),
      'http'=>array(
        'method'=>"GET",
        // PHP adds the line ends itself
        'header'=> array("Authorization: Bearer ".$key, "Connection: close", "User-Agent: Paystack-AbanteCart"),
        'ignore_errors' => true,
        'timeout' => 15
      )
  );
}

// returns the HTTP status (0 for none) and the decoded body
function paystack_get($url,$key){
  $context = stream_context_create(paystack_context_options($key));
  $stream = @fopen($url, 'r', false, $context);
  if ($stream === false) {
    return array(0, null);
  }
  $meta = stream_get_meta_data($stream);
  $request = (string)@stream_get_contents($stream);
  fclose($stream);

  // the last status line wins, after any proxy or redirect ones
  $status = 0;
  foreach ($meta['wrapper_data'] as $line) {
    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match)) {
      $status = (int)$match[1];
    }
  }
  return array($status, json_decode($request));
}

function verify_txn($code,$key){
  return paystack_get('https://api.paystack.co/transaction/verify/'.rawurlencode($code), $key);
}
