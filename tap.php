<?php

/*
 * Plugin Name: WooCommerce Tap Payment Gateway
 * Plugin URI: 
 * Description: Take credit card payments on your store. (Features : All In One - Popup, Redirect
 * Author: Waqas Zeeshan
 * Author URI: https://tap.company/
 * Version: 2.1.1
 */
 
 /* This action hook registers our PHP class as a WooCommerce payment gateway */
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

add_filter( 'woocommerce_payment_gateways', 'tap_add_gateway_class' );

function tap_add_gateway_class( $gateways ) {
	$gateways[] = 'WC_Tap_Gateway';
	return $gateways;
}

/**
 * Map a terminal Tap charge/authorization status to the closest-matching
 * native WooCommerce order status, plus the note describing what happened.
 * Used by the webhook, the thank-you page callback, and the cancel recheck so
 * all three agree on the same mapping — no custom order status is registered;
 * everything maps onto WooCommerce's own built-in statuses:
 *
 *   Tap status   WooCommerce status
 *   ----------   ------------------
 *   FAILED    -> failed     (WooCommerce's native status)
 *   DECLINED  -> failed     (closest native match; WooCommerce has no "declined")
 *   CANCELLED -> cancelled  (WooCommerce's native status)
 *   ABANDONED -> cancelled  (customer left checkout without completing payment)
 *   anything else -> cancelled (safe default; unrecognised Tap status)
 *
 * @param string $tap_status Tap status (e.g. FAILED, DECLINED, CANCELLED, ABANDONED).
 * @return array{status: string, note: string}
 */
function tap_map_charge_status_to_order_status( $tap_status ) {
	switch ( strtoupper( (string) $tap_status ) ) {
		case 'FAILED':
			return array( 'status' => 'failed', 'note' => 'Payment failed.' );
		case 'DECLINED':
			return array( 'status' => 'failed', 'note' => 'Payment declined.' );
		case 'CANCELLED':
			return array( 'status' => 'cancelled', 'note' => 'Payment was cancelled.' );
		case 'ABANDONED':
			return array( 'status' => 'cancelled', 'note' => 'Payment was abandoned.' );
		default:
			return array( 'status' => 'cancelled', 'note' => 'Payment failed.' );
	}
}

/**
 * Normalize WooCommerce checkbox/test-mode values.
 *
 * @param mixed $value Setting value.
 * @return bool
 */
function tap_setting_is_enabled( $value ) {
	return in_array( strtolower( (string) $value ), array( '1', 'yes', 'true', 'testmode' ), true );
}

/**
 * Keep test and live Tap customer IDs separate: customer tokens created in
 * one environment must never be sent to the other environment.
 *
 * @param mixed $testmode Gateway test-mode setting.
 * @return string
 */
function tap_customer_meta_key( $testmode ) {
	return tap_setting_is_enabled( $testmode ) ? '_tap_customer_id_test' : '_tap_customer_id_live';
}

/**
 * Return a saved Tap customer ID only when Save Cards is enabled and this is
 * an account order. Guest orders always return an empty string.
 *
 * @param WC_Order $order     WooCommerce order.
 * @param mixed    $save_card Save Cards gateway setting.
 * @param mixed    $testmode  Gateway test-mode setting.
 * @return string
 */
function tap_get_saved_customer_id( $order, $save_card, $testmode ) {
	if ( ! ( $order instanceof WC_Order ) || ! tap_setting_is_enabled( $save_card ) ) {
		return '';
	}
	$user_id = (int) $order->get_user_id();
	if ( $user_id <= 0 ) {
		return '';
	}
	$customer_id = sanitize_text_field( get_user_meta( $user_id, tap_customer_meta_key( $testmode ), true ) );
	return 0 === strpos( $customer_id, 'cus_' ) ? $customer_id : '';
}

/**
 * Save the Tap customer ID returned by a successful charge/authorization for
 * a registered customer. Never writes user meta for guest orders.
 *
 * @param WC_Order    $order     WooCommerce order.
 * @param object|array $response Tap API response.
 * @param mixed       $save_card Save Cards gateway setting.
 * @param mixed       $testmode  Gateway test-mode setting.
 * @return void
 */
function tap_maybe_save_customer_id( $order, $response, $save_card, $testmode ) {
	if ( ! ( $order instanceof WC_Order ) || ! tap_setting_is_enabled( $save_card ) ) {
		return;
	}
	$user_id = (int) $order->get_user_id();
	if ( $user_id <= 0 ) {
		return;
	}

	$customer_id = '';
	if ( is_object( $response ) && isset( $response->customer->id ) ) {
		$customer_id = $response->customer->id;
	} elseif ( is_array( $response ) && isset( $response['customer']['id'] ) ) {
		$customer_id = $response['customer']['id'];
	}
	$customer_id = sanitize_text_field( (string) $customer_id );
	if ( 0 !== strpos( $customer_id, 'cus_' ) ) {
		return;
	}

	update_user_meta( $user_id, tap_customer_meta_key( $testmode ), $customer_id );
	tap_log( 'Saved Tap customer ID for WooCommerce user #' . $user_id . '.', 'info' );
}

/**
 * Re-add every line item from a cancelled/failed order back into the
 * customer's current WooCommerce cart, so they don't lose their selections
 * and can retry checkout without re-picking products/variations manually.
 *
 * @param WC_Order $order Order whose items should be restored to the cart.
 * @return void
 */
function tap_restore_order_items_to_cart( $order ) {
	if ( ! ( $order instanceof WC_Order ) || ! function_exists( 'WC' ) || ! WC()->cart ) {
		return;
	}
	// Guard against re-adding items every time a failure/cancelled order's
	// page is reloaded (browser back button, refresh, revisiting the
	// thank-you page URL, etc.) — restore once per order only.
	if ( '1' === $order->get_meta( '_tap_cart_restored' ) ) {
		return;
	}
	foreach ( $order->get_items() as $item ) {
		$product_id           = $item->get_product_id();
		$product_quantity     = $item->get_quantity();
		$product_variation_id = $item->get_variation_id();
		$variation_attributes = array();
		if ( $product_variation_id ) {
			$variation             = new WC_Product_Variation( $product_variation_id );
			$variation_attributes  = $variation->get_variation_attributes();
		}
		WC()->cart->add_to_cart( $product_id, $product_quantity, $product_variation_id, $variation_attributes );
	}
	$order->update_meta_data( '_tap_cart_restored', '1' );
	$order->save();
}

/**
 * Write a message to the WooCommerce logs (WooCommerce > Status > Logs) under
 * the "tap" source. Falls back to PHP's error_log() when WooCommerce logging is
 * unavailable.
 *
 * @param string $message The message to log.
 * @param string $level   One of emergency|alert|critical|error|warning|notice|info|debug.
 */
function tap_log( $message, $level = 'error' ) {
	if ( function_exists( 'wc_get_logger' ) ) {
		$logger = wc_get_logger();
		if ( $logger ) {
			$logger->log( $level, $message, array( 'source' => 'tap' ) );
			return;
		}
	}
	error_log( 'Tap [' . $level . ']: ' . $message );
}

/**
 * Unified Tap API request helper.
 *
 * Centralises all cURL boilerplate for calls to the Tap API, wraps the request
 * in a try/catch and logs any transport/JSON exception. This avoids duplicating
 * the same cURL setup across the plugin.
 *
 * @param string $url        Full endpoint URL.
 * @param string $secret_key Tap secret key used for the Bearer token.
 * @param array  $args       Optional overrides:
 *                           - method  (string) HTTP method, default 'GET'.
 *                           - body    (array|string|null) request body; arrays are json_encoded.
 *                           - headers (array) extra headers beyond auth + content-type.
 *                           - assoc   (bool) decode JSON as associative array, default false.
 * @return mixed|null Decoded JSON response, or null on failure.
 */
function tap_api_request( $url, $secret_key, $args = array() ) {
	$args = array_merge( array(
		'method'  => 'GET',
		'body'    => null,
		'headers' => array(),
		'assoc'   => false,
	), $args );

	$headers = array_merge( array(
		'authorization: Bearer ' . $secret_key,
		'content-type: application/json',
	), (array) $args['headers'] );

	$body = $args['body'];
	if ( is_array( $body ) ) {
		$body = json_encode( $body );
	}

	$curl = null;
	try {
		$curl = curl_init();
		if ( false === $curl ) {
			throw new Exception( 'curl_init() failed' );
		}

		$opts = array(
			CURLOPT_URL            => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_ENCODING       => '',
			CURLOPT_MAXREDIRS      => 10,
			CURLOPT_TIMEOUT        => 60,
			CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
			CURLOPT_CUSTOMREQUEST  => strtoupper( $args['method'] ),
			CURLOPT_HTTPHEADER     => $headers,
		);
		if ( ! is_null( $body ) ) {
			$opts[ CURLOPT_POSTFIELDS ] = $body;
		}
		curl_setopt_array( $curl, $opts );

		$response  = curl_exec( $curl );
		$errno     = curl_errno( $curl );
		$error     = curl_error( $curl );
		$http_code = curl_getinfo( $curl, CURLINFO_HTTP_CODE );

		if ( $errno ) {
			throw new Exception( sprintf( 'cURL error (%d): %s', $errno, $error ) );
		}

		$decoded = json_decode( $response, (bool) $args['assoc'] );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			throw new Exception( 'Invalid JSON response: ' . json_last_error_msg() . ' | HTTP ' . $http_code . ' | Body: ' . substr( (string) $response, 0, 500 ) );
		}

		return $decoded;
	} catch ( Exception $e ) {
		tap_log( 'Tap API request failed [' . strtoupper( $args['method'] ) . ' ' . $url . ']: ' . $e->getMessage() );
		return null;
	} finally {
		if ( $curl instanceof CurlHandle || ( is_resource( $curl ) ) ) {
			curl_close( $curl );
		}
	}
}

/**
 * Compare an order's amount/currency against a Tap response's amount/currency
 * and describe exactly what mismatched, instead of a single generic
 * "amount/currency mismatch" for every case.
 *
 * Used by the webhook, the thank-you page callback, and the cancel recheck so
 * the refund/void reason sent to Tap and the order note shown to the merchant
 * always agree on whether it was the amount, the currency, or both.
 *
 * @param float|string $order_amount    Order total.
 * @param string       $order_currency  Order currency.
 * @param float|string $response_amount Amount reported by Tap.
 * @param string       $response_currency Currency reported by Tap.
 * @return array{
 *     currency_mismatch: bool,
 *     amount_mismatch: bool,
 *     label: string,
 *     reason: string,
 * }
 */
function tap_get_mismatch_details( $order_amount, $order_currency, $response_amount, $response_currency ) {
	$currency_mismatch = strtoupper( (string) $order_currency ) !== strtoupper( (string) $response_currency );
	$amount_mismatch   = (float) $order_amount !== (float) $response_amount;

	if ( $currency_mismatch && $amount_mismatch ) {
		$label  = 'amount and currency mismatch';
		$reason = 'Order amount and currency mismatch(fraudulent)';
	} elseif ( $currency_mismatch ) {
		$label  = 'currency mismatch';
		$reason = 'Order currency mismatch(fraudulent)';
	} elseif ( $amount_mismatch ) {
		$label  = 'amount mismatch';
		$reason = 'Order amount mismatch(fraudulent)';
	} else {
		// Should not happen — caller only reaches here when something differs —
		// but keep a safe, honest fallback rather than claiming a mismatch that
		// isn't there.
		$label  = 'amount/currency mismatch';
		$reason = 'Order amount/currency mismatch(fraudulent)';
	}

	return array(
		'currency_mismatch' => $currency_mismatch,
		'amount_mismatch'   => $amount_mismatch,
		'label'             => $label,
		'reason'            => $reason,
	);
}

