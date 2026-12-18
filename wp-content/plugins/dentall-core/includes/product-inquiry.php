<?php
/**
 * 单商品询价只保存 Fluent Forms 条目。报价和订单由业务人员另行确认。
 */

defined( 'ABSPATH' ) || exit;

function dentall_core_inquiry_form_id( $id = null ) {
	// Woo 在全部字段验证后才写入。保存候选编号时只验表单，运行时再核实收件配置。
	if ( null === $id ) {
		$id = absint( get_option( 'dentall_inquiry_form_id', 0 ) );
		if ( ! $id || ! dentall_core_get_shipping_quote_email() || $id === absint( get_option( DENTALL_SHIPPING_REQUEST_FORM_OPTION ) ) ) {
			return 0;
		}
	}
	if ( ! $id || $id === absint( get_option( 'dentall_contact_form_id' ) )
		|| ! class_exists( '\FluentForm\App\Models\Form' ) || ! function_exists( 'WC' ) ) {
		return 0;
	}

	// 误配 ID 时不接管其他表单。同一请求多张商品卡只检查一次。
	static $ready = array();
	if ( ! isset( $ready[ $id ] ) ) {
		$form   = \FluentForm\App\Models\Form::find( $id );
		$fields = $form ? \FluentForm\App\Modules\Form\FormFieldsParser::getInputs( $form ) : array();
		$ready[ $id ] = $form && 'published' === $form->status && 'form' === $form->type && empty( $form->has_payment )
			&& 'input_hidden' === ( $fields['dentall_inquiry_product']['element'] ?? '' )
			&& 'input_number' === ( $fields['inquiry_quantity']['element'] ?? '' )
			&& isset( $fields['inquiry_name'], $fields['inquiry_phone'], $fields['inquiry_email'], $fields['inquiry_message'] );
	}
	return $ready[ $id ] ? $id : 0;
}

// 复用 Woo 设置页的权限与 nonce。无效值返回 null，Woo 保留原设置。
add_filter( 'woocommerce_admin_settings_sanitize_option_dentall_inquiry_form_id', function ( $value ) {
	$id = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
	if ( 0 === $id || ( $id && dentall_core_inquiry_form_id( $id ) ) ) {
		return $id;
	}
	WC_Admin_Settings::add_error( __( '请填写已发布的独立单品询价表单编号。原绑定未变，关闭请填 0。', 'dentall-core' ) );
	return null;
} );

// 两项在同一页保存，防止把单品询价编号误填到整车运费栏。
add_filter( 'woocommerce_admin_settings_sanitize_option_' . DENTALL_SHIPPING_REQUEST_FORM_OPTION, function ( $value ) {
	if ( dentall_core_inquiry_form_id( absint( $value ) ) ) {
		WC_Admin_Settings::add_error( __( '运费申请不能使用单品询价表单，原绑定未变。', 'dentall-core' ) );
		return null;
	}
	return $value;
} );

/** 搜索结果中的商品到了表单页仍是公开商品，不能依赖当前请求的 is_search()。 */
function dentall_core_can_request_inquiry( $product ) {
	return dentall_core_is_inquiry_product( $product )
		&& ( $product->is_in_stock() || 'yes' !== get_option( 'woocommerce_hide_out_of_stock_items' ) )
		&& apply_filters( 'woocommerce_product_is_visible', true, $product->get_id() )
		&& dentall_core_inquiry_form_id();
}

/** 商品 ID 来自页面链接或表单，名称、SKU、链接一律从目录取得。 */
function dentall_core_get_inquiry_product( $id ) {
	if ( ( ! is_string( $id ) && ! is_int( $id ) ) || ! ctype_digit( (string) $id )
		|| ! filter_var( $id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) )
		|| ! function_exists( 'wc_get_product' ) ) {
		return false;
	}
	$product = wc_get_product( (int) $id );
	return dentall_core_can_request_inquiry( $product ) ? $product : false;
}

add_action( 'template_redirect', function () {
	if ( ! is_page( 'request-a-quote' ) ) {
		return;
	}
	if ( function_exists( 'wc_nocache_headers' ) ) {
		wc_nocache_headers();
	} else {
		nocache_headers();
	}
	header( 'X-Robots-Tag: noindex, follow', true );
	add_filter( 'wp_robots', 'wp_robots_no_robots' );
	add_filter( 'wpseo_robots_array', function ( $robots ) {
		$robots['index'] = 'noindex';
		return $robots;
	} );
	add_filter( 'wpseo_canonical', function () {
		return get_permalink( get_queried_object_id() );
	} );
} );

