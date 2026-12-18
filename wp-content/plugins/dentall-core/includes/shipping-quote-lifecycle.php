<?php
/**
 * 人工运费报价的签发、72小时失效与付款边界。
 */

defined( 'ABSPATH' ) || exit;

const DENTALL_SHIPPING_QUOTE_ISSUED_AT_META     = '_dentall_quote_issued_at';
const DENTALL_SHIPPING_QUOTE_EXPIRES_AT_META    = '_dentall_quote_expires_at';
const DENTALL_SHIPPING_QUOTE_SIGNATURE_META     = '_dentall_quote_signature';
const DENTALL_QUOTE_INQUIRY_ITEM = '_dentall_inquiry_product_id';
const DENTALL_SHIPPING_QUOTE_TOKEN_META         = '_dentall_quote_token';
const DENTALL_SHIPPING_QUOTE_CLOSED_AT_META     = '_dentall_quote_closed_at';
const DENTALL_SHIPPING_QUOTE_CLOSED_REASON_META = '_dentall_quote_closed_reason';
const DENTALL_SHIPPING_QUOTE_EXPIRY_HOOK        = 'dentall_expire_shipping_quote';
const DENTALL_SHIPPING_QUOTE_ACTION_GROUP       = 'dentall-shipping-quote';
const DENTALL_SHIPPING_QUOTE_LIFETIME           = 72 * HOUR_IN_SECONDS;
const DENTALL_SHIPPING_QUOTE_UNSETTLED_STATUSES = array( 'pending', 'failed', 'on-hold' );

/**
 * 以原始状态判断订单，避免展示Filter改变交易守卫。
 *
 * @param WC_Order|null       $order    订单。
 * @param array<string>|string $statuses 允许的状态。
 * @return bool
 */
function dentall_core_shipping_quote_order_has_status( $order, $statuses ) {
	return $order instanceof WC_Order
		&& in_array( (string) $order->get_status( 'edit' ), (array) $statuses, true );
}

add_filter( 'woocommerce_hidden_order_itemmeta', function ( $keys ) {
	$keys[] = DENTALL_QUOTE_INQUIRY_ITEM;
	return $keys;
} );

/** 添加询价行时即记下商品 ID。目录随后改价也不能漏审原行，已有行元数据随报价签名。 */
add_action( 'woocommerce_before_order_item_object_save', function ( $item ) {
	if ( $item->get_id() || ! $item instanceof WC_Order_Item_Product || ! $item->get_order_id() ) {
		return;
	}
	$product = $item->get_product();
	if ( ! dentall_core_is_inquiry_product( $product ) ) {
		return;
	}
	$order = $item->get_order();
	if ( $order instanceof WC_Order && 'admin' === $order->get_created_via( 'edit' ) ) {
		$item->update_meta_data( DENTALL_QUOTE_INQUIRY_ITEM, $product->get_id() );
	}
} );

/**
 * 判断订单是否属于本项目的后台人工报价流程。
 *
 * 已签发订单始终由本模块管理；未签发订单仅接管后台或站内申请创建的实体商品订单，
 * 避免把其他来源的普通订单误纳入报价生命周期。
 *
 * @param WC_Order|null $order 订单。
 * @return bool
 */
function dentall_core_is_shipping_quote_candidate( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return false;
	}

	if ( 0 < (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' ) ) {
		return true;
	}

	$source = $order->get_created_via( 'edit' );
	return 'dentall-shipping-request' === $source
		|| ( 'admin' === $source && dentall_core_order_contains_shipping_products( $order ) );
}

/**
 * 未预留库存的报价必须在激活及付款时复核商品；共享库存的变体合并数量。
 * 已由网关扣减库存的on-hold订单不能再次扣除自身数量。
 */
function dentall_core_shipping_quote_has_available_products( $order ) {
	$quantities = array();
	$products   = array();
	$stock_reduced = $order->get_data_store()->get_stock_reduced( $order->get_id() );
	foreach ( $order->get_items( 'line_item' ) as $item ) {
		$product = $item->get_product();
		$parent = $product instanceof WC_Product && $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
		$quantity = $item->get_quantity( 'edit' );
		if ( ! $product instanceof WC_Product || ! $parent instanceof WC_Product
			|| 'publish' !== $product->get_status() || 'publish' !== $parent->get_status() || '' !== $parent->get_post_password( 'edit' )
			|| $quantity <= 0 || ( ! $stock_reduced && ! $product->is_in_stock() ) ) {
			return false;
		}

		// 只给签发时明确批准的询价行使用本单价格，副本不保存，也不放开前台加购。
		$priced_product = $product;
		$inquiry_id     = (int) $item->get_meta( DENTALL_QUOTE_INQUIRY_ITEM, true, 'edit' );
		if ( $inquiry_id && ( 'admin' !== $order->get_created_via( 'edit' ) || $inquiry_id !== $product->get_id()
			|| ! $product->is_type( 'simple' ) || ! $product->needs_shipping() ) ) {
			return false;
		}
		if ( '' === $product->get_price( 'edit' ) ) {
			if ( ! $inquiry_id || ! dentall_core_is_inquiry_product( $product ) ) {
				return false;
			}
			$priced_product = clone $product;
			$priced_product->set_price( $order->get_item_total( $item, false, false ) );
		}
		if ( ! $priced_product->is_purchasable() ) {
			return false;
		}
		$stock_id = $product->get_stock_managed_by_id();
		$quantities[ $stock_id ] = ( $quantities[ $stock_id ] ?? 0 ) + $quantity;
		$products[ $stock_id ] = $product;
	}
	if ( empty( $products ) ) {
		return false;
	}
	if ( $stock_reduced ) {
		return true;
	}
	foreach ( $products as $product ) {
		if ( ! $product->has_enough_stock( $quantities[ $product->get_stock_managed_by_id() ] + wc_get_held_stock_quantity( $product, $order->get_id() ) ) ) {
			return false;
		}
	}
	return true;
}

/**
 * 递归稳定化签名数据，避免关联数组键顺序造成误判。
 *
 * @param mixed $value 待稳定化的数据。
 * @return mixed
 */
