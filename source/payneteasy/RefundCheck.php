<?php

namespace common\modules\orderPayment\payneteasy;

use common\modules\orderPayment\payneteasy\api\PaynetApi;

/**
 * Refunds the gateway accepted but did not confirm while the merchant waited.
 *
 * Such a refund is kept as a pending child record of the payment (OPYS_PROCESSING, transaction
 * status 'Pending'): the shop does not count it as refunded, and no new refund of the payment is
 * sent while it is pending. Earlier versions recorded it as refunded at once (OPYS_REFUNDED,
 * transaction status 'Not confirmed'); those records are checked the same way.
 *
 * The gateway is asked about each pending refund by the serial number of its refund request
 * (kept in the stored answer to that request):
 * - an approved reversal for that request: the refund is recorded (or confirmed), the order
 *   status becomes Refunded or Partially refunded, as for a refund confirmed at once;
 * - a declined, failed or filtered answer for that request: the record becomes refused, its
 *   amount can be refunded again;
 * - anything else (in progress, no answer, an answer about another operation): it stays pending.
 *
 * A refund whose request got no answer (the connection broke after the request was sent)
 * is kept pending as well, without a serial number: it is asked about by the refunded total of
 * the payment (total-reversal-amount), and taken as not made when the gateway still shows a
 * smaller total NOT_MADE_SECONDS after it was sent.
 *
 * The caller holds the refund lock of the payment (lock()).
 */
class RefundCheck
{
    const PENDING = 'Pending';
    const NOT_CONFIRMED = 'Not confirmed';

    /** At most this many gateway requests about pending refunds in one admin request */
    const MAX_CHECKS = 5;

    /** After a notification: one gateway request at most, the answer to the gateway waits for it */
    const MAX_CHECKS_AFTER_NOTIFICATION = 1;

    /**
     * A refund whose request got no answer is taken as not made when the gateway still shows
     * a smaller refunded total this long after it was sent (as in the Drupal module)
     */
    const NOT_MADE_SECONDS = 1800;

    /**
     * The refund lock of a payment record, the same lock the refund itself is sent under.
     */
    public static function lock($paymentId, $wait)
    {
        $row = tep_db_fetch_array(tep_db_query("SELECT GET_LOCK('payneteasy_refund_" . (int) $paymentId . "', " . (int) $wait . ") AS l"));

        return (string) ($row['l'] ?? '') === '1';
    }

    public static function unlock($paymentId)
    {
        tep_db_query("SELECT RELEASE_LOCK('payneteasy_refund_" . (int) $paymentId . "')");
    }

    /**
     * The pending refund records of the payment records of this module: of one payment record
     * ($paymentId > 0) or of every payment record of the order.
     *
     * @return \common\models\OrdersPayment[]
     */
    public static function pendingRecords($orderId, $paymentId = 0)
    {
        $query = \common\models\OrdersPayment::find()
            ->where([
                'orders_payment_order_id' => (int) $orderId,
                'orders_payment_module'   => 'payneteasy',
                'orders_payment_is_credit' => 0,
            ])
            ->andWhere(['>', 'orders_payment_id_parent', 0])
            ->andWhere(['or',
                ['orders_payment_status' => \common\helpers\OrderPayment::OPYS_PROCESSING, 'orders_payment_transaction_status' => self::PENDING],
                ['orders_payment_status' => \common\helpers\OrderPayment::OPYS_REFUNDED, 'orders_payment_transaction_status' => self::NOT_CONFIRMED],
            ])
            ->orderBy(['orders_payment_id' => SORT_ASC]);
        if ((int) $paymentId > 0) {
            $query->andWhere(['orders_payment_id_parent' => (int) $paymentId]);
        }

        return $query->all();
    }

    /**
     * Whether a pending refund of the payment record keeps a new refund from being sent: a
     * refund not counted as refunded yet (a refund of an earlier version is counted already,
     * so the amount left to refund is right).
     */
    public static function blocksNewRefund($orderId, $paymentId)
    {
        foreach (self::pendingRecords($orderId, $paymentId) as $record) {
            if ((int) $record->orders_payment_status === \common\helpers\OrderPayment::OPYS_PROCESSING) {
                return true;
            }
        }

        return false;
    }

