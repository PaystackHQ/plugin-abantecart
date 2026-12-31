<?php
$escape = function ($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8', false);
};
$payment = array(
    'key' => $key,
    // order details are stored HTML-encoded
    'email' => html_entity_decode((string)$email, ENT_QUOTES, 'UTF-8'),
    'amount' => $amount_minor,
    'currency' => $currency,
    'ref' => $txn_code,
);
?>
<form method="post" action="<?php echo $escape($form_callback); ?>" id="checkout_form" >
    <input type="hidden" name="txn_code" value="<?php echo $escape($txn_code); ?>"/>
    <div class="alert alert-danger paystack-error" style="display:none"><?php echo $escape($payment_window_error); ?></div>
    <div class="form-group action-buttons">
        <div class="col-md-12">
            <button type="button" class="btn btn-orange pull-right" data-paystack-ref="<?php echo $escape($txn_code); ?>">
                <i class="fa fa-check"></i>
                <?php echo $escape($button_confirm); ?>
            </button>
            <?php if (!empty($back)) { ?>
            <a id="<?php echo $escape($back->name); ?>" href="<?php echo $escape($back->href); ?>" class="btn btn-default mr10" title="<?php echo $escape($back->text); ?>">
                <i class="fa fa-arrow-left"></i>
                <?php echo $escape($back->text); ?>
            </a>
            <?php } ?>
        </div>
    </div>
</form>
<script type="text/javascript">
(function () {
    var payment = <?php echo json_encode($payment, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;

    function load(done) {
        if (window.PaystackPop) {
            done();
            return;
        }
        var script = document.querySelector('script[data-paystack-inline]');
        if (!script) {
            script = document.createElement('script');
            script.src = 'https://js.paystack.co/v1/inline.js';
            script.setAttribute('data-paystack-inline', '1');
            document.head.appendChild(script);
        }
        var finish = function () {
            // a failed tag is removed so that the next click requests it again
            if (!window.PaystackPop && script.parentNode) {
                script.parentNode.removeChild(script);
            }
            done();
        };
        script.addEventListener('load', finish);
        script.addEventListener('error', finish);
    }

    function pay() {
        var button = this;
        var form = button.form;
        var error = form.querySelector('.paystack-error');
        var failed = function () {
            button.disabled = false;
            error.style.display = 'block';
        };
        button.disabled = true;
        error.style.display = 'none';

        load(function () {
            // the checkout may have replaced this form meanwhile
            if (!document.documentElement.contains(form)) {
                return;
            }
            if (!window.PaystackPop) {
                failed();
                return;
            }
            try {
                window.PaystackPop.setup({
                    key: payment.key,
                    email: payment.email,
                    amount: payment.amount,
                    currency: payment.currency,
                    ref: payment.ref,
                    callback: function () {
                        // a form that is no longer in the page cannot be submitted
                        if (!document.documentElement.contains(form)) {
                            form.style.display = 'none';
                            document.body.appendChild(form);
                        }
                        form.submit();
                    },
                    onClose: function () {
                        button.disabled = false;
                    }
                }).openIframe();
            } catch (e) {
                failed();
            }
        });
    }

    // the same form can be inserted more than once
    var buttons = document.querySelectorAll('button[data-paystack-ref="' + payment.ref + '"]');
    for (var i = 0; i < buttons.length; i++) {
        buttons[i].onclick = pay;
    }
})();
</script>
