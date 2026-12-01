<?php
/** 首页活动的编辑字段与只读接口。 */

defined( 'ABSPATH' ) || exit;

const DENTALL_CORE_HOME_OFFER_META = '_dentall_home_offer';

function dentall_core_clean_home_offer( $raw ) {
	$raw = is_array( $raw ) ? $raw : array();
	$offer = array( 'enabled' => in_array( $raw['enabled'] ?? false, array( true, 1, '1' ), true ) );
	foreach ( array( 'title', 'body', 'button_label', 'cart_note' ) as $key ) {
		$value = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? $raw[ $key ] : '';
		$offer[ $key ] = 'body' === $key ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
	}
	// 仅允许以单个斜杠开头的站内路径，可随环境切换域名。
	$url = isset( $raw['button_url'] ) && is_string( $raw['button_url'] ) ? trim( $raw['button_url'] ) : '';
	$offer['button_url'] = str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) && ! str_contains( $url, '\\' )
		? esc_url_raw( $url ) : '';
	return $offer;
}

function dentall_core_get_home_offer() {
	if ( 'page' !== get_option( 'show_on_front' ) ) {
		return array();
	}
	$offer = dentall_core_clean_home_offer( get_post_meta( (int) get_option( 'page_on_front' ), DENTALL_CORE_HOME_OFFER_META, true ) );
	return $offer['enabled'] && '' !== $offer['title'] && '' !== $offer['body'] ? $offer : array();
}

function dentall_core_render_home_offer_editor( $post ) {
	$saved = get_post_meta( $post->ID, DENTALL_CORE_HOME_OFFER_META, true );
	$offer = is_array( $saved ) ? dentall_core_clean_home_offer( $saved ) : array(
		'enabled'      => false,
		'title'        => __( 'Free Shipping on Orders Under 1 kg for Existing ADS Dental Lab Clients', 'dentall-core' ),
		'body'         => __( 'Already working with ADS Dental Lab? Order dental materials and supplies in one place, with free shipping when your total order weighs less than 1 kg.', 'dentall-core' ),
		'button_label' => __( 'Browse Dental Supplies', 'dentall-core' ),
		'button_url'   => '/shop/',
		'cart_note'    => __( 'Existing ADS Dental Lab clients get free shipping on orders under 1 kg. We’ll confirm it in your quote.', 'dentall-core' ),
	);
	$labels = array(
		'title'        => __( '弹窗标题', 'dentall-core' ),
		'body'         => __( '弹窗正文', 'dentall-core' ),
		'button_label' => __( '按钮文字（选填）', 'dentall-core' ),
		'button_url'   => __( '按钮站内路径（例如 /shop/）', 'dentall-core' ),
		'cart_note'    => __( '购物车和运费申请页短提示（留空隐藏）', 'dentall-core' ),
	);
	wp_nonce_field( 'dentall_save_home_offer', 'dentall_home_offer_nonce', false );
	?>
	<p><label><input type="checkbox" name="dentall_home_offer[enabled]" value="1" <?php checked( $offer['enabled'] ); ?>> <?php esc_html_e( '启用首页优惠活动', 'dentall-core' ); ?></label></p>
	<p class="description"><?php esc_html_e( '填写标题和正文后启用。关闭活动会同时隐藏浮窗与购物车提示。', 'dentall-core' ); ?></p>
	<?php foreach ( $labels as $key => $label ) : ?>
		<p><label for="dentall-offer-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label><br>
		<?php if ( 'body' === $key ) : ?>
			<textarea class="widefat" id="dentall-offer-body" name="dentall_home_offer[body]" rows="3"><?php echo esc_textarea( $offer['body'] ); ?></textarea>
		<?php else : ?>
			<input type="text" class="widefat" id="dentall-offer-<?php echo esc_attr( $key ); ?>" name="dentall_home_offer[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $offer[ $key ] ); ?>" <?php if ( 'button_url' === $key ) : ?>pattern="/(?!/)[^\\]*" title="<?php esc_attr_e( '请输入以 / 开头的本站路径，例如 /shop/。', 'dentall-core' ); ?>"<?php endif; ?>>
		<?php endif; ?></p>
	<?php endforeach;
}

function dentall_core_save_home_offer( $post_id ) {
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id )
		|| (int) get_option( 'page_on_front' ) !== (int) $post_id || ! dentall_core_can_manage_home_trust( $post_id )
		|| ! isset( $_POST['dentall_home_offer_nonce'], $_POST['dentall_home_offer'] )
		|| ! is_string( $_POST['dentall_home_offer_nonce'] ) || ! is_array( $_POST['dentall_home_offer'] )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dentall_home_offer_nonce'] ) ), 'dentall_save_home_offer' ) ) {
		return;
	}
	$raw = wp_unslash( $_POST['dentall_home_offer'] );
	if ( isset( $raw['title'], $raw['body'], $raw['button_label'], $raw['button_url'], $raw['cart_note'] ) ) {
		update_post_meta( $post_id, DENTALL_CORE_HOME_OFFER_META, wp_slash( dentall_core_clean_home_offer( $raw ) ) );
	}
}
add_action( 'save_post_page', 'dentall_core_save_home_offer' );