    /**
     * Asks the gateway about the pending refunds of one payment record and records the final
     * results. The caller holds the refund lock of the payment record and has set up the
     * settings of the platform of the order.
     *
     * @param \common\models\OrdersPayment $payment The payment record (not a refund record)
     * @param object $order The order (\common\classes\Order)
     */
    public static function checkPayment($payment, $order, $maxChecks = self::MAX_CHECKS)
    {
        $checked = 0;
        foreach (self::pendingRecords($payment->orders_payment_order_id, $payment->orders_payment_id) as $record) {
            // A refund whose request got no answer is asked about by the refunded total of the
            // payment; any other record without the serial number of its request cannot be asked
            // about (only earlier versions may have left one; it is counted as refunded already)
            $serial = self::serialOf($record);
            $lost = $serial === '' ? self::lostOf($record) : null;
            if ($serial === '' && $lost === null) {
                continue;
            }
            if ($checked++ >= $maxChecks) {
                break;
            }
            try {
                if ($lost !== null) {
                    $result = self::askTotal($record->orders_payment_order_id, $record->orders_payment_transaction_id, $lost['expected']);
                    if ($result === 'approved') {
                        self::apply($record, $payment, $order, 'approved');
                    } elseif ($result === 'absent' && !$lost['legacy'] && time() - $lost['sent'] > self::NOT_MADE_SECONDS) {
                        self::apply($record, $payment, $order, 'not_made');
                    }
                    continue;
                }
                $result = self::ask($record->orders_payment_order_id, $record->orders_payment_transaction_id, $serial);
                if ($result === 'approved' || $result === 'declined') {
                    self::apply($record, $payment, $order, $result);
                } elseif ($result === 'unexpected') {
                    self::addNote($record->orders_payment_order_id, 'PaynetEasy: the answer about the refund of '
                        . self::amountText($record) . ' is approved, but not as a refund. The refund stays pending; check it in the PaynetEasy account.', true);
                }
            } catch (\Throwable $e) {
                // The refund stays pending: it is asked about again next time
                self::logFailure('the refund check failed', $e, $payment->orders_payment_order_id);
            }
        }

        return $checked;
    }

    /**
     * After a signed notification about the order: the pending refunds of all its payment
     * records, each only when its refund lock is free at once. Nothing is thrown.
     */
    public static function checkOrder($order)
    {
        try {
            $left = self::MAX_CHECKS_AFTER_NOTIFICATION;
            $orderId = (int) $order->order_id;
            $paymentIds = [];
            foreach (self::pendingRecords($orderId) as $record) {
                $paymentIds[(int) $record->orders_payment_id_parent] = true;
            }
            foreach (array_keys($paymentIds) as $paymentId) {
                if ($left <= 0) {
                    break;
                }
                if (!self::lock($paymentId, 0)) {
                    continue;
                }
                try {
                    $payment = \common\helpers\OrderPayment::getRecord($paymentId);
                    if ($payment instanceof \common\models\OrdersPayment
                        && (string) $payment->orders_payment_module === 'payneteasy'
                        && (int) $payment->orders_payment_order_id === $orderId
                        && (int) $payment->orders_payment_id_parent === 0) {
                        $left -= self::checkPayment($payment, $order, $left);
                    }
                } finally {
                    self::unlock($paymentId);
                }
            }
        } catch (\Throwable $e) {
            self::logFailure('the refund check after a notification failed', $e, (int) ($order->order_id ?? 0));
        }
    }

