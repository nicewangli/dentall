<?php
/**
 * 标准商品的人工运费邮件报价与结账边界。
 */

defined( 'ABSPATH' ) || exit;

const DENTALL_SHIPPING_QUOTE_EMAIL_OPTION = 'dentall_shipping_quote_email';
const DENTALL_SHIPPING_REQUEST_FORM_OPTION = 'dentall_shipping_request_form_id';
const DENTALL_SHIPPING_QUOTE_ALLOWED_COUNTRIES = array( 'US', 'CA', 'AU' );

/** 0表示入口关闭；与Contact表单必须保持独立，避免串用上下文规则。 */
function dentall_core_get_shipping_request_form_id() {
	$form_id = absint( get_option( DENTALL_SHIPPING_REQUEST_FORM_OPTION, 0 ) );
	if ( ! $form_id || $form_id === absint( get_option( 'dentall_contact_form_id', 0 ) ) || ! class_exists( '\FluentForm\App\Models\Form' ) ) {
		return 0;
	}

	static $ready = array();
	if ( ! array_key_exists( $form_id, $ready ) ) {
		$form = \FluentForm\App\Models\Form::find( $form_id );
		$fields = $form ? \FluentForm\App\Modules\Form\FormFieldsParser::getInputs( $form ) : array();
		$ready[ $form_id ] = $form && 'published' === $form->status && 'form' === $form->type && empty( $form->has_payment )
			&& 'input_hidden' === ( $fields['dentall_request_token']['element'] ?? '' )
			&& 'input_hidden' === ( $fields['dentall_cart_snapshot']['element'] ?? '' );
	}
	return $ready[ $form_id ] ? $form_id : 0;
}

/**
 * 取得已验证的报价收件邮箱。
 *
 * 空值表示尚未完成环境配置；不得静默回退到站点管理员邮箱。
 *
 * @return string
 */
function dentall_core_get_shipping_quote_email() {
	$value = get_option( DENTALL_SHIPPING_QUOTE_EMAIL_OPTION, '' );

	if ( ! is_string( $value ) ) {
		return '';
	}

	$email = sanitize_email( $value );

	return $email === $value && is_email( $email ) ? $email : '';
}

/**
 * 在WooCommerce Shipping设置中增加最小报价配置区。
 *
 * @param array<string, string> $sections Shipping设置区段。
 * @return array<string, string>
 */
function dentall_core_add_shipping_quote_section( $sections ) {
	$sections['dentall_shipping_quote'] = __( 'Manual shipping quote', 'dentall-core' );

	return $sections;
}
add_filter( 'woocommerce_get_sections_shipping', 'dentall_core_add_shipping_quote_section' );

/**
 * 输出人工报价设置。
 *
 * @param array<int, array<string, mixed>> $settings 既有设置。
 * @param string                           $section  当前区段。
 * @return array<int, array<string, mixed>>
 */
function dentall_core_get_shipping_quote_settings( $settings, $section ) {
	if ( 'dentall_shipping_quote' !== $section ) {
		return $settings;
	}

	return array(
		array(
			'title' => __( 'Manual shipping quote', 'dentall-core' ),
			'desc'  => __( 'Customers submit a shipping request. Staff confirm Shipping, Tax and Fee on a pending WooCommerce order before sending its payment link.', 'dentall-core' ),
			'id'    => 'dentall_shipping_quote_options',
			'type'  => 'title',
		),
		array(
			'title'    => __( 'Quote recipient email', 'dentall-core' ),
			'desc'     => __( 'Use a company-controlled inbox. Leaving this empty safely disables the cart email link; the site administrator email is never used as a fallback.', 'dentall-core' ),
			'id'       => DENTALL_SHIPPING_QUOTE_EMAIL_OPTION,
			'type'     => 'email',
			'css'      => 'min-width: 22rem;',
			'default'  => '',
			'desc_tip' => false,
		),
		array(
			'title'    => __( 'Shipping request form ID', 'dentall-core' ),
			'desc'     => __( 'Use the imported shipping request Fluent Forms ID, separate from Contact. Set to 0 to disable the online request form.', 'dentall-core' ),
			'id'       => DENTALL_SHIPPING_REQUEST_FORM_OPTION,
			'type'     => 'number',
			'default'  => 0,
			'custom_attributes' => array( 'min' => 0, 'step' => 1 ),
		),
		array(
			'title'    => __( '单品询价表单 ID', 'dentall-core' ),
			'desc'     => __( '填写已导入的 DentAll Product Inquiry 表单编号。通知使用上方报价邮箱，填 0 关闭单品询价入口。', 'dentall-core' ),
			'id'       => 'dentall_inquiry_form_id',
			'type'     => 'number',
			'default'  => 0,
			'custom_attributes' => array( 'min' => 0, 'step' => 1 ),
		),
		array(
			'id'   => 'dentall_shipping_quote_options',
			'type' => 'sectionend',
		),
	);
}
add_filter( 'woocommerce_get_settings_shipping', 'dentall_core_get_shipping_quote_settings', 10, 2 );

