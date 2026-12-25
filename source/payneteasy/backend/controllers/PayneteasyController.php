<?php

/**
 * This file is part of osCommerce ecommerce platform.
 * osCommerce the ecommerce
 * 
 * @link https://www.oscommerce.com
 * @copyright Copyright (c) 2000-2022 osCommerce LTD
 * 
 * Released under the GNU General Public License
 * For the full copyright and license information, please view the LICENSE.TXT file that was distributed with this source code.
 */
 
namespace common\modules\orderPayment\payneteasy\backend\controllers;

use common\helpers\Translation;
use common\classes\modules\ModulePayment;
use Yii;
use common\modules\orderPayment\payneteasy\api\PaynetApi;
use common\modules\orderPayment\payneteasy\RefundCheck;

/**
 * default controller to handle user requests.
 */
class PayneteasyController extends \backend\controllers\Sceleton {

    /**
     * The refund is made from the order payments page: the same access rights are required
     */
    public $acl = ['BOX_HEADING_CUSTOMERS', 'BOX_CUSTOMERS_ORDERS'];

    /**
     * The backend controllers do not validate the CSRF token by default
     */
    public $enableCsrfValidation = true;

    /**
     * An earlier refund of the payment is accepted by the gateway but not confirmed yet
     */
    const PENDING_TEXT = 'An earlier refund of this payment is not confirmed by PaynetEasy yet. It is counted as refunded once PaynetEasy confirms it; no new refund can be sent before that. Open the payment again later to check it. If the PaynetEasy account shows its final result, the status of the refund record can also be set by hand.';

    /**
     * The order of a payment record, with the settings of its platform set up (the keys of the
     * platform the order belongs to, not of a platform from the request); NULL when not found.
     */
    private function loadOrder($order_id)
    {
        $cartInstance = new \common\classes\shopping_cart((int)$order_id);
        if (!is_object($cartInstance)) {
            return null;
        }
        $managerInstance = \common\services\OrderManager::loadManager($cartInstance);
        if (!is_object($managerInstance)) {
            return null;
        }
        $orderInstance = $managerInstance->getOrderInstanceWithId('\common\classes\Order', (int)$order_id);
        if (!is_object($orderInstance)) {
            return null;
        }
        $platformId = (int)($orderInstance->info['platform_id'] ?? 0);
        if ($platformId <= 0) {
            return null;
        }
        Yii::$app->get('platform')->config($platformId)->constant_up();
        $managerInstance->set('platform_id', $platformId);

        return $orderInstance;
    }
    
    function showError($error_message) {
        $result = array(
            'message' => '<span class="warn warning"></span> <span class="text-error">'.htmlspecialchars((string)$error_message, ENT_QUOTES, 'UTF-8').'</span>',
            'error' => true
        );
        echo json_encode($result);
        exit();
    }

    public function actionRefundPayment()
    {

    }
    
    public function actionBalancePayment()
    {
        if( \Yii::$app->request->isPost === FALSE ) return;
        $post = \Yii::$app->request->post();
        $opyID = $post['opyID'];
        $paymentRecord = \common\helpers\OrderPayment::getRecord($opyID);
        // Only a payment record of this module, not a refund record or a record of another module
        if ($paymentRecord instanceof \common\models\OrdersPayment
            && (string) $paymentRecord["orders_payment_module"] === 'payneteasy'
            && (int) $paymentRecord["orders_payment_is_credit"] === 0
            && (int) $paymentRecord["orders_payment_id_parent"] === 0
            && (int) $paymentRecord["orders_payment_status"] === \common\helpers\OrderPayment::OPYS_SUCCESSFUL) {
            // A refund of the payment that the gateway has not confirmed yet is asked about first
            $orderId = (int) $paymentRecord["orders_payment_order_id"];
            if (RefundCheck::pendingRecords($orderId, $paymentRecord["orders_payment_id"])) {
                if (!RefundCheck::lock($paymentRecord["orders_payment_id"], 10)) {
                    echo json_encode(array(
                        'amount' => '0.00',
                        'message' => 'Another refund of this payment is being made. Open the payment again in a minute.',
                        'pending' => true,
                        'error' => false
                    ));
                    return;
                }
                try {
                    $orderInstance = $this->loadOrder($orderId);
                    if (is_object($orderInstance)) {
                        RefundCheck::checkPayment($paymentRecord, $orderInstance);
                    }
                } finally {
                    RefundCheck::unlock($paymentRecord["orders_payment_id"]);
                }
                if (RefundCheck::blocksNewRefund($orderId, $paymentRecord["orders_payment_id"])) {
                    echo json_encode(array(
                        'amount' => '0.00',
                        'message' => self::PENDING_TEXT,
                        'pending' => true,
                        'error' => false
                    ));
                    return;
                }
                $paymentRecord = \common\helpers\OrderPayment::getRecord($paymentRecord["orders_payment_id"]);
            }
            $orderPaymentAmountAvailable = \common\helpers\OrderPayment::getAmountAvailable($paymentRecord);
            $result = array(
                'amount' => sprintf("%1.2f",$orderPaymentAmountAvailable),
                'message' => 'Amount already refunded!',
                'error' => false
            );
            echo json_encode($result);
        } else {
            $result = array(
                'error' => true
            );
            echo json_encode($result);
        }
    }