    /**
     * The final result of a refund request: 'approved', 'declined', 'unexpected' (approved, but
     * not as a reversal: not taken as the refund) or '' (not final, not known, or an answer about
     * another operation). Only a status answer about this refund request of this payment of this
     * order counts.
     *
     * @throws \Throwable When the gateway cannot be asked
     */
    public static function ask($orderId, $transactionId, $serial)
    {
        $orderId = (string) (int) $orderId;
        $transactionId = trim((string) $transactionId);
        $serial = trim((string) $serial);
        if (!ctype_digit($transactionId) || $serial === '') {
            return '';
        }

        $state = self::status($orderId, $transactionId, $serial);

        $field = function ($name) use ($state) {
            return isset($state[$name]) && is_scalar($state[$name]) ? trim((string) $state[$name]) : '';
        };
        if ($field('type') !== 'status-response' || $field('by-request-sn') !== $serial
            || $field('paynet-order-id') !== $transactionId || $field('merchant-order-id') !== $orderId) {
            return '';
        }
        $status = $field('status');
        $reversal = strtolower($field('transaction-type')) === 'reversal';
        if ($status === 'approved') {
            if ($reversal) {
                return 'approved';
            }
            \Yii::error('PaynetEasy: the approved answer about a refund request is not a reversal ('
                . (preg_match('/^[a-z_-]{1,20}$/', strtolower($field('transaction-type'))) ? strtolower($field('transaction-type')) : '?')
                . '), the refund stays pending; order ' . (int) $orderId, 'payneteasy');
            return 'unexpected';
        }
        if ($reversal && in_array($status, ['declined', 'error', 'filtered'], true)) {
            return 'declined';
        }

        return '';
    }

    /**
     * The status answer of the gateway about a payment, about one request of it when $serial
     * is given.
     *
     * @throws \Throwable When the gateway cannot be asked
     */
    private static function status($orderId, $transactionId, $serial)
    {
        $sandbox = MODULE_PAYMENT_PAYNETEASY_SANDBOX == 'Yes';
        $action_url = $sandbox ? MODULE_PAYMENT_PAYNETEASY_SANDBOX_URL : MODULE_PAYMENT_PAYNETEASY_LIVE_URL;
        $paynetApi = new PaynetApi(
            MODULE_PAYMENT_PAYNETEASY_LOGIN,
            MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY,
            MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID,
            MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD,
            $sandbox
        );
        $data = [
            'login' => MODULE_PAYMENT_PAYNETEASY_LOGIN,
            'client_orderid' => (string) (int) $orderId,
            'orderid' => trim((string) $transactionId),
        ];
        $data['control'] = sha1($data['login'] . $data['client_orderid'] . $data['orderid'] . MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY);
        if ((string) $serial !== '') {
            $data['by-request-sn'] = (string) $serial;
        }

        return $paynetApi->status($data, MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD, $sandbox, $action_url, MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID);
    }

    /**
     * The serial number of the refund request of a refund record (its stored answer).
     */
    public static function serialOf($record)
    {
        $answer = json_decode((string) $record->orders_payment_transaction_full, true);
        $serial = is_array($answer) && isset($answer['serial-number']) && is_scalar($answer['serial-number'])
            ? trim((string) $answer['serial-number']) : '';

        return preg_match('/^[0-9A-Za-z-]{1,64}$/', $serial) ? $serial : '';
    }

    /**
     * What the stored answer of a refund whose request got no answer says: the refunded total
     * of the payment the gateway shows once the refund is made (cents), when it was sent, and
     * whether that total is uncertain ('legacy': the gateway did not show its refunded total
     * before the refund, it differed from the refunds recorded in the shop, or refunds of earlier
     * versions were not confirmed). An uncertain refund is never taken as not made by itself.
     * NULL for any other record.
     */
    public static function lostOf($record)
    {
        $answer = json_decode((string) $record->orders_payment_transaction_full, true);
        if (!is_array($answer) || (int) ($answer['lost-answer'] ?? 0) !== 1
            || !is_int($answer['expected-total'] ?? null) || !is_int($answer['sent'] ?? null)) {
            return null;
        }

        return [
            'expected' => $answer['expected-total'],
            'sent' => $answer['sent'],
            'legacy' => !empty($answer['legacy']),
        ];
    }

    /**
     * The stored answer of a refund whose request got no answer (see lostOf()).
     */
    public static function lostAnswer($expectedCents, $legacy)
    {
        return ['lost-answer' => 1, 'expected-total' => (int) $expectedCents, 'sent' => time(), 'legacy' => $legacy ? 1 : 0];
    }