/**
 * 拒绝保存格式错误的报价邮箱，同时允许显式清空配置。
 *
 * @param mixed                    $value     WooCommerce预处理后的值。
 * @param array<string, mixed>     $option    设置定义。
 * @param mixed                    $raw_value 原始提交值。
 * @return string
 */
function dentall_core_sanitize_shipping_quote_email( $value, $option, $raw_value ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	if ( ! is_string( $raw_value ) ) {
		return dentall_core_get_shipping_quote_email();
	}

	$raw_email = trim( $raw_value );

	if ( '' === $raw_email ) {
		return '';
	}

	$email = sanitize_email( $raw_email );

	if ( $email === $raw_email && is_email( $email ) ) {
		return $email;
	}

	if ( class_exists( 'WC_Admin_Settings' ) ) {
		WC_Admin_Settings::add_error( __( 'Enter a valid shipping quote email address.', 'dentall-core' ) );
	}

	return dentall_core_get_shipping_quote_email();
}
add_filter(
	'woocommerce_admin_settings_sanitize_option_' . DENTALL_SHIPPING_QUOTE_EMAIL_OPTION,
	'dentall_core_sanitize_shipping_quote_email',
	10,
	3
);

/**
 * 判断当前购物车是否必须先完成人工运费报价。
 *
 * @param WC_Cart|null $cart 购物车；缺省时使用当前WooCommerce会话。
 * @return bool
 */
function dentall_core_cart_requires_shipping_quote( $cart = null ) {
	if ( null === $cart && function_exists( 'WC' ) ) {
		$cart = WC()->cart;
	}

	if ( ! $cart instanceof WC_Cart || $cart->is_empty() ) {
		return false;
	}

	foreach ( $cart->get_cart() as $cart_item ) {
		$product = isset( $cart_item['data'] ) ? $cart_item['data'] : null;

		if ( $product instanceof WC_Product && $product->needs_shipping() ) {
			return true;
		}
	}

	return false;
}

/** 人工报价购物车不计算自动运费；商品自身配送事实和订单付款守卫保持独立。 */
function dentall_core_disable_automatic_quote_cart_shipping( $needs_shipping ) {
	return dentall_core_cart_requires_shipping_quote() ? false : $needs_shipping;
}
add_filter( 'woocommerce_cart_needs_shipping', 'dentall_core_disable_automatic_quote_cart_shipping' );

/**
 * 声明Cart Store API中的人工报价状态字段。
 *
 * WooCommerce在没有任何配送方式时会让WC_Cart::needs_shipping()返回false；
 * 这里按商品自身配送属性输出独立事实，保证人工报价模式仍可动态识别实体商品。
 *
 * @return array<string, array<string, mixed>>
 */
function dentall_core_get_shipping_quote_store_api_schema() {
	return array(
		'required' => array(
			'description' => __( 'Whether this cart must receive a manual shipping quote before checkout.', 'dentall-core' ),
			'type'        => 'boolean',
			'readonly'    => true,
		),
	);
}

