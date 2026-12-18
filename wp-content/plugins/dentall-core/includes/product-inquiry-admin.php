<?php
/**
 * 业务人员只读查看单品询价，不授予 Fluent Forms 通用条目或导出权限。
 */

defined( 'ABSPATH' ) || exit;

add_action( 'admin_menu', static function () {
	$title = __( '单品询价记录', 'dentall-core' );
	add_submenu_page(
		'edit.php?post_type=product',
		$title,
		$title,
		current_user_can( DENTALL_WEBSITE_MANAGER_MARKER ) ? DENTALL_WEBSITE_MANAGER_MARKER : 'manage_options',
		'dentall-product-inquiries',
		'dentall_core_render_product_inquiries'
	);
} );

function dentall_core_render_product_inquiries() {
	if ( ! current_user_can( DENTALL_WEBSITE_MANAGER_MARKER ) && ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( '无权查看单品询价记录。', 'dentall-core' ), 403 );
	}

	echo '<div class="wrap word-wrap-break-word"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
	$form_id = dentall_core_inquiry_form_id();
	if ( ! $form_id || ! class_exists( '\FluentForm\App\Models\Submission' ) ) {
		echo '<p>' . esc_html__( '单品询价表单未启用，请联系管理员。', 'dentall-core' ) . '</p></div>';
		return;
	}

	// 直接读取快照，避免打开原生详情时自动标记为已读。只接受页码，不接受表单或字段参数。
	$query = \FluentForm\App\Models\Submission::where( 'form_id', $form_id )->whereIn( 'status', array( 'read', 'unread' ) );
	$size  = 20;
	$pages = (int) ceil( $query->count() / $size );
	if ( ! $pages ) {
		echo '<p>' . esc_html__( '暂无单品询价记录。', 'dentall-core' ) . '</p></div>';
		return;
	}
	$page = min( $pages, max( 1, (int) filter_var( wp_unslash( $_GET['paged'] ?? 1 ), FILTER_VALIDATE_INT ) ) );
	$rows = $query->orderBy( 'id', 'desc' )->offset( ( $page - 1 ) * $size )->limit( $size )->get( array( 'id', 'created_at', 'response' ) );
	$url  = admin_url( 'edit.php?post_type=product&page=dentall-product-inquiries' );
	foreach ( $rows as $row ) {
		$data = json_decode( (string) $row->response, true );
		$data = is_array( $data ) ? array_filter( $data, 'is_scalar' ) : array();
		?>
		<hr>
		<h2>#<?php echo (int) $row->id; ?> · <?php echo esc_html( $row->created_at ); ?></h2>
		<p>
			<strong><?php esc_html_e( '商品', 'dentall-core' ); ?></strong> <?php echo esc_html( $data['dentall_inquiry_product'] ?? '—' ); ?><br>
			<strong><?php esc_html_e( '数量', 'dentall-core' ); ?></strong> <?php echo esc_html( $data['inquiry_quantity'] ?? '—' ); ?>
		</p>
		<p>
			<strong><?php esc_html_e( '联系人', 'dentall-core' ); ?></strong> <?php echo esc_html( $data['inquiry_name'] ?? '—' ); ?>
			<?php echo esc_html( $data['inquiry_company'] ?? '' ); ?><br>
			<strong><?php esc_html_e( '邮箱', 'dentall-core' ); ?></strong> <?php echo esc_html( $data['inquiry_email'] ?? '—' ); ?><br>
			<strong><?php esc_html_e( '电话 / WhatsApp', 'dentall-core' ); ?></strong> <?php echo esc_html( $data['inquiry_phone'] ?? '—' ); ?>
		</p>
		<p><strong><?php esc_html_e( '留言', 'dentall-core' ); ?></strong><br><?php echo nl2br( esc_html( $data['inquiry_message'] ?? '—' ) ); ?></p>
	<?php } ?>
	<?php if ( $page > 1 ) : ?>
		<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page - 1, $url ) ); ?>"><?php esc_html_e( '上一页', 'dentall-core' ); ?></a>
	<?php endif; ?>
	<?php if ( $page < $pages ) : ?>
		<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page + 1, $url ) ); ?>"><?php esc_html_e( '下一页', 'dentall-core' ); ?></a>
	<?php endif; ?>
	</div>
	<?php
}
