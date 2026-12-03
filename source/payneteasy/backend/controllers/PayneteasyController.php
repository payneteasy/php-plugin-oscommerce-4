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
    
    function formatCurrencyRaw($total, $currency_code = null, $currency_value = null)
    {

        if (!isset($currency_code)) {
            $currency_code = DEFAULT_CURRENCY;
        }

        $currencies = \Yii::$container->get('currencies');
        if (!isset($currency_value) || !is_numeric($currency_value)) {
            $currency_value = $currencies->currencies[$currency_code]['value'];
        }

        return number_format(self::round($total * $currency_value, $currencies->currencies[$currency_code]['decimal_places']), $currencies->currencies[$currency_code]['decimal_places'], '.', '');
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
        } else {
            $this->showError('Parent payment record not found!');
        }

        if( !$order_id ) $this->showError('The order id is missing.');

        $cartInstance = new \common\classes\shopping_cart((int)$order_id);
        if (is_object($cartInstance)) {
            $managerInstance = \common\services\OrderManager::loadManager($cartInstance);
            if (is_object($managerInstance)) {
                $orderInstance = $managerInstance->getOrderInstanceWithId('\common\classes\Order', (int)$order_id);
                if (is_object($orderInstance)) {
                    // The keys of the platform the order belongs to, not of a platform from the request
                    $platformId = (int)($orderInstance->info['platform_id'] ?? 0);
                    if ($platformId > 0) {
                        Yii::$app->get('platform')->config($platformId)->constant_up();
                        $managerInstance->set('platform_id', $platformId);
                    }
                }
            }
        }
        if (empty($platformId)) $this->showError('The platform of the order is not found.');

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

        try {
            $response = $paynetApi->return($data, $payment_payneteasy_payment_method, $sandbox, $action_url, $payment_payneteasy_endpoint_id);
        } catch (\Throwable $e) {
            $this->showError('The refund could not be sent to PaynetEasy. Please try again later.');
        }

        if (in_array(trim((string)($response['type'] ?? '')), ['error', 'validation-error'], true) || trim((string)($response['status'] ?? '')) === 'error') {
            $this->showError($response['error-message'] ?? 'PaynetEasy refused the refund.');
        }
        // Only an answer that accepted this refund request (it has a serial number)
        if (trim((string)($response['type'] ?? '')) !== 'async-response' || trim((string)($response['serial-number'] ?? '')) === '') {
            $this->showError('PaynetEasy did not accept the refund. Check the payment in the PaynetEasy account.');
        }

        // The refund is processed asynchronously: wait briefly for the final answer.
        // The status is asked for this refund request (by its serial number): without it
        // the gateway answers with the last operation of the payment, e.g. an earlier refund.
        $refundSerial = trim((string)($response['serial-number'] ?? ''));
        $refundConfirmed = false;
        for ($i = 0; $i < 5; $i++) {
            $statusData = [
                'login' => MODULE_PAYMENT_PAYNETEASY_LOGIN,
                'client_orderid' => (string)$order_id,
                'orderid' => $transactionId,
            ];
            $statusData['control'] = $this->signString($statusData['login'] . $statusData['client_orderid'] . $statusData['orderid'], MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY);
            if ($refundSerial !== '') {
                $statusData['by-request-sn'] = $refundSerial;
            }
            try {
                $state = $paynetApi->status($statusData, $payment_payneteasy_payment_method, $sandbox, $action_url, $payment_payneteasy_endpoint_id);
            } catch (\Throwable $e) {
                break;
            }
            $final = trim((string)($state['status'] ?? ''));
            if (in_array($final, ['declined', 'error', 'filtered'], true)) {
                // Declined: nothing is recorded
                $this->showError($state['error-message'] ?? 'PaynetEasy declined the refund.');
            }
            // Confirmed only by an approved reversal that answers this refund request
            $refundConfirmed = $final === 'approved'
                && trim((string)($state['transaction-type'] ?? '')) === 'reversal'
                && $refundSerial !== ''
                && trim((string)($state['by-request-sn'] ?? '')) === $refundSerial;
            if ($refundConfirmed) {
                break;
            }
            sleep(1);
        }
        // Not confirmed after the wait: the gateway accepted the request, so the refund
        // is still recorded (a second attempt would send a second refund), with a warning.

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
            $orderPayment->orders_payment_status = \common\helpers\OrderPayment::OPYS_REFUNDED;
            $orderPayment->orders_payment_amount = $post['amount'];
            $orderPayment->orders_payment_currency = trim($order_currency);
            $orderPayment->orders_payment_currency_rate = (float) $currency_value;
            $orderPayment->orders_payment_snapshot = json_encode(\common\helpers\OrderPayment::getOrderPaymentSnapshot($orderInstance));
            $orderPayment->orders_payment_transaction_status = $refundConfirmed ? 'OK' : 'Not confirmed';
            $orderPayment->orders_payment_transaction_commentary = $refundConfirmed ? '' : 'PaynetEasy accepted the refund but has not confirmed it yet. Check its final status in the PaynetEasy account.';
            $orderPayment->orders_payment_date_create = date('Y-m-d H:i:s');
            $orderPayment->orders_payment_transaction_full = json_encode($response);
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

                if ($refundConfirmed) {
                    $message = '<h2>Success!</h2><p>The refund of ' . htmlspecialchars($data['amount'] . ' ' . $data['currency'], ENT_QUOTES, 'UTF-8') . ' has been confirmed by PaynetEasy.</p>';
                } else {
                    $message = '<h2>Warning!</h2><p>PaynetEasy accepted the refund of ' . htmlspecialchars($data['amount'] . ' ' . $data['currency'], ENT_QUOTES, 'UTF-8') . ' but has not confirmed it yet. The refund is recorded, the order status is not changed. Check its final status in the PaynetEasy account before refunding again.</p>';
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