/** 绑定页面上的商品，过期或切换销售模式后必须重新打开。 */
function dentall_core_render_inquiry_product( $field, $form ) {
	if ( 'dentall_inquiry_product' === ( $field['attributes']['name'] ?? '' )
		&& dentall_core_inquiry_form_id() === (int) $form->id && is_page( 'request-a-quote' ) ) {
		$product = dentall_core_get_inquiry_product( wp_unslash( $_GET['product_id'] ?? '' ) );
		if ( $product ) {
			$id = $product->get_id();
			$field['attributes']['value'] = $id . ':' . wp_create_nonce( 'dentall_inquiry_' . $id );
		}
	}
	return $field;
}
add_filter( 'fluentform/rendering_field_data_input_hidden', 'dentall_core_render_inquiry_product', 10, 2 );

/** 启用专用反垃圾保护，禁用 IP 和按 IP 推断的国家记录。 */
function dentall_core_inquiry_protection( $enabled, $form_id ) {
	return $enabled || ( $form_id && absint( get_option( 'dentall_inquiry_form_id' ) ) === (int) $form_id && dentall_core_inquiry_form_id() );
}
add_filter( 'fluentform/honeypot_status', 'dentall_core_inquiry_protection', 10, 2 );
add_filter( 'fluentform/disable_ip_logging', 'dentall_core_inquiry_protection', 10, 2 );
add_filter( 'fluentform/disable_submission_country_detection', 'dentall_core_inquiry_protection', 10, 2 );
add_filter( 'fluentform/token_based_spam_protection_status', function ( $enabled, $form_id ) {
	// false 为插件注册获取令牌的 AJAX 处理器时的探测。
	return false === $form_id ? ( $enabled || get_option( 'dentall_inquiry_form_id' ) ) : dentall_core_inquiry_protection( $enabled, $form_id );
}, 10, 2 );

function dentall_core_validate_inquiry( $errors, $data, $form, $fields ) {
	if ( dentall_core_inquiry_form_id() !== (int) $form->id ) {
		if ( isset( $fields['dentall_inquiry_product'] ) ) {
			$errors['inquiry_quantity'][] = __( 'This form is unavailable. Please contact us.', 'dentall-core' );
		}
		return $errors;
	}

	$token   = $data['dentall_inquiry_product'] ?? '';
	$parts   = is_string( $token ) ? explode( ':', $token, 2 ) : array();
	$product = dentall_core_get_inquiry_product( $parts[0] ?? '' );
	if ( ! $product || ! wp_verify_nonce( $parts[1] ?? '', 'dentall_inquiry_' . $product->get_id() ) ) {
		$errors['inquiry_quantity'][] = __( 'Please reopen this product to request a new quote.', 'dentall-core' );
		return $errors;
	}

	$clean = array();
	foreach ( array( 'inquiry_name' => 100, 'inquiry_email' => 254, 'inquiry_phone' => 40, 'inquiry_company' => 200, 'inquiry_message' => 3000 ) as $key => $limit ) {
		$value = $data[ $key ] ?? '';
		$value = is_string( $value ) ? trim( $value ) : '';
		$clean[ $key ] = 'inquiry_message' === $key ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
		if ( ( '' === $clean[ $key ] && 'inquiry_company' !== $key ) || $length > $limit ) {
			$errors[ $key ][] = __( 'Check this field and its length.', 'dentall-core' );
		}
	}
	$email = $clean['inquiry_email'];
	if ( ! is_email( $email ) || sanitize_email( $email ) !== $email ) {
		$errors['inquiry_email'][] = __( 'Enter a valid email address.', 'dentall-core' );
	}
	if ( ! preg_match( '/^\+?[0-9]{7,15}$/D', preg_replace( '/[\s().-]/', '', $clean['inquiry_phone'] ) ) ) {
		$errors['inquiry_phone'][] = __( 'Enter a phone number with 7 to 15 digits.', 'dentall-core' );
	}
	$quantity = $data['inquiry_quantity'] ?? '';
	if ( ! is_string( $quantity ) || ! ctype_digit( $quantity ) || ! filter_var( $quantity, FILTER_VALIDATE_INT ) ) {
		$errors['inquiry_quantity'][] = __( 'Enter a positive whole number.', 'dentall-core' );
	}
	if ( $errors ) {
		return $errors;
	}
	// 同一邮箱连续提交时短暂冷却，不记录 IP，也不把明文邮箱写入限频表。
	if ( WC_Rate_Limiter::retried_too_soon( 'dentall_inquiry_' . wp_hash( strtolower( $email ) ) ) ) {
		$errors['inquiry_email'][] = __( 'Please wait a minute before sending another inquiry.', 'dentall-core' );
		return $errors;
	}

	// 仅在本次请求内传递已验证的快照，禁止前端自报其他商品或邮件字段。
	$clean['inquiry_quantity'] = $quantity;
	$clean['dentall_inquiry_product'] = sprintf( '%s (#%d)', $product->get_name(), $product->get_id() )
		. ( '' !== $product->get_sku() ? ' · SKU ' . $product->get_sku() : '' ) . ' · ' . $product->get_permalink();
	$GLOBALS['dentall_valid_inquiry'] = $clean;
	return $errors;
}
add_filter( 'fluentform/validation_errors', 'dentall_core_validate_inquiry', 20, 4 );