function dentall_core_normalize_quote_signature_value( $value ) {
	if ( is_object( $value ) ) {
		if ( $value instanceof JsonSerializable ) {
			$object_data = $value->jsonSerialize();
		} elseif ( is_callable( array( $value, 'get_data' ) ) ) {
			$object_data = $value->get_data();
		} else {
			$object_data = get_object_vars( $value );
		}

		return array(
			'object_class' => get_class( $value ),
			'object_data'  => dentall_core_normalize_quote_signature_value( $object_data ),
		);
	}

	if ( ! is_array( $value ) ) {
		return is_scalar( $value ) || null === $value ? $value : gettype( $value );
	}

	foreach ( $value as $key => $item ) {
		$value[ $key ] = dentall_core_normalize_quote_signature_value( $item );
	}

	if ( ! array_is_list( $value ) ) {
		ksort( $value, SORT_STRING );
	}

	return $value;
}

/**
 * 取得一类订单项目的稳定数据。
 *
 * @param WC_Order $order 订单。
 * @param string   $type  WooCommerce订单项目类型。
 * @return array<int, array<string, mixed>>
 */
function dentall_core_get_quote_item_signature_data( $order, $type ) {
	$rows = array();
	$items = $order->get_items( $type );

	ksort( $items, SORT_NUMERIC );

	foreach ( $items as $item_id => $item ) {
		if ( ! is_callable( array( $item, 'get_data' ) ) ) {
			continue;
		}

		$data = $item->get_data();

		/* Woo在on-hold扣库存时写入此运行标记；规格及其他业务meta仍参与签名。 */
		if ( 'line_item' === $type ) {
			foreach ( $data['meta_data'] ?? array() as $meta_index => $meta ) {
				if ( '_reduced_stock' === ( $meta->get_data()['key'] ?? '' ) ) {
					unset( $data['meta_data'][ $meta_index ] );
				}
			}
			$data['meta_data'] = array_values( $data['meta_data'] ?? array() );
		}

		$data['item_id']  = (int) $item_id;
		$rows[]           = dentall_core_normalize_quote_signature_value( $data );
	}

	return $rows;
}

/**
 * 取得订单地址的原始字段，避免展示过滤器改变报价签名。
 *
 * @param WC_Order $order 订单。
 * @param string   $type  地址类型：billing或shipping。
 * @return array<string, string>
 */
function dentall_core_get_quote_address_signature_data( $order, $type ) {
	$fields = array(
		'first_name',
		'last_name',
		'company',
		'country',
		'state',
		'postcode',
		'city',
		'address_1',
		'address_2',
		'phone',
	);

	if ( 'billing' === $type ) {
		$fields[] = 'email';
	}

	$address = array();

	foreach ( $fields as $field ) {
		$getter = 'get_' . $type . '_' . $field;

		if ( is_callable( array( $order, $getter ) ) ) {
			$address[ $field ] = (string) $order->{$getter}( 'edit' );
		}
	}

	return $address;
}

/**
 * 为会改变报价金额或履约条件的数据生成语义签名。
 *
 * @param WC_Order $order 订单。
 * @return string
 */
function dentall_core_get_shipping_quote_signature( $order ) {
	$payload = array(
		'customer_id'      => (int) $order->get_customer_id( 'edit' ),
		'currency'         => (string) $order->get_currency( 'edit' ),
		'line_items'       => dentall_core_get_quote_item_signature_data( $order, 'line_item' ),
		'coupons'          => dentall_core_get_quote_item_signature_data( $order, 'coupon' ),
		'shipping_lines'   => dentall_core_get_quote_item_signature_data( $order, 'shipping' ),
		'fees'             => dentall_core_get_quote_item_signature_data( $order, 'fee' ),
		'taxes'            => dentall_core_get_quote_item_signature_data( $order, 'tax' ),
		'billing_address'  => dentall_core_get_quote_address_signature_data( $order, 'billing' ),
		'shipping_address' => dentall_core_get_quote_address_signature_data( $order, 'shipping' ),
		'totals'           => array(
			'discount_total' => $order->get_discount_total( 'edit' ),
			'discount_tax'   => $order->get_discount_tax( 'edit' ),
			'shipping_total' => $order->get_shipping_total( 'edit' ),
			'shipping_tax'   => $order->get_shipping_tax( 'edit' ),
			'cart_tax'       => $order->get_cart_tax( 'edit' ),
			'total'          => $order->get_total( 'edit' ),
			'total_tax'      => $order->get_total_tax( 'edit' ),
		),
	);

	$json = wp_json_encode( dentall_core_normalize_quote_signature_value( $payload ) );

	return false === $json ? '' : hash( 'sha256', $json );
}

/**
 * 取得当前报价不能付款的原因。空字符串表示可付款或不归本模块管理。
 *
 * @param WC_Order|null $order         订单。
 * @param int|null      $now           测试可注入的UTC时间戳。
 * @param bool          $allow_on_hold 仅供网关完成与到期校验；客户不能重付on-hold订单。
 * @return string
 */
