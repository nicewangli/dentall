<?php
/** 首页活动共用浮栏位置；文案及编辑权限由 DentAll Core 维护。 */

defined( 'ABSPATH' ) || exit;

function dentall_home_offer() {
	if ( ! is_front_page() || is_paged() || ! function_exists( 'dentall_core_get_home_offer' ) ) {
		return array();
	}
	return dentall_core_get_home_offer();
}

function dentall_render_home_offer( $offer, $sprite ) {
	?>
	<details class="dentall-home-offer">
		<summary class="dentall-floating-contact__control dentall-home-offer__trigger">
			<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="<?php echo esc_url( $sprite . '#icon-offer' ); ?>"></use></svg>
			<?php esc_html_e( 'Offers', 'dentall' ); ?>
		</summary>
		<section class="dentall-home-offer__card" aria-labelledby="dentall-home-offer-title">
			<button type="button" class="dentall-home-offer__close" aria-label="<?php esc_attr_e( 'Close offer', 'dentall' ); ?>" hidden>&times;</button>
			<h2 id="dentall-home-offer-title"><?php echo esc_html( $offer['title'] ); ?></h2>
			<p><?php echo esc_html( $offer['body'] ); ?></p>
			<?php if ( ! empty( $offer['button_label'] ) && ! empty( $offer['button_url'] ) ) : ?>
				<a class="button" href="<?php echo esc_url( $offer['button_url'] ); ?>"><?php echo esc_html( $offer['button_label'] ); ?></a>
			<?php endif; ?>
		</section>
	</details>
	<?php
}
