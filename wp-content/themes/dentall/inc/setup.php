<?php

defined( 'ABSPATH' ) || exit;

/**
 * 初始化DentAll子主题自身能力。
 *
 * Storefront已经注册WooCommerce支持、菜单位置及通用主题能力，子主题不重复注册。
 *
 * @return void
 */
function dentall_theme_setup() {
	load_child_theme_textdomain( 'dentall', get_stylesheet_directory() . '/languages' );
	add_post_type_support( 'page', 'excerpt' );
}
add_action( 'after_setup_theme', 'dentall_theme_setup', 20 );

/**
 * 保留父主题字体与字符集，让正文在字体下载期间先用系统字体显示。
 */
function dentall_font_stylesheet_display( $src, $handle ) {
	return 'storefront-fonts' === $handle ? add_query_arg( 'display', 'swap', $src ) : $src;
}
add_filter( 'style_loader_src', 'dentall_font_stylesheet_display', 10, 2 );

/**
 * 加载全站壳层资源。
 *
 * Header、导航和Footer具有相同的全站加载生命周期，统一放入site-shell.css；
 * 依赖Storefront已经登记的子主题基础样式，确保Design Token和覆盖顺序稳定。D33移除
 * Handheld Footer DOM后，同步移除只为该DOM服务的父主题脚本。
 *
 * @return void
 */
function dentall_enqueue_site_shell_assets() {
	$theme = wp_get_theme( get_stylesheet() );

	wp_enqueue_style(
		'dentall-site-shell',
		get_stylesheet_directory_uri() . '/assets/css/site-shell.css',
		array( 'storefront-child-style' ),
		$theme->get( 'Version' )
	);

	wp_dequeue_script( 'storefront-handheld-footer-bar' );

	wp_enqueue_script(
		'dentall-site-shell',
		get_stylesheet_directory_uri() . '/assets/js/site-shell.js',
		array(),
		$theme->get( 'Version' ),
		array( 'in_footer' => true, 'strategy' => 'defer' )
	);

	// 字体地址随父主题安装路径变化，用受控接口覆盖原有两种图标字体声明。
	$font_base = esc_url( get_template_directory_uri() . '/assets/fonts/' );
	wp_add_inline_style(
		'storefront-icons',
		"
		@font-face {
			font-family: 'Font Awesome 5 Brands';
			font-style: normal;
			font-weight: 400;
			font-display: swap;
			src: url('{$font_base}fa-brands-400.woff2') format('woff2');
		}
		@font-face {
			font-family: 'Font Awesome 5 Free';
			font-style: normal;
			font-weight: 900;
			font-display: swap;
			src: url('{$font_base}fa-solid-900.woff2') format('woff2');
		}"
	);

	// 只延后独立展示脚本；依赖顺序仍交给WordPress，不改交易或同意机制。
	foreach ( array( 'storefront-navigation', 'storefront-header-cart', 'breeze-prefetch' ) as $handle ) {
		wp_script_add_data( $handle, 'strategy', 'defer' );
	}

	if ( has_nav_menu( 'primary' ) ) {
		wp_enqueue_script(
			'dentall-navigation',
			get_stylesheet_directory_uri() . '/assets/js/navigation.js',
			array( 'storefront-navigation' ),
			$theme->get( 'Version' ),
			array( 'in_footer' => true, 'strategy' => 'defer' )
		);
	}
}
add_action( 'wp_enqueue_scripts', 'dentall_enqueue_site_shell_assets', 40 );

/**
 * 按页面身份加载商品目录资源。
 *
 * Shop、商品taxonomy与商品搜索共享目录样式；移动筛选脚本只进入实际输出筛选DOM的
 * Shop与商品分类。普通WordPress搜索继续使用Storefront自身资源。
 *
 * @return void
 */
function dentall_enqueue_catalog_assets() {
	if (
		! function_exists( 'is_shop' )
		|| ! function_exists( 'is_product_taxonomy' )
	) {
		return;
	}

	$is_catalog_archive = ! is_search() && ( is_shop() || is_product_taxonomy() );
	$is_product_search  = is_search()
		&& is_post_type_archive( 'product' )
		&& 'product' === get_query_var( 'post_type' );

	if ( ! $is_catalog_archive && ! $is_product_search && ! is_page_template( 'template-brands.php' ) ) {
		return;
	}

	$theme = wp_get_theme( get_stylesheet() );

	wp_enqueue_style(
		'dentall-catalog',
		get_stylesheet_directory_uri() . '/assets/css/catalog.css',
		array( 'dentall-site-shell' ),
		$theme->get( 'Version' )
	);

	if ( function_exists( 'dentall_is_catalog_filter_archive' ) && dentall_is_catalog_filter_archive() ) {
		wp_enqueue_script(
			'dentall-catalog-filters',
			get_stylesheet_directory_uri() . '/assets/js/catalog-filters.js',
			array(),
			$theme->get( 'Version' ),
			array( 'in_footer' => true, 'strategy' => 'defer' )
		);
	}
}
add_action( 'wp_enqueue_scripts', 'dentall_enqueue_catalog_assets', 45 );

