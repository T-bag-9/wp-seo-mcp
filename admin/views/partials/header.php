<?php
declare(strict_types=1);
/**
 * هدر، سوییچ سطح نمایش (ساده / توسعه‌دهنده)، اعلان‌ها و ناوبری ۵ تبی پنل WP SEO MCP.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$cur_exec_mode  = (string) ( $settings['execution_mode'] ?? 'read_only' );
$cur_mode_human = $mode_labels_human[ $cur_exec_mode ] ?? $cur_exec_mode;
?>
<div class="wsmcp-hero">
	<div>
		<div class="wsmcp-hero-eyebrow">CONTROL ROOM · AI SEO PROTOCOL</div>
		<h1>مدیریت هوشمند سئو (WP SEO MCP) — نسخه <?php echo esc_html( WP_SEO_MCP_VERSION ); ?></h1>
		<p class="wsmcp-hero-sub">
			اتصال امن هوش مصنوعی به سایت شما با صف تایید انسانی و بازگشت سریع تغییرات
			| افزونه سئوی فعال: <strong><?php echo esc_html( strtoupper( $provider_name ) ); ?></strong>
		</p>
	</div>
	<div class="wsmcp-hero-meta">
		<span class="wsmcp-status-pill <?php echo ! empty( $settings['enabled'] ) ? 'is-active' : 'is-off'; ?>">
			<?php echo ! empty( $settings['enabled'] ) ? 'متصل و فعال' : 'خاموش'; ?>
		</span>
		<span class="wsmcp-mode-pill" title="<?php echo esc_attr( $cur_exec_mode ); ?>">
			<?php echo esc_html( $is_dev ? strtoupper( $cur_exec_mode ) : $cur_mode_human ); ?>
		</span>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wsmcp-ui-switch" aria-label="تغییر سطح نمایش رابط کاربری">
			<?php wp_nonce_field( 'wp_seo_mcp_toggle_ui_mode' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_toggle_ui_mode" />
			<input type="hidden" name="return_tab" value="<?php echo esc_attr( $active_tab ); ?>" />
			<input type="hidden" name="return_view" value="<?php echo esc_attr( $activity_view ); ?>" />
			<button type="submit" name="ui_mode" value="simple" class="<?php echo ! $is_dev ? 'is-selected' : ''; ?>">حالت ساده</button>
			<button type="submit" name="ui_mode" value="developer" class="<?php echo $is_dev ? 'is-selected' : ''; ?>">توسعه‌دهنده</button>
		</form>
	</div>
</div>

<?php
$wsmcp_safe_mode = class_exists( \WP_SEO_MCP\Performance\Perf_Runtime_Tweaks::class )
	&& \WP_SEO_MCP\Performance\Perf_Runtime_Tweaks::is_safe_mode_active();
if ( $wsmcp_safe_mode ) :
	$wsmcp_const_safe = defined( 'WP_SEO_MCP_SAFE_MODE' ) && WP_SEO_MCP_SAFE_MODE;
?>
	<div class="notice notice-warning" style="padding: 10px 14px;">
		<p style="margin: 0;">
			<strong>حالت امن عملکرد (Performance Safe Mode) فعال است:</strong>
			تمامی هوک‌ها و بهینه‌سازی‌های زمان اجرای ماژول عملکرد موقتاً متوقف شده‌اند.
			<?php if ( $wsmcp_const_safe ) : ?>
				(فعال‌شده از طریق ثابت <code>WP_SEO_MCP_SAFE_MODE</code> در <code>wp-config.php</code>)
			<?php else : ?>
				(فعال‌شده از طریق کلید اضطراری Kill-Switch — قابل تغییر در تب تنظیمات)
			<?php endif; ?>
		</p>
	</div>
<?php endif; ?>

<?php if ( '' !== $notice_err ) : ?>
	<div class="notice notice-error is-dismissible">
		<p><?php echo esc_html( $notice_err ); ?></p>
	</div>
<?php elseif ( '' !== $notice_code && isset( $notices_map[ $notice_code ] ) ) : ?>
	<div class="notice notice-success is-dismissible">
		<p>
			<?php echo esc_html( $notices_map[ $notice_code ] ); ?>
			<?php if ( in_array( $notice_code, [ 'logs_pruned', 'oauth_pruned', 'stale_rejected', 'gsc_pruned' ], true ) && null !== $pruned_count ) : ?>
				(<?php echo esc_html( (string) $pruned_count ); ?> مورد)
			<?php endif; ?>
		</p>
	</div>
<?php endif; ?>

<?php if ( $conflict_log_id > 0 && 'activity' === $active_tab ) : ?>
	<div class="notice notice-warning" style="padding: 12px 16px;">
		<p><strong>تعارض در Rollback شناسایی شد (شناسه لاگ #<?php echo esc_html( (string) $conflict_log_id ); ?>):</strong> مقدار زنده صفحه پس از اجرای MCP به‌صورت دستی تغییر کرده است. اگر مطمئن هستید، می‌توانید بازگشت اجباری را اجرا کنید:</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wp_seo_mcp_log_action_' . $conflict_log_id ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_log_action" />
			<input type="hidden" name="log_id" value="<?php echo esc_attr( (string) $conflict_log_id ); ?>" />
			<input type="hidden" name="return_tab" value="logs" />
			<button type="submit" name="mcp_action" value="force_rollback" class="button button-primary"
				onclick="return confirm('هشدار: ویرایش دستی بعدی بازنویسی خواهد شد. بازگشت اجباری (Force Rollback) انجام شود؟');">
				بازگشت اجباری (Force Rollback)
			</button>
		</form>
	</div>
<?php endif; ?>

<?php if ( '' !== $conflict_batch_id && 'activity' === $active_tab ) : ?>
	<div class="notice notice-warning" style="padding: 12px 16px;">
		<p><strong>تعارض در Rollback دسته‌ای (<code><?php echo esc_html( $conflict_batch_id ); ?></code>):</strong> برخی موارد این دسته پس از اجرای MCP به‌صورت دستی تغییر کرده‌اند. برای بازگشت اجباری موارد باقی‌مانده کلیک کنید:</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wp_seo_mcp_batch_action_' . $conflict_batch_id ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_batch_action" />
			<input type="hidden" name="batch_id" value="<?php echo esc_attr( $conflict_batch_id ); ?>" />
			<input type="hidden" name="return_tab" value="logs" />
			<button type="submit" name="batch_mcp_action" value="force_rollback_batch" class="button button-primary"
				onclick="return confirm('هشدار: ویرایش‌های دستی بعدی بازنویسی خواهند شد. بازگشت اجباری کل دسته انجام شود؟');">
				بازگشت اجباری کل دسته (Force Batch Rollback)
			</button>
		</form>
	</div>
<?php endif; ?>

<?php if ( is_array( $bulk_summary ) ) : ?>
	<div class="notice notice-info is-dismissible" style="padding: 10px 14px;">
		<p>
			<strong>گزارش عملیات گروهی:</strong>
			مجموع انتخاب‌شده: <?php echo esc_html( (string) ( $bulk_summary['total'] ?? 0 ) ); ?> |
			موفق: <strong style="color:#008a20;"><?php echo esc_html( (string) ( $bulk_summary['success_count'] ?? 0 ) ); ?></strong> |
			خطا: <strong style="color:#b32d2e;"><?php echo esc_html( (string) ( $bulk_summary['failed_count'] ?? 0 ) ); ?></strong>
		</p>
		<?php if ( ! empty( $bulk_summary['errors'] ) && is_array( $bulk_summary['errors'] ) ) : ?>
			<ul style="margin: 4px 18px; list-style: disc;">
				<?php foreach ( $bulk_summary['errors'] as $err_id => $err_info ) : ?>
					<li>لاگ #<?php echo esc_html( (string) $err_id ); ?>: <?php echo esc_html( (string) ( $err_info['message'] ?? '' ) ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</div>
<?php endif; ?>

<?php if ( '' !== $generated_token ) : ?>
	<div class="notice notice-warning" style="padding: 12px 16px;">
		<p><strong>کلید دسترسی MCP (فقط یک‌بار نمایش داده می‌شود):</strong></p>
		<p>
			<input type="text" readonly value="<?php echo esc_attr( $generated_token ); ?>" class="large-text code" onclick="this.select();" dir="ltr" />
		</p>
		<p class="description">این کلید را همین حالا در مکانی امن ذخیره کنید و در هدر <code>Authorization: Bearer</code> یا <code>X-SEO-MCP-Key</code> کلاینت MCP خود قرار دهید. پس از بستن صفحه دیگر قابل مشاهده نخواهد بود.</p>
	</div>
<?php endif; ?>

<h2 class="nav-tab-wrapper">
	<a href="<?php echo esc_url( add_query_arg( 'tab', 'overview', $base_url ) ); ?>" class="nav-tab <?php echo 'overview' === $active_tab ? 'nav-tab-active' : ''; ?>">
		نمای کلی
	</a>
	<a href="<?php echo esc_url( add_query_arg( 'tab', 'keywords', $base_url ) ); ?>" class="nav-tab <?php echo 'keywords' === $active_tab ? 'nav-tab-active' : ''; ?>">
		تحقیق کلمات کلیدی
	</a>
	<a href="<?php echo esc_url( add_query_arg( 'tab', 'connect', $base_url ) ); ?>" class="nav-tab <?php echo 'connect' === $active_tab ? 'nav-tab-active' : ''; ?>">
		اتصال هوش مصنوعی
	</a>
	<a href="<?php echo esc_url( add_query_arg( 'tab', 'activity', $base_url ) ); ?>" class="nav-tab <?php echo 'activity' === $active_tab ? 'nav-tab-active' : ''; ?>">
		مرکز فعالیت
		<?php if ( $pending_count > 0 ) : ?>
			<span class="update-plugins count-<?php echo esc_attr( (string) $pending_count ); ?>">
				<span class="plugin-count"><?php echo esc_html( (string) $pending_count ); ?></span>
			</span>
		<?php endif; ?>
	</a>
	<a href="<?php echo esc_url( add_query_arg( 'tab', 'reports', $base_url ) ); ?>" class="nav-tab <?php echo 'reports' === $active_tab ? 'nav-tab-active' : ''; ?>">
		گزارش‌ها و برندینگ
	</a>
	<a href="<?php echo esc_url( add_query_arg( 'tab', 'settings', $base_url ) ); ?>" class="nav-tab <?php echo 'settings' === $active_tab ? 'nav-tab-active' : ''; ?>">
		تنظیمات
	</a>
</h2>