    /**
     * The amount counted as refunded for a payment record (its refund records), in cents.
     */
    public static function refundedCents($paymentId)
    {
        $cents = 0;
        foreach (\common\models\OrdersPayment::find()->where([
            'orders_payment_id_parent' => (int) $paymentId,
            'orders_payment_module'    => 'payneteasy',
            'orders_payment_status'    => \common\helpers\OrderPayment::OPYS_REFUNDED,
        ])->all() as $record) {
            $cents += (int) round((float) $record->orders_payment_amount * 100);
        }

        return $cents;
    }

    /**
     * Whether a refund of an earlier version recorded as refunded is not confirmed yet.
     */
    public static function hasUnconfirmed($orderId, $paymentId)
    {
        foreach (self::pendingRecords($orderId, $paymentId) as $record) {
            if ((string) $record->orders_payment_transaction_status === self::NOT_CONFIRMED) {
                return true;
            }
        }

        return false;
    }

    /**
     * A refund whose request got no answer, by the refunded total of the payment (there is no
     * serial number to ask about): 'approved' when the refunded total the gateway shows covers
     * $expectedCents, 'absent' when it shows a smaller total, or no refund at all (the last
     * operation is the approved sale itself), '' when this cannot be told (in progress, no
     * refunded total in an answer about another operation, an answer about another payment).
     *
     * @throws \Throwable When the gateway cannot be asked
     */
    public static function askTotal($orderId, $transactionId, $expectedCents)
    {
        $state = self::paymentState($orderId, $transactionId);
        if ($state === null || $state['status'] === 'processing' || $state['status'] === '') {
            return '';
        }
        if ($state['total'] !== null) {
            return $state['total'] >= (int) $expectedCents ? 'approved' : 'absent';
        }

        return $state['status'] === 'approved' && $state['type'] === 'sale' ? 'absent' : '';
    }

    /**
     * The refunded total the gateway shows for the payment, in cents: its total-reversal-amount,
     * 0 when the last operation is the approved sale without that field, NULL when it is not
     * known (no usable answer, the gateway cannot be asked).
     */
    public static function gatewayRefundedCents($orderId, $transactionId)
    {
        try {
            $state = self::paymentState($orderId, $transactionId);
        } catch (\Throwable $e) {
            self::logFailure('the refunded total could not be asked', $e, $orderId);
            return null;
        }
        if ($state === null || $state['status'] === 'processing') {
            return null;
        }
        if ($state['total'] !== null) {
            return $state['total'];
        }

        return $state['status'] === 'approved' && $state['type'] === 'sale' ? 0 : null;
    }

    /**
     * The last operation of the payment as the gateway shows it (status, operation, refunded
     * total in cents or NULL); NULL for an answer that is not about this payment of this order.
     *
     * @throws \Throwable When the gateway cannot be asked
     */
    private static function paymentState($orderId, $transactionId)
    {
        $transactionId = trim((string) $transactionId);
        if (!ctype_digit($transactionId)) {
            return null;
        }
        $answer = self::status($orderId, $transactionId, '');
        $field = function ($name) use ($answer) {
            return isset($answer[$name]) && is_scalar($answer[$name]) ? trim((string) $answer[$name]) : '';
        };
        if ($field('type') !== 'status-response' || $field('paynet-order-id') !== $transactionId
            || $field('merchant-order-id') !== (string) (int) $orderId) {
            return null;
        }
        $total = $field('total-reversal-amount');

        return [
            'status' => $field('status'),
            'type'   => strtolower($field('transaction-type')),
            'total'  => preg_match('/^\d+(\.\d+)?$/', $total) ? (int) round((float) $total * 100) : null,
        ];
    }

    private static function amountText($record)
    {
        return number_format((float) $record->orders_payment_amount, 2, '.', '') . ' '
            . preg_replace('/[^A-Z]/', '', strtoupper((string) $record->orders_payment_currency));
    }