/**
 * When a mismatch-triggered refund/void could not be completed even after
 * all retry attempts (Tap API down, rejected, etc.), leave a highly visible,
 * separate order note calling out the suspected fraud with the charge amount
 * and other details — so it doesn't just silently vanish into the regular
 * cancellation note and a human can step in to refund/void manually.
 *
 * @param WC_Order     $order          Order being cancelled.
 * @param string       $action         'refund' or 'void'.
 * @param array        $mismatch       Result of tap_get_mismatch_details().
 * @param string       $charge_id      Tap charge/authorization id.
 * @param float|string $tap_amount     Amount actually charged/authorized at Tap.
 * @param string       $tap_currency   Currency actually charged/authorized at Tap.
 * @param float|string $order_amount   Order's own total.
 * @param string       $order_currency Order's own currency.
 * @return void
 */
function tap_add_fraud_alert_note( $order, $action, $mismatch, $charge_id, $tap_amount, $tap_currency, $order_amount, $order_currency ) {
	if ( ! ( $order instanceof WC_Order ) ) {
		return;
	}
	$verb = ( 'void' === $action ) ? 'Void' : 'Refund';
	$note = sanitize_text_field( '⚠ SUSPECTED FRAUD — automatic ' . strtolower( $verb ) . ' failed after 3 attempts. Manual review required.' )
		. '<br>Reason:' . $mismatch['label']
		. '<br>Charge ID:' . $charge_id
		. '<br>Charged Amount:' . $tap_amount . ' ' . strtoupper( (string) $tap_currency )
		. '<br>Order Amount:' . $order_amount . ' ' . strtoupper( (string) $order_currency );
	$order->add_order_note( $note );
	tap_log(
		$verb . ' for charge ' . $charge_id . ' failed after all retries on order #' . $order->get_id()
		. ' (' . $mismatch['label'] . ', charged ' . $tap_amount . ' ' . strtoupper( (string) $tap_currency )
		. ' vs order ' . $order_amount . ' ' . strtoupper( (string) $order_currency ) . ') — suspected fraud, flagged for manual review.',
		'error'
	);
}

/**
 * Send a mismatch refund/void through Tap's legacy platform endpoint while
 * retaining the existing three-attempt retry behavior.
 *
 * @param string       $secret_key   Active Tap secret key.
 * @param string       $tap_id       Charge or authorization ID.
 * @param string       $type         Either "refund" or "void".
 * @param float|string $amount       Tap transaction amount.
 * @param string       $currency     Tap transaction currency.
 * @param string       $reason       Mismatch reason.
 * @param int          $max_attempts Total attempts, including the first.
 * @return object Normalized result containing success, status, id, error,
 *                request_id, and raw response.
 */
function tap_request_legacy_adjustment_with_retries( $secret_key, $tap_id, $type, $amount, $currency, $reason, $max_attempts = 3 ) {
	$type       = ( 'void' === strtolower( (string) $type ) ) ? 'void' : 'refund';
	$request_id = 'legacy-refund_' . time();
	$result     = (object) array(
		'success'    => false,
		'status'     => '',
		'id'         => '',
		'error'      => '',
		'request_id' => $request_id,
		'raw'        => null,
	);

	for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
		$response = tap_api_request(
			'https://api.tap.company/v2/platform/magento/api/v2/legacy-refund',
			$secret_key,
			array(
				'method'  => 'POST',
				'headers' => array(
					'secret_key: ' . $secret_key,
				),
				'body'    => array(
					'request_id'      => $request_id,
					'tap_id'          => $tap_id,
					'type'            => $type,
					'amount'          => (float) $amount,
					'currency'        => $currency,
					'reason'          => $reason,
					'platform'        => 'wordpress',
					'website_address' => home_url(),
					'plugin_ver'      => '2.1.1',
				),
			)
		);

		$result->raw = $response;
		$parts       = is_object( $response )
			? array(
				$response,
				isset( $response->data ) ? $response->data : null,
				isset( $response->result ) ? $response->result : null,
				isset( $response->response ) ? $response->response : null,
			)
			: array();

		foreach ( $parts as $part ) {
			if ( ! is_object( $part ) ) {
				continue;
			}
			if ( isset( $part->status ) && is_string( $part->status ) ) {
				$candidate_status = strtoupper( $part->status );
				if ( '' === $result->status || in_array( $candidate_status, array( 'REFUNDED', 'VOID', 'VOIDED' ), true ) ) {
					$result->status = $candidate_status;
				}
			}
			if ( '' === $result->id && ! empty( $part->id ) ) {
				$result->id = sanitize_text_field( $part->id );
			}
		}

		if ( is_object( $response ) && isset( $response->errors->message ) ) {
			$result->error = sanitize_text_field( $response->errors->message );
		}

		$result->success = ( 'refund' === $type && 'REFUNDED' === $result->status )
			|| ( 'void' === $type && in_array( $result->status, array( 'VOID', 'VOIDED' ), true ) );
		if ( $result->success ) {
			if ( $attempt > 1 ) {
				tap_log( ucfirst( $type ) . ' for ' . $tap_id . ' succeeded on attempt ' . $attempt . '/' . $max_attempts . '; request=' . $request_id . '.', 'info' );
			}
			return $result;
		}

		tap_log( ucfirst( $type ) . ' attempt ' . $attempt . '/' . $max_attempts . ' failed for ' . $tap_id . '; request=' . $request_id . '.', 'warning' );
		if ( $attempt < $max_attempts ) {
			sleep( 2 );
		}
	}

	tap_log( ucfirst( $type ) . ' for ' . $tap_id . ' failed after ' . $max_attempts . ' attempts; request=' . $request_id . '.', 'error' );
	return $result;
}

/**
 * Void a Tap authorization, retrying if the attempt did not come back with a
 * VOID status — e.g. the Tap API is down, times out, or returns bad JSON.
 *
 * This legacy direct-void helper remains for the cancellation recheck path.
 *
 * @param string $secret_key   Active Tap secret key.
 * @param string $auth_id      Authorization id being voided.
 * @param int    $max_attempts Total attempts, including the first. Default 3.
 * @return object|null Decoded Tap response from the last attempt, or null if
 *                      the request itself failed on every attempt.
 */
function tap_request_void_with_retries( $secret_key, $auth_id, $max_attempts = 3 ) {
	$void_url = 'https://api.tap.company/v2/authorize/' . $auth_id . '/void';
	$response = null;

	for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
		$response = tap_api_request( $void_url, $secret_key, array(
			'method' => 'POST',
			'body'   => '{}',
		) );

		if ( is_object( $response ) && isset( $response->status ) && 'VOID' === strtoupper( $response->status ) ) {
			if ( $attempt > 1 ) {
				tap_log( 'Void for authorization ' . $auth_id . ' succeeded on attempt ' . $attempt . '/' . $max_attempts . '.', 'info' );
			}
			return $response;
		}

		tap_log( 'Void attempt ' . $attempt . '/' . $max_attempts . ' failed for authorization ' . $auth_id . '.', 'warning' );

		if ( $attempt < $max_attempts ) {
			sleep( 2 );
		}
	}

	tap_log( 'Void for authorization ' . $auth_id . ' failed after ' . $max_attempts . ' attempts; giving up.', 'error' );
	return $response;
}

add_action( 'plugins_loaded', 'tap_init_gateway_class' );
define('tap_imgdir', WP_PLUGIN_URL . "/" . plugin_basename(dirname(__FILE__)) . '/assets/img/');

