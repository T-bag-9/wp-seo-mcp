<?php
declare(strict_types=1);
/**
 * تب ۳: مرکز فعالیت (Activity Center) — ادغام صف تایید (Staging) و تاریخچه/Rollback با زیرفیلتر شفاف.
 */

use WP_SEO_MCP\Admin\Admin_Preview_Renderer;
use WP_SEO_MCP\Admin\Settings_Page;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wsmcp-subtabs">
	<a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'activity', 'view' => 'pending' ], $base_url ) ); ?>"
		class="button <?php echo 'pending' === $activity_view ? 'button-primary' : 'button-secondary'; ?>">
		پیشنهادهای منتظر تایید (<?php echo esc_html( (string) $pending_count ); ?>)
	</a>
	<a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'activity', 'view' => 'history' ], $base_url ) ); ?>"
		class="button <?php echo 'history' === $activity_view ? 'button-primary' : 'button-secondary'; ?>">
		تاریخچه تغییرات و بازگشت (Rollback)
	</a>
</div>

<?php if ( 'pending' === $activity_view ) : ?>
	<h2 style="margin-top: 8px;">تغییرات در انتظار تایید (Staging Queue)</h2>
	<?php if ( $stale_count > 0 ) : ?>
		<div class="notice notice-warning inline" style="padding: 10px 14px; margin: 10px 0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
			<p style="margin: 0;">
				<strong>هشدار تغییر زنده (Live Drift):</strong>
				<?php echo esc_html( (string) $stale_count ); ?> مورد در صف انتظار پس از ثبت به‌صورت دستی تغییر کرده‌اند (منسوخ / Stale) و اعمال آن‌ها با خطا متوقف خواهد شد.
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wp_seo_mcp_reject_stale' ); ?>
				<input type="hidden" name="action" value="wp_seo_mcp_reject_stale" />
				<button type="submit" class="button button-secondary" onclick="return confirm('همه موارد منسوخ (Stale) از صف تایید رد و پاکسازی شوند؟');">
					پاکسازی موارد منسوخ (Stale)
				</button>
			</form>
		</div>
	<?php endif; ?>

	<?php if ( empty( $pending_logs ) ) : ?>
		<p>در حال حاضر هیچ تغییر پیشنهادی در صف انتظار وجود ندارد.</p>
	<?php else : ?>
		<form id="mcp-bulk-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom: 10px; display: flex; gap: 8px; align-items: center;">
			<?php wp_nonce_field( 'wp_seo_mcp_bulk_log_action' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_bulk_log_action" />
			<button type="submit" name="bulk_mcp_action" value="bulk_approve" class="button button-primary" onclick="return confirm('موارد انتخاب‌شده تایید و روی سایت اعمال شوند؟');">
				تایید و اعمال انتخاب‌شده‌ها
			</button>
			<button type="submit" name="bulk_mcp_action" value="bulk_reject" class="button button-secondary" onclick="return confirm('موارد انتخاب‌شده رد شوند؟');">
				رد انتخاب‌شده‌ها
			</button>
		</form>

		<?php
		$queue_batches = [];
		foreach ( $pending_logs as $q_row ) {
			$q_bid = (string) ( $q_row['batch_id'] ?? '' );
			if ( '' !== $q_bid ) {
				$queue_batches[ $q_bid ] = ( $queue_batches[ $q_bid ] ?? 0 ) + 1;
			}
		}
		if ( ! empty( $queue_batches ) ) :
			?>
			<div class="wsmcp-batch-bar">
				<strong>عملیات سریع روی دسته‌ها (Batch):</strong>
				<?php foreach ( $queue_batches as $q_bid => $q_cnt ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wsmcp-batch-chip">
						<?php wp_nonce_field( 'wp_seo_mcp_batch_action_' . $q_bid ); ?>
						<input type="hidden" name="action" value="wp_seo_mcp_batch_action" />
						<input type="hidden" name="batch_id" value="<?php echo esc_attr( $q_bid ); ?>" />
						<input type="hidden" name="return_tab" value="queue" />
						<code><?php echo esc_html( $q_bid ); ?></code> <small>(<?php echo esc_html( (string) $q_cnt ); ?>)</small>
						<button type="submit" name="batch_mcp_action" value="approve_batch" class="button button-primary button-small" onclick="return confirm('کل دسته تایید و اعمال شود؟');">تایید کل دسته</button>
						<button type="submit" name="batch_mcp_action" value="reject_batch" class="button button-secondary button-small" onclick="return confirm('کل دسته رد شود؟');">رد کل دسته</button>
					</form>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<table class="widefat fixed striped">
			<thead>
				<tr>
					<th style="width: 30px;"><input type="checkbox" id="mcp-select-all" onclick="document.querySelectorAll('.mcp-row-check').forEach(c => c.checked = this.checked);" /></th>
					<th style="width: 55px;">شناسه</th>
					<th style="width: 170px;">نوشته / هدف</th>
					<th style="width: 140px;">فیلد / ریسک</th>
					<th>تفاوت مقدار (Diff: قبلی در برابر پیشنهادی)</th>
					<th style="width: 160px;">عملیات تکی</th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $pending_logs as $row ) : ?>
					<?php
					$pid       = (int) $row['post_id'];
					$is_term   = 0 === strpos( (string) $row['field_key'], 'term:' );
					$edit_link = ( ! $is_term && $pid > 0 ) ? get_edit_post_link( $pid ) : '';
					if ( $is_term ) {
						$title = sprintf( 'تاکسونومی (Term ID: %d)', $pid );
					} else {
						$title = $pid > 0 ? ( get_the_title( $pid ) ?: ( '#' . $pid ) ) : 'عمومی سایت';
					}
					$risk       = (string) ( $row['risk_level'] ?? 'medium' );
					$risk_color = $risk_colors[ $risk ] ?? '#475569';
					$old_fmt    = Settings_Page::format_diff_value( (string) $row['old_value'] );
					$new_fmt    = Settings_Page::format_diff_value( (string) $row['new_value'] );
					$exp_at     = isset( $row['expires_at'] ) ? (string) $row['expires_at'] : '';
					?>
					<tr>
						<td><input type="checkbox" class="mcp-row-check" form="mcp-bulk-form" name="log_ids[]" value="<?php echo esc_attr( (string) $row['id'] ); ?>" /></td>
						<td><?php echo esc_html( (string) $row['id'] ); ?></td>
						<td>
							<?php if ( $edit_link ) : ?>
								<a href="<?php echo esc_url( $edit_link ); ?>" target="_blank"><?php echo esc_html( $title ); ?></a>
							<?php else : ?>
								<?php echo esc_html( $title ); ?>
							<?php endif; ?>
							<br><small>ID: <?php echo esc_html( (string) $pid ); ?></small>
							<?php if ( $is_dev && ! empty( $row['client_id'] ) ) : ?>
								<br><small>کلاینت: <code><?php echo esc_html( (string) $row['client_id'] ); ?></code></small>
							<?php endif; ?>
							<?php if ( ! empty( $row['batch_id'] ) ) : ?>
								<br><span class="mcp-scope-pill" title="شناسه عملیات گروهی"><?php echo esc_html( (string) $row['batch_id'] ); ?></span>
							<?php endif; ?>
						</td>
						<td>
							<code><?php echo esc_html( (string) $row['field_key'] ); ?></code>
							<br>
							<span class="mcp-badge" style="margin-top: 4px; background: <?php echo esc_attr( $risk_color ); ?>;"><?php echo esc_html( strtoupper( $risk ) ); ?></span>
							<?php if ( ! empty( $row['_is_stale'] ) ) : ?>
								<br><span class="mcp-badge" style="margin-top: 4px; background: #b91c1c;" title="مقدار زنده پس از ثبت این پیشنهاد تغییر کرده است">منسوخ (STALE)</span>
							<?php endif; ?>
							<?php if ( '' !== $exp_at ) : ?>
								<br><small>انقضا: <span dir="ltr"><?php echo esc_html( $exp_at ); ?></span></small>
							<?php endif; ?>
						</td>
						<td>
							<div class="mcp-diff-box mcp-diff-old"><strong>قبل:</strong> <?php echo '' !== $old_fmt ? esc_html( $old_fmt ) : '<em>خالی</em>'; ?></div>
							<div class="mcp-diff-box mcp-diff-new"><strong>پیشنهاد:</strong> <?php echo esc_html( $new_fmt ); ?></div>
							<details style="margin-top:4px;">
								<summary style="cursor:pointer;font-size:12px;color:#2271b1;">Preview / Diff</summary>
								<?php
								$fk = (string) ( $row['field_key'] ?? '' );
								if ( in_array( $fk, [ 'seo:title', 'seo:description', 'seo_title', 'seo_description' ], true ) ) {
									$meta_now = $pid > 0 ? $this->adapter->get_meta( $pid ) : [];
									$serp_t   = in_array( $fk, [ 'seo:title', 'seo_title' ], true ) ? (string) $row['new_value'] : (string) ( $meta_now['title'] ?? '' );
									$serp_d   = in_array( $fk, [ 'seo:description', 'seo_description' ], true ) ? (string) $row['new_value'] : (string) ( $meta_now['description'] ?? '' );
									$serp_u   = $pid > 0 ? (string) get_permalink( $pid ) : '';
									echo Admin_Preview_Renderer::render_serp_preview( $serp_t, $serp_d, $serp_u ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								}
								if ( 'elementor:widget_batch' === $fk ) {
									echo Admin_Preview_Renderer::render_widget_batch_diff( (string) ( $row['old_value'] ?? '' ), (string) ( $row['new_value'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								} elseif ( 'classic_html:batch' === $fk ) {
									echo Admin_Preview_Renderer::render_classic_html_batch_diff( (string) ( $row['old_value'] ?? '' ), (string) ( $row['new_value'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								} else {
									echo Admin_Preview_Renderer::render_diff( $old_fmt, $new_fmt, (string) ( $log['field_key'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								}
								?>
							</details>
						</td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display: inline-block;">
								<?php wp_nonce_field( 'wp_seo_mcp_log_action_' . (int) $row['id'] ); ?>
								<input type="hidden" name="action" value="wp_seo_mcp_log_action" />
								<input type="hidden" name="log_id" value="<?php echo esc_attr( (string) $row['id'] ); ?>" />
								<input type="hidden" name="return_tab" value="queue" />
								<button type="submit" name="mcp_action" value="approve" class="button button-primary button-small">تایید</button>
								<button type="submit" name="mcp_action" value="reject" class="button button-link-delete button-small">رد</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

<?php else : ?>
	<div style="margin-top: 8px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
		<div>
			<strong>فیلتر وضعیت:</strong>
			<?php
			$filters = [
				''               => 'همه',
				'applied'        => 'اعمال‌شده (applied)',
				'apply_mismatch' => 'ناسازگاری تایید (apply_mismatch)',
				'reverted'       => 'بازگشت‌خورده (reverted)',
				'rejected'       => 'ردشده (rejected)',
			];
			foreach ( $filters as $f_val => $f_label ) :
				$f_url  = add_query_arg( [ 'tab' => 'activity', 'view' => 'history', 'log_status' => $f_val ], $base_url );
				$is_cur = $log_status === $f_val;
				?>
				<a href="<?php echo esc_url( $f_url ); ?>" class="button button-small <?php echo $is_cur ? 'button-primary' : 'button-secondary'; ?>">
					<?php echo esc_html( $f_label ); ?>
				</a>
			<?php endforeach; ?>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wp_seo_mcp_prune_logs' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_prune_logs" />
			<button type="submit" class="button button-secondary"
				onclick="return confirm('لاگ‌های نهایی‌شده قدیمی‌تر از <?php echo esc_attr( (string) $retention_days ); ?> روز پاکسازی شوند؟ (صف انتظار دست‌نخورده می‌ماند)');">
				پاکسازی لاگ‌های قدیمی‌تر از <?php echo esc_html( (string) $retention_days ); ?> روز
			</button>
		</form>
	</div>

	<h2 style="margin-top: 12px;">تاریخچه ۵۰ تغییر اخیر و بازگشت سریع (Rollback)</h2>
	<?php
	$log_batches = [];
	foreach ( $recent_logs as $l_row ) {
		$l_bid = (string) ( $l_row['batch_id'] ?? '' );
		if ( '' !== $l_bid && 'applied' === (string) ( $l_row['status'] ?? '' ) ) {
			$log_batches[ $l_bid ] = ( $log_batches[ $l_bid ] ?? 0 ) + 1;
		}
	}
	if ( ! empty( $log_batches ) ) :
		?>
		<div class="wsmcp-batch-bar">
			<strong>Rollback سریع دسته‌ها (Batch):</strong>
			<?php foreach ( $log_batches as $l_bid => $l_cnt ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wsmcp-batch-chip">
					<?php wp_nonce_field( 'wp_seo_mcp_batch_action_' . $l_bid ); ?>
					<input type="hidden" name="action" value="wp_seo_mcp_batch_action" />
					<input type="hidden" name="batch_id" value="<?php echo esc_attr( $l_bid ); ?>" />
					<input type="hidden" name="return_tab" value="logs" />
					<code><?php echo esc_html( $l_bid ); ?></code> <small>(<?php echo esc_html( (string) $l_cnt ); ?>)</small>
					<button type="submit" name="batch_mcp_action" value="rollback_batch" class="button button-small" onclick="return confirm('تمام تغییرات این دسته به حالت قبل بازگردانده شود؟');">Rollback کل دسته</button>
				</form>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>

	<?php if ( empty( $recent_logs ) ) : ?>
		<p>هنوز هیچ لاگی با این فیلتر ثبت نشده است.</p>
	<?php else : ?>
		<table class="widefat fixed striped">
			<thead>
				<tr>
					<th style="width: 145px;">زمان<?php echo $is_dev ? ' / کلاینت' : ''; ?></th>
					<th style="width: 160px;">نوشته / هدف</th>
					<th style="width: 125px;">فیلد / وضعیت</th>
					<th>تفاوت مقدار (Diff: قبلی و جدید)</th>
					<th style="width: 120px;">بازگشت</th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $recent_logs as $row ) : ?>
					<?php
					$pid       = (int) $row['post_id'];
					$is_term   = 0 === strpos( (string) $row['field_key'], 'term:' );
					$edit_link = ( ! $is_term && $pid > 0 ) ? get_edit_post_link( $pid ) : '';
					if ( $is_term ) {
						$title = sprintf( 'تاکسونومی (Term ID: %d)', $pid );
					} else {
						$title = $pid > 0 ? ( get_the_title( $pid ) ?: ( '#' . $pid ) ) : 'عمومی سایت';
					}
					$old_fmt = Settings_Page::format_diff_value( (string) $row['old_value'] );
					$new_fmt = Settings_Page::format_diff_value( (string) $row['new_value'] );
					?>
					<tr>
						<td>
							<small dir="ltr"><?php echo esc_html( (string) $row['created_at'] ); ?></small>
							<?php if ( $is_dev && ! empty( $row['client_id'] ) ) : ?>
								<br><small><code><?php echo esc_html( (string) $row['client_id'] ); ?></code></small>
							<?php endif; ?>
							<?php if ( ! empty( $row['batch_id'] ) ) : ?>
								<br><span class="mcp-scope-pill" title="شناسه عملیات گروهی"><?php echo esc_html( (string) $row['batch_id'] ); ?></span>
							<?php endif; ?>
						</td>
						<td>
							<?php if ( $edit_link ) : ?>
								<a href="<?php echo esc_url( $edit_link ); ?>" target="_blank"><?php echo esc_html( $title ); ?></a>
							<?php else : ?>
								<?php echo esc_html( $title ); ?>
							<?php endif; ?>
						</td>
						<td>
							<code><?php echo esc_html( (string) $row['field_key'] ); ?></code>
							<br><small>وضعیت: <code><?php echo esc_html( (string) $row['status'] ); ?></code></small>
						</td>
						<td>
							<div class="mcp-diff-box mcp-diff-old"><strong>قبل:</strong> <?php echo '' !== $old_fmt ? esc_html( $old_fmt ) : '<em>خالی</em>'; ?></div>
							<div class="mcp-diff-box mcp-diff-new"><strong>جدید:</strong> <?php echo esc_html( $new_fmt ); ?></div>
							<details style="margin-top:4px;">
								<summary style="cursor:pointer;font-size:12px;color:#2271b1;">Preview / Diff</summary>
								<?php
								$fk = (string) ( $row['field_key'] ?? '' );
								if ( in_array( $fk, [ 'seo:title', 'seo:description', 'seo_title', 'seo_description' ], true ) ) {
									$meta_now = $pid > 0 ? $this->adapter->get_meta( $pid ) : [];
									$serp_t   = in_array( $fk, [ 'seo:title', 'seo_title' ], true ) ? (string) $row['new_value'] : (string) ( $meta_now['title'] ?? '' );
									$serp_d   = in_array( $fk, [ 'seo:description', 'seo_description' ], true ) ? (string) $row['new_value'] : (string) ( $meta_now['description'] ?? '' );
									$serp_u   = $pid > 0 ? (string) get_permalink( $pid ) : '';
									echo Admin_Preview_Renderer::render_serp_preview( $serp_t, $serp_d, $serp_u ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								}
								if ( 'elementor:widget_batch' === $fk ) {
									echo Admin_Preview_Renderer::render_widget_batch_diff( (string) ( $row['old_value'] ?? '' ), (string) ( $row['new_value'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								} elseif ( 'classic_html:batch' === $fk ) {
									echo Admin_Preview_Renderer::render_classic_html_batch_diff( (string) ( $row['old_value'] ?? '' ), (string) ( $row['new_value'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								} else {
									echo Admin_Preview_Renderer::render_diff( $old_fmt, $new_fmt, (string) ( $log['field_key'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								}
								?>
							</details>
						</td>
						<td>
							<?php if ( 'applied' === $row['status'] ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<?php wp_nonce_field( 'wp_seo_mcp_log_action_' . (int) $row['id'] ); ?>
									<input type="hidden" name="action" value="wp_seo_mcp_log_action" />
									<input type="hidden" name="log_id" value="<?php echo esc_attr( (string) $row['id'] ); ?>" />
									<input type="hidden" name="return_tab" value="logs" />
									<button type="submit" name="mcp_action" value="rollback" class="button button-small"
										onclick="return confirm('مقدار این فیلد به حالت قبل بازگردانده شود؟');">
										Rollback
									</button>
								</form>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
<?php endif; ?>