/**
 * 只在WooCommerce商品详情页加载详情结构样式。
 *
 * D55保留WooCommerce与Storefront原生模板和Hook，只调整顶层PC骨架；
 * 图库、信息与购买区沿用同一按页样式。Variable页面额外加载一个语义适配脚本，
 * 交易交互继续由WooCommerce负责。
 *
 * @return void
 */
function dentall_enqueue_product_detail_assets() {
	if ( ! function_exists( 'is_product' ) || ! is_product() ) {
		return;
	}

	$theme = wp_get_theme( get_stylesheet() );

	wp_enqueue_style(
		'dentall-product-detail',
		get_stylesheet_directory_uri() . '/assets/css/product-detail.css',
		array( 'dentall-site-shell' ),
		$theme->get( 'Version' )
	);

	$product = function_exists( 'wc_get_product' )
		? wc_get_product( get_queried_object_id() )
		: false;

	if ( $product instanceof WC_Product && $product->is_type( 'variable' ) ) {
		wp_enqueue_script(
			'dentall-product-variation',
			get_stylesheet_directory_uri() . '/assets/js/product-variation.js',
			array( 'wc-add-to-cart-variation' ),
			$theme->get( 'Version' ),
			true
		);

		wp_localize_script(
			'dentall-product-variation',
			'dentallVariationStatus',
			array(
				'checkingText'   => __( 'Checking availability…', 'dentall' ),
				'errorText'      => __( "We couldn't check availability. Clear your selection and try again.", 'dentall' ),
				'requestTimeout' => 15000,
			)
		);
	}
}
add_action( 'wp_enqueue_scripts', 'dentall_enqueue_product_detail_assets', 50 );

/**
 * 只在WooCommerce购物车页加载响应式展示样式。
 *
 * 购物车数量、删除、库存与金额继续由Cart Block和Store API负责；主题只增强展示，
 * 避免把交易页样式加载到商品详情或其他页面。
 *
 * @return void
 */
function dentall_enqueue_cart_assets() {
	if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
		return;
	}

	$theme = wp_get_theme( get_stylesheet() );

	wp_enqueue_style(
		'dentall-cart',
		get_stylesheet_directory_uri() . '/assets/css/cart.css',
		array( 'dentall-site-shell' ),
		$theme->get( 'Version' )
	);

	wp_enqueue_script(
		'dentall-shipping-quote',
		get_stylesheet_directory_uri() . '/assets/js/shipping-quote.js',
		array( 'wc-blocks-checkout', 'wp-i18n', 'wp-element', 'wp-plugins' ),
		$theme->get( 'Version' ),
		true
	);

	wp_localize_script(
		'dentall-shipping-quote',
		'dentallShippingQuote',
		array(
			'requestUrl' => add_query_arg( 'shipping-request', '1', wc_get_cart_url() ),
			'offerNote'  => dentall_get_quote_offer_note(),
		)
	);
}
add_action( 'wp_enqueue_scripts', 'dentall_enqueue_cart_assets', 55 );

/**
 * 只在实际结账或付款端点加载订单摘要样式。
 *
 * 普通虚拟商品Checkout继续由WooCommerce Checkout Block和Store API提供金额事实；
 * 人工报价order-pay继续使用原生form-pay表格。主题只处理两者的四端可读布局。
 *
 * @return void
 */
function dentall_enqueue_checkout_assets() {
	if (
		! function_exists( 'is_checkout' )
		|| ! is_checkout()
		|| ( function_exists( 'is_order_received_page' ) && is_order_received_page() )
	) {
		return;
	}

	$theme = wp_get_theme( get_stylesheet() );

	wp_enqueue_style(
		'dentall-checkout',
		get_stylesheet_directory_uri() . '/assets/css/checkout.css',
		array( 'dentall-site-shell' ),
		$theme->get( 'Version' )
	);
}
add_action( 'wp_enqueue_scripts', 'dentall_enqueue_checkout_assets', 55 );