function tap_init_gateway_class() {

	class WC_Tap_Gateway extends WC_Payment_Gateway {
		public $testmode;
    	public $failer_page_id;
    	public $success_page_id;
    	public $description;
    	public $api_key;
    	public $test_secret_key;
    	public $test_public_key;
    	public $live_secret_key;
    	public $live_public_key;
    	public $payment_mode;
    	public $ui_mode;
    	public $ui_language;
    	public $post_url;
    	public $save_card;
    	public $merchant_id;


 		/**
 		 * Class constructor, more about it in Step 3
 		 */
 		public function __construct() {

 			global $woocommerce;

			$this->id = 'tap'; // payment gateway plugin ID
			$this->icon = ''; // URL of the icon that will be displayed on checkout page near your gateway name
			$this->has_fields = false; // in case you need a custom credit card form
			$this->method_title = 'Tap Gateway';
			$this->method_description = 'Get Paid via Tap Gateway'; // will be displayed on  the options page

			$this->supports = array(
				'products',
				'refunds',
				
			);
			// Method with all the options fields
			$this->init_form_fields();
			
			// Load the settings.
			$this->init_settings();
			
         	$this->icon = tap_imgdir . 'logo.png';
			$this->title = $this->get_option('title');
		   	$this->failer_page_id = $this->settings['failer_page_id'];
			$this->success_page_id = $this->settings['success_page_id'];
			$this->description = $this->get_option( 'description' );
			$this->enabled = $this->get_option('enabled');
			$this->testmode = 'yes' === $this->get_option('testmode');
			$this->api_key = $this->get_option('api_key');
	        $this->test_secret_key = $this->get_option('test_secret_key');
	        $this->test_public_key = $this->get_option('test_public_key');
	        $this->live_secret_key = $this->get_option('live_secret_key');
	        $this->live_public_key = $this->get_option('live_public_key');
	        $this->merchant_id = $this->get_option('merchant_id');
			$this->payment_mode = $this->get_option('payment_mode');
			//$this->type = 'type';
			$this->ui_mode = $this->get_option('ui_mode');
			$this->ui_language = $this->get_option('ui_language');
         	$this->post_url = $this->get_option('post_url');
			$this->save_card = $this->get_option('save_card');

			add_action( 'wp_enqueue_scripts', array( $this, 'payment_scripts' ), 11);
			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
			
			add_action( 'woocommerce_receipt_tap', array( $this, 'tap_checkout_receipt_page' ) );
			add_action( 'woocommerce_thankyou_tap', array( $this, 'tap_thank_you_page' ) );
			add_action( 'woocommerce_api_tap_webhook', array( $this, 'webhook' ) );
			add_filter( 'the_content', array( $this, 'tap_maybe_show_failure_notice' ) );

			
			
		}

		public function webhook($order_id) {
			exit;
			$data = json_decode(file_get_contents("php://input"), true);
        	$headers = apache_request_headers();
        	$header = getallheaders();
        	$active_sk = '';	
			if($this->testmode == '1') {
	 			$active_sk = $this->test_secret_key;
			}else {
	 			$active_sk = $this->live_secret_key;
			}
         	$orderid = $data['reference']['order'];
         	$status = $data['status'];
         	$charge_id = $data['id'];
        	$order = wc_get_order($orderid);

        	if($order->get_status() != 'pending'){
				return;
			}

        	$order_currency = $order->get_currency();
        	$order_amount = $order->get_total();
      		

        	if ($status !== 'CAPTURED' && $status !== 'AUTHORIZED') { 
        		// Map to WooCommerce's closest native status (failed/cancelled) so
        		// DECLINED/FAILED/CANCELLED/ABANDONED land on the right status.
        		$mapped = tap_map_charge_status_to_order_status( $status );
        		tap_flag_payment_auto_cancel( $order );
        		$order->update_status(
        			$mapped['status'],
        			sanitize_text_field( $mapped['note'] ) . ("<br>") . ('ID') . (':') . ( $charge_id . ("<br>") . ('Payment Type :') . ( isset( $data['source']['payment_method'] ) ? $data['source']['payment_method'] : '' ) . ("<br>") . ('Payment Ref:') . ( isset( $data['reference']['payment'] ) ? $data['reference']['payment'] : '' ) )
        		);
        	}

        	// Computed once here (rather than == below) so the "does it match"
        	// decision and the "what mismatched" label used in the else branch
        	// can never disagree with each other.
        	$mismatch = tap_get_mismatch_details( $order_amount, $order_currency, $data['amount'], $data['currency'] );

        	if ( ! $mismatch['currency_mismatch'] && ! $mismatch['amount_mismatch'] ) {
		        if ($status == 'CAPTURED'){
		         	tap_maybe_save_customer_id( $order, $data, $this->save_card, $this->testmode );
		         	$order->update_status('processing');
		         	$order->add_order_note(sanitize_text_field('Payment successful..').("<br>").('ID').(':'). ($charge_id.("<br>").('Payment Type :') . ($data['source']['payment_method']).("<br>").('Payment Ref:'). ($data['reference']['payment'])));
		         	$order->reduce_order_stock();
		         	update_option('webhook_debug', $_GET);
	         }
	         else if ($status == 'AUTHORIZED'){
	         	tap_maybe_save_customer_id( $order, $data, $this->save_card, $this->testmode );
	         	$order->update_status('pending');
	         	$order->add_order_note(sanitize_text_field('by post'));
	         	$order->add_order_note(sanitize_text_field('Payment successful..').("<br>").('ID').(':'). ($charge_id.("<br>").('Payment Type :') . ($data['source']['payment_method']).("<br>").('Payment Ref:'). ($data['reference']['payment'])));
	         }
	      }
	    else {
	      	if ($data['status'] == 'CAPTURED') {
                $refund_response  = tap_request_legacy_adjustment_with_retries( $active_sk, $data['id'], 'refund', $data['amount'], $data['currency'], $mismatch['reason'] );
                $refund_succeeded = $refund_response->success;
            	tap_flag_payment_auto_cancel( $order );
            	tap_flag_mismatch_cancel( $order );
            	$order->update_status(
            		'cancelled',
            		sanitize_text_field( 'Payment declined (' . $mismatch['label'] . ').' ) . ("<br>") . ('ID') . (':') . ( $charge_id . ("<br>") . ('Payment Type :') . ( isset( $data['source']['payment_method'] ) ? $data['source']['payment_method'] : '' ) . ("<br>") . ('Payment Ref:') . ( isset( $data['reference']['payment'] ) ? $data['reference']['payment'] : '' ) . ("<br>") . ('Refund ID') . (':') . $refund_response->id . ("<br>") . ('Request ID:') . $refund_response->request_id )
            	);
            	if ( ! $refund_succeeded ) {
            		tap_add_fraud_alert_note( $order, 'refund', $mismatch, $data['id'], $data['amount'], $data['currency'], $order_amount, $order_currency );
            	}
	      	}

	      	if ($data['status'] == 'AUTHORIZED') {
                $void_response  = tap_request_legacy_adjustment_with_retries( $active_sk, $data['id'], 'void', $data['amount'], $data['currency'], $mismatch['reason'] );
                $void_succeeded = $void_response->success;

               	tap_flag_payment_auto_cancel( $order );
               	tap_flag_mismatch_cancel( $order );
               	$order->update_status(
               		'cancelled',
               		sanitize_text_field( 'Payment declined (' . $mismatch['label'] . ').' ) . ("<br>") . ('ID') . (':') . ( $charge_id . ("<br>") . ('Payment Type :') . ( isset( $data['source']['payment_method'] ) ? $data['source']['payment_method'] : '' ) . ("<br>") . ('Payment Ref:') . ( isset( $data['reference']['payment'] ) ? $data['reference']['payment'] : '' ) . ("<br>") . ('Request ID:') . $void_response->request_id )
               	);
               	if ( ! $void_succeeded ) {
               		tap_add_fraud_alert_note( $order, 'void', $mismatch, $data['id'], $data['amount'], $data['currency'], $order_amount, $order_currency );
               	}
	      	}
	    }
  
	}
	


	/**
	 * Build the URL the customer is sent to when a payment fails/declines.
	 * A query flag is appended so the failure notice can be rendered on the
	 * destination page regardless of whether the theme prints WooCommerce notices.
	 */
	public function tap_get_failure_url( $message = '' ) {
		$failure_url = '';
		if ( ! empty( $this->failer_page_id ) ) {
			$failure_url = get_permalink( $this->failer_page_id );
		}
		if ( empty( $failure_url ) ) {
			$failure_url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url();
		}
		$args = array( 'tap_payment' => 'failed' );
		if ( ! empty( $message ) ) {
			// add_query_arg() url-encodes the value.
			$args['tap_msg'] = $message;
		}
		return add_query_arg( $args, $failure_url );
	}

	/**
	 * Redirect the customer to the failure page. Works even if output has
	 * already started (e.g. from within the thank-you page template), where a
	 * normal header redirect would silently fail. An optional gateway response
	 * message is carried through so it can be shown on the failure page.
	 *
	 * When no custom failure page is configured, the message is stored as a
	 * WooCommerce session notice because the query arg alone is not reliable:
	 * the fallback destination is the checkout URL, and WooCommerce's own
	 * `wc_template_redirect()` bounces an empty-cart checkout request straight
	 * to the plain cart URL (`wp_safe_redirect( wc_get_cart_url() )`) with no
	 * query args preserved — which silently swallows tap_msg/tap_payment
	 * before our `the_content` filter ever runs. A session notice survives
	 * that extra redirect. On a configured custom failure page, the query-arg
	 * renderer is used by itself so the same message is not shown twice.
	 */
	public function tap_redirect_failure( $message = '' ) {
		$notice_message = ( '' !== trim( (string) $message ) ) ? $message : __( 'Transaction Failed', 'woothemes' );
		$has_custom_failure_page = ! empty( $this->failer_page_id ) && get_permalink( $this->failer_page_id );
		if ( ! $has_custom_failure_page && function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $notice_message, 'error' );
		}

		$url = $this->tap_get_failure_url( $message );
		if ( ! headers_sent() ) {
			wp_safe_redirect( $url );
		} else {
			echo '<meta http-equiv="refresh" content="0;url=' . esc_url( $url ) . '" />';
			echo '<script>window.location.href = ' . wp_json_encode( $url ) . ';</script>';
		}
		exit;
	}

	/**
	 * Render the failure notice on the failure page. Prints the gateway response
	 * message when available, otherwise a generic "Transaction Failed". Uses
	 * WooCommerce notice markup so it inherits the store's styling.
	 */
	public function tap_maybe_show_failure_notice( $content ) {
		static $already_shown = false;
		if ( $already_shown || is_admin() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		if ( isset( $_GET['tap_payment'] ) && 'failed' === sanitize_text_field( wp_unslash( $_GET['tap_payment'] ) ) ) {
			$already_shown = true;
			$message = isset( $_GET['tap_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['tap_msg'] ) ) : '';
			if ( '' === trim( $message ) ) {
				$message = __( 'Transaction Failed', 'woothemes' );
			}
			$notice  = '<div class="woocommerce">';
			$notice .= '<ul class="woocommerce-error" role="alert"><li>' . esc_html( $message ) . '</li></ul>';
			$notice .= '</div>';
			return $notice . $content;
		}
		return $content;
	}

	public function tap_thank_you_page($order_id){
		global $woocommerce;
		$active_sk = '';	

		$order = wc_get_order( $order_id );
		if ( in_array( $order->get_status(), array( 'cancelled', 'failed' ), true ) ) {
			// The order may have already been cancelled/failed by the webhook
			// (a server-to-server call with no access to the customer's cart
			// session), so this thank-you page load is the first real chance
			// to put the items back in the customer's cart.
			tap_restore_order_items_to_cart( $order );
			$this->tap_redirect_failure( $order->get_meta( '_tap_fail_message' ) );
		}
		
		if($order->get_status() != 'pending'){
			return;
		}

		if ($this->testmode == '1') {
	 		$active_sk = $this->test_secret_key;
		}else {
	 		$active_sk = $this->live_secret_key;
		}
		// Determine the transaction type from the Tap id prefix rather than the
		// configured payment mode: charges start with "chg_" and authorizations
		// start with "auth_".
		$tap_id       = isset( $_GET['tap_id'] ) ? sanitize_text_field( wp_unslash( $_GET['tap_id'] ) ) : '';
		$is_authorize = ( strpos( $tap_id, 'auth_' ) === 0 );
		$is_charge    = ( strpos( $tap_id, 'chg_' ) === 0 );

		// Client-side SDK failover (load/render timeout) redirects with an empty
		// tap_id. Handle that BEFORE any Tap API call, otherwise a null response
		// falls through to the generic "Transaction Failed" path.
		if ( empty( $tap_id ) ) {
			tap_restore_order_items_to_cart( $order );

			$failover_msg = isset( $_GET['tap_failover_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['tap_failover_msg'] ) ) : '';
			if ( '' === trim( $failover_msg ) ) {
				$failover_msg = __( 'Something went wrong', 'woothemes' );
			}
			$order->update_meta_data( '_tap_fail_message', $failover_msg );
			$order->save();
			tap_flag_payment_auto_cancel( $order );
			$order->update_status( 'cancelled', $failover_msg );
			$this->tap_redirect_failure( $failover_msg );
		}

		$url      = $is_authorize
			? 'https://api.tap.company/v2/authorize/'
			: 'https://api.tap.company/v2/charges/';
		$response = tap_api_request( $url . $tap_id, $active_sk, array( 'method' => 'GET' ) );



 		// Gateway response message (e.g. decline reason) to show on failure.
 		$fail_message = ( isset( $response->response->message ) && $response->response->message ) ? $response->response->message : '';
		$order_amount = $order->get_total();
		$order_currency = $order->get_currency();
		if ( empty( $response ) || ( isset( $response->status ) && $response->status !== 'CAPTURED' && $response->status !== 'AUTHORIZED' ) ) { 
			// Map to WooCommerce's closest native status here (not just a
			// blanket 'cancelled') so DECLINED/FAILED/CANCELLED land on the
			// right status immediately, instead of relying on the cancel
			// recheck safety net to correct it with a second Tap API call.
			$mapped    = isset( $response->status )
				? tap_map_charge_status_to_order_status( $response->status )
				: array( 'status' => 'cancelled', 'note' => 'Payment failed.' );
			$fail_note = sanitize_text_field( $mapped['note'] ) . ("<br>") . ('Reason:') . ($fail_message) . ("<br>") . ('ID') . (':') . ( $tap_id . ("<br>") . ('Payment Type :') . ( isset( $response->source->payment_method ) ? $response->source->payment_method : '' ) . ("<br>") . ('Payment Ref:') . ( isset( $response->reference->payment ) ? $response->reference->payment : '' ) );
			tap_flag_payment_auto_cancel( $order );
 			$order->update_status( $mapped['status'], $fail_note );
			tap_restore_order_items_to_cart( $order );
			$order->update_meta_data( '_tap_fail_message', $fail_message );
			$order->save();
			$this->tap_redirect_failure( $fail_message );
 		}
		// Computed once here (rather than == in the condition below) so the
		// "does it match" decision and the "what mismatched" label used in the
		// else branch can never disagree with each other.

		$mismatch = tap_get_mismatch_details( $order_amount, $order_currency, $response->amount, $response->currency );

 		if ( ! $mismatch['currency_mismatch'] && ! $mismatch['amount_mismatch'] ) { 
 				
 			if (!empty($_GET['tap_id']) && $is_charge) {
				if ($response->status == 'CAPTURED') {
					tap_maybe_save_customer_id( $order, $response, $this->save_card, $this->testmode );
					$order->update_status('processing');
					$order->payment_complete($_GET['tap_id']);
						update_post_meta( $order->id, '_transaction_id', $_GET['tap_id']);
					$order->set_transaction_id( $_GET['tap_id'] );
				$order->add_order_note(sanitize_text_field('Payment successful').("<br>").('ID').(':'). ($_GET['tap_id'].("<br>").('Payment Type :') . ($response->source->payment_method).("<br>").('Payment Ref:'). ($response->reference->payment)));
					$order->payment_complete($_GET['tap_id']);
						$woocommerce->cart->empty_cart();
					if ( $this->success_page_id == "" || $this->success_page_id == 0 ) {
							$redirect_url = $order->get_checkout_order_received_url();
						} else {
							$redirect_url = get_permalink($this->success_page_id);
							wp_redirect($redirect_url);exit;
					}
				}
 			}

 			if (!empty($_GET['tap_id']) && $is_authorize) {
				if ($response->status == 'AUTHORIZED') {
						tap_maybe_save_customer_id( $order, $response, $this->save_card, $this->testmode );
						$order->update_status('pending');
					$order->add_order_note(sanitize_text_field('Payment successful').("<br>").('ID').(':'). ($_GET['tap_id'].("<br>").('Payment Type :') . ($response->source->payment_method).("<br>").('Payment Ref:'). ($response->reference->payment)));
					$woocommerce->cart->empty_cart();
						if ( $this->success_page_id == "" || $this->success_page_id == 0 ) {
							$redirect_url = $order->get_checkout_order_received_url();
						} else {
							$redirect_url = get_permalink($this->success_page_id);
							wp_redirect($redirect_url);exit;
						} 
				} 
				else {
						tap_flag_payment_auto_cancel( $order );
						$order->update_status( 'cancelled', $fail_message ? $fail_message : sanitize_text_field( 'Payment failed' ) );
						$order->update_meta_data( '_tap_fail_message', $fail_message );
						$order->save();
						tap_restore_order_items_to_cart( $order );
						$this->tap_redirect_failure( $fail_message );
				}
 			}
	 	}
	 	else {
			if ($response->status == 'CAPTURED') {
				$refund_response  = tap_request_legacy_adjustment_with_retries( $active_sk, $_REQUEST['tap_id'], 'refund', $response->amount, $response->currency, $mismatch['reason'] );
				$refund_succeeded = $refund_response->success;
				tap_flag_payment_auto_cancel( $order );
				tap_flag_mismatch_cancel( $order );
				$order->update_status(
					'cancelled',
					sanitize_text_field( 'Payment declined (' . $mismatch['label'] . ').' ) . ("<br>") . ('ID') . (':') . ( $_GET['tap_id'] . ("<br>") . ('Payment Type :') . ( $response->source->payment_method ) . ("<br>") . ('Payment Ref:') . ( $response->reference->payment ) . ("<br>") . ('Refund ID') . (':') . $refund_response->id . ("<br>") . ('Request ID:') . $refund_response->request_id )
				);
				if ( ! $refund_succeeded ) {
					tap_add_fraud_alert_note( $order, 'refund', $mismatch, $_REQUEST['tap_id'], $response->amount, $response->currency, $order_amount, $order_currency );
				}
				tap_restore_order_items_to_cart( $order );
				// The order note above keeps the precise reason (currency/amount/both)
				// for the merchant; the customer just sees the generic failure message.
				$this->tap_redirect_failure( __( 'Transaction Failed', 'woothemes' ) );
			}

			else if ($response->status == 'AUTHORIZED')
            {
                $void_response  = tap_request_legacy_adjustment_with_retries( $active_sk, $_REQUEST['tap_id'], 'void', $response->amount, $response->currency, $mismatch['reason'] );
                $void_succeeded = $void_response->success;
                tap_flag_payment_auto_cancel( $order );
                tap_flag_mismatch_cancel( $order );
                $order->update_status(
                	'cancelled',
                	sanitize_text_field( 'Payment declined (' . $mismatch['label'] . ').' ) . ("<br>") . ('ID') . (':') . ( $_GET['tap_id'] . ("<br>") . ('Payment Type :') . ( $response->source->payment_method ) . ("<br>") . ('Payment Ref:') . ( $response->reference->payment ) . ("<br>") . ('Request ID:') . $void_response->request_id )
                );
                if ( ! $void_succeeded ) {
                	tap_add_fraud_alert_note( $order, 'void', $mismatch, $_REQUEST['tap_id'], $response->amount, $response->currency, $order_amount, $order_currency );
                }
                tap_restore_order_items_to_cart( $order );
                $this->tap_redirect_failure( __( 'Transaction Failed', 'woothemes' ) );
            }
	 	}
	}


 	public function tap_checkout_receipt_page($order_id) {
 		global $woocommerce;
 		$order = wc_get_order( $order_id );
 		$saved_customer_id = tap_get_saved_customer_id( $order, $this->save_card, $this->testmode );
 		// Build items from the order being paid, not the live cart. On the
 		// order-pay endpoint the cart may be empty or hold different products,
 		// which would send Tap the wrong items (the SDK validates them client-side).
 		$items = $order->get_items();
 		if($this->testmode == "testmode"){
            $active_pk = $this->test_public_key;
            $active_sk = $this->test_secret_key;
 		}
 		else
 		{
 			$active_pk = $this->live_public_key;
 			$active_sk = $this->live_secret_key;
 		}
 		$merchant_id = $this->merchant_id;
 		$ref = '';
 		if ($order->currency=="KWD"){
			$Total_price = number_format((float)$order->total, 3, '.', '');
		} else {
			$Total_price = number_format((float)$order->total, 2, '.', '');
		}
        $Hash = 'x_publickey'. $active_pk.'x_amount'.$Total_price.'x_currency'.$order->currency.'x_transaction'.$ref.'x_post'.get_site_url()."/wc-api/tap_webhook";
        $hashstring = hash_hmac('sha256', $Hash, $active_sk);
 		$country_code = $this->getStorePhoneCountryCode($order->get_billing_country());

        $current_user = wp_get_current_user();
        $first_name = $current_user->user_firstname;
        $last_name  = $current_user->user_lastname;
        if(empty($first_name)){
         	$first_name = $order->billing_first_name;
        }
        if(empty($last_name)){
         	$last_name = $order->billing_last_name;
        }
 		echo '<div id="tap_root"></div>';
 		echo '<div id="tap_loading_overlay">
 				<div class="tap-spinner"></div>
 				<div class="tap-loading-text">' . esc_html__( 'Loading…', 'woothemes' ) . '</div>
 			  </div>';
 		echo '<style>
 			#tap_loading_overlay{position:fixed;top:0;left:0;right:0;bottom:0;z-index:99999;display:none;flex-direction:column;align-items:center;justify-content:center;background:rgba(255,255,255,0.92);}
 			#tap_loading_overlay .tap-spinner{width:48px;height:48px;border:5px solid #e0e0e0;border-top-color:#2d8cff;border-radius:50%;animation:tap-spin 1s linear infinite;}
 			#tap_loading_overlay .tap-loading-text{margin-top:16px;font-size:16px;color:#333;font-family:inherit;}
 			@keyframes tap-spin{to{transform:rotate(360deg);}}
 			</style>';
 			echo '<input type="hidden" id="publishable_key" value="' . $this->live_public_key . '" />';
        echo '<input type="hidden" id="test_public_key" value="' . $this->test_public_key . '" />';
        echo '<input type="hidden" id="testmode" value="' . $this->testmode . '" />';
        echo '<input type="hidden" id="post_url" value="' . get_site_url()."/wc-api/tap_webhook" . '" />';
 		echo '<input type="hidden" id="tap_end_url" value="' . $this->get_return_url($order) . '" />';
 		echo '<input type="hidden" id="order_id" value="' . $order->id . '" />';
 		echo '<input type="hidden" id="tap_ajax_url" value="' . admin_url('admin-ajax.php') . '" />';
 		echo '<input type="hidden" id="tap_ajax_nonce" value="' . wp_create_nonce('tap_save_charge_id') . '" />';
 		echo '<input type="hidden" id="hashstring" value="' . $hashstring . '" />';
 		echo '<input type="hidden" id="ui_language" value="' . $this->ui_language . '" />';
 		echo '<input type="hidden" id="countrycode" value="' . $country_code . '" />';
 			
 		echo '<input type="hidden" id="chg" value="' . $this->payment_mode . '" />';
 		echo '<input type="hidden" id="save_card" value="' . $this->save_card . '" />';
 		echo '<input type="hidden" id="tap_customer_id" value="' . esc_attr( $saved_customer_id ) . '" />';
 		echo '<input type="hidden" id="payment_mode" value="' . $this->payment_mode . '" />';
 		echo '<input type="hidden" id="amount" value="' . $order->total . '" />';
 		echo '<input type="hidden" id="currency" value="' . $order->currency . '" />';
 		echo '<input type="hidden" id="billing_first_name" value="' . $first_name . '" />';
 		echo '<input type="hidden" id="billing_last_name" value="' . $last_name . '" />';
 		echo '<input type="hidden" id="billing_email" value="' . $order->billing_email . '" />';
 		echo '<input type="hidden" id="billing_phone" value="' . $order->billing_phone . '" />';
 		echo '<input type="hidden" id="customer_user_id" value="' . absint( $order->get_user_id() ) . '" />';
 		echo '<input type="hidden" id="merchant_id" value="'. $merchant_id .'"/>';


 		$shipping_methods = $order->get_shipping_methods();

 		$shipping_carrier = [];// Initialize a new empty object
		foreach ($shipping_methods as $shipping_item_id => $shipping_item) {
			$shipping_carrier['amount'] = floatval($shipping_item->get_total());
		    $shipping_carrier['currency']  = $order->currency;
		    $shipping_carrier['description']  = $shipping_item->get_name();
		    $shipping_carrier['provider'] = $shipping_item->get_name();
		    $shipping_carrier['service'] = $shipping_item->get_name();

		}


		
 		$order_it = [];
 		$decimals = in_array($order->get_currency(), array('KWD','BHD','OMR','JOD'), true) ? 3 : 2;
 			
 		foreach($items as $item_id=>$item) {
 			$product  = $item->get_product();
 			$quantity = intval($item->get_quantity());
 			if ($quantity < 1) {
 				$quantity = 1;
 			}
 			// Unit price as actually charged on this order line.
 			$price = round(((float) $item->get_total()) / $quantity, $decimals);

 			$name       = $item->get_name();
 			$product_id = $item->get_product_id();
 			$description = $product ? $product->get_description() : '';
 			if (strlen($description) > 240) {
			    // Truncate to 240 characters and append '...'
			    $description = substr($description, 0, 240) . '...';
			}

 			$order_it[] = [
			    'name' => $name,
			    'description' => $description,
			    'quantity' => $quantity,
			    'currency' => $order->currency,
			    'amount' => $price
			];
 			echo '<input type="hidden" name="items_bulk[]" data-name="'.esc_attr($name).'" data-quantity="'.esc_attr($quantity).'" data-sale-price="'.esc_attr($price).'" data-item-product-id="'.esc_attr($product_id).'" data-product-total-amount="'.esc_attr($quantity*$price).'" class="items_bulk">';
 		}

 		echo '<input type="hidden" id="itm" value="' . htmlspecialchars(json_encode($order_it), ENT_QUOTES, 'UTF-8') . '">';
		echo '<input type="hidden" id="shippingItems" value="' . htmlspecialchars(json_encode($shipping_carrier), ENT_QUOTES, 'UTF-8') . '">';


 		if ( $this->ui_mode == 'popup') {	
 			static $already_rendered = false;
		    if ($already_rendered) {
		        return;
		    }
		    $already_rendered = true;
		    ?>
 			

            <script type="text/javascript">
             	jQuery(function(){
					
				jQuery("#submit_tap_payment_form").click();});
             </script>
            <?php
 				echo '<input type="button" value="Place order by Tap" id="submit_tap_payment_form" />';
 		}	
 	}


	public function init_form_fields(){

		$this->form_fields = array(
			'enabled' => array(
				'title'       => 'Enable/Disable',
				'label'       => 'Enable Tap Gateway',
				'type'        => 'checkbox',
				'description' => '',
				'default'     => 'no'
			),
			'title' => array(
				'title'       => 'Title',
				'type'        => 'text',
				'description' => 'This controls the title which the user sees duringcheckout.',
				'default'     => 'Credit Card',
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => 'Description',
				'type'        => 'textarea',
				'description' => 'This controls the description which the user sees during checkout.',
				'default'     => 'Pay with your credit card via Tap payment gateway. On clicking Place order payment will be processed.',
			),
			'testmode' => array(
				'title'       => 'Test mode',
				'label'       => 'Enable Test Mode',
				'type'        => 'checkbox',
				'description' => 'Place the payment gateway in test mode using test API keys.',
				'default'     => 'yes',
				'desc_tip'    => true,
			),
       		'test_secret_key' => array(
             	'title' => 'Test Secret Key',
             	'type'  => 'text'
            ),
       	  	'test_public_key' => array(
	            'title' => 'Test Public Key',
	            'type'  => 'text'
            ),
       	   'live_public_key' => array(
             	'title' => 'Live Public Key',
             	'type'  => 'text'
            ),
       		'live_secret_key' => array(
               'title' => 'Live Secret Key',
               'type'  => 'text'
            ),
            'merchant_id' => array(
               'title' => 'Merchant ID',
               'type'  => 'text'
            ),
			'payment_mode' => array(
               'title'       => 'Payment Mode',
               'type'        => 'select',
               'class'       => 'wc-enhanced-select',
               'default'     => '',
               'desc_tip'    => true,
               'options'     => array(
						'charge'    => 'Charge',
						'authorize' => 'Authorize',
						)
		 		),
		 	'ui_mode' => array(
               'title'       => 'Ui Mode',
               'type'        => 'select',
               'class'       => 'wc-enhanced-select',
               'default'     => '',
               'desc_tip'    => true,
               'options'     => array(
						'redirect' => 'redirect',
						'popup'    => 'popup'
						)
		 		),
		 	'ui_language' => array(
             	'title'       => 'Ui Language',
             	'type'        => 'select',
             	'class'       => 'wc-enhanced-select',
             	'default'     => '',
             	'desc_tip'    => true,
             	'options'     => array(
						'english' => 'English',
						'arabic'  => 'Arabic',	
 					)
		 		),
		 	'failer_page_id' => array(
					'title' 	=> __('Return to failure Page'),
					'type' 	=> 'select',
					'options' => $this->tap_get_pages('Select Page'),
					'description' => __('URL of failure page', 'kdc'),
					'desc_tip' => true
            ),
		 	'success_page_id' => array(
					'title' 	=> __('Return to success Page'),
					'type' 	=> 'select',
					'options' 	=> $this->tap_get_pages('Select Page'),
					'description' => __('URL of success page', 'kdc'),
					'desc_tip' 	=> true
            ),	
		 	'post_url' => array(
					'title' => 'Post URL',
					'type'  => 'text'
				),
		 	'save_card' => array(
					'title'  => 'Save Cards',
					'label'		=> 'Check if you want to save card data',
					'type'        => 'checkbox',
					'description' => '',
					'default'     => 'no'
				)
			);
	 	}


	
		


      	public function payment_scripts() {
      		if (is_checkout()) {
				if ($this->ui_mode == 'popup' || $this->ui_mode == 'redirect' ){
			
					wp_enqueue_script( 'tap_js', 'https://tap-sdks.b-cdn.net/checkout/1.5.0-beta/indexk.js', array('jquery') );
					$taap_version = @filemtime( plugin_dir_path( __FILE__ ) . 'tap.js' );
					wp_register_script( 'woocommerce_tap', plugins_url( 'tap.js', __FILE__ ), array('jquery'), $taap_version );
					wp_enqueue_style( 'tap-payment', plugins_url( 'tap-payment.css', __FILE__ ) );
					wp_localize_script( 'woocommerce_tap', 'tap_ajax_object', array(
						'ajax_url' => admin_url( 'admin-ajax.php' ),
						'nonce'    => wp_create_nonce( 'tap_save_charge_id' ),
					) );
					wp_enqueue_script( 'woocommerce_tap' );
				}
			}
		}

	 	public function getStorePhoneCountryCode($country_code)
    	{
        	$countrycode = array(
	            'AD'=>'376',
	            'AE'=>'971',
	            'AF'=>'93',
	            'AG'=>'1268',
	            'AI'=>'1264',
	            'AL'=>'355',
	            'AM'=>'374',
	            'AN'=>'599',
	            'AO'=>'244',
	            'AQ'=>'672',
	            'AR'=>'54',
	            'AS'=>'1684',
	            'AT'=>'43',
	            'AU'=>'61',
	            'AW'=>'297',
	            'AZ'=>'994',
	            'BA'=>'387',
	            'BB'=>'1246',
	            'BD'=>'880',
	            'BE'=>'32',
	            'BF'=>'226',
	            'BG'=>'359',
	            'BH'=>'973',
	            'BI'=>'257',
	            'BJ'=>'229',
	            'BL'=>'590',
	            'BM'=>'1441',
	            'BN'=>'673',
	            'BO'=>'591',
	            'BR'=>'55',
	            'BS'=>'1242',
	            'BT'=>'975',
	            'BW'=>'267',
	            'BY'=>'375',
	            'BZ'=>'501',
	            'CA'=>'1',
	            'CC'=>'61',
	            'CD'=>'243',
	            'CF'=>'236',
	            'CG'=>'242',
	            'CH'=>'41',
	            'CI'=>'225',
	            'CK'=>'682',
	            'CL'=>'56',
	            'CM'=>'237',
	            'CN'=>'86',
	            'CO'=>'57',
	            'CR'=>'506',
	            'CU'=>'53',
	            'CV'=>'238',
	            'CX'=>'61',
	            'CY'=>'357',
	            'CZ'=>'420',
	            'DE'=>'49',
	            'DJ'=>'253',
	            'DK'=>'45',
	            'DM'=>'1767',
	            'DO'=>'1809',
	            'DZ'=>'213',
	            'EC'=>'593',
	            'EE'=>'372',
	            'EG'=>'20',
	            'ER'=>'291',
	            'ES'=>'34',
	            'ET'=>'251',
	            'FI'=>'358',
	            'FJ'=>'679',
	            'FK'=>'500',
	            'FM'=>'691',
	            'FO'=>'298',
	            'FR'=>'33',
	            'GA'=>'241',
	            'GB'=>'44',
	            'GD'=>'1473',
	            'GE'=>'995',
	            'GH'=>'233',
	            'GI'=>'350',
	            'GL'=>'299',
	            'GM'=>'220',
	            'GN'=>'224',
	            'GQ'=>'240',
	            'GR'=>'30',
	            'GT'=>'502',
	            'GU'=>'1671',
	            'GW'=>'245',
	            'GY'=>'592',
	            'HK'=>'852',
	            'HN'=>'504',
	            'HR'=>'385',
	            'HT'=>'509',
	            'HU'=>'36',
	            'ID'=>'62',
	            'IE'=>'353',
	            'IL'=>'972',
	            'IM'=>'44',
	            'IN'=>'91',
	            'IQ'=>'964',
	            'IR'=>'98',
	            'IS'=>'354',
	            'IT'=>'39',
	            'JM'=>'1876',
	            'JO'=>'962',
	            'JP'=>'81',
	            'KE'=>'254',
	            'KG'=>'996',
	            'KH'=>'855',
	            'KI'=>'686',
	            'KM'=>'269',
	            'KN'=>'1869',
	            'KP'=>'850',
	            'KR'=>'82',
	            'KW'=>'965',
	            'KY'=>'1345',
	            'KZ'=>'7',
	            'LA'=>'856',
	            'LB'=>'961',
	            'LC'=>'1758',
	            'LI'=>'423',
	            'LK'=>'94',
	            'LR'=>'231',
	            'LS'=>'266',
	            'LT'=>'370',
	            'LU'=>'352',
	            'LV'=>'371',
	            'LY'=>'218',
	            'MA'=>'212',
	            'MC'=>'377',
	            'MD'=>'373',
	            'ME'=>'382',
	            'MF'=>'1599',
	            'MG'=>'261',
	            'MH'=>'692',
	            'MK'=>'389',
	            'ML'=>'223',
	            'MM'=>'95',
	            'MN'=>'976',
	            'MO'=>'853',
	            'MP'=>'1670',
	            'MR'=>'222',
	            'MS'=>'1664',
	            'MT'=>'356',
	            'MU'=>'230',
	            'MV'=>'960',
	            'MW'=>'265',
	            'MX'=>'52',
	            'MY'=>'60',
	            'MZ'=>'258',
	            'NA'=>'264',
	            'NC'=>'687',
	            'NE'=>'227',
	            'NG'=>'234',
	            'NI'=>'505',
	            'NL'=>'31',
	            'NO'=>'47',
	            'NP'=>'977',
	            'NR'=>'674',
	            'NU'=>'683',
	            'NZ'=>'64',
	            'OM'=>'968',
	            'PA'=>'507',
	            'PE'=>'51',
	            'PF'=>'689',
	            'PG'=>'675',
	            'PH'=>'63',
	            'PK'=>'92',
	            'PL'=>'48',
	            'PM'=>'508',
	            'PN'=>'870',
	            'PR'=>'1',
	            'PT'=>'351',
	            'PW'=>'680',
	            'PY'=>'595',
	            'QA'=>'974',
	            'RO'=>'40',
	            'RS'=>'381',
	            'RU'=>'7',
	            'RW'=>'250',
	            'SA'=>'966',
	            'SB'=>'677',
	            'SC'=>'248',
	            'SD'=>'249',
	            'SE'=>'46',
	            'SG'=>'65',
	            'SH'=>'290',
	            'SI'=>'386',
	            'SK'=>'421',
	            'SL'=>'232',
	            'SM'=>'378',
	            'SN'=>'221',
	            'SO'=>'252',
	            'SR'=>'597',
	            'ST'=>'239',
	            'SV'=>'503',
	            'SY'=>'963',
	            'SZ'=>'268',
	            'TC'=>'1649',
	            'TD'=>'235',
	            'TG'=>'228',
	            'TH'=>'66',
	            'TJ'=>'992',
	            'TK'=>'690',
	            'TL'=>'670',
	            'TM'=>'993',
	            'TN'=>'216',
	            'TO'=>'676',
	            'TR'=>'90',
	            'TT'=>'1868',
	            'TV'=>'688',
	            'TW'=>'886',
	            'TZ'=>'255',
	            'UA'=>'380',
	            'UG'=>'256',
	            'US'=>'1',
	            'UY'=>'598',
	            'UZ'=>'998',
	            'VA'=>'39',
	            'VC'=>'1784',
	            'VE'=>'58',
	            'VG'=>'1284',
	            'VI'=>'1340',
	            'VN'=>'84',
	            'VU'=>'678',
	            'WF'=>'681',
	            'WS'=>'685',
	            'XK'=>'381',
	            'YE'=>'967',
	            'YT'=>'262',
	            'ZA'=>'27',
	            'ZM'=>'260',
	            'ZW'=>'263'
        		);
        	return $countrycode[$country_code];
    	}

		public function payment_fields() {
			if ($this->ui_mode == 'popup' || $this->ui_mode == 'redirect' ){

           	global $woocommerce;
				$customer_user_id = get_current_user_id();
				$currency = get_woocommerce_currency();
				$amount = $woocommerce->cart->total;
				$mode = $this->payment_mode;
	 			if ( $this->description ) {
					if ( $this->testmode ) {
						$this->description .= ' TEST MODE ENABLED. In test mode, you can use the card numbers mentioned in documentation';
						$this->description  = trim( $this->description );
					}
					echo wpautop( wp_kses_post( $this->description ) );
				}
				echo '<fieldset id="wc-' . esc_attr( $this->id ) . '-cc-form" class="wc-credit-card-form wc-payment-form" style="background:transparent;">';
			
				do_action( 'woocommerce_credit_card_form_start', $this->id );
			?>
	 			<div id="tap_root"></div>
	 			<?php
				do_action( 'woocommerce_credit_card_form_end', $this->id );
				echo '<div class="clear"></div></fieldset>';
 			}

		}

	 	public function process_payment($order_id) {
	 		$order 	= new WC_Order( $order_id );
	 		if ($this->ui_mode == 'popup'){
	 			global $woocommerce;
				
				return array(
					'result' => 'success',
					'redirect' => $order->get_checkout_payment_url( true )
				);
			}

			if ($this->ui_mode == 'redirect') {
			
				$currencyCode = $order->get_currency();
				$should_save_card = tap_setting_is_enabled( $this->save_card ) && (int) $order->get_user_id() > 0;
				$saved_customer_id = tap_get_saved_customer_id( $order, $this->save_card, $this->testmode );
			   $orderid = $order->get_id();
			   $order_items = $order->get_items();
				if ($this->payment_mode	== 'authorize') {
		   		$charge_url = 'https://api.tap.company/v2/authorize';
		   	}
		   	else {
		   		$charge_url = 'https://api.tap.company/v2/charges';
		   	}
			   $first_name = isset($_POST['billing_first_name']) ? $_POST['billing_first_name'] : $order->get_billing_first_name();
			   $last_name  = isset($_POST['billing_last_name']) ? $_POST['billing_last_name'] : $order->get_billing_last_name();
			   $country    = isset($_POST['billing_country']) ? $_POST['billing_country'] : $order->get_billing_country();
			   $city       = isset($_POST['billing_city']) ? $_POST['billing_city'] : $order->get_billing_city();
				$billing_address = isset($_POST['billing_address_1']) ? $_POST['billing_address_1'] : $order->get_billing_address_1();
				$country_code = $this->getStorePhoneCountryCode($country);
			   $return_url    = $order->get_checkout_order_received_url();
			   $billing_email = isset($_POST['billing_email']) ? $_POST['billing_email'] : $order->get_billing_email();
			   $biliing_fone  = isset($_POST['billing_phone']) ? $_POST['billing_phone'] : $order->get_billing_phone();
			   $avenue = isset($_POST['billing_address_2']) ? $_POST['billing_address_2'] : $order->get_billing_address_2();
			   $order_amount  = $order->get_total();
			   $post_url      = get_site_url()."/wc-api/tap_webhook";
			   if($this->testmode == "testmode"){
                $active_pk = $this->test_public_key;
                $active_sk = $this->test_secret_key;
	 			}else{
	 				$active_pk = $this->live_public_key;
	 				$active_sk = $this->live_secret_key;
	 			}
	 			$merchant_id = $this->merchant_id;
			   	$ref = $order_id;

			   if($currencyCode=="KWD" || $currencyCode == "BHD" || $currencyCode == "OMR"){
					$order_amount = number_format((float)$order->get_total(), 3, '.', '');
			   	} else{
					$order_amount = number_format((float)$order->get_total(), 2, '.', '');
		   		}
		   		if ($this->ui_language == 'arabic') {
		   			$language = 'ar';
		   		}
		   		else {
		   			$language = 'en';
		   		}

			   	$Hash = 'x_publickey'. $active_pk.'x_amount'.$order_amount.'x_currency'.$currencyCode.'x_transaction'.$ref.'x_post'.get_site_url()."/wc-api/tap_webhook";
         		$hashstring = hash_hmac('sha256', $Hash, $active_sk);
         		$timestamp = base_convert((string) round(microtime(true) * 1000), 10, 36);
		        $bytes = random_bytes(10);
		        $hexPart = bin2hex($bytes);

		        $prefix = 'woo_';
		        $request_id = "{$prefix}{$timestamp}_{$hexPart}";

				$source_id = 'src_all';
				$trans_object["amount"]                   = $order_amount;
				$trans_object["currency"]                 = $currencyCode;
				$trans_object["threeDsecure"]             = true;
				$trans_object["save_card"]                = $should_save_card;
				$trans_object["description"]              = $orderid;
				$trans_object["statement_descriptor"]     = 'Sample';
				$trans_object["metadata"]["requestId"]         = $request_id;
				$trans_object["metadata"]["udf2"]         = 'test';
				$trans_object["reference"]["transaction"] = $ref;
				$trans_object["hashstring"] 					= $hashstring;
				$trans_object["merchant"]["id"] = $merchant_id;
				$trans_object["platform"]["id"] = 'commerce_platform_h8vB1824817Hyx71tc2A936';
				$trans_object["reference"]["order"]       = $orderid;
				$trans_object["receipt"]["email"]         = false;
				$trans_object["receipt"]["sms"]           = true;
				$trans_object["customer"]["first_name"]   = $first_name;
				$trans_object["customer"]["last_name"]    = $last_name;
				$trans_object["customer"]["email"]        = $billing_email;
				$trans_object["customer"]["phone"]["country_code"]  = $country_code;
				$trans_object["customer"]["phone"]["number"] = $biliing_fone;
				if ( '' !== $saved_customer_id ) {
					$trans_object["customer"]["id"] = $saved_customer_id;
				}
				$trans_object["source"]["id"] = $source_id;
				$trans_object["post"]["url"]  = $post_url;
				$trans_object["redirect"]["url"] = $return_url;


				$frequest = json_encode($trans_object, JSON_UNESCAPED_UNICODE);
				$frequest = stripslashes($frequest);


				
				if ($this->testmode == "testmode"){
                	$active_pk = $this->test_public_key;
                	$active_sk = $this->test_secret_key;
	 			} else {
	 				$active_pk = $this->live_public_key;
	 				$active_sk = $this->live_secret_key;
	 			}

				$obj = tap_api_request( $charge_url, $active_sk, array(
					'method'  => 'POST',
					'body'    => $frequest,
					'headers' => array( 'lang_code: ' . $language ),
				) );
				$charge_id   = isset( $obj->id ) ? $obj->id : '';
				$redirct_Url = isset( $obj->transaction->url ) ? $obj->transaction->url : '';

				if ( empty( $charge_id ) || empty( $redirct_Url ) ) {
					tap_log( 'Redirect charge creation failed for order #' . $orderid );
					wc_add_notice( __( 'Payment could not be initiated. Please try again.', 'woothemes' ), 'error' );
					return array( 'result' => 'fail' );
				}

				// Persist the initiated charge/authorize id (same as popup AJAX save).
				if ( $order->get_meta( '_tap_charge_id' ) !== $charge_id ) {
					$order->update_meta_data( '_tap_charge_id', $charge_id );
					$order->set_transaction_id( $charge_id );
					$order->add_order_note( sanitize_text_field( 'Tap charge initiated. Charge ID: ' . $charge_id ) );
					$order->save();
				}
				tap_log( 'Redirect charge initiated for order #' . $orderid . ' id=' . $charge_id, 'info' );
			    
			    return array(
					'result'   => 'success',
					'redirect' => $redirct_Url
				);
			}
		}

		public function tap_get_pages($title = false, $indent = true) {
			$wp_pages = get_pages('sort_column=menu_order');
			$page_list = array();
			if ($title) $page_list[] = $title;
			foreach ($wp_pages as $page) {
				$prefix = '';
				//show indented child pages?
				if ($indent) {
             	$has_parent = $page->post_parent;
             	while($has_parent) {
                 	$prefix .=  ' - ';
                 	$next_page = get_post($has_parent);
                 	$has_parent = $next_page->post_parent;
             	}
         	}
            //add to page list array array
            $page_list[$page->ID] = $prefix . $page->post_title;
        	}
        	return $page_list;
    	}

    	public function process_refund($order_id, $amount = null, $reason = ''){
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return new WP_Error( 'tap_refund_failed', __( 'Unable to refund. Please try again later.', 'woothemes' ) );
			}
			if ( '' === trim( (string) $reason ) ) {
				return new WP_Error( 'tap_refund_reason_required', __( 'Reason is required', 'woothemes' ) );
			}

			$transaction_id = $order->get_transaction_id();
			if ( empty( $transaction_id ) ) {
				$transaction_id = $order->get_meta( '_tap_charge_id' );
			}
			if ( empty( $transaction_id ) ) {
				$order->add_order_note( 'Refund failed: Tap charge ID is missing.' );
				return new WP_Error( 'tap_refund_failed', __( 'Unable to refund. Please try again later.', 'woothemes' ) );
			}

			$active_sk = ( '1' === (string) $this->testmode ) ? $this->test_secret_key : $this->live_secret_key;
			$is_void   = 0 === strpos( $transaction_id, 'auth_' );
			$request_id = 'legacy-refund_' . time();
			$response   = tap_api_request( 'https://api.tap.company/v2/platform/magento/api/v2/legacy-refund', $active_sk, array(
				'method' => 'POST',
				'body'   => array(
					'request_id'     => $request_id,
					'tap_id'         => $transaction_id,
					'type'           => $is_void ? 'void' : 'refund',
					'amount'         => (float) $amount,
					'currency'       => $order->get_currency(),
					'reason'         => $reason,
					'platform'       => 'wordpress',
					'website_address'=> home_url(),
					'plugin_ver'     => '2.1.1',
				),
				'headers' => array(
					'secret_key: ' . $active_sk,
				),
			) );

			// The legacy endpoint may return the Tap result directly or wrap it
			// in data/result/response. Read all supported shapes consistently.
			$status       = '';
			$response_id  = '';
			$response_set = is_object( $response )
				? array(
					$response,
					isset( $response->data ) ? $response->data : null,
					isset( $response->result ) ? $response->result : null,
					isset( $response->response ) ? $response->response : null,
				)
				: array();
			foreach ( $response_set as $response_part ) {
				if ( ! is_object( $response_part ) ) {
					continue;
				}
				if ( isset( $response_part->status ) && is_string( $response_part->status ) ) {
					$candidate_status = strtoupper( $response_part->status );
					if ( '' === $status || in_array( $candidate_status, array( 'REFUNDED', 'VOID', 'VOIDED' ), true ) ) {
						$status = $candidate_status;
					}
				}
				if ( '' === $response_id && ! empty( $response_part->id ) ) {
					$response_id = sanitize_text_field( $response_part->id );
				}
			}

			if ( $is_void && in_array( $status, array( 'VOID', 'VOIDED' ), true ) ) {
				$note = 'Void successful.'
					. '<br>Authorization ID:' . sanitize_text_field( $transaction_id )
					. '<br>Amount:' . wc_format_decimal( $amount ) . ' ' . $order->get_currency()
					. '<br>Request ID:' . sanitize_text_field( $request_id );
				$order->update_meta_data( '_tap_void_completed', '1' );
				$order->update_meta_data( '_tap_skip_cancel_recheck', '1' );
				$order->update_meta_data( '_tap_admin_success_message', 'Void successful.' );
				$order->save();
				if ( 'cancelled' === $order->get_status() ) {
					$order->add_order_note( $note );
				} else {
					$order->update_status( 'cancelled', $note );
				}
				return true;
			}

			if ( ! $is_void && 'REFUNDED' === $status ) {
				$refund_id = $response_id;
				$note      = 'Refund successful.'
					. ( $refund_id ? '<br>Refund ID:' . $refund_id : '' )
					. '<br>Amount:' . wc_format_decimal( $amount ) . ' ' . $order->get_currency()
					. '<br>Request ID:' . sanitize_text_field( $request_id );
				$order->update_status( 'refunded', $note );
				$order->update_meta_data( '_tap_admin_success_message', 'Refund successful.' );
				$order->save();
				return true;
			}

			$error_message = '';
			if ( is_object( $response ) && isset( $response->errors->message ) ) {
				$error_message = sanitize_text_field( $response->errors->message );
			}
			$operation = $is_void ? 'Void' : 'Refund';
			$order->add_order_note(
				$operation . ' failed.'
					. ( $status ? '<br>Tap status:' . sanitize_text_field( $status ) : '' )
					. ( $error_message ? '<br>Reason:' . $error_message : '' )
					. '<br>Request ID:' . sanitize_text_field( $request_id )
				. '<br>Please try again later.'
			);
			tap_log( $operation . ' failed for order #' . $order->get_id() . '; request=' . $request_id . '; Tap status=' . ( $status ? $status : 'empty response' ), 'error' );

			return new WP_Error(
				$is_void ? 'tap_void_failed' : 'tap_refund_failed',
				$is_void
					? __( 'Unable to void. Please try again later.', 'woothemes' )
					: __( 'Unable to refund. Please try again later.', 'woothemes' )
			);
		}
   	}
}


/**
 * Require a reason for Tap API refunds/voids, and relabel WooCommerce's
 * API-refund controls as "Void" for authorization transactions. WooCommerce
 * has no separate gateway void UI, so it still submits through
 * process_refund(), where the auth_ prefix selects the void operation.
 *
 * @param WC_Order $order Order currently being edited.
 * @return void
 */
add_action( 'woocommerce_order_item_add_action_buttons', 'tap_relabel_refund_controls_for_authorization' );
function tap_relabel_refund_controls_for_authorization( $order ) {
	if ( ! ( $order instanceof WC_Order ) || 'tap' !== $order->get_payment_method() ) {
		return;
	}

	$transaction_id = $order->get_transaction_id();
	if ( empty( $transaction_id ) ) {
		$transaction_id = $order->get_meta( '_tap_charge_id' );
	}
	$is_authorization = 0 === strpos( (string) $transaction_id, 'auth_' );
	?>
	<script>
	document.addEventListener('DOMContentLoaded', function () {
		<?php if ( $is_authorization ) : ?>
		var openButton = document.querySelector('button.refund-items');
		if (openButton) {
			openButton.textContent = <?php echo wp_json_encode( __( 'Void', 'woothemes' ) ); ?>;
		}

		var apiButton = document.querySelector('button.do-api-refund');
		if (apiButton) {
			apiButton.innerHTML = apiButton.innerHTML.replace(
				/^Refund\b/,
				<?php echo wp_json_encode( __( 'Void', 'woothemes' ) ); ?>
			);
		}
		<?php endif; ?>

		var tapApiButton = document.querySelector('button.do-api-refund');
		if (tapApiButton) {
			tapApiButton.addEventListener('click', function (event) {
				var reasonField = document.querySelector('#refund_reason');
				if (!reasonField || !reasonField.value.trim()) {
					event.preventDefault();
					event.stopImmediatePropagation();
					window.alert(<?php echo wp_json_encode( __( 'Reason is required', 'woothemes' ) ); ?>);
				}
			});
		}
	});
	</script>
	<?php
}

/**
 * Show the Tap refund/void success message after WooCommerce's AJAX request
 * reloads the order edit page.
 */
add_action( 'admin_notices', 'tap_show_refund_or_void_success_notice' );
function tap_show_refund_or_void_success_notice() {
	$order_id = 0;
	if ( isset( $_GET['post'] ) ) {
		$order_id = absint( wp_unslash( $_GET['post'] ) );
	} elseif ( isset( $_GET['id'] ) ) {
		$order_id = absint( wp_unslash( $_GET['id'] ) );
	}
	if ( ! $order_id ) {
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order || 'tap' !== $order->get_payment_method() ) {
		return;
	}

	$message = $order->get_meta( '_tap_admin_success_message' );
	if ( empty( $message ) ) {
		return;
	}

	$order->delete_meta_data( '_tap_admin_success_message' );
	$order->save();
	echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
}

/**
 * WooCommerce normally marks a fully refunded order as "refunded" after the
 * gateway call succeeds. A voided authorization was never captured, so keep
 * that order "cancelled" instead.
 *
 * @param string $status   WooCommerce's proposed fully-refunded status.
 * @param int    $order_id Order ID.
 * @return string
 */
add_filter( 'woocommerce_order_fully_refunded_status', 'tap_use_cancelled_status_for_void', 10, 2 );
function tap_use_cancelled_status_for_void( $status, $order_id ) {
	$order = wc_get_order( $order_id );
	if ( $order && 'tap' === $order->get_payment_method() && '1' === $order->get_meta( '_tap_void_completed' ) ) {
		return 'cancelled';
	}
	return $status;
}


/*
 * AJAX: save the Tap charge id onto the order as an order note.
 * Registered at plugin load (not inside the gateway constructor) so it is
 * available during admin-ajax.php requests, where the gateway is not built.
 */
add_action( 'wp_ajax_tap_save_charge_id', 'tap_ajax_save_charge_id' );
add_action( 'wp_ajax_nopriv_tap_save_charge_id', 'tap_ajax_save_charge_id' );

function tap_ajax_save_charge_id() {
	if ( ! check_ajax_referer( 'tap_save_charge_id', 'nonce', false ) ) {
		wp_send_json_error( 'bad_nonce' );
	}

	$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
	$charge_id = isset( $_POST['charge_id'] ) ? sanitize_text_field( wp_unslash( $_POST['charge_id'] ) ) : '';

	if ( ! $order_id || empty( $charge_id ) ) {
		wp_send_json_error( 'missing_params' );
	}

	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		wp_send_json_error( 'invalid_order' );
	}

	if ( $order->get_meta( '_tap_charge_id' ) !== $charge_id ) {
		$order->update_meta_data( '_tap_charge_id', $charge_id );
		$order->set_transaction_id( $charge_id );
		$order->add_order_note( sanitize_text_field( 'Tap charge initiated. Charge ID: ' . $charge_id ) );
		$order->save();
	}

	wp_send_json_success( array( 'charge_id' => $charge_id ) );
}


/*
 * Handles a transition to the "cancelled" status for Tap orders. It does two
 * things on the shared hook:
 *   1. Audit log: record who cancelled the order (or attempted it) and from
 *      where, as an order note and order meta.
 *   2. Safety net: re-check the stored charge id against the Tap API. If the
 *      charge was actually captured, move the order to "processing" instead of
 *      leaving it cancelled.
 */
add_action( 'woocommerce_order_status_cancelled', 'tap_handle_order_cancelled', 5, 2 );

/**
 * Before WooCommerce hold-stock cancels an unpaid order, check Tap. If the
 * charge is still INITIATED (or already CAPTURED/AUTHORIZED), do not cancel —
 * that avoids the default "Unpaid order cancelled – time limit reached" notes
 * on an order that should stay pending/processing.
 *
 * @param bool     $should_cancel Whether WC would cancel the unpaid order.
 * @param WC_Order $order         Order being considered.
 * @return bool
 */
add_filter( 'woocommerce_cancel_unpaid_order', 'tap_maybe_prevent_unpaid_cancel', 10, 2 );

function tap_maybe_prevent_unpaid_cancel( $should_cancel, $order ) {
	if ( ! $should_cancel || ! ( $order instanceof WC_Order ) ) {
		return $should_cancel;
	}
	if ( 'tap' !== $order->get_payment_method() ) {
		return $should_cancel;
	}

	$charge_id = $order->get_meta( '_tap_charge_id' );
	if ( empty( $charge_id ) ) {
		$charge_id = $order->get_transaction_id();
	}
	if ( empty( $charge_id ) || ! class_exists( 'WC_Tap_Gateway' ) ) {
		return $should_cancel;
	}

	$gateway   = new WC_Tap_Gateway();
	$active_sk = $gateway->testmode ? $gateway->test_secret_key : $gateway->live_secret_key;
	$url       = ( 0 === strpos( $charge_id, 'auth_' ) )
		? 'https://api.tap.company/v2/authorize/'
		: 'https://api.tap.company/v2/charges/';

	$response = tap_api_request( $url . $charge_id, $active_sk, array( 'method' => 'GET' ) );
	$status   = ( is_object( $response ) && ! empty( $response->status ) ) ? $response->status : '';

	if ( in_array( $status, array( 'INITIATED', 'CAPTURED', 'AUTHORIZED' ), true ) ) {
		tap_log(
			'Skipped unpaid hold-stock cancel for order #' . $order->get_id()
			. ' (Tap status=' . $status . ', charge=' . $charge_id . ')',
			'info'
		);

		// CAPTURED unpaid orders should be completed, not left pending forever.
		if ( 'CAPTURED' === $status ) {
			$tap_amount    = isset( $response->amount ) ? $response->amount : null;
			$tap_currency  = isset( $response->currency ) ? $response->currency : '';
			$amounts_match = ( (float) $order->get_total() == (float) $tap_amount )
				&& ( strtoupper( (string) $order->get_currency() ) === strtoupper( (string) $tap_currency ) );
			if ( $amounts_match && 'pending' === $order->get_status() ) {
				$order->payment_complete( $charge_id );
				$order->update_status(
					'processing',
					sanitize_text_field( 'Payment successful (verified before unpaid cancel).' )
					. '<br>ID:' . $charge_id
				);
			}
		}

		return false;
	}

	return $should_cancel;
}

function tap_handle_order_cancelled( $order_id, $order = null ) {
	if ( ! ( $order instanceof WC_Order ) ) {
		$order = wc_get_order( $order_id );
	}
	if ( ! $order ) {
		return;
	}

	// A successful admin void intentionally changes the order to cancelled.
	// Do not re-fetch the authorization and let the cancellation safety net
	// replace that definitive result with another status/note.
	if ( '1' === $order->get_meta( '_tap_skip_cancel_recheck' ) || '1' === $order->get_meta( '_tap_void_completed' ) ) {
		$order->delete_meta_data( '_tap_skip_cancel_recheck' );
		$order->save();
		tap_log( 'Skipped cancel recheck for order #' . $order->get_id() . ' — authorization was successfully voided.', 'info' );
		return;
	}

	tap_log_order_cancellation( $order );

	// An amount/currency mismatch was just confirmed against a live Tap
	// response and the refund/void already issued. Do not call
	// tap_recheck_charge_on_cancel() at all here — a second, independent Tap
	// lookup could disagree (e.g. against a since-changed order total) and
	// silently flip the order back to processing/pending right after it was
	// correctly cancelled for fraud/mismatch reasons.
	if ( '1' === $order->get_meta( '_tap_mismatch_cancel' ) ) {
		$order->delete_meta_data( '_tap_mismatch_cancel' );
		$order->save();
		tap_log( 'Skipped cancel recheck for order #' . $order->get_id() . ' — cancelled for a verified amount/currency mismatch.', 'info' );
		return;
	}

	tap_recheck_charge_on_cancel( $order );
}

/**
 * Mark the next cancel as caused by a verified amount/currency mismatch, so
 * tap_handle_order_cancelled() skips tap_recheck_charge_on_cancel() entirely
 * instead of asking Tap again.
 *
 * @param WC_Order $order Order object.
 */
function tap_flag_mismatch_cancel( $order ) {
	if ( ! ( $order instanceof WC_Order ) ) {
		return;
	}
	$order->update_meta_data( '_tap_mismatch_cancel', '1' );
	$order->save();
}

/**
 * Mark the next cancel as a Tap payment-failure auto-cancel so the audit
 * "Order cancelled by…" note is skipped (that note is only for real
 * admin/manual cancellations).
 *
 * @param WC_Order $order Order object.
 */
function tap_flag_payment_auto_cancel( $order ) {
	if ( ! ( $order instanceof WC_Order ) ) {
		return;
	}
	$order->update_meta_data( '_tap_payment_auto_cancel', '1' );
	$order->save();
}

/*
 * Audit log: record who cancelled the order (or attempted the cancellation)
 * and from where, storing the details as an order note and order meta.
 * Skipped for Tap payment-failure auto-cancels (thank-you / webhook / failover).
 */
function tap_log_order_cancellation( $order ) {
	// Payment failed → Tap cancelled the order; do not attribute it to the logged-in user.
	if ( '1' === $order->get_meta( '_tap_payment_auto_cancel' ) ) {
		$order->delete_meta_data( '_tap_payment_auto_cancel' );
		$order->save();
		return;
	}
	// Fallback if a failure path cancelled without the flag (callback / failover URL).
	if ( isset( $_GET['tap_id'] ) || isset( $_REQUEST['tap_id'] ) || isset( $_GET['tap_failover_msg'] ) ) {
		return;
	}
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	if ( false !== stripos( $uri, 'tap_webhook' )
		|| ( isset( $_GET['wc-api'] ) && 'tap_webhook' === strtolower( sanitize_text_field( wp_unslash( $_GET['wc-api'] ) ) ) ) ) {
		return;
	}

	// Hold-stock unpaid cancel for Tap orders with a charge id: skip the audit
	// note. Recheck may restore INITIATED/CAPTURED orders, so this should not
	// look like a real cancellation in the notes.
	if ( doing_action( 'woocommerce_cancel_unpaid_orders' ) && 'tap' === $order->get_payment_method() ) {
		$charge_id = $order->get_meta( '_tap_charge_id' );
		if ( empty( $charge_id ) ) {
			$charge_id = $order->get_transaction_id();
		}
		if ( ! empty( $charge_id ) ) {
			return;
		}
	}

	// Who triggered it.
	$user = wp_get_current_user();
	if ( $user && $user->ID ) {
		$roles = implode( ', ', (array) $user->roles );
		$who   = sprintf( '%s (#%d%s)', $user->display_name, $user->ID, $roles ? ', ' . $roles : '' );
	} else {
		$who = 'Guest / system (not logged in)';
	}

	// From where (request context).
	if ( doing_action( 'woocommerce_cancel_unpaid_orders' ) ) {
		$context = 'automatic (unpaid hold-stock time limit reached)';
	} elseif ( defined( 'DOING_CRON' ) && DOING_CRON ) {
		$context = 'scheduled task (cron)';
	} elseif ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
		$context = 'AJAX request';
	} elseif ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		$context = 'REST API';
	} elseif ( defined( 'WP_CLI' ) && WP_CLI ) {
		$context = 'WP-CLI';
	} elseif ( is_admin() ) {
		$context = 'admin dashboard';
	} else {
		$context = 'frontend';
	}

	// IP address.
	$ip = '';
	if ( class_exists( 'WC_Geolocation' ) ) {
		$ip = WC_Geolocation::get_ip_address();
	}
	if ( empty( $ip ) && isset( $_SERVER['REMOTE_ADDR'] ) ) {
		$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
	}

	$note = 'Order cancelled by: ' . $who . ' | Source: ' . $context;
	if ( $ip ) {
		$note .= ' | IP: ' . $ip;
	}

	$order->add_order_note( $note );
	$order->update_meta_data( '_tap_cancelled_by', $who );
	$order->update_meta_data( '_tap_cancelled_context', $context );
	$order->update_meta_data( '_tap_cancelled_ip', $ip );
	$order->update_meta_data( '_tap_cancelled_time', current_time( 'mysql' ) );
	$order->save();
}


