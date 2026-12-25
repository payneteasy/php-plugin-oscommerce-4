<?php
/**
 * namespace
 */
namespace common\modules\orderPayment;

/**
 * used classes
 */
use common\classes\modules\ModulePayment;
use common\classes\modules\ModuleStatus;
use common\classes\modules\ModuleSortOrder;
use common\modules\orderPayment\payneteasy\api\PaynetApi;
use common\modules\orderPayment\payneteasy\api\PaynetRequestException;

/**
 * class declaration
 */
class payneteasy extends ModulePayment {

    /**
     * variables
     */
    var $code, $title, $description, $enabled, $order_id;

    /**
     * True when the status request about a notified payment failed (nothing is known yet)
     */
    private $adoptRequestFailed = false;
    /** @var array Status of each attempt the gateway named in the last status check, by gateway id */
    private $checkedStates = [];
    /** @var array Attempts whose money the gateway reported returned or cancelled, by gateway id:
     *  the operation and the refunded total of the answer */
    private $reversedAttempts = [];

    /**
     * default values for translation
     */
    const TEXT_PAYMENT_TO_CHECK = 'The payment has to be checked by the shop. Please contact us.';
    /** Seconds the server mark "3-D Secure page shown / step over" of a payment attempt is kept */
    const THREE_DS_MARK_TTL = 3600;

    protected $defaultTranslationArray = [
        'MODULE_PAYMENT_PAYNETEASY_TEXT_TITLE' => 'PaynetEasy',
        'MODULE_PAYMENT_PAYNETEASY_TEXT_DESCRIPTION' => 'The PaynetEasy Payment Gateway enables merchants to accept credit card online during checkout.',
        'MODULE_PAYMENT_PAYNETEASY_ERROR' => 'There has been an error processing your credit card',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_JANUARY' => 'January',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_FEBRUARY' => 'February',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_MARCH' => 'March',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_APRIL' => 'April',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_MAY' => 'May',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_JUNE' => 'June',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_JULY' => 'July',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_AUGUST' => 'August',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_SEPTEMBER' => 'September',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_OCTOBER' => 'October',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_NOVEMBER' => 'November',
        'MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_DECEMBER' => 'December',
        'MODULE_PAYMENT_PAYNETEASY_RESPONSE_TEXT' => 'PaynetEasy payment completed for %1$s.%2$s <strong>Transaction ID:</strong>  %3$s.%4$s <strong>Approval Code:</strong> %5$s.%6$s <strong>RRN:</strong> %7$s',
    ];