    /**
     * Records the final result of a pending refund.
     */
    private static function apply($record, $payment, $order, $result)
    {
        $wasCounted = (int) $record->orders_payment_status === \common\helpers\OrderPayment::OPYS_REFUNDED;
        $amount = self::amountText($record);
        $orderId = $record->orders_payment_order_id;

        if ($result === 'approved') {
            $record->orders_payment_status = \common\helpers\OrderPayment::OPYS_REFUNDED;
            $record->orders_payment_transaction_status = 'OK';
            $record->orders_payment_transaction_commentary = '';
        } elseif ($result === 'not_made') {
            $record->orders_payment_status = \common\helpers\OrderPayment::OPYS_REFUSED;
            $record->orders_payment_transaction_status = 'Not made';
            $record->orders_payment_transaction_commentary = 'PaynetEasy shows no such refund.';
        } else {
            $record->orders_payment_status = \common\helpers\OrderPayment::OPYS_REFUSED;
            $record->orders_payment_transaction_status = 'Declined';
            $record->orders_payment_transaction_commentary = 'PaynetEasy declined the refund.';
        }
        if (!$record->save()) {
            return;
        }

        // The record is final now and is not asked about again: each later step is tried on its
        // own, a failure is logged and told in the note
        $failed = false;
        try {
            $order->updatePaidTotals();
        } catch (\Throwable $e) {
            $failed = true;
            self::logFailure('the paid totals were not updated after the refund check', $e, $orderId);
        }
        if ($result === 'approved') {
            try {
                // As for a refund confirmed at once: the whole payment or a part of it
                $left = (int) round((float) \common\helpers\OrderPayment::getAmountAvailable($payment) * 100);
                self::setRefundStatus($orderId, $left > 0 ? 'Partially refunded' : 'Refunded');
            } catch (\Throwable $e) {
                $failed = true;
                self::logFailure('the order status was not changed after the refund check', $e, $orderId);
            }
            $note = 'PaynetEasy confirmed the refund of ' . $amount . ($wasCounted ? '.' : '; it is counted as refunded now.');
        } elseif ($result === 'not_made') {
            $note = 'PaynetEasy did not answer the refund request of ' . $amount . ' and still shows no such refund '
                . (int) round(self::NOT_MADE_SECONDS / 60) . ' minutes later: it is taken as not made, the amount can be refunded again.';
        } else {
            $note = 'PaynetEasy declined the refund of ' . $amount
                . ($wasCounted ? '; the paid totals of the order are corrected, the amount can be refunded again.'
                    : '; the amount can be refunded again.');
        }
        if ($failed) {
            $note .= ' The order totals or status could not be updated: check the order.';
        }
        try {
            self::addNote($orderId, $note);
        } catch (\Throwable $e) {
            self::logFailure('the note after the refund check was not written', $e, $orderId);
        }
    }

    /**
     * The refund status of the order, when the shop has it (created by the module on install).
     */
    private static function setRefundStatus($orderId, $statusName)
    {
        $languages_id = \common\classes\language::get_id(DEFAULT_LANGUAGE);
        $row = tep_db_fetch_array(tep_db_query("SELECT orders_status_id FROM " . TABLE_ORDERS_STATUS
            . " WHERE orders_status_name = '" . tep_db_input($statusName) . "' AND language_id = '" . (int) $languages_id . "'"));
        if ($row) {
            \common\helpers\Order::setStatus((int) $orderId, (int) $row['orders_status_id'], [
                'customer_notified' => 1,
            ]);
        }
    }

    /**
     * A note for the merchant in the order history (the customer is not notified).
     */
    private static function addNote($orderId, $comment, $once = false)
    {
        if ($once && tep_db_fetch_array(tep_db_query("SELECT orders_id FROM " . TABLE_ORDERS_STATUS_HISTORY
                . " WHERE orders_id = '" . (int) $orderId . "' AND comments = '" . tep_db_input($comment) . "' LIMIT 1"))) {
            return;
        }
        $row = tep_db_fetch_array(tep_db_query(
            "SELECT orders_status FROM " . TABLE_ORDERS . " WHERE orders_id = '" . (int) $orderId . "'"
        ));
        if ($row) {
            \common\helpers\Order::setStatus((int) $orderId, (int) $row['orders_status'], [
                'comments' => $comment,
                'customer_notified' => 0,
            ], true);
        }
    }

    /**
     * A short log line: the class and the code only (the text may carry request data).
     */
    private static function logFailure($what, \Throwable $e, $orderId)
    {
        \Yii::error('PaynetEasy: ' . $what . ' (' . get_class($e) . ' ' . (int) $e->getCode() . '); order ' . (int) $orderId, 'payneteasy');
    }
}