/*
 * Safety net: when a Tap order is cancelled, re-check the stored charge id
 * against the Tap API and align WooCommerce status with webhook/callback rules:
 *   CAPTURED   → processing (+ success note)
 *   AUTHORIZED → pending (+ success note)
 *   INITIATED  → pending (pending payment; charge not finished)
 *   FAILED     → cancelled (+ failed note)
 *   other      → stay/set cancelled (+ failed note)
 * Amount/currency mismatch on CAPTURED/AUTHORIZED also keeps the order cancelled
 * (refund/void) the same way as webhook/callback.
 */

/**
 * Remove WooCommerce default unpaid-cancel notes after a cancel attempt is
 * reversed (e.g. Tap status INITIATED → restore to pending). Only touches
 * recent notes so older history is kept.
 *
 * @param WC_Order $order Order object.
 */
function tap_remove_attempted_cancel_notes( $order ) {
	if ( ! ( $order instanceof WC_Order ) || ! function_exists( 'wc_get_order_notes' ) ) {
		return;
	}

	$notes = wc_get_order_notes( array(
		'order_id' => $order->get_id(),
		'limit'    => 20,
		'orderby'  => 'date_created',
		'order'    => 'DESC',
	) );

	$cutoff = time() - 300; // last 5 minutes only

	foreach ( $notes as $note ) {
		$content = isset( $note->content ) ? wp_strip_all_tags( $note->content ) : '';
		$created = ( isset( $note->date_created ) && is_object( $note->date_created ) )
			? $note->date_created->getTimestamp()
			: 0;

		if ( $created && $created < $cutoff ) {
			continue;
		}

		$remove = (
			false !== stripos( $content, 'Unpaid order cancelled' )
			|| false !== stripos( $content, 'Pending payment to Cancelled' )
			|| false !== stripos( $content, 'pending payment to cancelled' )
			|| (
				false !== stripos( $content, 'Order cancelled by:' )
				&& false !== stripos( $content, 'unpaid hold-stock' )
			)
		);

		if ( $remove && ! empty( $note->id ) ) {
			// Prefer WC helper when available (HPOS-safe); fall back to wp_delete_comment.
			if ( function_exists( 'wc_delete_order_note' ) ) {
				wc_delete_order_note( $note->id );
			} else {
				wp_delete_comment( $note->id, true );
			}
		}
	}
}