function dentall_core_get_shipping_quote_block_reason( $order, $now = null, $allow_on_hold = false ) {
	if ( ! dentall_core_is_shipping_quote_candidate( $order ) ) {
		return '';
	}

	if ( 0 < (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_CLOSED_AT_META, true, 'edit' ) ) {
		return 'closed';
	}

	$statuses = $allow_on_hold ? DENTALL_SHIPPING_QUOTE_UNSETTLED_STATUSES : array( 'pending', 'failed' );

	if ( ! dentall_core_shipping_quote_order_has_status( $order, $statuses ) ) {
		return 'status';
	}

	if ( 'dentall-shipping-request' === $order->get_created_via( 'edit' ) && 'created' !== $order->get_meta( '_dentall_shipping_request_state', true, 'edit' ) ) {
		return 'details';
	}

	if ( ! dentall_core_order_has_quoted_shipping( $order ) ) {
		return 'shipping';
	}

	if ( ! dentall_core_order_has_required_quote_details( $order ) ) {
		return 'details';
	}

	if ( (float) $order->get_total( 'edit' ) <= 0 || (float) $order->get_total_refunded() > 0 || $order->get_date_paid( 'edit' ) ) {
		return 'amount';
	}

	if ( ! dentall_core_shipping_quote_has_available_products( $order ) ) {
		return 'stock';
	}

	$issued_at = (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' );
	$expires_at = (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_EXPIRES_AT_META, true, 'edit' );
	$token = (string) $order->get_meta( DENTALL_SHIPPING_QUOTE_TOKEN_META, true, 'edit' );
	$signature = (string) $order->get_meta( DENTALL_SHIPPING_QUOTE_SIGNATURE_META, true, 'edit' );

	if ( $issued_at <= 0 || $expires_at <= $issued_at || '' === $token || 64 !== strlen( $signature ) ) {
		return 'not_issued';
	}

	$current_time = null === $now ? time() : (int) $now;

	if ( $current_time >= $expires_at ) {
		return 'expired';
	}

	if ( ! hash_equals( $signature, dentall_core_get_shipping_quote_signature( $order ) ) ) {
		return 'changed';
	}

	return '';
}

/**
 * 取得对客户安全展示的付款阻断说明。
 *
 * @param string $reason 阻断原因代码。
 * @return string
 */
function dentall_core_get_shipping_quote_block_message( $reason ) {
	$messages = array(
		'closed'     => __( 'This quote was closed and cannot be reopened. Contact us for a new quote.', 'dentall-core' ),
		'expired'    => __( 'This quote has expired. Contact us for a new quote before payment.', 'dentall-core' ),
		'changed'    => __( 'This quote changed after it was issued and can no longer be paid. Contact us for a new quote.', 'dentall-core' ),
		'not_issued' => __( 'This payment link has not been activated. Contact us before payment.', 'dentall-core' ),
		'shipping'   => __( 'The shipping charges on this quote are inconsistent. Contact us before payment.', 'dentall-core' ),
		'details'    => __( 'This quote does not include complete billing and shipping details. Contact us before payment.', 'dentall-core' ),
		'amount'     => __( 'This quote does not have a valid payable total. Contact us before payment.', 'dentall-core' ),
		'stock'      => __( 'A quoted product is no longer available in the requested quantity. Contact us for a new quote.', 'dentall-core' ),
		'status'     => __( 'This quote can no longer be paid. Contact us for assistance.', 'dentall-core' ),
	);

	return $messages[ $reason ] ?? __( 'This quote cannot be paid. Contact us for assistance.', 'dentall-core' );
}

/**
 * 将仍可收款的旧报价设为不可付款。
 *
 * @param WC_Order $order  订单。
 * @param string   $reason 阻断原因代码。
 * @return bool 是否已经处于不可付款状态，且需要的状态变更成功保存。
 */
function dentall_core_cancel_shipping_quote( $order, $reason ) {
	if ( ! $order instanceof WC_Order ) {
		return false;
	}

	/* 状态本身不允许再次付款，不代表有效on-hold报价应被客户重访取消。 */
	if ( 'status' === $reason || ! dentall_core_shipping_quote_order_has_status( $order, DENTALL_SHIPPING_QUOTE_UNSETTLED_STATUSES ) ) {
		return true;
	}

	$notes = array(
		'closed'            => __( 'This issued quote was already closed and cannot be reopened. Create and confirm a new order before sending another payment request.', 'dentall-core' ),
		'expired'           => __( 'The 72-hour quote validity period ended. This order was cancelled; create and confirm a new order before sending another payment request.', 'dentall-core' ),
		'changed'           => __( 'The issued quote changed after activation. This order was cancelled; create and confirm a new order before sending another payment request.', 'dentall-core' ),
		'not_issued'        => __( 'Payment was attempted before this quote was activated. This order was cancelled; create and confirm a new order.', 'dentall-core' ),
		'shipping'          => __( 'Payment was attempted with invalid shipping charges. This order was cancelled; create and confirm a new order.', 'dentall-core' ),
		'details'           => __( 'Payment was attempted without complete billing and shipping details. This order was cancelled; create and confirm a new order.', 'dentall-core' ),
		'activation_failed' => __( 'This payment request could not be activated safely, so the order was cancelled. Investigate the order data and create a replacement quote.', 'dentall-core' ),
		'deactivated'       => __( 'DentAll Core was deactivated, so this active payment quote was cancelled to prevent an unguarded payment. Create and confirm a new order after reactivation.', 'dentall-core' ),
	);

	return true === $order->update_status(
		'cancelled',
		$notes[ $reason ] ?? __( 'This issued quote is no longer payable and was cancelled.', 'dentall-core' )
	);
}

/**
 * 向付款申请邮件说明有效期和进口费用边界。
 *
 * @param WC_Order $order         邮件订单。
 * @param bool     $sent_to_admin 是否发给管理员。
 * @param bool     $plain_text    是否纯文本邮件。
 * @param WC_Email $email         WooCommerce邮件对象。
 * @return void
 */
function dentall_core_add_shipping_quote_email_terms( $order, $sent_to_admin, $plain_text, $email ) {
	if (
		$sent_to_admin
		|| ! $email instanceof WC_Email
		|| 'customer_invoice' !== $email->id
		|| ! dentall_core_is_shipping_quote_candidate( $order )
		|| ! dentall_core_shipping_quote_order_has_status( $order, array( 'pending', 'failed' ) )
	) {
		return;
	}

	$message = sprintf(
		/* translators: %s: the saved quote deadline and timezone. */
		__( 'Payment deadline: %s. This quote is valid for 72 hours from activation. Sending it again does not extend the deadline.', 'dentall-core' ),
		dentall_core_format_shipping_quote_expiry( $order->get_meta( DENTALL_SHIPPING_QUOTE_EXPIRES_AT_META, true, 'edit' ) )
	);
	$duties  = __( 'The customer is the importer of record. Import duties, import taxes, customs clearance fees and carrier brokerage charges are not included in the DentAll order total and are payable by the customer directly to customs or the carrier. Any sales tax, VAT, GST or HST that DentAll is required to collect will be shown separately in the order total.', 'dentall-core' );

	$entry_id = absint( $order->get_meta( '_dentall_shipping_request_entry_id', true, 'edit' ) );
	if ( $entry_id && $order->is_created_via( 'dentall-shipping-request' ) ) {
		$reference = sprintf( __( 'Quote request #%d', 'dentall-core' ), $entry_id );
		echo $plain_text ? "\n" . esc_html( $reference ) . "\n" : '<p><strong>' . esc_html( $reference ) . '</strong></p>';
	}

	if ( $plain_text ) {
		echo "\n" . wp_strip_all_tags( $message ) . "\n" . wp_strip_all_tags( $duties ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		return;
	}

	echo '<p>' . esc_html( $message ) . '<br>' . esc_html( $duties ) . '</p>';
}
add_action( 'woocommerce_email_after_order_table', 'dentall_core_add_shipping_quote_email_terms', 20, 4 );

/**
 * 以站点语言与时区格式化报价截止时间。
 *
 * 时间事实始终读取首次签发时保存的UTC时间戳；这里只负责展示，不能据当前请求
 * 重新推算72小时。明确附带时区，避免海外客户把深圳站点时间误认为浏览器本地时间。
 *
 * @param int $expires_at UTC时间戳。
 * @return string
 */
function dentall_core_format_shipping_quote_expiry( $expires_at ) {
	$expires_at = (int) $expires_at;

	if ( $expires_at <= 0 ) {
		return '';
	}

	$date_format = (string) get_option( 'date_format', 'F j, Y' );
	$time_format = (string) get_option( 'time_format', 'g:i a' );
	$timezone    = wp_timezone();
	$timezone_id = wp_timezone_string();

	if ( '' === $timezone_id ) {
		$timezone_id = 'UTC';
	}

	return sprintf(
		/* translators: 1: localized date and time, 2: site timezone identifier. */
		__( '%1$s (%2$s)', 'dentall-core' ),
		wp_date( trim( $date_format . ' ' . $time_format ), $expires_at, $timezone ),
		$timezone_id
	);
}

/**
 * 在Woo完成订单、订单密钥/归属与Guest邮箱验证后展示报价期限和费用边界。
 *
 * 金额明细继续完全由紧随其后的WooCommerce原生form-pay表格输出；本函数不读取
 * 请求中的订单ID、不计算金额，也不为没有真实税额的订单制造Tax 0行。
 *
 * @param WC_Order $order WooCommerce已授权访问的待付款订单。
 * @return void
 */
function dentall_core_render_shipping_quote_payment_terms( $order ) {
	if (
		! $order instanceof WC_Order
		|| ! dentall_core_is_shipping_quote_candidate( $order )
		|| '' !== dentall_core_get_shipping_quote_block_reason( $order )
	) {
		return;
	}

	$issued_at  = (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' );
	$expires_at = (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_EXPIRES_AT_META, true, 'edit' );

	if ( $issued_at <= 0 || $expires_at <= $issued_at ) {
		return;
	}

	$heading_id = 'dentall-quote-terms-' . $order->get_id();
	$datetime   = gmdate( 'Y-m-d\TH:i:s\Z', $expires_at );
	$deadline   = dentall_core_format_shipping_quote_expiry( $expires_at );
	$terms      = __( 'This deadline was fixed when the quote was activated. Sending the payment request again does not extend it.', 'dentall-core' );
	$charges    = __( 'The customer is the importer of record. Import duties, import taxes, customs clearance fees and carrier brokerage charges are not included in this order total and are payable by the customer directly to customs or the carrier. Any sales tax, VAT, GST or HST that DentAll is required to collect will be shown separately in the order total.', 'dentall-core' );

	echo '<section class="dentall-quote-terms" aria-labelledby="' . esc_attr( $heading_id ) . '">';
	echo '<h2 id="' . esc_attr( $heading_id ) . '">' . esc_html__( 'Quote validity and charges', 'dentall-core' ) . '</h2>';
	echo '<p><strong>' . esc_html__( 'Payment deadline:', 'dentall-core' ) . '</strong> <time datetime="' . esc_attr( $datetime ) . '">' . esc_html( $deadline ) . '</time></p>';
	// 零额的原生运费行可能只显示配送方式，无配送行时则省略；在已确认报价中明确金额。
	if ( 0.0 === (float) $order->get_shipping_total( 'edit' ) ) {
		echo '<p><strong>' . esc_html__( 'Confirmed shipping:', 'dentall-core' ) . '</strong> ' . wp_kses_post( wc_price( 0, array( 'currency' => $order->get_currency() ) ) ) . '</p>';
	}
	echo '<p>' . esc_html( $terms ) . '</p>';
	echo '<p>' . esc_html( $charges ) . '</p>';
	echo '</section>';
}
add_action( 'before_woocommerce_pay_form', 'dentall_core_render_shipping_quote_payment_terms', 20, 1 );

/**
 * 阻止向资料不完整或已失效的待付款报价发送Customer Invoice。
 *
 * Customer Invoice是人工邮件，会绕过WooCommerce常规enabled开关，因此通过
 * 收件人Filter使发送安全失败。必须先显式激活，邮件不再承担签发和计时职责。
 *
 * @param string        $recipient 收件人。
 * @param WC_Order|null $order     邮件订单。
 * @param WC_Email      $email     邮件对象。
 * @return string
 */
function dentall_core_guard_shipping_quote_invoice_recipient( $recipient, $order, $email ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	if (
		! $order instanceof WC_Order
		|| ! dentall_core_is_shipping_quote_candidate( $order )
		|| ( ! dentall_core_shipping_quote_order_has_status( $order, array( 'pending', 'failed' ) )
			&& ( 'dentall-shipping-request' !== $order->get_created_via( 'edit' ) || 0 < (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' ) ) )
	) {
		return $recipient;
	}

	$issued_at = (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' );
	$reason    = dentall_core_get_shipping_quote_block_reason( $order );

	if ( '' !== $reason && '' !== $recipient && function_exists( 'is_admin' ) && is_admin() && class_exists( 'WC_Admin_Meta_Boxes' ) ) {
		WC_Admin_Meta_Boxes::add_error(
			0 < $issued_at
				? __( 'Payment email not sent: this issued quote is no longer valid. Create and confirm a replacement order before sending another payment email.', 'dentall-core' )
				: __( 'Payment email not sent: confirm all charges and addresses, then use the order action to activate the payment link first.', 'dentall-core' )
		);
	}

	return '' === $reason ? $recipient : '';
}
add_filter( 'woocommerce_email_recipient_customer_invoice', 'dentall_core_guard_shipping_quote_invoice_recipient', PHP_INT_MAX, 3 );

/**
 * 复用原生订单操作，不增加页面或独立写入入口。
 */
function dentall_core_add_shipping_quote_order_action( $actions, $order ) {
	if (
		dentall_core_is_shipping_quote_candidate( $order )
		&& current_user_can( 'edit_shop_order', $order->get_id() )
		&& dentall_core_shipping_quote_order_has_status( $order, array( 'pending', 'failed' ) )
	) {
		if ( '' !== dentall_core_get_shipping_quote_block_reason( $order ) ) {
			unset( $actions['send_order_details'] );
		}
		if ( ! $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' ) && ! $order->get_meta( DENTALL_SHIPPING_QUOTE_CLOSED_AT_META, true, 'edit' ) ) {
			$actions['dentall_activate_shipping_quote'] = __( 'Confirm quote and activate payment link (72 hours)', 'dentall-core' );
		}
	}
	return $actions;
}
add_filter( 'woocommerce_order_actions', 'dentall_core_add_shipping_quote_order_action', 20, 2 );

/**
 * 管理员显式确认后一次性签发；锁内重新读订单，防止并发操作重置截止时间。
 * Woo原生保存链已校验nonce；回调仍复核nonce与订单权限，不信任直接触发Hook。
 */
function dentall_core_activate_shipping_quote( $order ) {
	$nonce = $_POST['_wpnonce'] ?? $_POST['woocommerce_meta_nonce'] ?? '';
	if ( ! $order instanceof WC_Order || ! current_user_can( 'edit_shop_order', $order->get_id() ) || ! is_string( $nonce )
		|| ( ! wp_verify_nonce( wp_unslash( $nonce ), 'update-order_' . $order->get_id() ) && ! wp_verify_nonce( wp_unslash( $nonce ), 'woocommerce_save_data' ) ) ) {
		return;
	}

	global $wpdb;
	$lock = 'dentall_activate_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix . ':' . $order->get_id() ), 0, 40 );
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
		WC_Admin_Meta_Boxes::add_error( __( 'This quote is being updated. Reload the order before trying again.', 'dentall-core' ) );
		return;
	}

	try {
		/* 和既有网关恢复一致，必须能够读取锁内最新订单事实。 */
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_datastore_cache_enabled() ) {
			throw new RuntimeException( 'Fresh quote reads require order datastore caching to be disabled.' );
		}
		$order = new WC_Order( $order->get_id() );
		if ( ! dentall_core_is_shipping_quote_candidate( $order ) ) {
			return;
		}
		if ( 0 < (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' ) ) {
			WC_Admin_Meta_Boxes::add_error( __( 'This quote was already activated. Its saved deadline cannot be extended; use a new order if a replacement quote is needed.', 'dentall-core' ) );
			return;
		}

		// 不能用运费或其他商品凑成正总额，每项询价都须有明确的成交金额。
		if ( 'admin' === $order->get_created_via( 'edit' ) ) {
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				if ( ! $item->get_meta( DENTALL_QUOTE_INQUIRY_ITEM, true, 'edit' ) && ! dentall_core_is_inquiry_product( $item->get_product() ) ) {
					continue;
				}
				$total = $item->get_total( 'edit' );
				if ( ! is_numeric( $total ) || ! is_finite( (float) $total ) || wc_format_decimal( $total, wc_get_price_decimals() ) <= 0 ) {
					WC_Admin_Meta_Boxes::add_error( __( 'Enter a positive line total for each inquiry product before confirming the quote.', 'dentall-core' ) );
					return;
				}
			}
		}

		$reason = dentall_core_get_shipping_quote_block_reason( $order );
		if ( 'not_issued' !== $reason ) {
			WC_Admin_Meta_Boxes::add_error( dentall_core_get_shipping_quote_block_message( $reason ) );
			return;
		}
		$issued_at  = time();
		$expires_at = $issued_at + DENTALL_SHIPPING_QUOTE_LIFETIME;
		$token      = wp_generate_uuid4();
		$signature  = dentall_core_get_shipping_quote_signature( $order );
		if ( '' === $signature || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) ) ) {
			throw new RuntimeException( 'Quote activation lost its data contract or lock.' );
		}
		$order->update_meta_data( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, $issued_at );
		$order->update_meta_data( DENTALL_SHIPPING_QUOTE_EXPIRES_AT_META, $expires_at );
		$order->update_meta_data( DENTALL_SHIPPING_QUOTE_SIGNATURE_META, $signature );
		$order->update_meta_data( DENTALL_SHIPPING_QUOTE_TOKEN_META, $token );
		$order->save();
		$action_id = function_exists( 'as_schedule_single_action' )
			? as_schedule_single_action( $expires_at, DENTALL_SHIPPING_QUOTE_EXPIRY_HOOK, array( 'order_id' => $order->get_id(), 'token' => $token ), DENTALL_SHIPPING_QUOTE_ACTION_GROUP, true )
			: 0;
		$order->add_order_note(
			sprintf(
				/* translators: 1: UTC expiry time, 2: duration in hours. */
				__( 'Payment quote activated. It expires at %1$s UTC (%2$d hours after activation); sending or copying the link does not extend it.', 'dentall-core' ),
				gmdate( 'Y-m-d H:i:s', $expires_at ),
				(int) ( DENTALL_SHIPPING_QUOTE_LIFETIME / HOUR_IN_SECONDS )
			)
		);
		if ( ! $action_id ) {
			$order->add_order_note( __( 'The quote expiry task could not be scheduled. The real-time payment guard still enforces the saved expiry; investigate Scheduled Actions.', 'dentall-core' ) );
		}
	} catch ( Throwable $error ) {
		WC_Admin_Meta_Boxes::add_error( __( 'The payment link could not be activated safely. Reload the order and check its quote status before trying again.', 'dentall-core' ) );
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}
add_action( 'woocommerce_order_action_dentall_activate_shipping_quote', 'dentall_core_activate_shipping_quote' );

/** 在原生订单资料区解释当前报价状态；链接仍使用Woo原生订单密钥URL。 */
function dentall_core_render_admin_shipping_quote_status( $order ) {
	if ( ! dentall_core_is_shipping_quote_candidate( $order ) || ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
		return;
	}
	$issued_at = (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' );
	$reason    = dentall_core_get_shipping_quote_block_reason( $order );
	echo '<p class="form-field form-field-wide"><strong>' . esc_html__( 'Shipping quote:', 'dentall-core' ) . '</strong><br>';
	if ( dentall_core_shipping_quote_order_has_status( $order, array( 'processing', 'completed' ) ) ) {
		echo esc_html__( 'Payment received. This quote is closed and the payment link can no longer be used.', 'dentall-core' );
	} elseif ( ! $issued_at && dentall_core_shipping_quote_order_has_status( $order, array( 'pending', 'failed' ) ) && ! $order->get_meta( DENTALL_SHIPPING_QUOTE_CLOSED_AT_META, true, 'edit' ) ) {
		echo esc_html__( 'Review product prices, shipping, tax, fees and both addresses. For free shipping, leave out the shipping line or set it to zero. Then choose “Confirm quote and activate payment link” under Order actions. Saving alone does not activate payment.', 'dentall-core' );
	} elseif ( '' === $reason ) {
		echo esc_html( sprintf( __( 'Payment deadline: %s', 'dentall-core' ), dentall_core_format_shipping_quote_expiry( $order->get_meta( DENTALL_SHIPPING_QUOTE_EXPIRES_AT_META, true, 'edit' ) ) ) );
		echo '<br>' . esc_html__( 'Copy the Customer payment page link above for WhatsApp, or use Send order details to customer. Sending again does not extend the deadline.', 'dentall-core' );
	} else {
		echo esc_html( dentall_core_get_shipping_quote_block_message( $reason ) );
	}
	echo '</p>';
}
add_action( 'woocommerce_admin_order_data_after_order_details', 'dentall_core_render_admin_shipping_quote_status' );

/**
 * 验证经典order-pay请求中的订单密钥，避免按可枚举ID变更订单。
 *
 * @param WC_Order $order 订单。
 * @return bool
 */
function dentall_core_request_has_valid_quote_order_key( $order ) {
	if ( ! isset( $_GET['key'] ) || ! is_string( $_GET['key'] ) ) {
		return false;
	}

	$key = wc_clean( wp_unslash( $_GET['key'] ) );

	return '' !== $key && hash_equals( $order->get_order_key( 'edit' ), $key );
}

/**
 * 报价付款操作处理已保存的订单，不消费买家现在的购物车。
 * 经典收据会直接调用 empty_cart(false)，不经过付款后清车过滤器。
 * Woo 初始化时会复用已有 WC_Cart；保留原生构造、会话和收据权限检查。
 */
function dentall_core_prepare_quote_payment_cart() {
	if ( ! isset( $_GET['key'] ) || ! is_string( $_GET['key'] ) || '' === $_GET['key'] || is_admin() || null !== WC()->cart ) {
		return;
	}

	// 此时 WP 尚未解析路由。仅在 Woo 的付款/收据 URL 上预备，真正清车时再核验端点与密钥。
	$path = trailingslashit( rawurldecode( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ) );
	$vars = WC()->query->get_query_vars();
	$matches_endpoint = false;
	foreach ( array( 'order-pay', 'order-received' ) as $endpoint ) {
		$slug = $vars[ $endpoint ] ?? '';
		if ( $slug && ( isset( $_GET[ $slug ] ) || false !== strpos( $path, '/' . rawurldecode( $slug ) . '/' ) ) ) {
			$matches_endpoint = true;
			break;
		}
	}
	if ( ! $matches_endpoint ) {
		return;
	}

	WC()->cart = new class() extends WC_Cart {
		public function empty_cart( $clear_persistent_cart = true ) {
			global $wp;
			$order_id = absint( $wp->query_vars['order-received'] ?? $wp->query_vars['order-pay'] ?? 0 );
			$order    = $order_id && ( is_order_received_page() || is_checkout_pay_page() ) ? wc_get_order( $order_id ) : false;
			if ( $order instanceof WC_Order && dentall_core_request_has_valid_quote_order_key( $order )
				&& ( $order->is_created_via( 'dentall-shipping-request' ) || $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' ) ) ) {
				return;
			}
			parent::empty_cart( $clear_persistent_cart );
		}
	};
}
add_action( 'before_woocommerce_init', 'dentall_core_prepare_quote_payment_cart' );

/**
 * 在Woo表单处理前实时拦截未签发、过期或被修改的经典付款链接。
 *
 * @return void
 */
function dentall_core_guard_shipping_quote_order_pay_request() {
	global $wp;

	$order_id = isset( $wp->query_vars['order-pay'] ) ? absint( $wp->query_vars['order-pay'] ) : 0;

	if ( ! $order_id ) {
		return;
	}

	$order = wc_get_order( $order_id );

	if ( ! $order instanceof WC_Order || ! dentall_core_request_has_valid_quote_order_key( $order ) ) {
		return;
	}

	$reason = dentall_core_get_shipping_quote_block_reason( $order );

	if ( '' === $reason ) {
		return;
	}

	$is_issued = 0 < (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' );

	/* 未签发草稿只阻断付款，不因预览或无有效nonce的请求产生持久化变更。 */
	if ( $is_issued ) {
		dentall_core_cancel_shipping_quote( $order, $reason );
	}

	wc_add_notice( dentall_core_get_shipping_quote_block_message( $reason ), 'error' );
}
add_action( 'wp', 'dentall_core_guard_shipping_quote_order_pay_request', 19 );

/**
 * 全局移除不可付款报价的状态，原生后台付款链接和My Account Pay随之隐藏。
 * 使用最高优先级，避免WooCommerce Blocks在999优先级重新加入订单状态。
 *
 * @param array<string> $statuses WooCommerce默认可付款状态。
 * @param WC_Order      $order    订单。
 * @return array<string>
 */
function dentall_core_guard_shipping_quote_payment_statuses( $statuses, $order ) {
	if ( ! dentall_core_is_shipping_quote_candidate( $order ) ) {
		return $statuses;
	}

	return '' === dentall_core_get_shipping_quote_block_reason( $order ) ? $statuses : array();
}
add_filter( 'woocommerce_valid_order_statuses_for_payment', 'dentall_core_guard_shipping_quote_payment_statuses', PHP_INT_MAX, 2 );

/**
 * 实时拦截Store API对旧报价的付款提交。
 *
 * @param mixed           $dispatch_result 既有短路结果。
 * @param WP_REST_Request $request 当前REST请求。
 * @param string          $route 匹配路由。
 * @param array<mixed>    $handler 路由处理器。
 * @return mixed
 */
function dentall_core_guard_shipping_quote_store_api_payment( $dispatch_result, $request, $route, $handler ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	if ( null !== $dispatch_result || ! $request instanceof WP_REST_Request || 'POST' !== $request->get_method() ) {
		return $dispatch_result;
	}

	$request_route = $request->get_route();

	if ( ! is_string( $request_route ) || 1 !== preg_match( '#^/wc/store(?:/v[0-9]+)?/checkout/([0-9]+)$#i', $request_route, $matches ) ) {
		return $dispatch_result;
	}

	$order = wc_get_order( absint( $matches[1] ) );

	/*
	 * rest_dispatch_request只会在路由permission_callback通过后执行。Guest由Woo校验
	 * order key，已登录客户则可由订单归属授权；这里不能再次强制要求key，否则会
	 * 放过Woo已授权但没有key的客户请求。
	 */
	if ( ! $order instanceof WC_Order ) {
		return $dispatch_result;
	}

	$reason = dentall_core_get_shipping_quote_block_reason( $order );

	if ( '' === $reason ) {
		return $dispatch_result;
	}

	/* 与经典付款入口一致：未签发草稿只拒付，不产生持久化状态变更。 */
	if ( 0 < (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' ) ) {
		dentall_core_cancel_shipping_quote( $order, $reason );
	}

	return new WP_Error(
		'dentall_shipping_quote_unpayable',
		dentall_core_get_shipping_quote_block_message( $reason ),
		array( 'status' => 409 )
	);
}
add_filter( 'rest_dispatch_request', 'dentall_core_guard_shipping_quote_store_api_payment', 9, 4 );

/**
 * 到期任务将仍待付款的报价设为Cancelled。
 *
 * @param int    $order_id 订单ID。
 * @param string $token    签发版本标识。
 * @return void
 */
function dentall_core_expire_shipping_quote( $order_id, $token ) {
	$order = wc_get_order( absint( $order_id ) );

	if (
		! $order instanceof WC_Order
		|| ! is_string( $token )
		|| '' === $token
		|| ! hash_equals( (string) $order->get_meta( DENTALL_SHIPPING_QUOTE_TOKEN_META, true, 'edit' ), $token )
		|| ! dentall_core_shipping_quote_order_has_status( $order, DENTALL_SHIPPING_QUOTE_UNSETTLED_STATUSES )
	) {
		return;
	}

	$expires_at = (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_EXPIRES_AT_META, true, 'edit' );

	if ( $expires_at <= 0 || time() < $expires_at ) {
		return;
	}

	$reason = dentall_core_get_shipping_quote_block_reason( $order, null, true );
	dentall_core_cancel_shipping_quote( $order, '' === $reason ? 'expired' : $reason );
}
add_action( DENTALL_SHIPPING_QUOTE_EXPIRY_HOOK, 'dentall_core_expire_shipping_quote', 10, 2 );

/**
 * 已签发报价内容一旦保存为不同签名，立即取消旧单。
 *
 * @param int      $order_id 订单ID。
 * @param WC_Order $order    订单。
 * @return void
 */
function dentall_core_invalidate_changed_shipping_quote( $order_id, $order ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	static $updating = false;

	if (
		$updating
		|| ! $order instanceof WC_Order
		|| ! dentall_core_shipping_quote_order_has_status( $order, DENTALL_SHIPPING_QUOTE_UNSETTLED_STATUSES )
		|| 0 >= (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' )
	) {
		return;
	}

	$signature = (string) $order->get_meta( DENTALL_SHIPPING_QUOTE_SIGNATURE_META, true, 'edit' );

	if ( 64 === strlen( $signature ) && hash_equals( $signature, dentall_core_get_shipping_quote_signature( $order ) ) ) {
		return;
	}

	$updating = true;
	dentall_core_cancel_shipping_quote( $order, 'changed' );
	$updating = false;
}
add_action( 'woocommerce_update_order', 'dentall_core_invalidate_changed_shipping_quote', 20, 2 );

/**
 * 进入付款完成或关闭终态后永久关闭报价，并清理尚未执行的单次任务。
 *
 * on-hold可能是网关授权或待确认中间态，继续保留签名与原截止时间；
 * 能否接收payment_complete由独立守卫校验，不因此开放客户再次付款。
 *
 * @param int      $order_id 订单ID。
 * @param string   $old_status 原状态。
 * @param string   $new_status 新状态。
 * @param WC_Order $order 订单。
 * @return void
 */
function dentall_core_unschedule_settled_shipping_quote( $order_id, $old_status, $new_status, $order ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	/* Woo原生终态释放已覆盖成功/取消/on-hold；failed也结束本次付款占用。 */
	if ( 'failed' === $new_status && dentall_core_is_shipping_quote_candidate( $order ) ) {
		wc_release_stock_for_order( $order );
	}
	if ( ! $order instanceof WC_Order || in_array( $new_status, DENTALL_SHIPPING_QUOTE_UNSETTLED_STATUSES, true ) ) {
		return;
	}

	if (
		0 < (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_ISSUED_AT_META, true, 'edit' )
		&& 0 >= (int) $order->get_meta( DENTALL_SHIPPING_QUOTE_CLOSED_AT_META, true, 'edit' )
	) {
		$order->update_meta_data( DENTALL_SHIPPING_QUOTE_CLOSED_AT_META, time() );
		$order->update_meta_data( DENTALL_SHIPPING_QUOTE_CLOSED_REASON_META, (string) $new_status );
		$order->save_meta_data();
	}

	if (
		! function_exists( 'as_unschedule_action' )
		|| ( function_exists( 'doing_action' ) && doing_action( DENTALL_SHIPPING_QUOTE_EXPIRY_HOOK ) )
	) {
		return;
	}

	$token = (string) $order->get_meta( DENTALL_SHIPPING_QUOTE_TOKEN_META, true, 'edit' );

	if ( '' !== $token ) {
		as_unschedule_action(
			DENTALL_SHIPPING_QUOTE_EXPIRY_HOOK,
			array( 'order_id' => (int) $order_id, 'token' => $token ),
			DENTALL_SHIPPING_QUOTE_ACTION_GROUP
		);
	}
}
add_action( 'woocommerce_order_status_changed', 'dentall_core_unschedule_settled_shipping_quote', 20, 4 );

/**
 * 阻止过期或被修改报价被晚到的payment_complete()重新标为已付款。
 *
 * @param array<string> $statuses WooCommerce默认可完成付款状态。
 * @param WC_Order      $order    订单。
 * @return array<string>
 */
function dentall_core_guard_shipping_quote_payment_complete( $statuses, $order ) {
	if ( ! dentall_core_is_shipping_quote_candidate( $order ) ) {
		return $statuses;
	}

	/* 避免Factory请求缓存沿用旧对象；目标datastore caching关闭时重新走CRUD读取。 */
	try {
		$fresh_order = new WC_Order( $order );
		return (float) $fresh_order->get_total_refunded() <= 0
			&& '' === dentall_core_get_shipping_quote_block_reason( $fresh_order, null, true )
			&& '' === dentall_core_get_shipping_quote_block_reason( $order, null, true ) ? $statuses : array();
	} catch ( Exception $exception ) {
		return array();
	}
}
add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', 'dentall_core_guard_shipping_quote_payment_complete', PHP_INT_MAX, 2 );

/**
 * 插件停用时先预检在途报价，再关闭待付款报价并清理专属任务组。
 *
 * 停用后实时付款守卫不会运行，因此不能让已签发的pending/failed报价继续
 * 保持WooCommerce原生可付款状态。邮件发送与签发写入之间也可能中断，所以
 * 连尚未签发的后台实体订单候选也要关闭。当前B2B订单量低，停用时用一次
 * HPOS兼容的Woo订单查询同步处理，比保留无守卫付款链接更安全。
 *
 * @return void
 */
function dentall_core_deactivate_shipping_quote_lifecycle() {
	try {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			throw new RuntimeException( 'WooCommerce order queries are unavailable.' );
		}

		$order_ids = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'status'     => DENTALL_SHIPPING_QUOTE_UNSETTLED_STATUSES,
				'limit'      => -1,
				'return'     => 'ids',
				'orderby'    => 'ID',
				'order'      => 'ASC',
			)
		);

		if ( ! is_array( $order_ids ) ) {
			throw new UnexpectedValueException( 'WooCommerce did not return an order ID list.' );
		}

		/* 先检查整批在途订单；停用失败时不应提前取消其他有效报价。 */
		$orders = array();
		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( absint( $order_id ) );

			if ( ! $order instanceof WC_Order ) {
				throw new RuntimeException( 'A payable order returned by WooCommerce could not be loaded.' );
			}

			if ( ! dentall_core_is_shipping_quote_candidate( $order ) || ! dentall_core_shipping_quote_order_has_status( $order, DENTALL_SHIPPING_QUOTE_UNSETTLED_STATUSES ) ) {
				continue;
			}

			/* 取消本地订单不能撤销远端授权，不能在在途回调仍可能到达时移除守卫。 */
			if ( dentall_core_shipping_quote_order_has_status( $order, 'on-hold' ) ) {
				throw new RuntimeException( 'A payment quote is on hold. Reconcile its gateway payment before deactivating DentAll Core.' );
			}
			$orders[] = $order;
		}

		foreach ( $orders as $order ) {
			$order_id = $order->get_id();
			$order    = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				throw new RuntimeException( 'A payment quote could not be reloaded before deactivation.' );
			}
			if ( ! dentall_core_is_shipping_quote_candidate( $order ) || ! dentall_core_shipping_quote_order_has_status( $order, DENTALL_SHIPPING_QUOTE_UNSETTLED_STATUSES ) ) {
				continue;
			}
			if ( dentall_core_shipping_quote_order_has_status( $order, 'on-hold' ) ) {
				throw new RuntimeException( 'A payment quote entered on hold during deactivation. Reconcile its gateway payment first.' );
			}
			if ( true !== dentall_core_cancel_shipping_quote( $order, 'deactivated' ) ) {
				throw new RuntimeException( 'An active payment quote could not be cancelled.' );
			}

			$persisted_order = wc_get_order( absint( $order_id ) );

			if ( ! $persisted_order instanceof WC_Order ) {
				throw new RuntimeException( 'A cancelled payment quote could not be read back from WooCommerce.' );
			}

			if ( dentall_core_shipping_quote_order_has_status( $persisted_order, DENTALL_SHIPPING_QUOTE_UNSETTLED_STATUSES ) ) {
				throw new RuntimeException( 'An active payment quote remained payable after cancellation.' );
			}
		}

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), DENTALL_SHIPPING_QUOTE_ACTION_GROUP );
		}
	} catch ( Throwable $error ) {
		error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			sprintf( 'DentAll Core safe deactivation failed: %s', $error->getMessage() )
		);

		if ( function_exists( 'wp_die' ) ) {
			wp_die(
				esc_html( __( 'DentAll Core could not safely close every active payment quote, so deactivation was stopped. Check the PHP error log and try again.', 'dentall-core' ) ),
				esc_html( __( 'DentAll Core deactivation stopped', 'dentall-core' ) ),
				array( 'response' => 500, 'back_link' => true )
			);
		}

		throw $error;
	}
}
