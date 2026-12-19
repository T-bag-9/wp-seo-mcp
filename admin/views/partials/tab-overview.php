<?php
declare(strict_types=1);
/**
 * تب ۱: نمای کلی (Overview Dashboard) — فوق‌سبک و مبتنی بر health_snapshot.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$snap_score      = (int) ( $health_snapshot['health_score'] ?? 100 );
$snap_status     = (string) ( $health_snapshot['status'] ?? 'healthy' );
$snap_index      = is_array( $health_snapshot['index'] ?? null ) ? $health_snapshot['index'] : [];
$snap_gsc        = is_array( $health_snapshot['gsc'] ?? null ) ? $health_snapshot['gsc'] : [];
$snap_queue      = is_array( $health_snapshot['queue'] ?? null ) ? $health_snapshot['queue'] : [];
$snap_alerts     = is_array( $health_snapshot['alerts'] ?? null ) ? $health_snapshot['alerts'] : [];
$is_enabled      = ! empty( $settings['enabled'] );
$exec_mode       = (string) ( $settings['execution_mode'] ?? 'read_only' );
$exec_mode_label = $mode_labels_human[ $exec_mode ] ?? $exec_mode;
$coverage_pct    = (int) ( $snap_index['coverage_percent'] ?? 0 );
$applied_7d      = (int) ( $snap_queue['applied_7d'] ?? 0 );
$gsc_configured  = ! empty( $snap_gsc['configured'] );

$status_labels_fa = [
	'healthy'  => 'سالم و آماده',
	'warning'  => 'نیاز به توجه',
	'critical' => 'نیاز به بررسی فوری',
];
$status_label_fa  = $status_labels_fa[ $snap_status ] ?? $snap_status;

$quick_prompts = [
	'audit'   => [
		'title' => 'ممیزی سریع سلامت سایت',
		'text'  => 'سلامت فنی و سئوی سایت من را بررسی کن و ۵ اولویت مهم قابل اصلاح را با دلیل لیست کن.',
	],
	'links'   => [
		'title' => 'پیشنهاد لینک‌سازی داخلی',
		'text'  => 'صفحات یتیم و فرصت‌های لینک داخلی سایت را پیدا کن و پیشنهادهای دقیق انکرتکست بده.',
	],
	'ai_aeo'  => [
		'title' => 'بررسی دیده‌شدن در جست‌وجوی AI',
		'text'  => 'وضعیت خزنده‌های هوش مصنوعی، یکپارچگی برند (NAP) و آمادگی استناد صفحات مهم سایت را بررسی کن.',
	],
	'perf'    => [
		'title' => 'ممیزی سرعت، کش و Core Web Vitals',
		'text'  => 'سلامت سرور/PHP، دیتابیس autoload، کش و CWV صفحه اصلی را بررسی کن و ۳ بهبود امن پیشنهاد بده.',
	],
];
?>
<div class="wsmcp-grid-4">
	<div class="wsmcp-kpi-card">
		<div class="wsmcp-kpi-label">وضعیت اتصال و سلامت</div>
		<div class="wsmcp-kpi-value">
			<?php echo $is_enabled ? esc_html( $snap_score . ' / 100' ) : 'خاموش'; ?>
		</div>
		<div class="wsmcp-kpi-sub">
			<?php echo $is_enabled ? esc_html( $status_label_fa ) : 'برای شروع، سرور را در تنظیمات روشن کنید.'; ?>
		</div>
	</div>

	<div class="wsmcp-kpi-card">
		<div class="wsmcp-kpi-label">سطح استقلال هوش مصنوعی</div>
		<div class="wsmcp-kpi-value" style="font-size: 16px;">
			<?php echo esc_html( $exec_mode_label ); ?>
		</div>
		<div class="wsmcp-kpi-sub">
			<?php echo esc_html( sprintf( '%d تغییر اعمال‌شده در ۷ روز اخیر', $applied_7d ) ); ?>
		</div>
	</div>

	<div class="wsmcp-kpi-card">
		<div class="wsmcp-kpi-label">پیشنهادهای منتظر تایید</div>
		<div class="wsmcp-kpi-value">
			<?php echo esc_html( (string) $pending_count ); ?>
		</div>
		<div class="wsmcp-kpi-sub">
			<a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'activity', 'view' => 'pending' ], $base_url ) ); ?>">
				<?php echo $pending_count > 0 ? 'مشاهده و تایید پیشنهادها ←' : 'صف تایید خالی است'; ?>
			</a>
		</div>
	</div>

	<div class="wsmcp-kpi-card">
		<div class="wsmcp-kpi-label">پوشش ایندکس و سرچ کنسول</div>
		<div class="wsmcp-kpi-value">
			<?php echo esc_html( $coverage_pct . '%' ); ?>
		</div>
		<div class="wsmcp-kpi-sub">
			GSC: <strong><?php echo $gsc_configured ? 'متصل' : 'متصل نیست'; ?></strong>
			<?php if ( $gsc_configured ) : ?>
				| کلیک ۲۸ روزه: <?php echo esc_html( (string) ( $snap_gsc['clicks_period'] ?? 0 ) ); ?>
			<?php endif; ?>
		</div>
	</div>
</div>

<?php
$wsmcp_perf_enabled = ! empty( $settings['enable_performance_module'] );
$wsmcp_perf_safe    = class_exists( \WP_SEO_MCP\Performance\Perf_Runtime_Tweaks::class )
	&& \WP_SEO_MCP\Performance\Perf_Runtime_Tweaks::is_safe_mode_active();
$wsmcp_perf_snap    = null;
$wsmcp_cwv_snap     = null;
if ( class_exists( \WP_SEO_MCP\Integrations\Snapshot_Store::class ) ) {
	$wsmcp_snap_store = new \WP_SEO_MCP\Integrations\Snapshot_Store();
	$wsmcp_perf_snap  = $wsmcp_snap_store->get_latest( \WP_SEO_MCP\Integrations\Snapshot_Store::TYPE_PERF_HEALTH, 'site_perf_summary' );
	$wsmcp_home_key   = md5( \WP_SEO_MCP\Helpers\Path_Normalizer::normalize_url( home_url( '/' ) ) . '|mobile' );
	$wsmcp_cwv_snap   = $wsmcp_snap_store->get_latest( \WP_SEO_MCP\Integrations\Snapshot_Store::TYPE_CWV_MOBILE, $wsmcp_home_key );
}
$wsmcp_perf_payload = is_array( $wsmcp_perf_snap['payload'] ?? null ) ? $wsmcp_perf_snap['payload'] : [];
$wsmcp_cwv_payload  = is_array( $wsmcp_cwv_snap['payload'] ?? null ) ? $wsmcp_cwv_snap['payload'] : [];
$wsmcp_autoload_kb  = $wsmcp_perf_payload['database_bloat']['autoload']['total_kb'] ?? null;
$wsmcp_autoload_st  = (string) ( $wsmcp_perf_payload['database_bloat']['autoload']['status'] ?? '' );
$wsmcp_ttfb_ms      = $wsmcp_perf_payload['ttfb_probe']['ttfb_ms'] ?? null;
$wsmcp_lcp_ms       = $wsmcp_cwv_payload['lab_metrics']['lcp_ms'] ?? $wsmcp_cwv_payload['field_metrics']['lcp_ms'] ?? null;
?>
<div class="card" style="margin-top: 16px;">
	<h2>خلاصه عملکرد و پایش (Performance &amp; Watchdog Snapshot)</h2>
	<div class="wsmcp-grid-4" style="margin-top: 8px;">
		<div class="wsmcp-kpi-card">
			<div class="wsmcp-kpi-label">وضعیت ماژول عملکرد</div>
			<div class="wsmcp-kpi-value" style="font-size: 16px;">
				<?php echo $wsmcp_perf_safe ? 'Safe Mode' : ( $wsmcp_perf_enabled ? 'فعال (Opt-In)' : 'غیرفعال' ); ?>
			</div>
			<div class="wsmcp-kpi-sub">
				<?php echo ! empty( $settings['enable_scheduled_dual_watchdog'] ) ? 'پایش روزانه: فعال' : 'پایش روزانه: خاموش'; ?>
			</div>
		</div>
		<div class="wsmcp-kpi-card">
			<div class="wsmcp-kpi-label">Autoload دیتابیس</div>
			<div class="wsmcp-kpi-value" style="font-size: 16px;">
				<?php echo null !== $wsmcp_autoload_kb ? esc_html( (string) $wsmcp_autoload_kb . ' KB' ) : '—'; ?>
			</div>
			<div class="wsmcp-kpi-sub">
				<?php echo '' !== $wsmcp_autoload_st ? esc_html( strtoupper( $wsmcp_autoload_st ) ) : 'هنوز اسنپ‌شاتی ثبت نشده'; ?>
			</div>
		</div>
		<div class="wsmcp-kpi-card">
			<div class="wsmcp-kpi-label">آخرین TTFB</div>
			<div class="wsmcp-kpi-value" style="font-size: 16px;">
				<?php echo null !== $wsmcp_ttfb_ms ? esc_html( (string) $wsmcp_ttfb_ms . ' ms' ) : '—'; ?>
			</div>
			<div class="wsmcp-kpi-sub">مبتنی بر آخرین اسنپ‌شات محلی</div>
		</div>
		<div class="wsmcp-kpi-card">
			<div class="wsmcp-kpi-label">آخرین LCP موبایل</div>
			<div class="wsmcp-kpi-value" style="font-size: 16px;">
				<?php echo null !== $wsmcp_lcp_ms ? esc_html( (string) $wsmcp_lcp_ms . ' ms' ) : '—'; ?>
			</div>
			<div class="wsmcp-kpi-sub">بدون درخواست HTTP زنده در پیشخوان</div>
		</div>
	</div>
</div>

<?php if ( ! empty( $snap_alerts ) ) : ?>
	<div class="notice notice-warning inline" style="max-width: 1020px; margin: 14px 0 0; padding: 10px 14px;">
		<p style="margin: 0 0 6px;"><strong>هشدارهای نیازمند بررسی:</strong></p>
		<ul style="margin: 0 18px; list-style: disc;">
			<?php foreach ( $snap_alerts as $al ) : ?>
				<li><?php echo esc_html( is_array( $al ) ? (string) ( $al['message'] ?? $al['code'] ?? '' ) : (string) $al ); ?></li>
			<?php endforeach; ?>
		</ul>
	</div>
<?php endif; ?>

<div class="card" style="margin-top: 16px;">
	<h2>کارهایی که همین الان می‌توانید انجام دهید</h2>
	<div class="wsmcp-grid-4" style="margin-top: 0;">
		<a class="wsmcp-action-card" href="<?php echo esc_url( add_query_arg( 'tab', 'connect', $base_url ) ); ?>">
			<strong>اتصال هوش مصنوعی</strong>
			<span>اتصال Gemini، Claude، Cursor و سرچ کنسول به سایت</span>
		</a>
		<a class="wsmcp-action-card" href="<?php echo esc_url( add_query_arg( [ 'tab' => 'activity', 'view' => 'pending' ], $base_url ) ); ?>">
			<strong>بررسی پیشنهادها (<?php echo esc_html( (string) $pending_count ); ?>)</strong>
			<span>تایید، رد یا مشاهده پیش‌نمایش تغییرات پیشنهادی AI</span>
		</a>
		<a class="wsmcp-action-card" href="<?php echo esc_url( add_query_arg( 'tab', 'reports', $base_url ) ); ?>">
			<strong>دریافت گزارش عملکرد</strong>
			<span>خروجی چاپی PDF/HTML و اکسل CSV آماده تحویل</span>
		</a>
		<a class="wsmcp-action-card" href="<?php echo esc_url( add_query_arg( 'tab', 'settings', $base_url ) ); ?>">
			<strong>تنظیم سطح استقلال</strong>
			<span>کنترل اختیارات و محدوده صفحات مجاز برای هوش مصنوعی</span>
		</a>
	</div>
	<p style="margin: 12px 0 0;">
		<a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'overview', 'wizard' => '1' ], $base_url ) ); ?>" class="button button-secondary button-small">
			اجرای مجدد راه‌انداز سریع (Setup Wizard)
		</a>
	</p>
</div>

<div class="card" style="margin-top: 16px;">
	<h2>پرامپت‌های آماده برای شروع در چت هوش مصنوعی</h2>
	<p class="description" style="margin-bottom: 12px;">یکی از دستورهای زیر را کپی کنید و در Gemini، Claude یا Cursor بفرستید تا افزونه کارش را شروع کند:</p>
	<div class="wsmcp-grid-3">
		<?php foreach ( $quick_prompts as $pk => $pm ) : ?>
			<div class="wsmcp-subbox" style="margin: 0;">
				<strong><?php echo esc_html( $pm['title'] ); ?></strong>
				<textarea id="wsmcp-prompt-<?php echo esc_attr( $pk ); ?>" rows="3" readonly class="large-text" style="margin-top: 6px;"><?php echo esc_textarea( $pm['text'] ); ?></textarea>
				<button type="button" class="button button-secondary button-small" style="margin-top: 6px;"
					onclick="var el=document.getElementById('wsmcp-prompt-<?php echo esc_attr( $pk ); ?>'); if(navigator.clipboard){navigator.clipboard.writeText(el.value);} else {el.select();document.execCommand('copy');}">
					کپی پرامپت
				</button>
			</div>
		<?php endforeach; ?>
	</div>
</div>

<div class="card" style="margin-top: 16px;">
	<h2>آخرین فعالیت‌های ثبت‌شده</h2>
	<?php if ( empty( $recent_activity ) ) : ?>
		<p class="description">هنوز هیچ فعالیتی ثبت نشده است. پس از اتصال هوش مصنوعی، تمام پیشنهادها و تغییرات اینجا نمایش داده می‌شوند.</p>
	<?php else : ?>
		<table class="widefat fixed striped">
			<thead>
				<tr>
					<th style="width: 150px;">زمان</th>
					<th>نوشته / هدف</th>
					<th style="width: 150px;">فیلد</th>
					<th style="width: 110px;">وضعیت</th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $recent_activity as $act_row ) : ?>
					<?php
					$act_pid   = (int) ( $act_row['post_id'] ?? 0 );
					$act_title = $act_pid > 0 ? ( get_the_title( $act_pid ) ?: ( '#' . $act_pid ) ) : 'عمومی سایت';
					?>
					<tr>
						<td><small dir="ltr"><?php echo esc_html( (string) ( $act_row['created_at'] ?? '' ) ); ?></small></td>
						<td><?php echo esc_html( $act_title ); ?></td>
						<td><code><?php echo esc_html( (string) ( $act_row['field_key'] ?? '' ) ); ?></code></td>
						<td><code><?php echo esc_html( (string) ( $act_row['status'] ?? '' ) ); ?></code></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p style="margin-top: 10px;">
			<a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'activity', 'view' => 'history' ], $base_url ) ); ?>" class="button button-secondary">
				مشاهده تمام تاریخچه و بازگشت تغییرات (Rollback)
			</a>
		</p>
	<?php endif; ?>
</div>

<?php if ( $is_dev ) : ?>
	<div class="card" style="margin-top: 16px;">
		<h2>تست سلامت Endpoint و OAuth Discovery <span class="wsmcp-dev-badge">توسعه‌دهنده</span></h2>
		<?php if ( '' !== $site_id ) : ?>
			<p class="description" style="margin-bottom: 10px;">
				شناسه فدراسیون سایت (<code>site_id</code>): <code dir="ltr"><?php echo esc_html( $site_id ); ?></code>
				| آدرس Endpoint: <code dir="ltr"><?php echo esc_html( $endpoint_url ); ?></code>
			</p>
		<?php endif; ?>
		<?php if ( ! empty( $health_checks ) ) : ?>
			<table class="widefat fixed striped">
				<thead>
					<tr>
						<th style="width: 240px;">بخش</th>
						<th style="width: 110px;">وضعیت</th>
						<th>جزئیات</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $health_checks as $hc ) : ?>
						<tr>
							<td><strong><?php echo esc_html( (string) ( $hc['label'] ?? '' ) ); ?></strong></td>
							<td>
								<strong style="color: <?php echo ! empty( $hc['ok'] ) ? '#008a20' : '#b32d2e'; ?>;">
									<?php echo ! empty( $hc['ok'] ) ? 'سالم' : 'نیاز به بررسی'; ?>
								</strong>
							</td>
							<td><small dir="ltr"><?php echo esc_html( (string) ( $hc['detail'] ?? '' ) ); ?></small></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
<?php endif; ?>
