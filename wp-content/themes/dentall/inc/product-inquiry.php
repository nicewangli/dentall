<?php
/**
 * 商品询价入口与单品询价页。商品资格和提交校验由 DentAll Core 统一负责。
 */

defined( 'ABSPATH' ) || exit;

function dentall_setup_product_inquiry() {
	if ( is_page( 'request-a-quote' ) ) {
		// 短代码在正文渲染时才生成，提前通知 Fluent Forms 在页头加载样式。
		add_filter( 'fluentform/load_styles', '__return_true' );
		add_action( 'wp_enqueue_scripts', 'dentall_enqueue_inquiry_styles', 50 );
		add_filter( 'the_content', 'dentall_render_product_inquiry', 20 );
		return;
	}

	if ( function_exists( 'dentall_core_can_request_inquiry' ) && shortcode_exists( 'fluentform' ) ) {
		add_filter( 'woocommerce_empty_price_html', 'dentall_inquiry_price_label', 10, 2 );
		add_filter( 'woocommerce_loop_add_to_cart_link', 'dentall_inquiry_link', 10, 2 );
		add_action( 'woocommerce_simple_add_to_cart', 'dentall_single_product_inquiry' );
	}
}
add_action( 'wp', 'dentall_setup_product_inquiry' );

function dentall_inquiry_price_label( $price, $product ) {
	return dentall_core_can_request_inquiry( $product )
		? '<span class="dentall-inquiry-price">' . esc_html__( 'Price on request', 'dentall' ) . '</span>'
		: $price;
}

/** 复用同一个普通链接，避免把询价误标为 AJAX 加购。 */
function dentall_inquiry_link( $link, $product ) {
	if ( ! dentall_core_can_request_inquiry( $product ) ) {
		return $link;
	}

	$url = add_query_arg( 'product_id', $product->get_id(), home_url( '/request-a-quote/' ) );
	/* translators: %s: 商品名称。 */
	$label = sprintf( __( 'Get a Quote for %s', 'dentall' ), $product->get_name() );
	return '<a class="button dentall-inquiry-link" rel="nofollow" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '">'
		. esc_html__( 'Get a Quote', 'dentall' ) . '</a>';
}

function dentall_single_product_inquiry() {
	global $product;
	$link = dentall_inquiry_link( '', $product );
	if ( $link ) {
		echo '<p>' . esc_html__( 'Contact us for pricing and availability.', 'dentall' ) . '</p>';
		echo '<p>' . wp_kses_post( $link ) . '</p>';
	}
}

function dentall_enqueue_inquiry_styles() {
	wp_enqueue_style(
		'dentall-product-inquiry',
		get_stylesheet_directory_uri() . '/assets/css/product-inquiry.css',
		array( 'dentall-site-shell' ),
		wp_get_theme()->get( 'Version' )
	);
}

/** 只替换当前页面的主正文，在原生短代码解析后输出商品名称与 SKU。 */
function dentall_render_product_inquiry( $content ) {
	if ( ! is_main_query() || ! in_the_loop() || get_the_ID() !== get_queried_object_id() || post_password_required() ) {
		return $content;
	}

	$form_id = function_exists( 'dentall_core_inquiry_form_id' ) ? dentall_core_inquiry_form_id() : 0;
	$id      = wp_unslash( $_GET['product_id'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 仅展示，Core 严格校验公开商品。
	$product = $form_id && shortcode_exists( 'fluentform' ) ? dentall_core_get_inquiry_product( $id ) : false;
	$form    = $product ? do_shortcode( '[fluentform id="' . absint( $form_id ) . '"]' ) : '';
	$contact = '<a href="' . esc_url( home_url( '/contact-us/' ) ) . '">' . esc_html__( 'Contact Us', 'dentall' ) . '</a>';

	if ( ! trim( $form ) ) {
		$shop = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' );
		return '<p role="status">' . esc_html__( 'This product is unavailable for a quote. Please choose another product or contact us.', 'dentall' ) . '</p>'
			. '<p><a href="' . esc_url( $shop ) . '">' . esc_html__( 'Return to shop', 'dentall' ) . '</a> · ' . $contact . '</p>';
	}

	$privacy = get_privacy_policy_url();
	ob_start();
	?>
	<div class="dentall-inquiry">
		<section class="dentall-inquiry__product" aria-labelledby="dentall-inquiry-product">
			<?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail', array( 'alt' => '' ) ) ); ?>
			<div>
				<h2 id="dentall-inquiry-product"><?php echo esc_html( $product->get_name() ); ?></h2>
				<?php if ( '' !== $product->get_sku() ) : ?>
					<p><?php echo esc_html( sprintf( __( 'SKU: %s', 'dentall' ), $product->get_sku() ) ); ?></p>
				<?php endif; ?>
				<a href="<?php echo esc_url( $product->get_permalink() ); ?>"><?php esc_html_e( 'View product', 'dentall' ); ?></a>
			</div>
		</section>
		<section aria-labelledby="dentall-inquiry-details">
			<h2 id="dentall-inquiry-details"><?php esc_html_e( 'Your information', 'dentall' ); ?></h2>
			<p><?php esc_html_e( 'Tell us how many you need. We’ll contact you with pricing and availability.', 'dentall' ); ?></p>
			<noscript><p><?php esc_html_e( 'Enable JavaScript to use this form or visit', 'dentall' ); ?> <?php echo wp_kses_post( $contact ); ?></p></noscript>
			<?php echo $form; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 由已配置的 Fluent Forms 短代码生成完整表单。 ?>
			<p class="dentall-inquiry__privacy">
				<?php esc_html_e( 'Please do not include payment details or patient information.', 'dentall' ); ?>
				<?php if ( $privacy ) : ?>
					<a href="<?php echo esc_url( $privacy ); ?>"><?php esc_html_e( 'Privacy Policy', 'dentall' ); ?></a>
				<?php endif; ?>
			</p>
		</section>
	</div>
	<?php
	return ob_get_clean();
}