/**
 * 输出当前购物车的人工报价状态。
 *
 * @return array<string, bool>
 */
function dentall_core_get_shipping_quote_store_api_data() {
	return array(
		'required' => dentall_core_cart_requires_shipping_quote(),
	);
}

/**
 * 使用WooCommerce公开扩展点登记Cart Store API字段。
 *
 * @return void
 */
function dentall_core_register_shipping_quote_store_api_data() {
	if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
		return;
	}

	woocommerce_store_api_register_endpoint_data(
		array(
			'endpoint'        => 'cart',
			'namespace'       => 'dentall/shipping-quote',
			'schema_callback' => 'dentall_core_get_shipping_quote_store_api_schema',
			'data_callback'   => 'dentall_core_get_shipping_quote_store_api_data',
		)
	);
}
add_action( 'woocommerce_blocks_loaded', 'dentall_core_register_shipping_quote_store_api_data' );

/**
 * 阻止访客通过普通Checkout页面绕过人工报价。
 *
 * 人工订单付款链接和订单完成页属于既有订单流程，必须保持可用。
 *
 * @return void
 */
function dentall_core_redirect_unquoted_checkout() {
	if (
		is_admin()
		|| wp_doing_ajax()
		|| ! function_exists( 'is_checkout' )
		|| ! is_checkout()
		|| ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) )
		|| ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) )
		|| ! dentall_core_cart_requires_shipping_quote()
	) {
		return;
	}

	wc_add_notice(
		__( 'Shipping must be confirmed by email before this order can proceed to payment.', 'dentall-core' ),
		'notice'
	);

	wp_safe_redirect( wc_get_cart_url() );
	exit;
}
add_action( 'template_redirect', 'dentall_core_redirect_unquoted_checkout', 20 );

/**
 * 阻止经典结账AJAX直接提交需配送购物车。
 *
 * @return void
 */
function dentall_core_block_unquoted_classic_checkout() {
	if ( dentall_core_cart_requires_shipping_quote() ) {
		wc_add_notice(
			__( 'Shipping must be confirmed by email before this order can proceed to payment.', 'dentall-core' ),
			'error'
		);
	}
}
add_action( 'woocommerce_checkout_process', 'dentall_core_block_unquoted_classic_checkout', 1 );

/**
 * 在REST回调执行期间记录实际子请求路由。
 *
 * WordPress Batch会在同一HTTP请求内派发子请求，外层REQUEST_URI无法代表
 * 正在执行的Checkout路由，因此用栈保留嵌套路由，并在回调结束后恢复。
 *
 * @param mixed           $response 当前REST响应。
 * @param array<mixed>    $handler  当前路由处理器。
 * @param WP_REST_Request $request  当前REST请求。
 * @return mixed
 */
function dentall_core_track_rest_route_before_callback( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	if ( $request instanceof WP_REST_Request ) {
		$route = $request->get_route();

		if ( is_string( $route ) ) {
			if ( ! isset( $GLOBALS['dentall_core_rest_route_stack'] ) || ! is_array( $GLOBALS['dentall_core_rest_route_stack'] ) ) {
				$GLOBALS['dentall_core_rest_route_stack'] = array();
			}

			$GLOBALS['dentall_core_rest_route_stack'][] = $route;
		}
	}

	return $response;
}
add_filter( 'rest_request_before_callbacks', 'dentall_core_track_rest_route_before_callback', 10, 3 );

/**
 * 清理当前REST子请求路由。
 *
 * @param mixed           $response 当前REST响应。
 * @param array<mixed>    $handler  当前路由处理器。
 * @param WP_REST_Request $request  当前REST请求。
 * @return mixed
 */
