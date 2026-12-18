<?php
declare(strict_types=1);
/**
 * تب تحقیق کلمات کلیدی (Keyword Research Workspace) — متصل به Service Layer بدون تکرار منطق.
 *
 * @var array  $kw_workspace
 * @var string $base_url
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$kw_mode        = (string) ( $kw_workspace['mode'] ?? 'mine_gsc_gaps' );
$kw_seed        = (string) ( $kw_workspace['seed'] ?? '' );
$kw_filters     = (array) ( $kw_workspace['filters'] ?? [] );
$kw_rows        = (array) ( $kw_workspace['filtered_rows'] ?? [] );
$cluster_packet = $kw_workspace['cluster_packet'] ?? null;
$kw_error       = (string) ( $kw_workspace['error_message'] ?? '' );
$byok_statuses  = (array) ( $kw_workspace['byok_statuses'] ?? [] );
$recent_batches = (array) ( $kw_workspace['recent_batches'] ?? [] );
$impact_batch   = (string) ( $kw_workspace['impact_batch'] ?? '' );
$impact_days    = (int) ( $kw_workspace['impact_days'] ?? 30 );
$impact_report  = $kw_workspace['impact_report'] ?? null;

$serper_st = (array) ( $byok_statuses['serper'] ?? [] );
$df_st     = (array) ( $byok_statuses['dataforseo'] ?? [] );
?>

<div class="card" style="margin-top: 16px;">
	<h2>میز کار تحقیق کلمات کلیدی (Keyword Research Workspace)</h2>
	<p class="description">
		کشف فرصت‌ها از Search Console، گسترش ساجست‌ها، کالبدشکافی کلاستر و ارزیابی رقابت SERP مستقیماً روی لایه سرویس افزونه.
	</p>

	<form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>" style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end; margin-top:12px;">
		<input type="hidden" name="page" value="wp-seo-mcp" />
		<input type="hidden" name="tab" value="keywords" />

		<div>
			<label for="kw_mode" style="display:block; font-weight:600; margin-bottom:4px;">حالت تحلیل</label>
			<select name="kw_mode" id="kw_mode">
				<option value="mine_gsc_gaps" <?php selected( $kw_mode, 'mine_gsc_gaps' ); ?>>شکاف‌های GSC (Mine Gaps)</option>
				<option value="quick_wins" <?php selected( $kw_mode, 'quick_wins' ); ?>>بردهای سریع (رتبه ۵–۲۰)</option>
				<option value="expand_seed" <?php selected( $kw_mode, 'expand_seed' ); ?>>گسترش کلمه بذر (Suggest)</option>
				<option value="analyze_cluster" <?php selected( $kw_mode, 'analyze_cluster' ); ?>>تحلیل عمیق کلاستر + SERP</option>
			</select>
		</div>

		<div>
			<label for="kw_seed" style="display:block; font-weight:600; margin-bottom:4px;">کلمه کلیدی / بذر</label>
			<input type="text" name="kw_seed" id="kw_seed" class="regular-text" value="<?php echo esc_attr( $kw_seed ); ?>" placeholder="مثلاً: خرید تردمیل خانگی" />
		</div>

		<div>
			<label for="kw_intent" style="display:block; font-weight:600; margin-bottom:4px;">Intent</label>
			<select name="kw_intent" id="kw_intent">
				<option value="">همه</option>
				<option value="informational" <?php selected( (string) ( $kw_filters['intent'] ?? '' ), 'informational' ); ?>>Informational</option>
				<option value="commercial" <?php selected( (string) ( $kw_filters['intent'] ?? '' ), 'commercial' ); ?>>Commercial</option>
				<option value="transactional" <?php selected( (string) ( $kw_filters['intent'] ?? '' ), 'transactional' ); ?>>Transactional</option>
				<option value="navigational" <?php selected( (string) ( $kw_filters['intent'] ?? '' ), 'navigational' ); ?>>Navigational</option>
			</select>
		</div>

		<div>
			<label for="kw_funnel" style="display:block; font-weight:600; margin-bottom:4px;">Funnel</label>
			<select name="kw_funnel" id="kw_funnel">
				<option value="">همه</option>
				<option value="tofu" <?php selected( (string) ( $kw_filters['funnel'] ?? '' ), 'tofu' ); ?>>TOFU</option>
				<option value="mofu" <?php selected( (string) ( $kw_filters['funnel'] ?? '' ), 'mofu' ); ?>>MOFU</option>
				<option value="bofu" <?php selected( (string) ( $kw_filters['funnel'] ?? '' ), 'bofu' ); ?>>BOFU</option>
			</select>
		</div>

		<div>
			<label for="kw_action" style="display:block; font-weight:600; margin-bottom:4px;">اقدام پیشنهادی</label>
			<select name="kw_action" id="kw_action">
				<option value="">همه</option>
				<option value="create_new_page" <?php selected( (string) ( $kw_filters['action'] ?? '' ), 'create_new_page' ); ?>>ایجاد صفحه جدید</option>
				<option value="optimize_existing" <?php selected( (string) ( $kw_filters['action'] ?? '' ), 'optimize_existing' ); ?>>بهینه‌سازی صفحه فعلی</option>
				<option value="resolve_cannibalization" <?php selected( (string) ( $kw_filters['action'] ?? '' ), 'resolve_cannibalization' ); ?>>رفع کنیبالیزاسیون</option>
			</select>
		</div>

		<div>
			<button type="submit" class="button button-primary">اجرای تحلیل</button>
		</div>
	</form>

	<div style="display:flex; gap:8px; margin-top:12px; flex-wrap:wrap;">
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wp_seo_mcp_export_keywords' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_export_keywords" />
			<input type="hidden" name="format" value="csv" />
			<input type="hidden" name="kw_mode" value="<?php echo esc_attr( $kw_mode ); ?>" />
			<input type="hidden" name="kw_seed" value="<?php echo esc_attr( $kw_seed ); ?>" />
			<input type="hidden" name="kw_intent" value="<?php echo esc_attr( (string) ( $kw_filters['intent'] ?? '' ) ); ?>" />
			<input type="hidden" name="kw_funnel" value="<?php echo esc_attr( (string) ( $kw_filters['funnel'] ?? '' ) ); ?>" />
			<input type="hidden" name="kw_action" value="<?php echo esc_attr( (string) ( $kw_filters['action'] ?? '' ) ); ?>" />
			<button type="submit" class="button button-secondary">خروجی CSV (اکسل فارسی)</button>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wp_seo_mcp_export_keywords' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_export_keywords" />
			<input type="hidden" name="format" value="json" />
			<input type="hidden" name="kw_mode" value="<?php echo esc_attr( $kw_mode ); ?>" />
			<input type="hidden" name="kw_seed" value="<?php echo esc_attr( $kw_seed ); ?>" />
			<input type="hidden" name="kw_intent" value="<?php echo esc_attr( (string) ( $kw_filters['intent'] ?? '' ) ); ?>" />
			<input type="hidden" name="kw_funnel" value="<?php echo esc_attr( (string) ( $kw_filters['funnel'] ?? '' ) ); ?>" />
			<input type="hidden" name="kw_action" value="<?php echo esc_attr( (string) ( $kw_filters['action'] ?? '' ) ); ?>" />
			<button type="submit" class="button button-secondary">خروجی JSON</button>
		</form>
	</div>

	<?php if ( '' !== $kw_error ) : ?>
		<div class="notice notice-warning inline" style="margin-top:12px;">
			<p><?php echo esc_html( $kw_error ); ?></p>
		</div>
	<?php endif; ?>

	<table class="widefat fixed striped" style="margin-top:14px;">
		<thead>
			<tr>
				<th>کلمه کلیدی / کلاستر</th>
				<th>Intent / Funnel</th>
				<th>وضعیت و اقدام</th>
				<th>Opportunity</th>
				<th>مقاومت SERP</th>
				<th>GSC (ایمپرشن / رتبه)</th>
				<th>عملیات</th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $kw_rows ) ) : ?>
				<tr>
					<td colspan="7">موردی برای نمایش با فیلترهای فعلی یافت نشد. برای حالت‌های «گسترش کلمه بذر» یا «تحلیل عمیق»، کلمه کلیدی را وارد کنید.</td>
				</tr>
			<?php else : ?>
				<?php foreach ( $kw_rows as $r ) : ?>
					<?php
					$deep_url = add_query_arg(
						[
							'tab'     => 'keywords',
							'kw_mode' => 'analyze_cluster',
							'kw_seed' => (string) $r['keyword'],
						],
						$base_url
					);
					?>
					<tr>
						<td>
							<strong><?php echo esc_html( (string) $r['keyword'] ); ?></strong>
							<?php if ( ! empty( $r['intent_mismatch'] ) ) : ?>
								<div style="color:#b45309; font-size:11px;">هشدار: ناهماهنگی نیت (محصول ووکامرس موجود است)</div>
							<?php endif; ?>
							<?php if ( '' !== (string) ( $r['target_url'] ?? '' ) ) : ?>
								<div style="color:#50575e; font-size:11px;" dir="ltr"><?php echo esc_html( (string) $r['target_url'] ); ?></div>
							<?php endif; ?>
						</td>
						<td>
							<code><?php echo esc_html( (string) $r['intent'] ); ?></code>
							/
							<code><?php echo esc_html( strtoupper( (string) $r['funnel_stage'] ) ); ?></code>
							<div style="font-size:11px; color:#50575e;"><?php echo esc_html( (string) $r['expected_page_type'] ); ?></div>
						</td>
						<td>
							<strong><?php echo esc_html( (string) $r['mapping_status'] ); ?></strong>
							<div style="font-size:11px; color:#50575e;"><?php echo esc_html( (string) $r['recommended_action'] ); ?></div>
						</td>
						<td>
							<strong><?php echo esc_html( (string) $r['opportunity_score'] ); ?>/100</strong>
							<div style="font-size:11px; color:#50575e;">Confidence: <?php echo esc_html( (string) $r['confidence'] ); ?></div>
						</td>
						<td>
							<?php if ( null !== ( $r['serp_content_resistance'] ?? null ) ) : ?>
								<strong><?php echo esc_html( (string) $r['serp_content_resistance'] ); ?>/100</strong>
							<?php else : ?>
								<span style="color:#646970;">— (نیازمند SERP)</span>
							<?php endif; ?>
						</td>
						<td>
							<?php echo esc_html( number_format( (int) ( $r['impressions'] ?? 0 ) ) ); ?>
							/
							<?php echo null !== ( $r['position'] ?? null ) ? esc_html( (string) $r['position'] ) : '—'; ?>
						</td>
						<td>
							<a href="<?php echo esc_url( $deep_url ); ?>" class="button button-small">تحلیل عمیق</a>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>

	<?php if ( is_array( $cluster_packet ) ) : ?>
		<div style="margin-top:16px; padding:12px; background:#f8fafc; border:1px solid #dcdcde; border-radius:6px;">
			<h3 style="margin-top:0;">بسته تحلیلی کلاستر (Brief Data Packet): <?php echo esc_html( (string) ( $cluster_packet['keyword_profile']['raw'] ?? '' ) ); ?></h3>
			<p>
				<strong>پیشنهاد ابزار بعدی:</strong>
				<code><?php echo esc_html( (string) ( $cluster_packet['execution_handoff']['recommended_next_tool'] ?? '' ) ); ?></code>
				<?php if ( ! empty( $cluster_packet['serp_analysis']['ugc_weak_spots'] ) ) : ?>
					| <strong>فرصت‌های ضعیف UGC در SERP:</strong>
					<?php
					$ugc_domains = array_map( static fn( array $u ): string => (string) ( $u['domain'] ?? '' ), (array) $cluster_packet['serp_analysis']['ugc_weak_spots'] );
					echo esc_html( implode( ', ', $ugc_domains ) );
					?>
				<?php endif; ?>
			</p>
			<?php if ( ! empty( $cluster_packet['discovery']['questions'] ) ) : ?>
				<p><strong>سوالات کشف‌شده (Suggest + PAA):</strong> <?php echo esc_html( implode( ' | ', array_slice( (array) $cluster_packet['discovery']['questions'], 0, 8 ) ) ); ?></p>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</div>

<div class="card" style="margin-top: 16px;">
	<h2>حلقه بازخورد ۳۰ روزه (Measure Batch Impact)</h2>
	<p class="description">ارزیابی تاثیر واقعی تغییرات تایید و اعمال‌شده روی کلیک، ایمپرشن و جایگاه در بازه ۳۰ روزه Search Console.</p>

	<form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>" style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end; margin-top:10px;">
		<input type="hidden" name="page" value="wp-seo-mcp" />
		<input type="hidden" name="tab" value="keywords" />
		<input type="hidden" name="kw_mode" value="<?php echo esc_attr( $kw_mode ); ?>" />
		<input type="hidden" name="kw_seed" value="<?php echo esc_attr( $kw_seed ); ?>" />

		<div>
			<label for="impact_batch_id" style="display:block; font-weight:600; margin-bottom:4px;">شناسه دسته (Batch ID)</label>
			<?php if ( ! empty( $recent_batches ) ) : ?>
				<select name="impact_batch_id" id="impact_batch_id">
					<option value="">انتخاب کنید...</option>
					<?php foreach ( $recent_batches as $b ) : ?>
						<option value="<?php echo esc_attr( (string) $b['batch_id'] ); ?>" <?php selected( $impact_batch, (string) $b['batch_id'] ); ?>>
							<?php echo esc_html( (string) $b['batch_id'] . ' (' . (string) $b['created_at'] . ')' ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			<?php else : ?>
				<input type="text" name="impact_batch_id" id="impact_batch_id" class="regular-text" dir="ltr" value="<?php echo esc_attr( $impact_batch ); ?>" placeholder="batch_..." />
			<?php endif; ?>
		</div>

		<div>
			<label for="impact_days" style="display:block; font-weight:600; margin-bottom:4px;">بازه مقایسه (روز)</label>
			<input type="number" name="impact_days" id="impact_days" min="7" max="60" value="<?php echo esc_attr( (string) $impact_days ); ?>" class="small-text" />
		</div>

		<div>
			<button type="submit" class="button button-secondary">سنجش بازخورد</button>
		</div>
	</form>

	<?php if ( is_array( $impact_report ) ) : ?>
		<div style="margin-top:12px; padding:10px 12px; background:#f0f6fc; border:1px solid #c3c4c7; border-radius:4px;">
			<strong>نتیجه سنجش دسته <code><?php echo esc_html( $impact_batch ); ?></code>:</strong>
			<pre dir="ltr" style="margin:8px 0 0; max-height:220px; overflow:auto; font-size:11px;"><?php echo esc_html( (string) wp_json_encode( $impact_report['data'] ?? $impact_report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ); ?></pre>
		</div>
	<?php endif; ?>
</div>

<div class="card" style="margin-top: 16px;">
	<h2>تنظیمات پروایدرهای BYOK (Serper.dev و DataForSEO)</h2>
	<p class="description">کلیدهای API به‌صورت رمزنگاری‌شده با <code>Secret_Vault</code> ذخیره می‌شوند و هرگز در خروجی نمایش داده نمی‌شوند.</p>

	<div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(300px, 1fr)); gap:16px; margin-top:12px;">
		<div style="border:1px solid #dcdcde; padding:12px; border-radius:6px;">
			<h3 style="margin-top:0;">Serper.dev (SERP, PAA &amp; Related)</h3>
			<p>وضعیت: <strong><?php echo ! empty( $serper_st['configured'] ) ? 'متصل و فعال' : 'تنظیم‌نشده'; ?></strong></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wp_seo_mcp_save_serper' ); ?>
				<input type="hidden" name="action" value="wp_seo_mcp_save_serper" />
				<p>
					<label for="serper_api_key">کلید API (X-API-KEY)</label><br />
					<input type="password" name="serper_api_key" id="serper_api_key" class="regular-text" dir="ltr" autocomplete="off" placeholder="کلید Serper.dev را وارد کنید" />
				</p>
				<p>
					<label for="serper_daily_cap">سقف درخواست روزانه</label><br />
					<input type="number" name="serper_daily_cap" id="serper_daily_cap" min="1" max="10000" value="<?php echo esc_attr( (string) ( $serper_st['daily_cap'] ?? 100 ) ); ?>" class="small-text" />
				</p>
				<button type="submit" class="button button-primary">ذخیره کلید Serper</button>
			</form>
			<?php if ( ! empty( $serper_st['configured'] ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px;">
					<?php wp_nonce_field( 'wp_seo_mcp_delete_serper' ); ?>
					<input type="hidden" name="action" value="wp_seo_mcp_delete_serper" />
					<button type="submit" class="button button-link-delete">حذف کلید Serper</button>
				</form>
			<?php endif; ?>
		</div>

		<div style="border:1px solid #dcdcde; padding:12px; border-radius:6px;">
			<h3 style="margin-top:0;">DataForSEO (Search Volume &amp; Metrics)</h3>
			<p>وضعیت: <strong><?php echo ! empty( $df_st['configured'] ) ? 'متصل و فعال' : 'تنظیم‌نشده'; ?></strong></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wp_seo_mcp_save_dataforseo' ); ?>
				<input type="hidden" name="action" value="wp_seo_mcp_save_dataforseo" />
				<p>
					<label for="df_login">API Login</label><br />
					<input type="text" name="df_login" id="df_login" class="regular-text" dir="ltr" autocomplete="off" />
				</p>
				<p>
					<label for="df_password">API Password</label><br />
					<input type="password" name="df_password" id="df_password" class="regular-text" dir="ltr" autocomplete="off" />
				</p>
				<button type="submit" class="button button-primary">ذخیره اعتبارنامه DataForSEO</button>
			</form>
			<?php if ( ! empty( $df_st['configured'] ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px;">
					<?php wp_nonce_field( 'wp_seo_mcp_delete_dataforseo' ); ?>
					<input type="hidden" name="action" value="wp_seo_mcp_delete_dataforseo" />
					<button type="submit" class="button button-link-delete">حذف اعتبارنامه DataForSEO</button>
				</form>
			<?php endif; ?>
		</div>
	</div>
</div>