    public function actionReturnPayment()
    {
                if( \Yii::$app->request->isPost === FALSE ) return;

        $post = \Yii::$app->request->post();

        if( !$post['opyID'] ) $this->showError('The Payment ID is missing.');
        elseif( !$post['amount'] ) $this->showError('The amount is missing.');
        elseif( !is_numeric($post['amount']) ) $this->showError('The amount is invalid.');

//        $query = tep_db_query(
//            "select configuration_key, configuration_value from " . TABLE_PLATFORMS_CONFIGURATION . " ".
//            "where platform_id = '".intval($post['platform_id'])."' AND configuration_key in (
//                'MODULE_PAYMENT_PAYNETEASY_FRONT_TITLE',
//                'MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID',
//                'MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY',
//                'MODULE_PAYMENT_PAYNETEASY_LOGIN',
//                'MODULE_PAYMENT_PAYNETEASY_SANDBOX',
//            )"
//        );
//
//        while( $row = tep_db_fetch_array($query) ) {
//            define($row["configuration_key"], $row["configuration_value"]);
//        }

        $transactionId = '';

        $order_id      = 0;
        $order_currency = '';
        $partialRefund = false;
        $opyID = (int) $post['opyID'];

        // One refund of a payment at a time: a second request (another tab, a repeated
        // request) waits and then sees the amount left after the first refund.
        // The lock is released when the request ends.
        $locked = tep_db_fetch_array(tep_db_query("SELECT GET_LOCK('payneteasy_refund_" . $opyID . "', 30) AS l"));
        if ((string) ($locked['l'] ?? '') !== '1') {
            $this->showError('Another refund of this payment is being made. Please try again in a minute.');
        }

        $paymentRecord = \common\helpers\OrderPayment::getRecord($opyID);
        // Only a successful payment record of this module, not a refund record, a declined
        // attempt or a record of another module
        if ($paymentRecord instanceof \common\models\OrdersPayment
            && (string) $paymentRecord["orders_payment_module"] === 'payneteasy'
            && (int) $paymentRecord["orders_payment_is_credit"] === 0
            && (int) $paymentRecord["orders_payment_id_parent"] === 0
            && (int) $paymentRecord["orders_payment_status"] === \common\helpers\OrderPayment::OPYS_SUCCESSFUL) {
            $order_id       = $paymentRecord["orders_payment_order_id"];
            $order_currency = $paymentRecord["orders_payment_currency"];
            $currency_value = $paymentRecord["orders_payment_currency_rate"];
            $payment        = json_decode($paymentRecord["orders_payment_transaction_full"], true);
            $transactionId  = (string)$paymentRecord["orders_payment_transaction_id"];
        } else {
            $this->showError('Parent payment record not found!');
        }

        if( !$order_id ) $this->showError('The order id is missing.');

        $orderInstance = $this->loadOrder($order_id);
        if (!is_object($orderInstance)) $this->showError('The platform of the order is not found.');

        // An earlier refund the gateway has not confirmed yet is asked about first: no new
        // refund is sent while its result is not known (a second refund could be made)
        RefundCheck::checkPayment($paymentRecord, $orderInstance);
        if (RefundCheck::blocksNewRefund($order_id, $opyID)) {
            $this->showError(self::PENDING_TEXT);
        }

        $paymentRecord = \common\helpers\OrderPayment::getRecord($opyID);
        $orderPaymentAmountAvailable = \common\helpers\OrderPayment::getAmountAvailable($paymentRecord);
        // The gateway takes the amount in cents: a part of a cent is not a refund
        $post['amount'] = round((float)$post['amount'], 2);
        // Amounts are compared in cents: 10.10 and 10.1000001 are the same amount
        $availableCents = (int) round((float)$orderPaymentAmountAvailable * 100);
        if ((int) round($post['amount'] * 100) > $availableCents) {
            $post['amount'] = $availableCents / 100;
        }
        if ((int) round($post['amount'] * 100) < 1) {
            $this->showError('Amount already refunded!');
        }
        if ((int) round($post['amount'] * 100) < $availableCents) {
            $partialRefund = true;
        }

        $sandbox = MODULE_PAYMENT_PAYNETEASY_SANDBOX;
        $action_url = MODULE_PAYMENT_PAYNETEASY_LIVE_URL;

        if ($sandbox == 'Yes')
            $sandbox = true;
        else
            $sandbox = false;

        if ($sandbox)
            $action_url = MODULE_PAYMENT_PAYNETEASY_SANDBOX_URL;

        $payment_payneteasy_payment_method = MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD;
        $payment_payneteasy_endpoint_id = MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID;

        $paynetApi = new PaynetApi(
            MODULE_PAYMENT_PAYNETEASY_LOGIN,
            MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY,
            $payment_payneteasy_endpoint_id,
            $payment_payneteasy_payment_method,
            $sandbox
        );

        // Refund the transaction of the paid payment record
        if (!ctype_digit($transactionId)) {
            $row = tep_db_fetch_array(tep_db_query("SELECT paynet_order_id FROM payneteasy_payments WHERE merchant_order_id = '" . (int)$order_id . "' ORDER BY paynet_order_id DESC LIMIT 1"));
            $transactionId = (string)($row['paynet_order_id'] ?? '');
        }
        if (!ctype_digit($transactionId)) $this->showError('PaynetEasy transaction not found.');
        $paynet_order_id = ['paynet_order_id' => $transactionId];

        $data = [
            'login' => MODULE_PAYMENT_PAYNETEASY_LOGIN,
            'client_orderid' => (string)$order_id,
            'orderid' => $transactionId,
            'amount' => number_format((float)$post['amount'], 2, '.', ''),
            'currency' => strtoupper(trim($order_currency)),
            'comment' => 'Refund'
        ];

        $data['control'] = $this->signString(
            $data['login'] . $data['client_orderid'] . $data['orderid'] . (int)round($data['amount'] * 100) . $data['currency'],
            MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY
        );

        // The refunded total of the payment the gateway shows once this refund is made: a refund
        // whose request gets no answer is told by it (see RefundCheck::askTotal()). It starts from
        // the total the gateway shows now; when that is not known, or differs from the refunds
        // recorded in the shop, such a refund is never taken as not made by itself.
        $gatewayCents = RefundCheck::gatewayRefundedCents($order_id, $transactionId);
        $shopCents = RefundCheck::refundedCents($opyID);
        $expectedCents = ($gatewayCents !== null ? $gatewayCents : $shopCents) + (int) round($post['amount'] * 100);
        $uncertainTotal = $gatewayCents === null || $gatewayCents !== $shopCents || RefundCheck::hasUnconfirmed($order_id, $opyID);

        $lostAnswer = false;
        try {
            $response = $paynetApi->return($data, $payment_payneteasy_payment_method, $sandbox, $action_url, $payment_payneteasy_endpoint_id);
        } catch (\Throwable $e) {
            // Not sent (no connection, refused): nothing is recorded, the refund may be sent again.
            // Sent without an answer: the gateway may have made it, it is checked below.
            if (!($e instanceof \common\modules\orderPayment\payneteasy\api\PaynetRequestException) || !$e->isRequestSent()) {
                $this->showError('The refund could not be sent to PaynetEasy. Please try again later.');
            }
            $lostAnswer = true;
            $response = [];
        }

        if (!$lostAnswer) {
            if (in_array(trim((string)($response['type'] ?? '')), ['error', 'validation-error'], true) || trim((string)($response['status'] ?? '')) === 'error') {
                $this->showError($response['error-message'] ?? 'PaynetEasy refused the refund.');
            }
            // Only an answer that accepted this refund request (it has a serial number)
            if (trim((string)($response['type'] ?? '')) !== 'async-response' || trim((string)($response['serial-number'] ?? '')) === '') {
                $this->showError('PaynetEasy did not accept the refund. Check the payment in the PaynetEasy account.');
            }
        }

        // The refund is processed asynchronously: wait briefly for the final answer.
        // The status is asked for this refund request (by its serial number): without it
        // the gateway answers with the last operation of the payment, e.g. an earlier refund.
        $refundSerial = trim((string)($response['serial-number'] ?? ''));
        $refundConfirmed = false;
        for ($i = 0; $i < 5; $i++) {
            try {
                if ($lostAnswer) {
                    // Without the answer only the refunded total of the payment tells it; a smaller
                    // total is not final yet (the refund may still be processed)
                    $result = RefundCheck::askTotal($order_id, $transactionId, $expectedCents) === 'approved' ? 'approved' : '';
                } else {
                    $result = RefundCheck::ask($order_id, $transactionId, $refundSerial);
                }
            } catch (\Throwable $e) {
                break;
            }
            if ($result === 'declined') {
                // Declined: nothing is recorded
                $this->showError('PaynetEasy declined the refund.');
            }
            // Confirmed only by an approved reversal that answers this refund request
            if ($result === 'approved') {
                $refundConfirmed = true;
                break;
            }
            sleep(1);
        }
        // Not confirmed after the wait: the gateway accepted the request. The refund is kept as
        // a pending record, not counted as refunded until the gateway confirms it (RefundCheck);
        // no new refund of the payment is sent while it is pending.

        {
            $currencies = \Yii::$container->get('currencies');
//            $orders_payment_transaction_id = $response->txnid;
//            $orders_payment_token = $response->token;
//            $orders_payment_rrn = $response->rrn;
//            $orders_payment_approval_code = $response->approval_code;
//
//            $result = array (
//                "Transaction ID" => $orders_payment_transaction_id,
//                "Token" => $orders_payment_token,
//                "RRN" => $orders_payment_rrn,
//                "Approval Code" => $orders_payment_approval_code
//            );
//
//            $response_string = sprintf(
//                  'PaynetPos payment %1$s for %2$s.%3$s <strong>Transaction ID:</strong>  %4$s.%5$s <strong>Approval Code:</strong> %6$s.%7$s <strong>RRN:</strong> %8$s',
//                "completed",
//                $currencies->format($post['amount'], true, $order_currency, $currency_value),
//                "<br />",
//                $orders_payment_transaction_id,
//                "<br />",
//                $orders_payment_approval_code,
//                "<br />",
//                $orders_payment_rrn
//            );
//
            $orderPayment = new \common\models\OrdersPayment();
            $orderPayment->orders_payment_module = 'payneteasy';
            $orderPayment->orders_payment_module_name = MODULE_PAYMENT_PAYNETEASY_FRONT_TITLE;
            $orderPayment->orders_payment_transaction_id = $paynet_order_id['paynet_order_id'];
            $orderPayment->orders_payment_id_parent = $opyID;
            $orderPayment->orders_payment_order_id = $order_id;
            $orderPayment->orders_payment_is_credit = 0;
            $orderPayment->deferred = 0;
            $orderPayment->orders_payment_status = $refundConfirmed ? \common\helpers\OrderPayment::OPYS_REFUNDED : \common\helpers\OrderPayment::OPYS_PROCESSING;
            $orderPayment->orders_payment_amount = $post['amount'];
            $orderPayment->orders_payment_currency = trim($order_currency);
            $orderPayment->orders_payment_currency_rate = (float) $currency_value;
            $orderPayment->orders_payment_snapshot = json_encode(\common\helpers\OrderPayment::getOrderPaymentSnapshot($orderInstance));
            $orderPayment->orders_payment_transaction_status = $refundConfirmed ? 'OK' : RefundCheck::PENDING;
            $orderPayment->orders_payment_transaction_commentary = $refundConfirmed ? ''
                : ($lostAnswer ? 'PaynetEasy did not answer the refund request; its result is not known yet.'
                    : 'PaynetEasy accepted the refund but has not confirmed it yet. It is counted as refunded once PaynetEasy confirms it.');
            $orderPayment->orders_payment_date_create = date('Y-m-d H:i:s');
            $orderPayment->orders_payment_transaction_full = json_encode($lostAnswer ? RefundCheck::lostAnswer($expectedCents, $uncertainTotal) : $response);
            global $login_id;
            $orderPayment->orders_payment_admin_create = (int)$login_id;

            if( $orderPayment->save() ) {

                $languages_id = \common\classes\language::get_id(DEFAULT_LANGUAGE);

                $updated = $orderInstance->updatePaidTotals();

                // The order status changes only when the gateway confirmed the refund
                if( $refundConfirmed && !$partialRefund ) {

                    //check refunded order status if exist get id or insert then get id
                    $order_status_query = tep_db_query("SELECT orders_status_id FROM " . TABLE_ORDERS_STATUS . " WHERE orders_status_name = 'Refunded' AND language_id = '" . $languages_id . "'");
                    if ( tep_db_num_rows($order_status_query) > 0 ) {
                        $order_status = tep_db_fetch_array($order_status_query);
                        \common\helpers\Order::setStatus($order_id, (int)$order_status['orders_status_id'], [
                            'customer_notified' => 1,
                        ]);
                    }

                }

                if( $refundConfirmed && $partialRefund ) {

                    //check partial refunded order status if exist get id or insert then get id
                    $order_status_query = tep_db_query("SELECT orders_status_id FROM " . TABLE_ORDERS_STATUS . " WHERE orders_status_name = 'Partially refunded' AND language_id = '" . $languages_id . "'");
                    if ( tep_db_num_rows($order_status_query) > 0 ) {
                        $order_status = tep_db_fetch_array($order_status_query);
                        \common\helpers\Order::setStatus($order_id, (int)$order_status['orders_status_id'], [
                            'customer_notified' => 1,
                        ]);
                    }

                }

                if ($lostAnswer && !$refundConfirmed) {
                    $message = '<h2>Warning!</h2><p>PaynetEasy did not answer the refund request of ' . htmlspecialchars($data['amount'] . ' ' . $data['currency'], ENT_QUOTES, 'UTF-8') . ', so its result is not known. It is kept as pending: it is counted as refunded once PaynetEasy shows it' . ($uncertainTotal ? '' : ', or taken as not made if PaynetEasy still shows no such refund 30 minutes after it was sent') . '. If PaynetEasy does not show its refunded total, check the refund in the PaynetEasy account and set the status of the refund record by hand. No new refund of this payment can be sent before that: open the payment again later to check it.</p>';
                } elseif ($refundConfirmed) {
                    $message = '<h2>Success!</h2><p>The refund of ' . htmlspecialchars($data['amount'] . ' ' . $data['currency'], ENT_QUOTES, 'UTF-8') . ' has been confirmed by PaynetEasy.</p>';
                } else {
                    $message = '<h2>Warning!</h2><p>PaynetEasy accepted the refund of ' . htmlspecialchars($data['amount'] . ' ' . $data['currency'], ENT_QUOTES, 'UTF-8') . ' but has not confirmed it yet. It is kept as pending and counted as refunded once PaynetEasy confirms it; the order status is not changed now. No new refund of this payment can be sent before that: open the payment again later to check it.</p>';
                }
                echo json_encode(array(
                    'message' => $message,
                    'warning' => !$refundConfirmed,
                    'error' => false
                ));

//                $response_string = sprintf(
//                    '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" fill="currentColor" class="bi bi-check-circle-fill" viewBox="0 0 16 16"><path d="M16 8A8 8 0 1 1 0 8a8 8 0 0 1 16 0zm-3.97-3.03a.75.75 0 0 0-1.08.022L7.477 9.417 5.384 7.323a.75.75 0 0 0-1.06 1.06L6.97 11.03a.75.75 0 0 0 1.079-.02l3.992-4.99a.75.75 0 0 0-.01-1.05z"/></svg> <h2>Success!</h2><p>The Payment %2$s has been %1$s successfully.%3$s<strong>Transaction ID:</strong>  %4$s.%5$s <strong>Approval Code:</strong> %6$s.%7$s <strong>RRN:</strong> %8$s</p><div class="buttonbox"><button type="button" id="donebutton" class="btn btn-primary">Ok</button></div>',
//                "refunded",
//                $currencies->format($post['amount'], true, $order_currency, $currency_value),
//                "<br /><br />",
//                $orders_payment_transaction_id,
//                "<br />",
//                $orders_payment_approval_code,
//                "<br />",
//                $orders_payment_rrn
//                );
//
//                $result = array(
//                    'message' => $response_string,
//                    'error' => false
//                );
//                echo json_encode($result);
//
            } else {

                $result = array(
                    'message' => '<span class="warn warning"></span> <span class="text-error">Error while updating Order totals!</span>',
                    'error' => true
                );
                echo json_encode($result);

            }

        }
    }

    private function signPaymentRequest($requestFields, $endpointId, $merchantControl)
    {
        $base = '';
        $base .= $endpointId;
        $base .= $requestFields['client_orderid'];
        $base .= (int) round((float) $requestFields['amount'] * 100);
        $base .= $requestFields['email'];

        return $this->signString($base, $merchantControl);
    }

    private function signString($s, $merchantControl)
    {
        return sha1($s . $merchantControl);
    }

}