function dentall_core_track_rest_route_after_callback( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	if (
		$request instanceof WP_REST_Request
		&& isset( $GLOBALS['dentall_core_rest_route_stack'] )
		&& is_array( $GLOBALS['dentall_core_rest_route_stack'] )
	) {
		array_pop( $GLOBALS['dentall_core_rest_route_stack'] );
	}

	return $response;
}
add_filter( 'rest_request_after_callbacks', 'dentall_core_track_rest_route_after_callback', 10, 3 );

/**
 * 判断待付款订单是否包含需配送或已无法解析的商品。
 *
 * 无法解析历史商品时采用安全失败，避免商品删除后丢失人工报价边界。
 *
 * @param WC_Order|null $order 订单。
 * @return bool
 */
function dentall_core_order_requires_shipping_quote( $order ) {
	return $order instanceof WC_Order
		&& $order->needs_payment()
		&& dentall_core_order_contains_shipping_products( $order );
}

/**
 * 判断订单是否包含需配送或已无法解析的商品，不受订单状态影响。
 *
 * 生命周期守卫需要在订单过期并取消后仍能识别人工报价订单，因此不能把
 * needs_payment()混入这项商品事实。
 *
 * @param WC_Order|null $order 订单。
 * @return bool
 */
function dentall_core_order_contains_shipping_products( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return false;
	}

	foreach ( $order->get_items( 'line_item' ) as $item ) {
		$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;

		if ( ! $product instanceof WC_Product || $product->needs_shipping() || $item->get_meta( DENTALL_QUOTE_INQUIRY_ITEM, true, 'edit' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * 检查资费数据；人工报价可以确认零运费，实际签发仍由报价生命周期校验。
 *
 * @param WC_Order|null $order 订单。
 * @return bool
 */
function dentall_core_order_has_quoted_shipping( $order ) {
	if ( ! dentall_core_order_contains_shipping_products( $order ) ) {
		return false;
	}

	$shipping_total = $order->get_shipping_total( 'edit' );
	$shipping_tax   = $order->get_shipping_tax( 'edit' );
	$amounts        = array( $shipping_total, $shipping_tax );
	$has_charge     = false;
	foreach ( $order->get_items( 'shipping' ) as $shipping_item ) {
		if ( ! $shipping_item instanceof WC_Order_Item_Shipping ) {
			return false;
		}
		$total     = $shipping_item->get_total( 'edit' );
		$tax       = $shipping_item->get_total_tax( 'edit' );
		$amounts[] = $total;
		$amounts[] = $tax;
		$has_charge = $has_charge || (float) $total > 0;
		if ( 0.0 === (float) $total && (float) $tax > 0 ) {
			return false;
		}
		if ( 0.0 === (float) $shipping_total ) {
			foreach ( $shipping_item->get_taxes( 'edit' )['total'] ?? array() as $rate_tax ) {
				if ( '' !== $rate_tax && ( ! is_numeric( $rate_tax ) || 0.0 !== (float) $rate_tax ) ) {
					return false;
				}
			}
		}
	}
	foreach ( $amounts as $amount ) {
		if ( ! is_numeric( $amount ) || ! is_finite( (float) $amount ) || (float) $amount < 0 ) {
			return false;
		}
	}
	if ( $has_charge || (float) $shipping_total > 0 ) {
		return $has_charge && (float) $shipping_total > 0;
	}
	foreach ( $order->get_items( 'tax' ) as $tax_item ) {
		$rate_tax = $tax_item->get_shipping_tax_total( 'edit' );
		if ( '' !== $rate_tax && ( ! is_numeric( $rate_tax ) || 0.0 !== (float) $rate_tax ) ) {
			return false;
		}
	}
	return 0.0 === (float) $shipping_tax && dentall_core_is_shipping_quote_candidate( $order );
}

/**
 * 判断人工报价订单是否具备付款前必须核实的联系与地址资料。
 *
 * Company、Address 2、电话和WhatsApp不是第一版必填项。Shipping仅允许
 * 美国、加拿大和澳大利亚；Billing国家不限制，并按WooCommerce对应国家的
 * 地址字段规则决定州省、邮编等字段是否必填。
 *
 * @param WC_Order|null $order 订单。
 * @return bool
 */
function dentall_core_order_has_required_quote_details( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return false;
	}

	foreach ( array( 'shipping', 'billing' ) as $address_type ) {
		$country_getter = 'get_' . $address_type . '_country';
		$country        = is_callable( array( $order, $country_getter ) )
			? strtoupper( trim( (string) $order->{$country_getter}( 'edit' ) ) )
			: '';

		if ( ! dentall_core_quote_country_exists( $country ) ) {
			return false;
		}

		if ( 'shipping' === $address_type && ! in_array( $country, DENTALL_SHIPPING_QUOTE_ALLOWED_COUNTRIES, true ) ) {
			return false;
		}

		$required_fields = dentall_core_get_quote_required_address_fields( $address_type, $country );

		foreach ( $required_fields as $field ) {
			$getter = 'get_' . $address_type . '_' . $field;
			$value  = is_callable( array( $order, $getter ) ) ? trim( (string) $order->{$getter}( 'edit' ) ) : '';

			if ( '' === $value ) {
				return false;
			}
		}
	}

	return is_email( (string) $order->get_billing_email( 'edit' ) );
}

/**
 * 确认国家代码存在于当前WooCommerce国家集合。
 *
 * WooCommerce会为未知代码回退默认地址字段，因此不能只依赖
 * get_address_fields()判断国家是否有效；国家服务不可用时安全拒绝。
 *
 * @param string $country ISO 3166-1 alpha-2国家代码。
 * @return bool
 */
function dentall_core_quote_country_exists( $country ) {
	if ( 1 !== preg_match( '/^[A-Z]{2}$/', $country ) ) {
		return false;
	}

	$woocommerce = function_exists( 'WC' ) ? WC() : null;
	$countries   = is_object( $woocommerce ) && isset( $woocommerce->countries ) ? $woocommerce->countries : null;

	if ( ! is_object( $countries ) ) {
		return false;
	}

	if ( is_callable( array( $countries, 'country_exists' ) ) ) {
		return (bool) $countries->country_exists( $country );
	}

	if ( is_callable( array( $countries, 'get_countries' ) ) ) {
		return array_key_exists( $country, (array) $countries->get_countries() );
	}

	return false;
}

/**
 * 按WooCommerce国家地址合同取得报价必须字段。
 *
 * 只从第一版已确认的姓名和地址字段中读取required；Billing email在订单层
 * 单独校验，避免Woo默认电话规则意外扩大已确认业务范围。Woo不可用时采用
 * 保守字段集，防止在异常引导环境中放行资料不完整的报价。
 *
 * @param string $address_type billing或shipping。
 * @param string $country      ISO 3166-1 alpha-2国家代码。
 * @return string[]
 */
function dentall_core_get_quote_required_address_fields( $address_type, $country ) {
	$candidate_fields = array( 'first_name', 'last_name', 'country', 'state', 'postcode', 'city', 'address_1' );
	$required_fields  = $candidate_fields;
	$woocommerce      = function_exists( 'WC' ) ? WC() : null;
	$countries        = is_object( $woocommerce ) && isset( $woocommerce->countries ) ? $woocommerce->countries : null;

	if ( is_object( $countries ) && is_callable( array( $countries, 'get_address_fields' ) ) ) {
		$prefix          = $address_type . '_';
		$address_fields  = $countries->get_address_fields( $country, $prefix );
		if ( 'billing' === $address_type && $countries instanceof WC_Countries && ! isset( $countries->get_allowed_countries()[ $country ] ) ) {
			// Woo会按销售/配送国家裁剪locale；海外账单仅在独立对象本次读取中补入。
			$include_country = static function ( $allowed ) use ( $country ) {
				$allowed[ $country ] = $country;
				return $allowed;
			};
			add_filter( 'woocommerce_countries_allowed_countries', $include_country, PHP_INT_MAX );
			try {
				$address_fields = ( new WC_Countries() )->get_address_fields( $country, $prefix );
			} finally {
				remove_filter( 'woocommerce_countries_allowed_countries', $include_country, PHP_INT_MAX );
			}
		}
		$required_fields = array();

		foreach ( $candidate_fields as $field ) {
			$key = $prefix . $field;
			if ( ! empty( $address_fields[ $key ]['required'] ) ) {
				$required_fields[] = $field;
			}
		}
	}

	return array_values( array_unique( array_merge( array( 'first_name', 'last_name', 'country', 'address_1' ), $required_fields ) ) );
}

/**
 * 比较付款请求与人工报价订单中的配送地址。
 *
 * @param WP_REST_Request $request 付款请求。
 * @param WC_Order        $order   已报价订单。
 * @return bool
 */
function dentall_core_order_shipping_address_matches_request( $request, $order ) {
	$billing  = $request->get_param( 'billing_address' );
	$shipping = $request->get_param( 'shipping_address' );

	if ( ! is_array( $shipping ) ) {
		$shipping = is_array( $billing ) ? $billing : array();
	}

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

	foreach ( $fields as $field ) {
		$request_value = isset( $shipping[ $field ] ) && is_scalar( $shipping[ $field ] )
			? sanitize_text_field( (string) $shipping[ $field ] )
			: '';
		$getter        = 'get_shipping_' . $field;
		$order_value   = is_callable( array( $order, $getter ) ) ? sanitize_text_field( (string) $order->{$getter}( 'edit' ) ) : '';

		if ( $request_value !== $order_value ) {
			return false;
		}
	}

	return true;
}

/**
 * 锁定报价采用的完整账单地址和付款联系资料。
 *
 * 即使当前税基不是账单地址，客户变更账单资料也属于已确认报价内容变化，
 * 必须先停用旧单并重新报价。
 *
 * @param WP_REST_Request $request 付款请求。
 * @param WC_Order        $order   已报价订单。
 * @return bool
 */
function dentall_core_order_billing_address_matches_request( $request, $order ) {
	$billing = $request->get_param( 'billing_address' );

	if ( ! is_array( $billing ) ) {
		return false;
	}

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
		'email',
		'phone',
	);

	foreach ( $fields as $field ) {
		$request_value = isset( $billing[ $field ] ) && is_scalar( $billing[ $field ] )
			? sanitize_text_field( (string) $billing[ $field ] )
			: '';
		$getter        = 'get_billing_' . $field;
		$order_value   = is_callable( array( $order, $getter ) ) ? sanitize_text_field( (string) $order->{$getter}( 'edit' ) ) : '';

		if ( $request_value !== $order_value ) {
			return false;
		}
	}

	return true;
}

/**
 * 锁定已人工报价订单的配送地址，避免客户用旧运费改送新目的地。
 *
 * 该Filter在REST权限检查通过后、Woo更新订单前运行；经典order-pay页面不受影响。
 *
 * @param mixed           $dispatch_result 既有短路结果。
 * @param WP_REST_Request $request         当前REST请求。
 * @param string          $route           匹配到的路由表达式。
 * @param array<mixed>    $handler         当前路由处理器。
 * @return mixed
 */
function dentall_core_lock_quoted_order_shipping_address( $dispatch_result, $request, $route, $handler ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	if ( null !== $dispatch_result || ! $request instanceof WP_REST_Request || 'POST' !== $request->get_method() ) {
		return $dispatch_result;
	}

	$request_route = $request->get_route();

	if ( ! is_string( $request_route ) || 1 !== preg_match( '#^/wc/store(?:/v[0-9]+)?/checkout/([0-9]+)$#i', $request_route, $matches ) ) {
		return $dispatch_result;
	}

	$order = wc_get_order( absint( $matches[1] ) );

	if ( ! dentall_core_order_requires_shipping_quote( $order ) ) {
		return $dispatch_result;
	}

	if ( ! dentall_core_order_has_quoted_shipping( $order ) ) {
		return new WP_Error(
			'dentall_shipping_quote_required',
			__( 'Shipping must be confirmed before this order can proceed to payment.', 'dentall-core' ),
			array( 'status' => 409 )
		);
	}

	if ( ! dentall_core_order_has_required_quote_details( $order ) ) {
		return new WP_Error(
			'dentall_shipping_quote_details_required',
			__( 'Complete billing and shipping details are required before this order can proceed to payment.', 'dentall-core' ),
			array( 'status' => 409 )
		);
	}

	if (
		dentall_core_order_shipping_address_matches_request( $request, $order )
		&& dentall_core_order_billing_address_matches_request( $request, $order )
	) {
		return $dispatch_result;
	}

	return new WP_Error(
		'dentall_shipping_quote_address_locked',
		__( 'The shipping and tax location is locked to the approved quote. Contact us for a revised quote before payment.', 'dentall-core' ),
		array( 'status' => 409 )
	);
}
add_filter( 'rest_dispatch_request', 'dentall_core_lock_quoted_order_shipping_address', 10, 4 );

/**
 * 校验经典 order-pay 的配送金额与地址；签发状态由独立的生命周期守卫校验。
 *
 * @param WC_Order $order 待付款订单。
 * @return void
 */
function dentall_core_block_unquoted_order_pay_action( $order ) {
	if ( ! dentall_core_order_requires_shipping_quote( $order ) ) {
		return;
	}

	if ( dentall_core_order_has_quoted_shipping( $order ) && dentall_core_order_has_required_quote_details( $order ) ) {
		return;
	}

	wc_add_notice(
		__( 'Confirmed shipping charges and complete billing and shipping details are required before payment.', 'dentall-core' ),
		'error'
	);

	wp_safe_redirect( $order->get_checkout_payment_url() );
	exit;
}
add_action( 'woocommerce_before_pay_action', 'dentall_core_block_unquoted_order_pay_action', 1 );

/**
 * 判断当前REST请求是否为会从购物车创建订单的结账端点。
 *
 * @return bool
 */
function dentall_core_is_cart_checkout_store_api_request() {
	if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
		return false;
	}

	$route = '';

	if ( ! empty( $GLOBALS['dentall_core_rest_route_stack'] ) && is_array( $GLOBALS['dentall_core_rest_route_stack'] ) ) {
		$current_route = end( $GLOBALS['dentall_core_rest_route_stack'] );
		$route         = is_string( $current_route ) ? $current_route : '';
	} elseif ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) && is_string( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
		$route = $GLOBALS['wp']->query_vars['rest_route'];
	} elseif ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
		$route = wp_unslash( $_GET['rest_route'] );
	} elseif ( isset( $_SERVER['REQUEST_URI'] ) ) {
		$route = (string) wp_parse_url(
			sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ),
			PHP_URL_PATH
		);
	}

	$route = untrailingslashit( '/' . ltrim( sanitize_text_field( $route ), '/' ) );

	return 1 === preg_match(
		'#^/wc/(?:store(?:/v[0-9]+)?/checkout|agentic/v[0-9]+/checkout_sessions/[a-zA-Z0-9._-]+/complete)$#i',
		$route
	);
}

/**
 * 在Store API创建草稿订单之前阻止未报价购物车提交。
 *
 * @param WP_Error $errors Store API购物车错误容器。
 * @param WC_Cart  $cart   当前购物车。
 * @return void
 */
function dentall_core_block_unquoted_store_api_checkout( $errors, $cart ) {
	if (
		! $errors instanceof WP_Error
		|| ! dentall_core_is_cart_checkout_store_api_request()
		|| ! dentall_core_cart_requires_shipping_quote( $cart )
	) {
		return;
	}

	$errors->add(
		'dentall_shipping_quote_required',
		__( 'Shipping must be confirmed by email before this order can proceed to payment.', 'dentall-core' )
	);
}
add_action( 'woocommerce_store_api_cart_errors', 'dentall_core_block_unquoted_store_api_checkout', 10, 2 );