    /**
     * class constructor
     */
    function __construct($order_id = -1) {
        parent::__construct();
        
        $this->code = 'payneteasy';
        $this->title = MODULE_PAYMENT_PAYNETEASY_TEXT_TITLE;
        $this->description = MODULE_PAYMENT_PAYNETEASY_TEXT_DESCRIPTION;
        if (!defined('MODULE_PAYMENT_PAYNETEASY_STATUS')) {
            $this->enabled = false;
            return false;
        }

        $this->sort_order = MODULE_PAYMENT_PAYNETEASY_SORT_ORDER;
        $this->enabled = ((MODULE_PAYMENT_PAYNETEASY_STATUS == 'True') ? true : false);
        $this->order_id = $order_id;
        $this->order_status = MODULE_PAYMENT_PAYNETEASY_ORDER_STATUS_ID;
        $this->paid_status = 0;
        
        if( $this->manager ) {
            $platform_id  = $this->manager->getPlatformId();
            $return_url = \Yii::$app->urlManager->createUrl('payneteasy/return-payment');
            $refund_url   = \Yii::$app->urlManager->createUrl('payneteasy/refund-payment');
            $balancepayment_url = \Yii::$app->urlManager->createUrl('payneteasy/balance-payment');
            $opyID        = \Yii::$app->request->get('opyID');
            // Values are JSON-encoded: request data must not break out of the script
            $script = 'var payneteasy = ' . json_encode([
                    'platform_id'        => (int)$platform_id,
                    'return_url'         => (string)$return_url,
                    'refund_url'         => (string)$refund_url,
                    'balancepayment_url' => (string)$balancepayment_url,
                    'opyID'              => (string)$opyID,
                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ';';
            \Yii::$app->getView()->registerJs($script);
        }

        // Card data of an unfinished checkout is not kept longer than 15 minutes
        $this->removeExpiredCardData();
        
        if ($this->checkView() == "admin") {
            $adminrefund = tep_catalog_href_link('lib/common/modules/orderPayment/payneteasy/js/adminrefund.js');
            $adminrefundcss = tep_catalog_href_link('lib/common/modules/orderPayment/payneteasy/css/adminrefund.css');
            \Yii::$app->getView()->registerJsFile($adminrefund);
            \Yii::$app->getView()->registerCssFile($adminrefundcss);
        } else {
            $branddetection = $this->assetUrl('lib/common/modules/orderPayment/payneteasy/js/BrandDetection.js');
            $creditcard = $this->assetUrl('lib/common/modules/orderPayment/payneteasy/js/creditcard.js');
            $cc = $this->assetUrl('lib/common/modules/orderPayment/payneteasy/js/cc.js');
            // A changed script (the card token field) is not taken from the browser cache
            $ccTime = @filemtime(__DIR__ . '/payneteasy/js/cc.js');
            if ($ccTime) {
                $cc .= '?v=' . (int) $ccTime;
            }
            $payneteasycss = $this->assetUrl('lib/common/modules/orderPayment/payneteasy/css/payneteasy.css');
            \Yii::$app->getView()->registerJsFile($branddetection);
            \Yii::$app->getView()->registerJsFile($creditcard);
            \Yii::$app->getView()->registerJsFile($cc);
            \Yii::$app->getView()->registerCssFile($payneteasycss);
        }
        $this->update_status();
    }

    /**
     * URL of a static file of the module. tep_href_link() adds the language or
     * currency prefix of the page (e.g. /EUR/), under which static files are not served.
     */
    protected function assetUrl($path)
    {
        $base = (class_exists('\\Yii') && isset(\Yii::$app->request) && method_exists(\Yii::$app->request, 'getBaseUrl'))
            ? \Yii::$app->request->getBaseUrl() : '';
        return rtrim($base, '/') . '/' . ltrim($path, '/');
    }

    function getScriptName() {
        global $PHP_SELF;
        if (class_exists('\Yii') && is_object(\Yii::$app)) {
            return \Yii::$app->controller->id;
        } else {
            return basename($PHP_SELF);
        }
    }
    
    function checkView() {
        $view = "admin";
        if (tep_session_name() != 'tlAdminID') {
            if ($this->getScriptName() == 'checkout' /* FILENAME_CHECKOUT_PAYMENT */) {
                $view = "checkout";
            } else {
                $view = "frontend";
            }
        }
        return $view;
    }

    function update_status() {
        if (($this->enabled == true) && ((int) MODULE_PAYMENT_PAYNETEASY_ZONE > 0)) {
            $check_flag = false;
            $check_query = tep_db_query("select zone_id from " . TABLE_ZONES_TO_GEO_ZONES . " where geo_zone_id = '" . MODULE_PAYMENT_PAYNETEASY_ZONE . "' and zone_country_id = '" . $this->billing['country']['id'] . "' order by zone_id");
            while ($check = tep_db_fetch_array($check_query)) {
                if ($check['zone_id'] < 1) {
                    $check_flag = true;
                    break;
                } elseif ($check['zone_id'] == $this->billing['zone_id']) {
                    $check_flag = true;
                    break;
                }
            }

            if ($check_flag == false) {
                $this->enabled = false;
            }
        }
    }

    function selection() {

        // The customer is choosing the payment again: drop card data left from an earlier attempt
        $this->forgetCardData();

        //if store currency not euro then ignore payneteasy payment gateway
        $transaction_currency = \Yii::$app->settings->get('currency');
        if (strtolower($transaction_currency) != "eur") {
            $this->enabled = false;
            return false;
        }
        
        $months_array     = array();
        $months_array[0]  = array('', 'Month');
        $months_array[1]  = array('01', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_JANUARY);
        $months_array[2]  = array('02', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_FEBRUARY);
        $months_array[3]  = array('03', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_MARCH);
        $months_array[4]  = array('04', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_APRIL);
        $months_array[5]  = array('05', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_MAY);
        $months_array[6]  = array('06', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_JUNE);
        $months_array[7]  = array('07', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_JULY);
        $months_array[8]  = array('08', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_AUGUST);
        $months_array[9]  = array('09', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_SEPTEMBER);
        $months_array[10] = array('10', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_OCTOBER);
        $months_array[11] = array('11', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_NOVEMBER);
        $months_array[12] = array('12', MODULE_PAYMENT_PAYNETEASY_CC_TEXT_MONTH_DECEMBER);
        
        $today         = getdate();
        $years_array   = array();
        $years_array[] = array('','Year');

        for ($i = $today['year']; $i < $today['year'] + 10; $i++) {
            $years_array[$i] = array((string) $i, (string) $i);
        }

        $logos = '';
        if( strstr(MODULE_PAYMENT_PAYNETEASY_ACCEPTED_CARDS,'American Express') ) {
            $amex = $this->assetUrl('lib/common/modules/orderPayment/payneteasy/images/amex.png');
            $logos .= '<img src="'.$amex.'" class="payneteasy-cc-logo" id="payneteasy-cc-amex" alt="American Express"/>';
        }
        if( strstr(MODULE_PAYMENT_PAYNETEASY_ACCEPTED_CARDS,'Visa') ) {
            $visa = $this->assetUrl('lib/common/modules/orderPayment/payneteasy/images/visa.png');
            $logos .= '<img src="'.$visa.'" class="payneteasy-cc-logo" id="payneteasy-cc-visa" alt="VISA"/>';
        }
        if( strstr(MODULE_PAYMENT_PAYNETEASY_ACCEPTED_CARDS,'MasterCard') ) {
            $mastercard = $this->assetUrl('lib/common/modules/orderPayment/payneteasy/images/mastercard.png');
            $logos .= '<img src="'.$mastercard.'" class="payneteasy-cc-logo" id="payneteasy-cc-mastercard" alt="Master Card"/>';
        }
        if( strstr(MODULE_PAYMENT_PAYNETEASY_ACCEPTED_CARDS,'Discover') ) {
            $discover = $this->assetUrl('lib/common/modules/orderPayment/payneteasy/images/discover.png');
            $logos .= '<img src="'.$discover.'" class="payneteasy-cc-logo" id="payneteasy-cc-discover" alt="Discover"/>';
        }
        if( strstr(MODULE_PAYMENT_PAYNETEASY_ACCEPTED_CARDS,'JCB') ) {
            $jcb = $this->assetUrl('lib/common/modules/orderPayment/payneteasy/images/jcb.png');
            $logos .= '<img src="'.$jcb.'" class="payneteasy-cc-logo" id="payneteasy-cc-jcb" alt="JCB"/>';
        }
        if( strstr(MODULE_PAYMENT_PAYNETEASY_ACCEPTED_CARDS,'Diners') ) {
            $diners = $this->assetUrl('lib/common/modules/orderPayment/payneteasy/images/diners.png');
            $logos .= '<img src="'.$diners.'" class="payneteasy-cc-logo" id="payneteasy-cc-diners-club" alt="Diners"/>';
        }

        if ($this->checkView() == "admin") {
            $paynetlogo = tep_catalog_href_link('lib/common/modules/orderPayment/payneteasy/logo/PaynetLogo.svg');
        } else {
            $paynetlogo = $this->assetUrl('lib/common/modules/orderPayment/payneteasy/logo/PaynetLogo.svg');
        }
        
        $billing_address = $this->manager->getBillingAddress();
            
        $customer_id = \Yii::$app->user->getId();

        // The card fields carry the token of this session: card data is taken only with it
        $card_token = $this->cardFormToken();

        $script = '<script type="text/javascript">'
                  . 'var payneteasy_cc_months = ' . json_encode($months_array) . ';'
                  . 'var payneteasy_cc_years = ' . json_encode($years_array) . ';'
                  . 'var payneteasy_logos = \'' . $logos . '\';'
                  . 'var payneteasy_street_address = ' . json_encode((string)($billing_address["street_address"] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ';'
                  . 'var payneteasy_postcode = ' . json_encode((string)($billing_address["postcode"] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ';'
                  . 'var payneteasy_customer_id = ' . json_encode((string)$customer_id, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ';'
                  . 'var payneteasy_payment_method = \'' . MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD . '\';'
                  . 'var payneteasy_card_token = ' . json_encode((string)$card_token) . ';'
                  . 'var payneteasy_brand_logo_path = \'' . $this->assetUrl('lib/common/modules/orderPayment/payneteasy/images') . '\';'
                . '</script>';
                
        return array('id' => $this->code,
            'module' => (MODULE_PAYMENT_PAYNETEASY_SHOWLOGO=='Yes'?'<img src="'.$paynetlogo.'" width="150px">':MODULE_PAYMENT_PAYNETEASY_FRONT_TITLE).$script
        );
    
    }

    public function install($platform_id) {
        // The refund statuses are created once, each with its own id, for every language
        foreach (['Refunded' => 5, 'Partially refunded' => 2] as $status_name => $status_group) {
            $exists = tep_db_fetch_array(tep_db_query(
                "SELECT orders_status_id FROM " . TABLE_ORDERS_STATUS . " WHERE orders_status_name = '" . tep_db_input($status_name) . "' LIMIT 1"
            ));
            if ($exists) {
                continue;
            }

            $max = tep_db_fetch_array(tep_db_query("SELECT MAX(orders_status_id) AS current_max_id FROM " . TABLE_ORDERS_STATUS));
            $new_status_id = (int) $max['current_max_id'] + 1;
            $languages_query = tep_db_query("SELECT languages_id FROM " . TABLE_LANGUAGES);
            while ($language = tep_db_fetch_array($languages_query)) {
                tep_db_query(
                    "INSERT INTO ".TABLE_ORDERS_STATUS." (orders_status_id, orders_status_groups_id, language_id, orders_status_name, 
                    orders_status_template, automated, orders_status_template_confirm, orders_status_template_sms, 
                    order_evaluation_state_id, order_evaluation_state_default, orders_status_allocate_allow, 
                    orders_status_release_deferred, orders_status_send_ga, comment_template_id, hidden) 
                    VALUES (" . $new_status_id . ", " . (int) $status_group . ", " . (int) $language['languages_id'] . ", '" . tep_db_input($status_name) . "', 'Order Status Update', 0, 'Order Status Update', '', 60, 0, 1, 0, -1, 0, 0)"
                );
            }
        }

        // The table stays when the module is removed: a new installation uses it again
        tep_db_query("CREATE TABLE IF NOT EXISTS `payneteasy_payments` (`paynet_order_id` bigint(20) unsigned NOT NULL, `merchant_order_id` int(11) NOT NULL, KEY `merchant_order_id` (`merchant_order_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci;");

        //copy ot_payneteasy.php file to orderTotal module
        if( file_exists(__DIR__."/ot_payneteasy.php") && copy(__DIR__."/ot_payneteasy.php",__DIR__."/../orderTotal/ot_payneteasy.php") ) {
            unlink(__DIR__."/ot_payneteasy.php");
        }

        parent::install($platform_id);

    }

    function process_button() {
        return false;
    }

    function _post_transaction()
    {

    }

    function _start_transaction($order)
    {
        $billing  = $order->billing;
        $shipping = $order->delivery;
        $customer = $order->customer;

        $card                         = $this->takeCardData();
        $payneteasy_card_number       = $card['number'];
        $payneteasy_card_expiry_month = $card['month'];
        $payneteasy_card_expiry_year  = $card['year'];
        $payneteasy_card_name         = $card['name'];
        $payneteasy_card_cvv          = $card['cvv'];
        $payneteasy_card_address      = $this->manager->get('payneteasy-card-address');
        $payneteasy_card_zip          = $this->manager->get('payneteasy-card-zip');
        $payneteasy_remote_address    = $this->manager->get('payneteasy-remote-address');

        $card_data = [
            'credit_card_number' => $payneteasy_card_number?:'',
            'card_printed_name' => $payneteasy_card_name?:'',
            'expire_month' => $payneteasy_card_expiry_month?:'',
            'expire_year' => $payneteasy_card_expiry_year?:'',
            'cvv2' => $payneteasy_card_cvv?:'',
        ];

        $data = [
            'client_orderid' => (string)$order->order_id,
            'order_desc' => 'Order # ' . $order->order_id,
            'amount' => $this->orderAmount($order),
            'currency' => trim($order->info['currency'])?:'',
            'address1' => $payneteasy_card_address?:$billing["street_address"],
            'city' => $billing["city"]?:$shipping["city"],
            'zip_code' => $payneteasy_card_zip?:$billing["postcode"],
            'country' => $billing["country"]["iso_code_2"]?:$shipping["country"]["iso_code_2"],
            'phone'      => $billing["telephone"]?:$shipping["telephone"],
            'email'      => $customer["email_address"],
            'ipaddress' => $_SERVER['REMOTE_ADDR'],
            'cvv2' => $card_data['cvv2'],
            'credit_card_number' => $card_data['credit_card_number'],
            'card_printed_name' => $card_data['card_printed_name'],
            'expire_month' => $card_data['expire_month'],
            'expire_year' => $card_data['expire_year'],
            'first_name' => $customer['first_name'],
            'last_name'  => $customer['last_name'],
//            'redirect_success_url'      => HTTP_SERVER.'/checkout/success?order_id='.$order->order_id,
            // The customer addresses carry the return token of the order: the result page knows its customer
            'redirect_success_url' => tep_href_link('callback/webhooks.payment.' . $this->code, 'action=success&orders_id=' . (int) $order->order_id . $this->returnTokenParam($order->order_id), 'SSL'),
//            'redirect_fail_url'      => HTTP_SERVER.'/checkout?payment_error=PaynetEasy&order_id='.$order->order_id,
            'redirect_fail_url' => tep_href_link('callback/webhooks.payment.' . $this->code, 'action=error&orders_id=' . (int) $order->order_id . $this->returnTokenParam($order->order_id), 'SSL'),
//            'redirect_url' => HTTP_SERVER.'/checkout/success?order_id='.$order->order_id,
            // Also the return address after the 3-D Secure page
            'redirect_url' => tep_href_link('callback/webhooks.payment.' . $this->code, 'action=success&orders_id=' . (int) $order->order_id . $this->returnTokenParam($order->order_id), 'SSL'),
            // The server callback has its own mark: it gets a short answer, not a page
            'server_callback_url' => tep_href_link('callback/webhooks.payment.' . $this->code, 'action=success&callback=1&orders_id=' . $order->order_id, 'SSL'),
        ];

        $payment_payneteasy_endpoint_id = MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID;

        $payment_payneteasy_control_key = MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY;

        $data['control'] = $this->signPaymentRequest($data, $payment_payneteasy_endpoint_id, $payment_payneteasy_control_key);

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

        if ($payment_payneteasy_payment_method == 'Form') {
            $response = $paynetApi->saleForm(
                $data,
                $payment_payneteasy_payment_method,
                $sandbox,
                $action_url,
                $payment_payneteasy_endpoint_id
            );
        } elseif ($payment_payneteasy_payment_method == 'Direct') {
            $response = $paynetApi->saleDirect(
                $data,
                $payment_payneteasy_payment_method,
                $sandbox,
                $action_url,
                $payment_payneteasy_endpoint_id
            );
        }

        if (isset($response['paynet-order-id'], $response['merchant-order-id'])) {
            $this->ensurePaymentsTable();
            tep_db_query(
                "INSERT INTO payneteasy_payments (paynet_order_id, merchant_order_id) 
                    VALUES (" . (int) $response['paynet-order-id'] . ", " . (int) $response['merchant-order-id'] . ")"
            );
        }
        return $response;
    }

    function _save_order() {
        global $languages_id;

        if (!empty($this->order_id) && $this->order_id > 0) {
            return;
        }

        $order = $this->manager->getOrderInstance();

        $order->save_order();

        $order->save_details();

        $order->save_products(false);

        $stock_updated = false;

        $this->order_id = $order->order_id;
    }

    function before_process()
    {
        return false;
    }

    function after_process()
    {
        $order = $this->manager->getOrderInstance();
        $since = time();
        // The attempts of the order known before this sale: none of them is the sale sent now
        $before = [];
        $rows = tep_db_query("SELECT paynet_order_id FROM payneteasy_payments WHERE merchant_order_id = " . (int) $order->order_id);
        while ($row = tep_db_fetch_array($rows)) {
            $before[] = (string) $row['paynet_order_id'];
        }

        try {
            $response = $this->_start_transaction($order);
        } catch (\Throwable $e) {
            // The details stay in the log, not in the order note
            $this->logFailure('sale failed', $e, $order->order_id);
            $accepted = !(MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD == 'Form'
                || ($e instanceof PaynetRequestException && !$e->isRequestSent()));
            if (!$accepted) {
                // The payment form request creates no payment, or the request did not reach
                // the gateway: the customer can pay again
                $this->markNotAccepted($order);
            }
            // No answer to the payment request: the gateway may have accepted it.
            // The order keeps its status, the gateway callback records the result.
            $this->addOrderNote($order->order_id, 'PaynetEasy: no answer from the gateway to the payment request. Check the payment in the PaynetEasy account before taking another one.');
            // The gateway may already have the card sale: found by the order number, it is
            // handled below like the answer to the sale (3-D Secure, the result)
            $found = $accepted ? $this->lookupLostSale($order, $since, $before) : '';
            if ($found === '') {
                $this->redirectToPaymentStep('unknown');
            }
            $response = ['paynet-order-id' => $found];
        }

        // The gateway did not accept the sale: the order is not left as placed,
        // the customer goes back to the payment step
        if (empty($response['paynet-order-id'])) {
            // A clear refusal (or a payment form without a payment): the customer can pay again.
            // Any other answer without an id is not clear: the sale may have been made.
            $refused = MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD == 'Form'
                || in_array((string) ($response['type'] ?? ''), ['validation-error', 'error'], true);
            if ($refused) {
                $this->markNotAccepted($order);
            }
            $this->addOrderNote($order->order_id, 'PaynetEasy: the answer to the payment request is not clear. Check the payment in the PaynetEasy account before taking another one.');
            $found = $refused ? '' : $this->lookupLostSale($order, $since, $before);
            if ($found === '') {
                $this->redirectToPaymentStep('unknown');
            }
            $response['paynet-order-id'] = $found;
        }

        $status = $this->safePaymentStatus($order);

        // A card sale without a 3-D Secure page is usually finished within seconds:
        // wait for its result, the customer does not come back through the gateway
        if (MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD == 'Direct') {
            for ($attempt = 0; $attempt < 10 && trim($status['status'] ?? '') === 'processing' && empty($status['html']); $attempt++) {
                sleep(1);
                $status = $this->safePaymentStatus($order);
            }
        }

        // Not a final result (in progress, unknown status or no usable answer):
        // the order is not shown as placed and paid
        if (!$this->isFinalStatus($status)) {
            if (MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD == 'Form'
                && strpos((string) ($response['redirect-url'] ?? ''), 'https://') === 0) {
                tep_redirect($response['redirect-url']);
            }
            if (MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD == 'Direct' && !empty($status['html'])) {
                // The 3-D Secure page of the gateway; it returns the customer to the result page
                $this->showThreeDsPage($status);
            }
            // The customer waits on the result page until the gateway gives the result
            tep_redirect($this->resultUrl($order));
        }

        // The server callback may record the same result at the same time
        $result = '';
        try {
            $result = $this->applyStatus($order, $status);
        } catch (\Throwable $e) {
            $this->logFailure('the result was not recorded', $e, $order->order_id);
            $this->redirectToPaymentStep('unknown');
        }

        // A decline that could not be recorded is still final: the customer may pay again
        if ($result === 'not_saved' && $this->finalState($status) !== 'approved') {
            $this->redirectToPaymentStep('declined');
        }
        // Being recorded by another request, or not recorded: the customer waits on the result
        // page, which records and checks the result again; the cart is kept
        if ($result === 'busy' || $result === 'not_saved') {
            tep_redirect($this->resultUrl($order));
        }

        // Recorded by the callback already: the customer sees the result itself
        if ($result === 'recorded') {
            $state = $this->finalState($status);
            $result = $state === 'approved' ? 'paid' : $state;
        }

        if ($result === 'mismatch') {
            $this->redirectToPaymentStep('check');
        }
        // The cart is emptied for a paid order only: after a decline the customer pays again
        if ($result === 'approved' || $result === 'paid') {
            $this->clearCart($order);
        }
        if ($result === 'declined' || $result === 'error') {
            $this->redirectToPaymentStep('declined');
        }
    }

    /**
     * A card sale of the order sent at $since got no usable answer: the gateway is asked for the
     * sale by the order number (a status request without the gateway id). A sale of this order
     * that the shop does not know yet, of the order amount and currency, a sale operation created
     * around $since, is stored as the payment attempt of the order: its gateway id is returned,
     * its result is then asked as usual. A notification of the gateway may have stored it for this
     * order meanwhile: that id is returned too. The attempts of the order known before the sale
     * ($before) are never taken. Any other answer changes nothing ('').
     */
    private function lookupLostSale($order, $since, array $before)
    {
        $orderId = (string) (int) $order->order_id;
        if ((int) $orderId <= 0) {
            return '';
        }

        $sandbox = MODULE_PAYMENT_PAYNETEASY_SANDBOX == 'Yes';
        $action_url = $sandbox ? MODULE_PAYMENT_PAYNETEASY_SANDBOX_URL : MODULE_PAYMENT_PAYNETEASY_LIVE_URL;
        $data = [
            'login' => MODULE_PAYMENT_PAYNETEASY_LOGIN,
            'client_orderid' => $orderId,
        ];
        $data['control'] = $this->signString(MODULE_PAYMENT_PAYNETEASY_LOGIN . $orderId, MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY);

        try {
            $paynetApi = new PaynetApi(
                MODULE_PAYMENT_PAYNETEASY_LOGIN,
                MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY,
                MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID,
                MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD,
                $sandbox
            );
            $answer = (array) $paynetApi->status($data, MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD, $sandbox, $action_url, MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID);
        } catch (\Throwable $e) {
            \Yii::error('PaynetEasy: the sale was not looked up by the order number (' . get_class($e) . '); order ' . $orderId, 'payneteasy');
            return '';
        }

        $field = function ($name) use ($answer) {
            return isset($answer[$name]) && is_scalar($answer[$name]) ? trim((string) $answer[$name]) : '';
        };
        $paynetId = $field('paynet-order-id');
        if ($field('type') !== 'status-response' || $field('merchant-order-id') !== $orderId || !preg_match('/^[1-9][0-9]{0,18}$/', $paynetId)) {
            // An answer about this order, or an answer without an order (an error answer): its code
            // goes to the log, unless the gateway has no sale of the order
            if (in_array($field('merchant-order-id'), [$orderId, ''], true) && !($field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND')) {
                // Only the code of the answer goes to the log
                \Yii::error('PaynetEasy: the sale was not found by the order number: '
                    . (preg_match('/^[a-z-]{1,30}$/', $field('type')) ? $field('type') : '?') . ' '
                    . (preg_match('/^[a-z-]{1,20}$/', $field('status')) ? $field('status') : '?') . ' '
                    . (preg_match('/^[0-9]{1,10}$/', $field('error-code')) ? $field('error-code') : '-') . '; order ' . $orderId, 'payneteasy');
            }
            return '';
        }

        $this->ensurePaymentsTable();
        // A payment the shop already knows is not the lost sale: an attempt of the order from before
        // this sale, or a payment of another order. Only a notification of the gateway may have
        // stored the sale for this very order meanwhile (it is checked below like a new one)
        $known = tep_db_fetch_array(tep_db_query("SELECT merchant_order_id FROM payneteasy_payments WHERE paynet_order_id = " . $paynetId . " LIMIT 1"));
        if (in_array($paynetId, $before, true) || ($known && (string) (int) $known['merchant_order_id'] !== $orderId)) {
            return '';
        }

        // The same order number may belong to another shop on the endpoint or to an old database:
        // only the sale of the order amount and currency, created around the time of the request,
        // is taken (the gateway gives the time with its zone)
        $created = strtotime($field('transaction-date'));
        $differs = [];
        if (strtolower($field('transaction-type')) !== 'sale') {
            $differs[] = 'operation type';
        }
        if (!is_numeric($field('amount'))
            || (int) round((float) $field('amount') * 100) !== (int) round((float) $this->orderAmount($order) * 100)) {
            $differs[] = 'amount';
        }
        if (strtoupper($field('currency')) !== strtoupper(trim((string) $order->info['currency']))) {
            $differs[] = 'currency';
        }
        if (!$created || $created < $since - 600 || $created > $since + 3600) {
            $differs[] = 'time';
        }
        if ($differs) {
            $what = implode(' and ', $differs);
            \Yii::error('PaynetEasy: the payment ' . $paynetId . ' found by the order number is not the sale of this order (' . $what . '), not attached; order ' . $orderId, 'payneteasy');
            if ($known) {
                // Attached to this order already (by a notification): no note that it was not attached
                return '';
            }
            // The merchant is told once per payment
            $prefix = 'PaynetEasy: a payment ' . $paynetId . ' was found by the order number but not attached';
            $this->addOrderNote($orderId, $prefix . ': its '
                . $what . (count($differs) > 1 ? ' do' : ' does') . ' not match the order. Check the payment.', $prefix);
            return '';
        }

        if ($known) {
            return $paynetId;
        }

        // A notification may store the same id meanwhile: one row
        tep_db_query(
            "INSERT INTO payneteasy_payments (paynet_order_id, merchant_order_id) SELECT " . $paynetId . ", " . (int) $orderId
            . " FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM payneteasy_payments WHERE paynet_order_id = " . $paynetId . " AND merchant_order_id = " . (int) $orderId . ")"
        );
        $this->addOrderNote($orderId, 'PaynetEasy: the card payment ' . $paynetId . ', whose request got no answer, was found in the gateway and attached to the order.');

        return $paynetId;
    }

    /**
     * The sale was not accepted: the order is not left as placed, the customer goes back to the payment step
     */
    private function markNotAccepted($order)
    {
        if ($this->failedStatusId() > 0) {
            \common\helpers\Order::setStatus($order->order_id, $this->failedStatusId(), [
                'comments' => 'PaynetEasy: the payment request was not accepted',
                'customer_notified' => 0,
            ]);
        } else {
            $this->addOrderNote($order->order_id, 'PaynetEasy: the payment request was not accepted');
        }
        $this->redirectToPaymentStep('not_accepted');
    }

    public function call_webhooks() {
        $isCallback = (string) ($_GET['callback'] ?? '') === '1';
        $orderId = $_REQUEST['merchant_order'] ?? $_REQUEST['orders_id'] ?? '';
        $orderId = is_scalar($orderId) ? (string) $orderId : '';

        try {
            // The kind of the request is known before the order is read: a signed request of the
            // gateway, the customer of the order, or anyone else
            $kind = $this->requestKind($orderId);
            if ($kind === '') {
                $this->answerUnknownRequest($isCallback);
            }
            $this->handleResult($orderId, $isCallback, $kind === 'signed');
        } catch (\Throwable $e) {
            // The end of the request in Yii (\yii\base\ExitException, e.g. after a redirect) is not a failure
            if (is_a($e, 'yii\base\ExitException')) {
                throw $e;
            }
            $this->logFailure('the result request failed', $e, ctype_digit($orderId) ? (int) $orderId : 0);
            // The gateway repeats the notification; the customer is not told more than that the
            // result is not known yet
            if ($isCallback) {
                http_response_code(503);
                header('Retry-After: 60');
                exit('retry');
            }
            $this->redirectToPaymentStep('unknown');
        }
    }

    /**
     * The return of the customer or a notification of the gateway about the payment of the order.
     * Only for a signed request of the gateway ($signed) or the customer of the order (see requestKind()).
     */
    private function handleResult($orderId, $isCallback, $signed)
    {
        // The same signed request is handled once in 3 seconds: a repeat waits (the customer
        // return and the notification carry the same signature, each has its own window)
        if ($signed && !$this->claimWindow('signed|' . ($isCallback ? 'callback' : 'return') . '|'
                . strtolower(trim((string) $_REQUEST['control'])), 3)) {
            if ($isCallback) {
                http_response_code(503);
                header('Retry-After: 3');
                exit('busy');
            }
            $this->waitPage((int) $orderId, 3);
        }
        // A signed return or notification about a payment attempt: its 3-D Secure step is over,
        // the result page does not show the page of the bank for it any more
        if ($signed) {
            $this->writeThreeDsMark((string) $_REQUEST['orderid']);
        }

        // Only orders sent to the gateway by this module; a callback for a payment whose
        // answer to the payment request was lost is accepted once the gateway confirms it
        // (also for a newer attempt of the order whose answer was lost, when the notification is signed)
        $known = ctype_digit($orderId) ? tep_db_fetch_array(tep_db_query(
            "SELECT paynet_order_id FROM payneteasy_payments WHERE merchant_order_id = " . (int) $orderId
        )) : false;
        if ($known && $signed) {
            $notified_id = (string) ($_REQUEST['orderid'] ?? '');
            $stored = tep_db_fetch_array(tep_db_query(
                "SELECT paynet_order_id FROM payneteasy_payments WHERE merchant_order_id = " . (int) $orderId
                . " AND paynet_order_id = " . (int) $notified_id . " LIMIT 1"
            ));
            if (!$stored) {
                $this->adoptCallbackPayment((int) $orderId);
            }
            // The notified payment could not be checked now: the stored attempts do not decide
            // about it, the gateway sends the notification again
            if ($isCallback && $this->adoptRequestFailed) {
                http_response_code(503);
                header('Retry-After: 60');
                exit('retry');
            }
        }
        // A payment id is taken from a request signed by the gateway only
        if (!ctype_digit($orderId) || (!$known && !($signed && $this->adoptCallbackPayment((int) $orderId)))) {
            // The gateway could not be asked about the notified payment: it is not refused,
            // the gateway sends the notification again
            if ($isCallback && $this->adoptRequestFailed) {
                http_response_code(503);
                header('Retry-After: 60');
                exit('retry');
            }
            if (!$isCallback) {
                // The customer gets the text of the shop only
                $this->redirectToPaymentStep('unknown');
            }
            http_response_code(400);
            exit('error');
        }

        // The customer asks the gateway about the order once in 3 seconds at most: inside the window
        // the waiting page is shown without a request (signed requests have their own window above)
        if (!$signed && !$this->claimWindow('order|' . (int) $orderId, 3)) {
            $this->waitPage((int) $orderId, 3);
        }

        $order = $this->manager->getOrderInstanceWithId('\common\classes\Order', (int) $orderId);

        try {
            $status = $this->getPaymentStatus($order);
        } catch (\Throwable $e) {
            $this->logFailure('status failed', $e, $order->order_id);
            // No answer from the gateway: the gateway repeats the notification, the customer waits
            if ($isCallback) {
                http_response_code(503);
                header('Retry-After: 60');
                exit('retry');
            }
            $this->waitPage((int) $order->order_id);
        }

        $result = $this->applyStatus($order, $status);

        if ($result === 'recorded') {
            $state = $this->finalState($status);
            $result = $state === 'approved' ? 'paid' : $state;
        }

        if ($result === 'busy' || $result === 'not_saved') {
            // Another request records the result, or it could not be recorded now: the gateway
            // repeats the notification, the customer waits (the page records it again); a decline
            // that could not be recorded is still final, the customer may pay again
            if (!$isCallback) {
                if ($result === 'not_saved' && $this->finalState($status) !== 'approved') {
                    $this->redirectToPaymentStep('declined');
                }
                $this->waitPage((int) $order->order_id);
            }
            http_response_code(503);
            header('Retry-After: 60');
            exit('busy');
        }
        // The gateway needs only the answer code: it stops sending the notification after
        // HTTP 200, so 200 only for a final result; a status that is not final yet is
        // answered so that the gateway sends the notification again
        if ($isCallback) {
            if (!in_array($result, ['paid', 'approved', 'declined', 'error', 'mismatch', 'reversed'], true)) {
                http_response_code(503);
                header('Retry-After: 60');
                exit('retry');
            }
            // A signed notification is about its own payment: a refusal or a returned payment of another
            // attempt does not answer it while the gateway gave no final status of the notified payment
            // itself (its answer was not usable), the gateway sends it again
            $notified = trim((string) ($_REQUEST['orderid'] ?? ''));
            if (in_array($result, ['declined', 'error', 'reversed'], true) && $this->isSignedCallback((string) $orderId)
                && trim((string) ($status['paynet-order-id'] ?? '')) !== $notified
                && !in_array($this->checkedStates[$notified] ?? '', ['approved', 'declined', 'filtered', 'error', 'reversed'], true)) {
                http_response_code(503);
                header('Retry-After: 60');
                exit('retry');
            }
            // The cart is emptied when the payment is recorded
            if ($result === 'approved') {
                $this->clearCart($order);
            }
            // The gateway could not be asked about the notified payment (the result of another
            // attempt is recorded): the gateway sends the notification again
            if ($this->isSignedCallback((string) $orderId) && ($this->checkedStates[$notified] ?? '') === 'unchecked'
                && trim((string) ($status['paynet-order-id'] ?? '')) !== $notified) {
                http_response_code(503);
                header('Retry-After: 60');
                exit('retry');
            }
            // A refund of the order that the gateway had not confirmed while the merchant waited
            // is asked about now (the answer to the gateway does not depend on it)
            if ($signed) {
                \common\modules\orderPayment\payneteasy\RefundCheck::checkOrder($order);
            }
            exit('OK');
        }

        if ($result === 'paid' || $result === 'approved') {
            // An order recorded before: only its customer's session empties the cart
            if ($result === 'approved' || $this->isOrderOfSession($order)) {
                $this->clearCart($order);
            }
            tep_redirect(tep_href_link('checkout/success', 'order_id=' . (int) $order->order_id, 'SSL'));
        }
        // The customer gets the texts of the payment step, chosen by their codes (as after the sale)
        if ($result === 'mismatch') {
            $this->redirectToPaymentStep('check');
        }
        if ($result === 'error' || $result === 'declined') {
            $this->redirectToPaymentStep('declined');
        }
        if ($result === 'reversed') {
            // The money of the payment was returned: the result is not known to the customer,
            // the shop checks the payment
            $this->redirectToPaymentStep('unknown');
        }
        // Direct mode: the 3-D Secure page that came after the customer was sent to this page is
        // shown to the customer of the order once per payment attempt (notifications have been
        // answered above; signed returns of the gateway never get it)
        if (!$signed && MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD == 'Direct'
            && trim((string) ($status['status'] ?? '')) === 'processing'
            && isset($status['html']) && is_string($status['html']) && trim($status['html']) !== ''
            && $this->mayShowThreeDsPage($status)
            && $this->writeThreeDsMark((string) $status['paynet-order-id'])) {
            // Shown only when the server mark of the attempt was written: otherwise the next
            // refresh could not know that the page was shown
            $this->showThreeDsPage($status);
        }
        // Not final yet (in progress, no usable answer, an operation that is not the sale):
        // the customer waits, the page asks again
        $this->waitPage((int) $order->order_id);
    }

    /**
     * Status of the order payment; a failed request gives no status (the result is not known)
     */
    private function safePaymentStatus($order)
    {
        try {
            return $this->getPaymentStatus($order);
        } catch (\Throwable $e) {
            return ['status' => ''];
        }
    }

    /**
     * Final gateway status: approved, declined (filtered is a decline) or error; '' otherwise
     */
    private function finalState(array $status)
    {
        $state = trim((string) ($status['status'] ?? ''));
        if ($state === 'filtered') {
            return 'declined';
        }

        return in_array($state, ['approved', 'declined', 'error'], true) ? $state : '';
    }

    private function isFinalStatus(array $status)
    {
        return $this->finalState($status) !== '';
    }

    /**
     * The result page of the order: the return address of the gateway
     */
    private function resultUrl($order)
    {
        return $this->resultUrlFor((int) $order->order_id);
    }

    private function resultUrlFor($orderId)
    {
        return tep_href_link('callback/webhooks.payment.' . $this->code, 'action=success&orders_id=' . (int) $orderId . $this->returnTokenParam($orderId), 'SSL');
    }

    /**
     * Return token of the order: the first 32 hex digits of an HMAC of the order number with the
     * control key. Nothing is stored; '' without a control key.
     */
    private function returnToken($orderId)
    {
        $key = trim((string) MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY);
        if ($key === '' || (int) $orderId <= 0) {
            return '';
        }

        return substr(hash_hmac('sha256', 'return:' . (int) $orderId, $key), 0, 32);
    }

    /**
     * The return token as a parameter of a customer address ('' without a control key)
     */
    private function returnTokenParam($orderId)
    {
        $token = $this->returnToken($orderId);

        return $token !== '' ? '&rt=' . $token : '';
    }

    /**
     * Kind of a request to the result address, found before the order is read:
     * 'signed' (a valid signature of the gateway for the order), 'owner' (the return token of the
     * order in the address, or the customer of this session placed the order), '' for anyone else.
     * A server notification (callback=1) is taken with the signature of the gateway only.
     */
    private function requestKind($orderId)
    {
        if ($this->isSignedCallback($orderId)) {
            return 'signed';
        }
        if ((string) ($_GET['callback'] ?? '') === '1' || !preg_match('/^[1-9][0-9]{0,9}$/', $orderId)) {
            return '';
        }

        $token = $_GET['rt'] ?? '';
        $expected = $this->returnToken($orderId);
        if ($expected !== '' && is_string($token) && hash_equals($expected, strtolower($token))) {
            return 'owner';
        }

        // Orders placed before the return token: the customer of the session only
        return $this->isSessionCustomerOrder((int) $orderId) ? 'owner' : '';
    }

    /**
     * The answer to a request that is neither signed by the gateway nor of the customer of the
     * order: the same for any order number (whether the order exists, its payment method and
     * result). Nothing is read, locked, asked or written.
     *
     * @return never
     */
    private function answerUnknownRequest($isCallback)
    {
        if ($isCallback) {
            http_response_code(400);
            exit('error');
        }
        // The home page of the shop (the Yii home address where the shop defines no home page file)
        tep_redirect(defined('FILENAME_DEFAULT') ? tep_href_link(FILENAME_DEFAULT, '', 'SSL') : \Yii::$app->getHomeUrl());
        exit;
    }

    /**
     * True when the 3-D Secure page of this payment attempt was shown neither in this session nor
     * (by the server mark) anywhere else, and no signed request about the attempt came. Without a
     * session or when the server mark can not be read the page is not shown here: the customer
     * waits on the result page as before.
     */
    private function mayShowThreeDsPage(array $status)
    {
        $attempt = trim((string) ($status['paynet-order-id'] ?? ''));
        if (!preg_match('/^[1-9][0-9]{0,19}$/', $attempt) || session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        $shown = isset($_SESSION['payneteasy_3ds_shown']) && is_array($_SESSION['payneteasy_3ds_shown'])
            ? $_SESSION['payneteasy_3ds_shown'] : [];
        if (isset($shown[$attempt])) {
            return false;
        }

        return $this->readThreeDsMark($attempt) === false;
    }

    /**
     * The file of the server mark of a payment attempt (the folder of the claimWindow() files), or
     * '' when the folder can not be used safely. The name ends with '.3ds': the cleanup of the
     * window files does not remove it, the marks have their own lifetime (THREE_DS_MARK_TTL).
     */
    private function threeDsMarkFile($attempt)
    {
        if (!preg_match('/^[1-9][0-9]{0,19}$/', (string) $attempt)) {
            return '';
        }
        $dir = rtrim(sys_get_temp_dir(), '/') . '/payneteasy_window_' . (function_exists('posix_geteuid') ? posix_geteuid() : 'u');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return '';
        }
        // A directory of another user or a link in the shared temporary folder is not used
        if (is_link($dir) || (function_exists('posix_geteuid') && @fileowner($dir) !== posix_geteuid())) {
            return '';
        }

        // Now and then the marks that ended long ago are removed
        if (mt_rand(1, 100) === 1) {
            foreach ((array) glob($dir . '/*.3ds') as $old) {
                if (is_string($old) && preg_match('/\/[0-9a-f]{64}\.3ds$/', $old) && !is_link($old)
                    && @filemtime($old) < time() - self::THREE_DS_MARK_TTL) {
                    @unlink($old);
                }
            }
        }

        // The control key of the shop is part of the hash, as for the window files
        $file = $dir . '/' . hash('sha256', 'osc4|' . (string) MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY . '|3ds|' . (string) $attempt) . '.3ds';

        return is_link($file) ? '' : $file;
    }

    /**
     * The server mark of a payment attempt: true when it was set within THREE_DS_MARK_TTL,
     * false when there is none, null when it can not be read.
     */
    private function readThreeDsMark($attempt)
    {
        $file = $this->threeDsMarkFile($attempt);
        if ($file === '') {
            return null;
        }
        clearstatcache(true, $file);
        if (!file_exists($file)) {
            return false;
        }
        $time = @filemtime($file);
        if ($time === false) {
            return null;
        }

        return $time >= time() - self::THREE_DS_MARK_TTL;
    }

    /**
     * Sets the server mark of a payment attempt; false when it could not be written.
     */
    private function writeThreeDsMark($attempt)
    {
        $file = $this->threeDsMarkFile($attempt);
        if ($file === '') {
            return false;
        }

        return @file_put_contents($file, (string) time()) !== false && @touch($file);
    }

    /**
     * Outputs the 3-D Secure page of the gateway (it returns the customer to the result page) and
     * remembers in the session and on the server (writeThreeDsMark()) that the page of this payment
     * attempt was shown: a used page of the bank is not posted again, the result page shows the
     * waiting page instead.
     *
     * @return never
     */
    private function showThreeDsPage(array $status)
    {
        $attempt = trim((string) ($status['paynet-order-id'] ?? ''));
        // A failed mark does not stop the page here: after the sale it is the only chance to
        // show it, the result page then does not show it (it can not read or write the mark)
        $this->writeThreeDsMark($attempt);
        if ($attempt !== '' && session_status() === PHP_SESSION_ACTIVE) {
            $shown = isset($_SESSION['payneteasy_3ds_shown']) && is_array($_SESSION['payneteasy_3ds_shown'])
                ? $_SESSION['payneteasy_3ds_shown'] : [];
            $shown[$attempt] = time();
            // A few recent attempts are enough
            arsort($shown);
            $_SESSION['payneteasy_3ds_shown'] = array_slice($shown, 0, 10, true);
        }
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Pragma: no-cache');
        }
        print $status['html'];
        exit;
    }

    /**
     * A page that asks again in a few seconds; the gateway only needs the answer code.
     * The customer's requests to the gateway are limited per order (claimWindow()).
     *
     * @return never
     */
    private function waitPage($orderId, $seconds = 10)
    {
        header('Cache-Control: no-store');
        $refresh = $orderId > 0 ? (int) $seconds . ';url=' . htmlspecialchars($this->resultUrlFor($orderId), ENT_QUOTES, 'UTF-8') : (string) (int) $seconds;
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            . '<meta http-equiv="refresh" content="' . $refresh . '"></head>'
            . '<body><div style="text-align: center;width: 100%;"><p>The payment is being processed. This page will refresh in a few seconds; please do not pay again.</p></div></body></html>';
        exit;
    }

    /**
     * A callback names a payment the shop has no record of (the answer to the payment
     * request was lost): the payment is recorded for the order only when the gateway
     * says it belongs to this order.
     */
    private function adoptCallbackPayment($orderId)
    {
        $paynetId = (string) ($_REQUEST['orderid'] ?? '');
        // A payment id is never taken from a request without the signature of the gateway
        if ($orderId <= 0 || !preg_match('/^\d{1,20}$/', $paynetId) || !$this->isSignedCallback((string) $orderId)) {
            return false;
        }

        $row = tep_db_fetch_array(tep_db_query(
            "SELECT payment_class FROM " . TABLE_ORDERS . " WHERE orders_id = '" . (int) $orderId . "'"
        ));
        if (!$row || $row['payment_class'] !== $this->code) {
            return false;
        }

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
            'client_orderid' => (string) $orderId,
            'orderid' => $paynetId,
        ];
        $data['control'] = $this->signStatusRequest($data, MODULE_PAYMENT_PAYNETEASY_LOGIN, MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY);

        try {
            $response = $paynetApi->status($data, MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD, $sandbox, $action_url, MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID);
        } catch (\Throwable $e) {
            // Nothing is known about the payment now: a notification is answered so that
            // the gateway sends it again
            $this->adoptRequestFailed = true;
            $this->logFailure('status for a notified payment failed', $e, $orderId);
            return false;
        }

        // The gateway answers for any id: only an answer about this payment of this order counts
        if (trim((string) ($response['paynet-order-id'] ?? '')) !== $paynetId
            || trim((string) ($response['merchant-order-id'] ?? '')) !== (string) $orderId
            || trim((string) ($response['status'] ?? '')) === '') {
            // A notification signed by the gateway names a payment of this order: an answer
            // that does not confirm it yet (an error answer) is not a refusal, it comes again
            $this->adoptRequestFailed = true;
            return false;
        }

        $this->ensurePaymentsTable();
        // Two requests with the same id (notification and return) store one row
        tep_db_query(
            "INSERT INTO payneteasy_payments (paynet_order_id, merchant_order_id) SELECT " . $paynetId . ", " . (int) $orderId
            . " FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM payneteasy_payments WHERE paynet_order_id = " . $paynetId . " AND merchant_order_id = " . (int) $orderId . ")"
        );

        return true;
    }

    /**
     * Records the gateway result of the order once, under the lock of the order:
     * the customer return and the server callback come almost together.
     *
     * The order status is changed only while the order waits for its payment
     * (the status it was placed with, or the status of a failed attempt):
     * a status set by the merchant is kept, an approved payment is still recorded.
     *
     * @return string paid (recorded before), approved, mismatch, declined, error,
     *                recorded (this result was recorded before), busy (another request holds
     *                the order), not_saved (the result could not be recorded), reversed
     *                (the money of the payment was returned), unconfirmed (an approved
     *                operation that is not the sale), or the not final status
     */
    private function applyStatus($order, array $status)
    {
        $raw = trim((string) ($status['status'] ?? ''));
        $state = $this->finalState($status);
        // The merchant notes about a returned payment or another operation are written under
        // the lock of the order as well
        if ($state === '' && !in_array($raw, ['reversed', 'unconfirmed'], true) && !$this->reversedAttempts) {
            return $raw;
        }

        $lock = 'payneteasy_order_' . (int) $order->order_id;
        $locked = tep_db_fetch_array(tep_db_query("SELECT GET_LOCK('" . $lock . "', 30) AS l"));
        if ((string) ($locked['l'] ?? '') !== '1') {
            return 'busy';
        }

        try {
            $paid = \common\models\OrdersPayment::find()->where([
                'orders_payment_order_id' => $order->order_id,
                'orders_payment_module'   => $this->code,
                'orders_payment_status'   => \common\helpers\OrderPayment::OPYS_SUCCESSFUL,
            ])->exists();

            // Every attempt whose money was returned gets its own note, whichever attempt decides
            $decisive = preg_replace('/[^0-9]/', '', (string) ($status['paynet-order-id'] ?? ''));
            foreach ($this->reversedAttempts as $reversedId => $reversal) {
                // A failed note does not stop the result: it is written at the next check
                try {
                    // A refund made in the shop: the gateway shows exactly the refunds the shop
                    // recorded for this payment, nothing to check
                    if ($paid && $this->isShopRefund($order, (string) $reversedId, $reversal)) {
                        continue;
                    }
                    $this->noteReversal($order, (string) $reversedId, $paid, $raw === 'reversed' && (string) $reversedId === $decisive);
                } catch (\Throwable $e) {
                    $this->logFailure('the note about a returned payment was not written', $e, $order->order_id);
                }
            }
            if ($raw === 'reversed') {
                return $paid ? 'paid' : 'reversed';
            }
            if ($raw === 'unconfirmed') {
                $type = strtolower(trim((string) ($status['transaction-type'] ?? '')));
                $prefix = 'PaynetEasy: the payment ' . $decisive . " has an approved operation '"
                    . (preg_match('/^[a-z_-]{1,20}$/', $type) ? $type : '?') . "' that is not the sale";
                $this->addOrderNote($order->order_id, $prefix . ($paid
                    ? '; the order was recorded as paid before: check the payment.'
                    : '; the order was not marked as paid. Check the payment.'), $prefix);
                // An order recorded as paid before stays paid: the notification is answered
                return $paid ? 'paid' : 'unconfirmed';
            }
            if ($state === '') {
                return $raw;
            }

            if ($paid) {
                return 'paid';
            }

            // A record of this gateway transaction; an answer without a transaction id matches nothing
            $transactionId = trim((string) ($status['paynet-order-id'] ?? ''));
            if ($transactionId !== '' && \common\models\OrdersPayment::find()->where([
                'orders_payment_order_id'       => $order->order_id,
                'orders_payment_module'         => $this->code,
                'orders_payment_transaction_id' => $transactionId,
            ])->exists()) {
                return 'recorded';
            }

            if ($state === 'approved' && !$this->isPaidInFull($order, $status)) {
                // The paid amount is not the order total: nothing is recorded as paid
                $this->addOrderNote($order->order_id, $this->mismatchNote($status));
                return 'mismatch';
            }

            $approved = $state === 'approved';
            $payment = preg_replace('/[^0-9]/', '', $transactionId);
            if (!$this->savePayment($order, $status, $approved)) {
                // Nothing recorded: the gateway repeats the notification, the customer waits
                \Yii::error('PaynetEasy: the ' . $state . ' result of the payment ' . $payment . ' was not recorded; order ' . (int) $order->order_id, 'payneteasy');
                if ($approved) {
                    // One note per payment: the time of the first failure
                    $prefix = 'PaynetEasy: payment ' . $payment . ' was approved but could not be recorded in the order';
                    try {
                        $this->addOrderNote($order->order_id, $prefix . ' at ' . date('Y-m-d H:i:s')
                            . '; if the order is paid now, ignore this note, otherwise check the order and the payment.', $prefix);
                    } catch (\Throwable $e) {
                        $this->logFailure('the note about an unrecorded payment was not written', $e, $order->order_id);
                    }
                }
                return 'not_saved';
            }

            try {
                $newStatus = $approved ? $this->paidStatusId() : $this->failedStatusId();
                if ($newStatus > 0 && $this->mayChangeOrderStatus($order->order_id)) {
                    \common\helpers\Order::setStatus($order->order_id, $newStatus, [
                        'comments' => '',
                        'customer_notified' => 0,
                    ]);
                } elseif ($approved) {
                    $this->addOrderNote($order->order_id, 'PaynetEasy: payment ' . $payment
                        . ' was approved and recorded. The order status set before is kept.');
                }
            } catch (\Throwable $e) {
                // The payment is recorded already: a repeated request finds it and does not
                // change the order status, so the merchant is told here
                $this->logFailure('the order status was not changed', $e, $order->order_id);
                if ($approved) {
                    try {
                        $this->addOrderNote($order->order_id, 'PaynetEasy: payment ' . $payment
                            . ' was approved and recorded, but the order status could not be changed; check the order.');
                    } catch (\Throwable $ignored) {
                        // The log line above stays
                    }
                }
            }

            return $state;
        } finally {
            tep_db_query("SELECT RELEASE_LOCK('" . $lock . "')");
        }
    }

    /**
     * Whether a returned payment is explained by the refunds made in the shop: the operation is
     * a refund (reversal; not a chargeback, cancel or void) and the refunded total the gateway
     * shows equals the refunds of this payment recorded in the shop: the counted ones, or the
     * counted and the pending ones (a pending refund may not be made at the gateway yet).
     */
    private function isShopRefund($order, $paynetId, $reversal)
    {
        if (!is_array($reversal) || ($reversal['type'] ?? '') !== 'reversal'
            || !preg_match('/^\d+(\.\d+)?$/', (string) ($reversal['total'] ?? ''))) {
            return false;
        }
        $counted = 0;
        $pending = 0;
        $found = false;
        foreach (\common\models\OrdersPayment::find()->where([
            'orders_payment_order_id'       => $order->order_id,
            'orders_payment_module'         => $this->code,
            'orders_payment_transaction_id' => $paynetId,
            'orders_payment_status'         => [\common\helpers\OrderPayment::OPYS_REFUNDED, \common\helpers\OrderPayment::OPYS_PROCESSING],
        ])->andWhere(['>', 'orders_payment_id_parent', 0])->all() as $record) {
            $found = true;
            $cents = (int) round((float) $record->orders_payment_amount * 100);
            if ((int) $record->orders_payment_status === \common\helpers\OrderPayment::OPYS_REFUNDED) {
                $counted += $cents;
            } else {
                $pending += $cents;
            }
        }
        $total = (int) round((float) $reversal['total'] * 100);

        return $found && ($total === $counted || $total === $counted + $pending);
    }

    /**
     * The money of the payment was returned or cancelled at the gateway (reversal, chargeback,
     * cancel, void): one note per payment. $paid: the order was recorded as paid before;
     * $decisive: this payment decides the result of the order (it is not marked as paid).
     * Called under the lock of the order.
     */
    private function noteReversal($order, $paynetId, $paid, $decisive)
    {
        $prefix = 'PaynetEasy: the money of the payment ' . preg_replace('/[^0-9]/', '', (string) $paynetId)
            . ' was returned or cancelled at the gateway (refund, chargeback or cancel).';
        if ($paid) {
            $end = ' The order was recorded as paid before: check the payment and the order in the PaynetEasy account.';
        } elseif ($decisive) {
            $end = ' The order is not marked as paid: check the payment in the PaynetEasy account.';
        } else {
            $end = ' Check the payment and the order in the PaynetEasy account.';
        }
        $this->addOrderNote($order->order_id, $prefix . $end, $prefix);
    }

    /**
     * A short log line about a failure: the class and the numeric code only (for a gateway
     * request: the cURL error or the HTTP code). The text of an exception may carry request
     * or customer data (addresses, card numbers): it is not logged.
     */
    private function logFailure($what, \Throwable $e, $orderId)
    {
        \Yii::error('PaynetEasy: ' . $what . ': ' . get_class($e) . ' ' . (int) $e->getCode()
            . '; order ' . (int) $orderId, 'payneteasy');
    }

    /**
     * True while the order waits for its payment: it has the status it was placed
     * with, or the status of a failed attempt
     */
    private function mayChangeOrderStatus($order_id)
    {
        $row = tep_db_fetch_array(tep_db_query(
            "SELECT orders_status FROM " . TABLE_ORDERS . " WHERE orders_id = '" . (int) $order_id . "'"
        ));
        if (!$row) {
            return false;
        }

        $waiting = [$this->failedStatusId(), (int) (defined('DEFAULT_ORDERS_STATUS_ID') ? DEFAULT_ORDERS_STATUS_ID : 1)];
        if ((int) $this->order_status > 0) {
            $waiting[] = (int) $this->order_status;
        }

        return in_array((int) $row['orders_status'], $waiting, true);
    }

    /**
     * Payment record of the gateway result: successful for an approved sale, cancelled otherwise.
     * False when it was not saved (also when saving failed with an exception).
     */
    private function savePayment($order, array $status, $approved)
    {
        try {
            return $this->savePaymentRecord($order, $status, $approved);
        } catch (\Throwable $e) {
            $this->logFailure('the payment record was not saved', $e, $order->order_id);
            return false;
        }
    }

    private function savePaymentRecord($order, array $status, $approved)
    {
        $orderPayment = new \common\models\OrdersPayment();
        $orderPayment->orders_payment_module = $this->code;
        $orderPayment->orders_payment_module_name = $this->title;
        $orderPayment->orders_payment_transaction_id = (string) ($status['paynet-order-id'] ?? '');
        $orderPayment->orders_payment_id_parent = 0;
        $orderPayment->orders_payment_order_id = $order->order_id;
        $orderPayment->orders_payment_is_credit = 0;
        $orderPayment->orders_payment_status = $approved ? \common\helpers\OrderPayment::OPYS_SUCCESSFUL : \common\helpers\OrderPayment::OPYS_CANCELLED;
        $orderPayment->orders_payment_amount = $this->orderAmount($order);
        $orderPayment->orders_payment_currency = trim($order->info['currency']);
        $orderPayment->orders_payment_currency_rate = (float) $order->info['currency_value'];
        $orderPayment->orders_payment_snapshot = json_encode(\common\helpers\OrderPayment::getOrderPaymentSnapshot($order));
        $orderPayment->orders_payment_transaction_status = $approved ? 'OK' : '';
        $orderPayment->orders_payment_transaction_commentary = '';
        $orderPayment->orders_payment_date_create = date('Y-m-d H:i:s');
        $orderPayment->orders_payment_transaction_full = json_encode($status);

        return (bool) $orderPayment->save();
    }

    /**
     * Status of a paid order: the setting, or 100006 of earlier versions; 0 when the
     * status does not exist in the shop (the order status is not changed then)
     */
    private function paidStatusId()
    {
        return $this->existingStatusId(defined('MODULE_PAYMENT_PAYNETEASY_PAID_STATUS_ID') ? (int) MODULE_PAYMENT_PAYNETEASY_PAID_STATUS_ID : 0, 100006);
    }

    /**
     * Status of an order whose payment failed: the setting, or 5 of earlier versions
     */
    private function failedStatusId()
    {
        return $this->existingStatusId(defined('MODULE_PAYMENT_PAYNETEASY_FAILED_STATUS_ID') ? (int) MODULE_PAYMENT_PAYNETEASY_FAILED_STATUS_ID : 0, 5);
    }

    private function existingStatusId($configured, $default)
    {
        static $known = [];
        $id = $configured > 0 ? $configured : $default;
        if (!isset($known[$id])) {
            $known[$id] = (bool) tep_db_fetch_array(tep_db_query(
                "SELECT orders_status_id FROM " . TABLE_ORDERS_STATUS . " WHERE orders_status_id = '" . (int) $id . "' LIMIT 1"
            ));
        }

        return $known[$id] ? $id : 0;
    }

    /**
     * True for a request with a valid signature of the gateway for the order
     */
    private function isSignedCallback($orderId)
    {
        $field = function ($name) {
            return isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name]) ? trim((string) $_REQUEST[$name]) : '';
        };
        $key = trim((string) MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY);

        return $key !== '' && $orderId !== '' && $field('status') !== ''
            && $field('client_orderid') === $orderId
            && preg_match('/^\d{1,20}$/', $field('orderid'))
            && hash_equals(sha1($field('status') . $field('orderid') . $field('client_orderid') . $key), strtolower($field('control')));
    }

    /**
     * A time window per key: true when the key was not claimed in the last $seconds (the window
     * starts now), false inside the window. One small file per key in the temporary folder;
     * when the folder can not be used safely, no window is kept (true).
     */
    private function claimWindow($key, $seconds)
    {
        $dir = rtrim(sys_get_temp_dir(), '/') . '/payneteasy_window_' . (function_exists('posix_geteuid') ? posix_geteuid() : 'u');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return true;
        }
        // A directory of another user or a link in the shared temporary folder is not used
        if (is_link($dir) || (function_exists('posix_geteuid') && @fileowner($dir) !== posix_geteuid())) {
            return true;
        }

        // Now and then the files of windows that ended long ago are removed
        if (mt_rand(1, 100) === 1) {
            foreach ((array) glob($dir . '/*') as $old) {
                if (is_string($old) && preg_match('/\/[0-9a-f]{64}$/', $old) && !is_link($old) && @filemtime($old) < time() - 600) {
                    @unlink($old);
                }
            }
        }

        // Shops of the same system user have their own windows: the control key of the shop is
        // part of the hash (it never appears in a file name in clear)
        $file = $dir . '/' . hash('sha256', 'osc4|' . (string) MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY . '|' . (string) $key);
        if (is_link($file)) {
            return true;
        }
        $handle = @fopen($file, 'c+');
        if (!$handle) {
            return true;
        }

        try {
            flock($handle, LOCK_EX);
            $now = microtime(true);
            $last = (float) stream_get_contents($handle);
            // A time in the future (a changed clock) does not keep the window
            if ($last > $now - $seconds && $last <= $now + 1) {
                return false;
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, sprintf('%.3F', $now));

            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * The customer of this session (0 without a signed-in customer)
     */
    private function sessionCustomerId()
    {
        $session_customer = 0;
        if (!\Yii::$app->user->isGuest) {
            $session_customer = (int) \Yii::$app->user->getId();
        }
        if ($session_customer <= 0) {
            $session_customer = (int) ($_SESSION['customer_id'] ?? 0);
        }

        return $session_customer;
    }

    /**
     * True when the customer of the order is the customer of this session
     */
    private function isOrderOfSession($order)
    {
        $session_customer = $this->sessionCustomerId();

        return $session_customer > 0 && $session_customer === (int) $order->customer['id'];
    }

    /**
     * True when the customer of this session placed the order. Without a signed-in customer
     * nothing is read; any failure counts as not the customer.
     */
    private function isSessionCustomerOrder($orderId)
    {
        try {
            $session_customer = $this->sessionCustomerId();
            if ($session_customer <= 0 || $orderId <= 0) {
                return false;
            }

            return (bool) tep_db_fetch_array(tep_db_query(
                "SELECT orders_id FROM " . TABLE_ORDERS . " WHERE orders_id = " . (int) $orderId
                . " AND customers_id = " . (int) $session_customer . " LIMIT 1"
            ));
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function clearCart($order)
    {
        if ((int) $order->customer['id'] <= 0) {
            return;
        }
        tep_db_query("DELETE FROM " . TABLE_CUSTOMERS_BASKET . " WHERE customers_id = '" . (int) $order->customer['id'] . "'");
        tep_db_query("DELETE FROM " . TABLE_CUSTOMERS_BASKET_ATTRIBUTES . " WHERE customers_id = '" . (int) $order->customer['id'] . "'");
    }

    /**
     * Back to the payment step with a message chosen by its code: no text comes from the address
     */
    private function redirectToPaymentStep($code)
    {
        tep_redirect(tep_href_link(FILENAME_CHECKOUT_PAYMENT, 'payment_error=' . $this->code . '&error=' . urlencode($code), 'SSL', false));
    }

    /**
     * True, if the gateway amount and currency match the order total
     */
    private function isPaidInFull($order, $status)
    {
        $amount   = trim((string) ($status['amount'] ?? ''));
        $currency = trim((string) ($status['currency'] ?? ''));

        if (!preg_match('/^\d+(\.\d{1,2})?$/', $amount)) {
            return false;
        }

        // _start_transaction() sends this amount and currency
        $expected = $this->orderAmount($order);

        return strcasecmp($currency, trim((string) $order->info['currency'])) === 0
            && (int) round((float) $amount * 100) === (int) round((float) $expected * 100);
    }

    /**
     * Order comment about an approved payment that does not match the order total
     */
    private function mismatchNote($status)
    {
        $payment  = preg_replace('/[^0-9]/', '', (string) ($status['paynet-order-id'] ?? ''));
        $amount   = preg_replace('/[^0-9.]/', '', (string) ($status['amount'] ?? ''));
        $currency = preg_replace('/[^A-Za-z]/', '', (string) ($status['currency'] ?? ''));

        return 'PaynetEasy: payment ' . trim($payment . ' (' . trim($amount . ' ' . $currency) . ')')
             . ' was approved, but it does not match the order total. The order was not marked as paid, check the payment.';
    }

    /**
     * Adds a comment to the order history once, the order status is not changed
     */
    private function addOrderNote($order_id, $comment, $prefix = '')
    {
        // With a prefix, a note that starts the same way counts as written (its end may differ)
        $match = $prefix !== ''
            ? "comments LIKE '" . tep_db_input(addcslashes($prefix, '%_\\')) . "%'"
            : "comments = '" . tep_db_input($comment) . "'";
        $exists = tep_db_fetch_array(tep_db_query(
            "SELECT orders_id FROM " . TABLE_ORDERS_STATUS_HISTORY . " WHERE orders_id = '" . (int) $order_id . "' AND " . $match . " LIMIT 1"
        ));
        if ($exists) {
            return;
        }

        $row = tep_db_fetch_array(tep_db_query(
            "SELECT orders_status FROM " . TABLE_ORDERS . " WHERE orders_id = '" . (int) $order_id . "'"
        ));
        if ($row) {
            \common\helpers\Order::setStatus((int) $order_id, (int) $row['orders_status'], [
                'comments' => $comment,
                'customer_notified' => 0,
            ], true);
        }
    }

    function get_error()
    {
        // The address carries only a code: the text shown is chosen here
        $texts = [
            'not_accepted' => 'The payment could not be started. Please try again or choose another payment method.',
            'declined'     => 'The payment was declined. Please try again or choose another payment method.',
            'check'        => self::TEXT_PAYMENT_TO_CHECK,
            'unknown'      => 'The result of the payment is not known yet. Please do not pay again: check the order in your account or contact us.',
        ];
        $code = is_string($_GET['error'] ?? null) ? $_GET['error'] : '';

        return array('title' => 'Payment error',
            'error' => htmlspecialchars($texts[$code] ?? 'The payment was not completed. Please try again.', ENT_QUOTES, 'UTF-8'));
    }

    function pre_confirmation_check()
    {
        $this->forgetCardData();

        // Card fields are entered on the shop page only in the direct mode
        $tokenValid = false;
        if (MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD == 'Direct') {
            // Card data is taken only from the card fields of this session (their token):
            // a request from another site does not start a payment. The admin pages have no
            // card fields: no card data is taken there (as before, the sale gets no card).
            $expected = $this->manager ? $this->manager->get('payneteasy-card-token') : null;
            $given = $_POST['payneteasy-card-token'] ?? '';
            $tokenValid = is_string($expected) && preg_match('/^[0-9a-f]{32}$/', $expected)
                && is_string($given) && hash_equals($expected, $given);
            if (!$tokenValid) {
                $this->dropPostedCardFields();
                if ($this->checkView() != 'admin') {
                    $this->redirectToPaymentStep('not_accepted');
                }
            }
        }
        if (MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD == 'Direct' && $tokenValid) {
            $card = json_encode([
                'number' => str_replace(' ', '', (string)($_POST['payneteasy-card-number'] ?? '')),
                'month'  => (string)($_POST['payneteasy-card-expiry-month'] ?? ''),
                'year'   => (string)($_POST['payneteasy-card-expiry-year'] ?? ''),
                'name'   => (string)($_POST['payneteasy-card-name'] ?? ''),
                'cvv'    => (string)($_POST['payneteasy-card-cvv'] ?? ''),
                'time'   => time(),
            ]);

            // The session keeps the card data only encrypted with the application key
            $this->manager->set('payneteasy-card', base64_encode(\Yii::$app->security->encryptByKey($card, $this->cardDataKey())));

            $this->dropPostedCardFields();
        }

        $this->manager->set('payneteasy-card-address', $_POST['payneteasy-card-address'] ?? '');
        $this->manager->set('payneteasy-card-zip', $_POST['payneteasy-card-zip'] ?? '');
        $this->manager->set('payneteasy-remote-address', $_SERVER['REMOTE_ADDR']);
    }

    /**
     * The card fields are not left in the request: the checkout keeps posted fields in the session
     */
    private function dropPostedCardFields()
    {
        $cardFields = ['payneteasy-card-number', 'payneteasy-card-expiry-month', 'payneteasy-card-expiry-year',
                       'payneteasy-card-name', 'payneteasy-card-cvv'];
        foreach ($cardFields as $field) {
            unset($_POST[$field], $_REQUEST[$field]);
        }
        $request = \Yii::$app->request;
        if (method_exists($request, 'setBodyParams') && is_array($request->getBodyParams())) {
            $request->setBodyParams(array_diff_key($request->getBodyParams(), array_flip($cardFields)));
        }
        $this->forgetCardData(false);
    }

    /**
     * Token of the card fields: random, kept in the session, the same for the whole session
     * (the checkout may render the payment methods again)
     */
    private function cardFormToken()
    {
        if (!$this->manager) {
            return '';
        }
        $token = $this->manager->get('payneteasy-card-token');
        if (!is_string($token) || !preg_match('/^[0-9a-f]{32}$/', $token)) {
            $token = bin2hex(random_bytes(16));
            $this->manager->set('payneteasy-card-token', $token);
        }

        return $token;
    }

    /**
     * Key for the card data in the session: it is not stored in the session.
     */
    private function cardDataKey()
    {
        return hash('sha256', 'payneteasy-card|' . (string)\Yii::$app->request->cookieValidationKey . '|' . (string)MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY, true);
    }

    /**
     * Takes the card data from the session and removes it there.
     * Data older than 15 minutes is not used.
     */
    private function takeCardData()
    {
        $empty = ['number' => '', 'month' => '', 'year' => '', 'name' => '', 'cvv' => ''];

        $card = $this->readCardData();
        $this->forgetCardData();

        if ($card === null) {
            return $empty;
        }

        return array_merge($empty, array_intersect_key($card, $empty));
    }

    /**
     * Card data from the session, or null when there is none or it is older than 15 minutes.
     */
    private function readCardData()
    {
        $stored = $this->manager ? $this->manager->get('payneteasy-card') : null;

        if (empty($stored)) {
            return null;
        }

        $json = \Yii::$app->security->decryptByKey(base64_decode((string)$stored), $this->cardDataKey());
        $card = $json === false ? null : json_decode($json, true);

        if (!is_array($card) || empty($card['time']) || time() - (int)$card['time'] > 900) {
            return null;
        }

        return $card;
    }

    /**
     * Removes the card data from the session when it is older than 15 minutes.
     */
    private function removeExpiredCardData()
    {
        if ($this->manager && $this->manager->has('payneteasy-card') && $this->readCardData() === null) {
            $this->forgetCardData();
        }
    }

    /**
     * Removes the card data from the session (including the fields of earlier versions).
     */
    private function forgetCardData($withCard = true)
    {
        if (!$this->manager) {
            return;
        }

        $fields = ['payneteasy-card-number', 'payneteasy-card-expiry-month', 'payneteasy-card-expiry-year',
                   'payneteasy-card-name', 'payneteasy-card-cvv'];

        // The checkout also copies every posted field as one_page_checkout_<field>
        $keys = $withCard ? ['payneteasy-card'] : [];
        foreach ($fields as $field) {
            $keys[] = $field;
            $keys[] = 'one_page_checkout_' . $field;
        }

        foreach ($keys as $key) {
            if ($this->manager->has($key)) {
                $this->manager->remove($key);
            }
        }
    }

    function formatCurrencyRaw($total, $currency_code = null, $currency_value = null) {

        if (!isset($currency_code)) {
            $currency_code = DEFAULT_CURRENCY;
        }

        $currencies = \Yii::$container->get('currencies');
        if (!isset($currency_value) || !is_numeric($currency_value) || (float) $currency_value <= 0) {
            $currency_value = $currencies->currencies[$currency_code]['value'];
        }
        $decimals = (int) ($currencies->currencies[$currency_code]['decimal_places'] ?? 2);

        return number_format(self::round($total * $currency_value, $decimals), $decimals, '.', '');
    }

    /**
     * The order total in the order currency, at the rate the order was placed with:
     * a later change of the rate does not change the amount of the order
     */
    private function orderAmount($order)
    {
        return $this->formatCurrencyRaw($order->info['total_inc_tax'], $order->info['currency'], $order->info['currency_value'] ?? null);
    }
	

    function isOnline() {
        return true;
    }

    public function configure_keys() {
        return array(
            'MODULE_PAYMENT_PAYNETEASY_STATUS' => array(
                'title' => 'Enable PaynetPos',
                'value' => 'True',
                'description' => 'Do you want to accept PaynetEasy payments?',
                'sort_order' => '1',
                'set_function' => 'tep_cfg_select_option(array(\'True\', \'False\'), ',
            ),
            'MODULE_PAYMENT_PAYNETEASY_FRONT_TITLE' => array(
                'title' => 'Title',
                'value' => '',
                'description' => 'PaynetEasy APP Checkout Title',
                'sort_order' => '2',
            ),
            'MODULE_PAYMENT_PAYNETEASY_SANDBOX_URL' => array(
                'title' => 'Gateway url (SANDBOX)',
                'value' => '',
                'description' => 'https://sandbox.payneteasy.com/ etc.',
                'sort_order' => '3',
            ),
            'MODULE_PAYMENT_PAYNETEASY_LIVE_URL' => array(
                'title' => 'Gateway url (LIVE)',
                'value' => '',
                'description' => 'https://gate.payneteasy.com/ etc.',
                'sort_order' => '4',
            ),
            'MODULE_PAYMENT_PAYNETEASY_THREE_D_SECURE' => array(
                'title' => '3D Secure',
                'value' => 'No',
                'description' => '3D Secure or Non 3D Secure (WORK ONLY WITH DIRECT INTEGRATION METHOD).',
                'sort_order' => '5',
                'set_function' => 'multiOption(\'dropdown\', array(\'Yes\', \'No\'), ',
            ),
            'MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID' => array(
                'title' => 'Endpoint ID',
                'value' => '',
                'description' => 'Merchant ENDPOINT ID is required to call the API',
                'sort_order' => '6',
            ),
            'MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY' => array(
                'title' => 'Control Key',
                'value' => '',
                'description' => 'Merchant Control Key is required to call the API',
                'sort_order' => '7',
            ),
            'MODULE_PAYMENT_PAYNETEASY_LOGIN' => array(
                'title' => 'Login',
                'value' => '',
                'description' => 'Request header used by the merchant resource for additional authentication when accessing the payment gateway.',
                'sort_order' => '8',
            ),
            'MODULE_PAYMENT_PAYNETEASY_SANDBOX' => array(
                'title' => 'Use Sandbox',
                'value' => 'Yes',
                'description' => 'Set No if Production Keys are set OR Set Yes if Sandbox Keys are set then Live payments will not be taken.',
                'sort_order' => '9',
                'set_function' => 'multiOption(\'dropdown\', array(\'Yes\', \'No\'), ',
            ),
            'MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD' => array(
                'title' => 'Integration method',
                'value' => 'Direct',
                'description' => 'Select integration method (Direct or Form).',
                'sort_order' => '10',
                'set_function' => 'multiOption(\'dropdown\', array(\'Direct\', \'Form\'), ',
            ),
            'MODULE_PAYMENT_PAYNETEASY_SHOWLOGO' => array(
                'title' => 'Show Logo',
                'value' => 'Yes',
                'description' => 'Set Yes to show logo at checkout page OR Set No to show only title while selecting payment method.',
                'sort_order' => '11',
                'set_function' => 'multiOption(\'dropdown\', array(\'Yes\', \'No\'), ',
            ),
            'MODULE_PAYMENT_PAYNETEASY_ZONE' => array(
                'title' => 'Payment Zone',
                'value' => '0',
                'description' => 'If a zone is selected, only enable this payment method for that zone.',
                'sort_order' => '12',
                'use_function' => '\\common\\helpers\\Zones::get_zone_class_title',
                'set_function' => 'tep_cfg_pull_down_zone_classes(',
            ),
            'MODULE_PAYMENT_PAYNETEASY_ORDER_STATUS_ID' => array(
                'title' => 'Set Order Status',
                'value' => '0',
                'description' => 'Set the status of orders made with this payment module to this value.',
                'sort_order' => '13',
                'set_function' => 'tep_cfg_pull_down_order_statuses(',
                'use_function' => '\\common\\helpers\\Order::get_order_status_name',
            ),
            'MODULE_PAYMENT_PAYNETEASY_PAID_STATUS_ID' => array(
                'title' => 'Paid Order Status',
                'value' => '100006',
                'description' => 'Status of an order whose payment was approved.',
                'sort_order' => '13',
                'set_function' => 'tep_cfg_pull_down_order_statuses(',
                'use_function' => '\\common\\helpers\\Order::get_order_status_name',
            ),
            'MODULE_PAYMENT_PAYNETEASY_FAILED_STATUS_ID' => array(
                'title' => 'Failed Payment Order Status',
                'value' => '5',
                'description' => 'Status of an order whose payment was declined or failed.',
                'sort_order' => '13',
                'set_function' => 'tep_cfg_pull_down_order_statuses(',
                'use_function' => '\\common\\helpers\\Order::get_order_status_name',
            ),
            'MODULE_PAYMENT_PAYNETEASY_SORT_ORDER' => array(
                'title' => 'Sort order of display',
                'value' => '0',
                'description' => 'Sort order of PaynetEasy display. Lowest is displayed first.',
                'sort_order' => '14',
            ),
            'MODULE_PAYMENT_PAYNETEASY_ACCEPTED_CARDS' => array(
                'title' => 'Accepted Cards',
                'value' => '',
                'description' => 'Allow Credit or Debit cards while purchasing at checkout page',
                'sort_order' => '15',
                'set_function' => "tep_cfg_select_multioption(array('American Express', 'Visa', 'MasterCard', 'Discover', 'JCB', 'Diners'),",
            ),
        );
    }



    public function describe_status_key()
    {
        return new ModuleStatus('MODULE_PAYMENT_PAYNETEASY_STATUS', 'True', 'False');
    }

    public function describe_sort_key()
    {
        return new ModuleSortOrder('MODULE_PAYMENT_PAYNETEASY_SORT_ORDER');
    }

    /**
     * Status of the order payment: all attempts of the order are checked, newest first
     * (the customer may pay in an older tab; gateway ids grow with every payment).
     * An approved sale wins (the other attempts are still checked for returned payments),
     * then a processing attempt, then any other attempt whose status is not final, then
     * a returned payment, otherwise the latest attempt. An approved return or
     * cancel of the money (reversal, chargeback, cancel, void) is not a payment: it is given as
     * 'reversed'. An approved operation of any other kind is given as 'unconfirmed' (not final).
     */
    public function getPaymentStatus($order)
    {
        // The returned payments of this check only
        $this->reversedAttempts = [];
        $attempts = [];
        $attempts_query = tep_db_query("SELECT paynet_order_id FROM payneteasy_payments WHERE merchant_order_id = '" . (int) $order->order_id . "' ORDER BY paynet_order_id DESC LIMIT 5");
        while ($row = tep_db_fetch_array($attempts_query)) {
            $attempts[] = (string) $row['paynet_order_id'];
        }
        // Without a stored attempt there is nothing to ask the gateway about
        if (!$attempts) {
            return ['status' => ''];
        }

        $sandbox = MODULE_PAYMENT_PAYNETEASY_SANDBOX;
        $action_url = MODULE_PAYMENT_PAYNETEASY_LIVE_URL;

        if ($sandbox == 'Yes')
            $sandbox = true;
        else
            $sandbox = false;

        if ($sandbox)
            $action_url = MODULE_PAYMENT_PAYNETEASY_SANDBOX_URL;

        $paynetApi = new PaynetApi(
            MODULE_PAYMENT_PAYNETEASY_LOGIN,
            MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY,
            MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID,
            MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD,
            $sandbox
        );

        $latest = null;
        $processing = null;
        $reversed = null;
        $open = null;
        $sale = null;

        foreach ($attempts as $index => $paynet_order_id) {
            $data = [
                'login' => MODULE_PAYMENT_PAYNETEASY_LOGIN,
                'client_orderid' => (string)$order->order_id,
                'orderid' => $paynet_order_id,
            ];
            $data['control'] = $this->signStatusRequest($data, MODULE_PAYMENT_PAYNETEASY_LOGIN, MODULE_PAYMENT_PAYNETEASY_CONTROL_KEY);

            if ($sale === null) {
                $response = $paynetApi->status($data, MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD, $sandbox, $action_url, MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID);
            } else {
                // The approved sale is known already: a failed request about another attempt
                // does not hide it, the remaining attempts are not asked then
                try {
                    $response = $paynetApi->status($data, MODULE_PAYMENT_PAYNETEASY_PAYMENT_METHOD, $sandbox, $action_url, MODULE_PAYMENT_PAYNETEASY_ENDPOINT_ID);
                } catch (\Throwable $e) {
                    $this->logFailure('status of another attempt failed', $e, $order->order_id);
                    // The attempts not asked are not known: a notification about one of them
                    // is answered so that the gateway sends it again
                    foreach (array_slice($attempts, $index) as $unchecked) {
                        $this->checkedStates[(string) $unchecked] = 'unchecked';
                    }
                    break;
                }
            }

            // The gateway answers for any transaction id: use only answers for this attempt
            // of this order, also when the order has one attempt only
            if (trim((string) ($response['paynet-order-id'] ?? '')) !== (string) $paynet_order_id) {
                continue;
            }
            if (trim((string) ($response['merchant-order-id'] ?? '')) !== (string) $order->order_id) {
                continue;
            }

            $state = trim((string) ($response['status'] ?? ''));
            if ($state === 'approved') {
                $type = strtolower(trim((string) ($response['transaction-type'] ?? '')));
                if (in_array($type, ['reversal', 'chargeback', 'cancel', 'void'], true)) {
                    // The last operation of the attempt returned or cancelled the money: not a payment
                    $state = 'reversed';
                } elseif ($type !== 'sale' && $type !== '') {
                    // An approved operation of another kind is not taken as the payment of the order
                    // (an answer without the operation is the sale, as before)
                    $state = 'unconfirmed';
                    \Yii::error('PaynetEasy: the approved operation of the payment ' . (int) $paynet_order_id . ' is not a sale ('
                        . (preg_match('/^[a-z_-]{1,20}$/', $type) ? $type : '?') . '), not taken as paid; order ' . (int) $order->order_id, 'payneteasy');
                }
                $response['status'] = $state;
            }
            // The status of each attempt the gateway named: a notification is answered by its own attempt
            $this->checkedStates[(string) $paynet_order_id] = $state;
            if ($state === 'approved') {
                // The approved sale wins; the other attempts are still checked for returned payments
                if ($sale === null) {
                    $sale = $response;
                }
                continue;
            }
            if ($state === 'reversed') {
                // Kept before a decline of another attempt: the merchant has to check the payment
                if ($reversed === null) {
                    $reversed = $response;
                }
                $this->reversedAttempts[(string) $paynet_order_id] = [
                    'type'  => strtolower(trim((string) ($response['transaction-type'] ?? ''))),
                    'total' => is_scalar($response['total-reversal-amount'] ?? null) ? trim((string) $response['total-reversal-amount']) : '',
                ];
                continue;
            }
            if ($state === 'processing' && $processing === null) {
                $processing = $response;
            }
            if ($open === null && $this->finalState($response) === '') {
                $open = $response;
            }
            if ($latest === null) {
                $latest = $response;
            }
        }

        // An attempt whose status is not final may still be paid: it comes before a returned
        // payment and before a decline of another attempt; a returned payment comes before a decline
        return $sale ?? $processing ?? $open ?? $reversed ?? $latest ?? ['status' => ''];
    }

    /**
     * Gateway ids do not fit into int: widen the column of tables created by older versions.
     */
    private function ensurePaymentsTable()
    {
        $column = tep_db_fetch_array(tep_db_query("SHOW COLUMNS FROM `payneteasy_payments` LIKE 'paynet_order_id'"));
        if ($column && stripos($column['Type'], 'bigint') !== 0) {
            tep_db_query("ALTER TABLE `payneteasy_payments` MODIFY `paynet_order_id` bigint(20) unsigned NOT NULL");
        }
        // The attempts are looked up by the order
        if (!tep_db_fetch_array(tep_db_query("SHOW INDEX FROM `payneteasy_payments` WHERE Column_name = 'merchant_order_id'"))) {
            tep_db_query("ALTER TABLE `payneteasy_payments` ADD KEY `merchant_order_id` (`merchant_order_id`)");
        }
    }

    private function signStatusRequest($requestFields, $login, $merchantControl)
    {
        $base = '';
        $base .= $login;
        $base .= $requestFields['client_orderid'];
        $base .= $requestFields['orderid'];

        return $this->signString($base, $merchantControl);
    }

    private function signPaymentRequest($data, $endpointId, $merchantControl)
    {
        $base = '';
        $base .= $endpointId;
        $base .= $data['client_orderid'];
        // An integer: a float product like 19.99 * 100 may print as 1998.9999999999998
        $base .= (int) round((float) $data['amount'] * 100);
        $base .= $data['email'];

        return $this->signString($base, $merchantControl);
    }

    private function signString($s, $merchantControl)
    {
        return sha1($s . $merchantControl);
    }

}