/**
 * 只在Cart Block页面同步Store API购物车与经典Header Cart fragments。
 *
 * Cart Block以wc/store/cart为真实状态源；本脚本不保存第二份购物车数据，
 * 仅在服务端返回的商品键或数量发生变化后请求WooCommerce重绘现有fragments。
 *
 * @return void
 */
function dentall_enqueue_cart_header_sync_assets() {
	if (
		! function_exists( 'is_cart' )
		|| ! is_cart()
		|| ! has_block( 'woocommerce/cart' )
	) {
		return;
	}

	$theme = wp_get_theme( get_stylesheet() );

	wp_enqueue_script(
		'dentall-cart-header-sync',
		get_stylesheet_directory_uri() . '/assets/js/cart-header-sync.js',
		array( 'jquery', 'wp-data', 'wc-blocks-data-store', 'wc-cart-fragments' ),
		$theme->get( 'Version' ),
		true
	);

	wp_script_add_data( 'dentall-cart-header-sync', 'strategy', 'defer' );
}
add_action( 'wp_enqueue_scripts', 'dentall_enqueue_cart_header_sync_assets', 55 );

/**
 * 只为“我的账户”认证与找回密码页加载布局样式。
 *
 * 登录、注册、Nonce、会话和邮件继续由WooCommerce负责；主题不覆盖账户模板。
 * 已登录Dashboard及后续地址、订单端点留在各自工作日处理。
 *
 * @return void
 */
function dentall_enqueue_account_auth_assets() {
	if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
		return;
	}

	$is_lost_password = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'lost-password' );
	if ( is_user_logged_in() && ! $is_lost_password ) {
		return;
	}

	$theme = wp_get_theme( get_stylesheet() );

	wp_enqueue_style(
		'dentall-account-auth',
		get_stylesheet_directory_uri() . '/assets/css/account-auth.css',
		array( 'dentall-site-shell' ),
		$theme->get( 'Version' )
	);
}
add_action( 'wp_enqueue_scripts', 'dentall_enqueue_account_auth_assets', 60 );

/**
 * 只为登录后的账户页加载导航与表单样式；邮箱提示脚本只进入资料端点。
 *
 * @return void
 */
function dentall_enqueue_customer_account_assets() {
	if (
		! function_exists( 'is_account_page' )
		|| ! is_account_page()
		|| ! is_user_logged_in()
		|| ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'lost-password' ) )
	) {
		return;
	}

	$theme = wp_get_theme( get_stylesheet() );

	wp_enqueue_style(
		'dentall-customer-account',
		get_stylesheet_directory_uri() . '/assets/css/customer-account.css',
		array( 'dentall-site-shell' ),
		$theme->get( 'Version' )
	);

	if (
		function_exists( 'is_wc_endpoint_url' )
		&& is_wc_endpoint_url( 'edit-account' )
		&& in_array( 'customer', wp_get_current_user()->roles, true )
	) {
		wp_enqueue_script(
			'dentall-account-email',
			get_stylesheet_directory_uri() . '/assets/js/account-email.js',
			array(),
			$theme->get( 'Version' ),
			true
		);
	}
}
add_action( 'wp_enqueue_scripts', 'dentall_enqueue_customer_account_assets', 60 );

/**
 * 让Woo邮箱验证提示先说明原因，再给出操作链接。
 *
 * 仅匹配当前Woo原生Orders提示；标记变化时保留原通知，避免改写其他消息。
 *
 * @param string $message WooCommerce通知HTML。
 * @return string
 */
function dentall_account_verification_notice_order( $message ) {
	if (
		! is_string( $message )
		|| ! function_exists( 'is_account_page' )
		|| ! function_exists( 'is_wc_endpoint_url' )
		|| ! is_account_page()
		|| ! is_wc_endpoint_url( 'orders' )
		|| ! is_user_logged_in()
	) {
		return $message;
	}

	if ( 1 !== preg_match( '/\A(<a href="[^"]*wc_send_verification=1[^"]*" class="button wc-forward">[^<]+<\/a>)\s+(.+)\z/s', $message, $parts ) ) {
		return $message;
	}

	return '<span class="dentall-account-verification-prompt"><span>' . $parts[2] . '</span> ' . $parts[1] . '</span>';
}
add_filter( 'woocommerce_add_notice', 'dentall_account_verification_notice_order' );