add_filter( 'fluentform/insert_response_data', function ( $data, $form_id ) {
	return dentall_core_inquiry_form_id() === (int) $form_id ? ( $GLOBALS['dentall_valid_inquiry'] ?? array() ) : $data;
}, 20, 2 );

add_filter( 'fluentform/filter_insert_data', function ( $row ) {
	if ( isset( $GLOBALS['dentall_valid_inquiry'] ) && dentall_core_inquiry_form_id() === (int) $row['form_id'] ) {
		$row['source_url'] = home_url( '/request-a-quote/' );
	}
	return $row;
} );

/** 条目入库后独立交付两封纯文本邮件，单封失败不回滚已保存的咨询。 */
function dentall_core_notify_inquiry( $entry_id, $data, $form ) {
	if ( ! $entry_id || dentall_core_inquiry_form_id() !== (int) $form->id || ! isset( $GLOBALS['dentall_valid_inquiry'] ) ) {
		return;
	}
	$data = $GLOBALS['dentall_valid_inquiry'];
	unset( $GLOBALS['dentall_valid_inquiry'] );
	$company  = dentall_core_get_shipping_quote_email();
	$customer = $data['inquiry_email'];
	WC_Rate_Limiter::set_rate_limit( 'dentall_inquiry_' . wp_hash( strtolower( $customer ) ), MINUTE_IN_SECONDS );
	$summary  = $data['dentall_inquiry_product'] . "\n"
		. __( 'Quantity', 'dentall-core' ) . ': ' . $data['inquiry_quantity'];
	$staff = $data['inquiry_name'] . "\n" . $data['inquiry_company'] . "\n" . $customer . "\n" . $data['inquiry_phone']
		. "\n\n" . __( 'Message', 'dentall-core' ) . ":\n" . $data['inquiry_message'];
	$receipt = __( 'Thank you for your inquiry. Our team will contact you with pricing and availability. No order has been placed.', 'dentall-core' );
	$messages = array(
		'company'  => array( $company, $customer, __( 'New product inquiry #%d', 'dentall-core' ), $staff ),
		'customer' => array( $customer, $company, __( 'DentAll | We received your inquiry #%d', 'dentall-core' ), $receipt ),
	);
	foreach ( $messages as $type => list( $to, $reply, $subject, $intro ) ) {
		try {
			$sent = wp_mail( $to, sprintf( $subject, $entry_id ), $intro . "\n\n" . $summary, array( 'Reply-To: ' . $reply ) );
		} catch ( Throwable $error ) {
			$sent = false;
		}
		if ( ! $sent ) {
			wc_get_logger()->warning( 'Inquiry email handoff failed.', array( 'source' => 'dentall-inquiry', 'entry_id' => $entry_id, 'recipient' => $type ) );
		}
	}
}
add_action( 'fluentform/submission_inserted', 'dentall_core_notify_inquiry', 10, 3 );