function tap_recheck_charge_on_cancel( $order ) {
	if ( $order->get_payment_method() !== 'tap' ) {
		return;
	}

	$charge_id = $order->get_meta( '_tap_charge_id' );
	if ( empty( $charge_id ) ) {
		$charge_id = $order->get_transaction_id();
	}
	if ( empty( $charge_id ) ) {
		return;
	}



	if ( ! class_exists( 'WC_Tap_Gateway' ) ) {
		return;
	}
	$gateway   = new WC_Tap_Gateway();
	$active_sk = $gateway->testmode ? $gateway->test_secret_key : $gateway->live_secret_key;

	// Prefer the Tap id prefix over configured payment mode (same as thank-you).
	$url = ( 0 === strpos( $charge_id, 'auth_' ) )
		? 'https://api.tap.company/v2/authorize/'
		: 'https://api.tap.company/v2/charges/';

	$response = tap_api_request( $url . $charge_id, $active_sk, array( 'method' => 'GET' ) );


	// Mark as rechecked regardless, so we don't hit the API repeatedly.


	if ( empty( $response ) || empty( $response->status ) ) {
		tap_log( 'Cancel recheck: empty Tap response for charge ' . $charge_id . ' order #' . $order->get_id() );
		return;
	}

	$status         = $response->status;
	$payment_method = isset( $response->source->payment_method ) ? $response->source->payment_method : '';
	$payment_ref    = isset( $response->reference->payment ) ? $response->reference->payment : '';
	$detail_note    = '<br>ID:' . $charge_id . '<br>Payment Type :' . $payment_method . '<br>Payment Ref:' . $payment_ref;
	$tap_amount     = isset( $response->amount ) ? $response->amount : null;
	$tap_currency   = isset( $response->currency ) ? $response->currency : '';
	$amounts_match  = ( (float) $order->get_total() == (float) $tap_amount )
		&& ( strtoupper( (string) $order->get_currency() ) === strtoupper( (string) $tap_currency ) );

	tap_log( 'Cancel recheck for order #' . $order->get_id() . ' charge=' . $charge_id . ' status=' . $status, 'info' );

	$already_cancelled = ( 'cancelled' === $order->get_status() );
	$fail_message      = ( isset( $response->response->message ) && $response->response->message )
		? $response->response->message
		: $status;

	if ( 'INITIATED' === $status ) {
		// Payment not finished — restore pending payment and drop WC's default
		// unpaid-cancel notes from the attempted cancellation.
		$order->update_status( 'pending', sanitize_text_field( 'Payment initiated — awaiting completion.' ) . $detail_note );
		tap_remove_attempted_cancel_notes( $order );

	} elseif ( in_array( $status, array( 'FAILED', 'DECLINED', 'CANCELLED', 'ABANDONED' ), true ) ) {
		// Map to WooCommerce's closest native status (failed/cancelled) and
		// make sure a note is always recorded, even when the mapped status
		// is the same one the order is already in (update_status() is a
		// no-op — including skipping the note — when from === to).
		$mapped       = tap_map_charge_status_to_order_status( $status );
		$status_note  = sanitize_text_field( $mapped['note'] ) . '<br>Reason:' . $fail_message . $detail_note;
		if ( $mapped['status'] === $order->get_status() ) {
			$order->add_order_note( $status_note );
		} else {
			$order->update_status( $mapped['status'], $status_note );
		}
		$order->update_meta_data( '_tap_fail_message', $fail_message );
		$order->save();

	} elseif ( $amounts_match && 'CAPTURED' === $status ) {
		$order->payment_complete( $charge_id );
		$order->update_status( 'processing', sanitize_text_field( 'Payment successful.' ) . $detail_note );
		tap_remove_attempted_cancel_notes( $order );

	} elseif ( $amounts_match && 'AUTHORIZED' === $status ) {
		$order->update_status( 'pending', sanitize_text_field( 'Payment successful (AUTHORIZED).' ) . $detail_note );
		tap_remove_attempted_cancel_notes( $order );

	} elseif ( ! $amounts_match && 'CAPTURED' === $status ) {
		// Mismatch — refund like webhook/callback, naming exactly what differed.
		$mismatch         = tap_get_mismatch_details( $order->get_total(), $order->get_currency(), $tap_amount, $tap_currency );
		$refund_response  = tap_request_legacy_adjustment_with_retries( $active_sk, $charge_id, 'refund', $tap_amount, $tap_currency, $mismatch['reason'] );
		$refund_succeeded = $refund_response->success;
		$refund_id        = $refund_succeeded ? $refund_response->id : '';
		$mismatch_note = sanitize_text_field( 'Payment failed (' . $mismatch['label'] . ').' )
			. $detail_note
			. ( $refund_id ? '<br>Refund ID:' . $refund_id : '' )
			. '<br>Request ID:' . $refund_response->request_id;
		if ( $already_cancelled ) {
			$order->add_order_note( $mismatch_note );
		} else {
			$order->update_status( 'cancelled', $mismatch_note );
		}
		if ( ! $refund_succeeded ) {
			tap_add_fraud_alert_note( $order, 'refund', $mismatch, $charge_id, $tap_amount, $tap_currency, $order->get_total(), $order->get_currency() );
		}

	} elseif ( ! $amounts_match && 'AUTHORIZED' === $status ) {
		// Mismatch — void like webhook/callback, naming exactly what differed.
		$mismatch       = tap_get_mismatch_details( $order->get_total(), $order->get_currency(), $tap_amount, $tap_currency );
		$void_response  = tap_request_void_with_retries( $active_sk, $charge_id );
		$void_succeeded = is_object( $void_response ) && isset( $void_response->status ) && 'VOID' === strtoupper( $void_response->status );
		$mismatch_note = sanitize_text_field( 'Payment failed (' . $mismatch['label'] . ').' ) . $detail_note;
		if ( $already_cancelled ) {
			$order->add_order_note( $mismatch_note );
		} else {
			$order->update_status( 'cancelled', $mismatch_note );
		}
		if ( ! $void_succeeded ) {
			tap_add_fraud_alert_note( $order, 'void', $mismatch, $charge_id, $tap_amount, $tap_currency, $order->get_total(), $order->get_currency() );
		}

	} else {
		// Other/unrecognised non-success statuses — safe default mapping.
		$mapped      = tap_map_charge_status_to_order_status( $status );
		$status_note = sanitize_text_field( $mapped['note'] ) . '<br>Reason:' . $fail_message . $detail_note;
		if ( $mapped['status'] === $order->get_status() ) {
			$order->add_order_note( $status_note );
		} else {
			$order->update_status( $mapped['status'], $status_note );
		}
		$order->update_meta_data( '_tap_fail_message', $fail_message );
		$order->save();
	}
	return;
}


//Support for the Checkout Block
add_action('woocommerce_blocks_loaded', 'woocommerce_gateway_tap_woocommerce_block_support');

function woocommerce_gateway_tap_woocommerce_block_support() {
	if ( class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
		require_once dirname( __FILE__ ) . '/class-wc-tap-blocks-support.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function( Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry ) {

				$container = Automattic\WooCommerce\Blocks\Package::container();
				// registers as shared instance.
				$container->register(
					WC_Tap_Blocks_Support::class,
					function(Automattic\WooCommerce\Blocks\Registry\Container $container) {
						$asset_api = $container->get( Automattic\WooCommerce\Blocks\Assets\Api::class );
						return new WC_Tap_Blocks_Support($asset_api);
					}
				);
				$payment_method_registry->register(
					$container->get( WC_Tap_Blocks_Support::class )
				);
			},
		);
	}
}