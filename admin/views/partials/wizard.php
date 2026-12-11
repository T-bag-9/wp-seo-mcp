<?php
declare(strict_types=1);
/**
 * راه‌انداز اولیه ۴ مرحله‌ای (Setup Wizard) — تجربه کاربری ساده بدون درگیر کردن کاربر با OAuth/DCR/Token.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wiz_mode     = (string) ( $settings['execution_mode'] ?? 'staging' );
if ( 'read_only' === $wiz_mode && empty( $settings['enabled'] ) ) {
	$wiz_mode = 'staging';
}
$wiz_profile  = (string) ( $settings['tool_profile'] ?? 'full' );
$wiz_types    = (array) ( $settings['allowed_post_types'] ?? [ 'post', 'page' ] );
$wiz_bound_id = (int) ( $settings['bound_user_id'] ?? get_current_user_id() );
if ( $wiz_bound_id <= 0 ) {
	$wiz_bound_id = get_current_user_id();
}
?>
<div class="wsmcp-wizard-wrap" id="wsmcp-setup-wizard">
	<div class="card">
		<div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 10px;">
			<div>
				<h2 style="margin-bottom: 4px; border-bottom: 0; padding-bottom: 0;">راه‌اندازی سریع WP SEO MCP (۴ مرحله ساده)</h2>
				<p class="description" style="margin: 0;">در کمتر از یک دقیقه سایت خود را برای اتصال امن به هوش مصنوعی آماده کنید.</p>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wp_seo_mcp_skip_wizard' ); ?>
				<input type="hidden" name="action" value="wp_seo_mcp_skip_wizard" />
				<button type="submit" class="button button-secondary">رد کردن راه‌انداز</button>
			</form>
		</div>

		<div class="wsmcp-wizard-steps" role="tablist">
			<button type="button" class="wsmcp-wizard-step-pill is-active" data-wsmcp-step-btn="1">۱. انتخاب هوش مصنوعی</button>
			<button type="button" class="wsmcp-wizard-step-pill" data-wsmcp-step-btn="2">۲. میزان استقلال</button>
			<button type="button" class="wsmcp-wizard-step-pill" data-wsmcp-step-btn="3">۳. محدوده مدیریت سایت</button>
			<button type="button" class="wsmcp-wizard-step-pill" data-wsmcp-step-btn="4">۴. بررسی اتصال و فعال‌سازی</button>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wp_seo_mcp_complete_wizard' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_complete_wizard" />

			<!-- مرحله ۱: انتخاب هوش مصنوعی -->
			<div class="wsmcp-wizard-panel" data-wsmcp-step-panel="1">
				<h3>مرحله ۱ از ۴ — کدام ابزار هوش مصنوعی را می‌خواهید متصل کنید؟</h3>
				<div class="wsmcp-choice-grid">
					<label class="wsmcp-choice-card">
						<input type="radio" name="wizard_client" value="gemini" checked />
						<span class="wsmcp-choice-title">Gemini (Developer Mode / CLI)</span>
						<span class="wsmcp-choice-desc">اتصال خودکار و امن فقط با وارد کردن نشانی سایت (بدون نیاز به ساخت دستی کلید).</span>
					</label>
					<label class="wsmcp-choice-card">
						<input type="radio" name="wizard_client" value="claude" />
						<span class="wsmcp-choice-title">Claude (Desktop / Web / Code)</span>
						<span class="wsmcp-choice-desc">لاگین مستقیم با حساب وردپرس شما؛ بدون کپی کردن رمز یا کلید ثابت.</span>
					</label>
					<label class="wsmcp-choice-card">
						<input type="radio" name="wizard_client" value="cursor" />
						<span class="wsmcp-choice-title">Cursor / VS Code</span>
						<span class="wsmcp-choice-desc">مناسب توسعه‌دهندگان؛ تنظیم آماده در تب «اتصال هوش مصنوعی» در دسترس است.</span>
					</label>
					<label class="wsmcp-choice-card">
						<input type="radio" name="wizard_client" value="other" />
						<span class="wsmcp-choice-title">سایر ایجنت‌های MCP</span>
						<span class="wsmcp-choice-desc">سازگار با هر کلاینت استاندارد Streamable HTTP و OAuth 2.1.</span>
					</label>
				</div>
				<div class="wsmcp-subbox" style="margin-top: 12px;">
					<strong>نشانی اتصال سایت شما:</strong>
					<div style="display: flex; gap: 8px; align-items: center; margin-top: 6px; flex-wrap: wrap;">
						<input type="text" id="wsmcp-wiz-endpoint" readonly value="<?php echo esc_attr( $endpoint_url ); ?>" class="large-text code" dir="ltr" style="max-width: 560px;" onclick="this.select();" />
						<button type="button" class="button button-secondary"
							onclick="var el=document.getElementById('wsmcp-wiz-endpoint'); if(navigator.clipboard){navigator.clipboard.writeText(el.value);} else {el.select();document.execCommand('copy');}">
							کپی نشانی
						</button>
					</div>
				</div>
			</div>

			<!-- مرحله ۲: میزان استقلال هوش مصنوعی -->
			<div class="wsmcp-wizard-panel" data-wsmcp-step-panel="2" style="margin-top: 16px;">
				<h3>مرحله ۲ از ۴ — دوست دارید هوش مصنوعی چقدر مستقل عمل کند؟</h3>
				<div class="wsmcp-choice-grid">
					<label class="wsmcp-choice-card">
						<input type="radio" name="execution_mode" value="read_only" <?php checked( $wiz_mode, 'read_only' ); ?> />
						<span class="wsmcp-choice-title">فقط بررسی و گزارش</span>
						<span class="wsmcp-choice-desc">هوش مصنوعی فقط سایت را تحلیل و ممیزی می‌کند و هیچ تغییری اعمال نمی‌کند.</span>
					</label>
					<label class="wsmcp-choice-card">
						<input type="radio" name="execution_mode" value="staging" <?php checked( $wiz_mode, 'staging' ); ?> />
						<span class="wsmcp-choice-title">پیشنهاد بده و برای تایید من نگه دار <span class="wsmcp-rec-tag">توصیه‌شده</span></span>
						<span class="wsmcp-choice-desc">تمام تغییرات با پیش‌نمایش دقیق در «مرکز فعالیت» می‌مانند تا خودتان تایید کنید.</span>
					</label>
					<label class="wsmcp-choice-card">
						<input type="radio" name="execution_mode" value="live_safe" <?php checked( $wiz_mode, 'live_safe' ); ?> />
						<span class="wsmcp-choice-title">کارهای کم‌ریسک را خودکار انجام بده</span>
						<span class="wsmcp-choice-desc">تغییرات کم‌ریسک (با امکان بازگشت یک‌کلیکی) اعمال می‌شوند؛ موارد حساس همچنان نیازمند تایید شما هستند.</span>
					</label>
				</div>
			</div>

			<!-- مرحله ۳: محدوده محتوا و هدف کاری -->
			<div class="wsmcp-wizard-panel" data-wsmcp-step-panel="3" style="margin-top: 16px;">
				<h3>مرحله ۳ از ۴ — هوش مصنوعی به چه بخش‌هایی از سایت دسترسی داشته باشد؟</h3>
				<div class="wsmcp-subbox">
					<strong>انواع محتوای مجاز:</strong>
					<div style="margin-top: 8px;">
						<?php foreach ( $public_types as $type_obj ) : ?>
							<label style="display: inline-block; margin-left: 16px;">
								<input type="checkbox" name="allowed_post_types[]" value="<?php echo esc_attr( $type_obj->name ); ?>"
									<?php checked( in_array( $type_obj->name, $wiz_types, true ) ); ?> />
								<?php echo esc_html( $type_obj->labels->name ); ?>
							</label>
						<?php endforeach; ?>
					</div>
				</div>

				<strong style="display: block; margin-bottom: 6px;">هدف اصلی شما از استفاده از افزونه چیست؟</strong>
				<div class="wsmcp-choice-grid">
					<label class="wsmcp-choice-card">
						<input type="radio" name="tool_profile" value="full" <?php checked( $wiz_profile, 'full' ); ?> />
						<span class="wsmcp-choice-title">مدیریت کامل سئو و محتوا <span class="wsmcp-rec-tag">پیش‌فرض</span></span>
						<span class="wsmcp-choice-desc">دسترسی به همه ابزارهای ممیزی، متا، صفحه‌سازها، لینک داخلی، ریدایرکت و سرچ کنسول.</span>
					</label>
					<label class="wsmcp-choice-card">
						<input type="radio" name="tool_profile" value="seo_core" <?php checked( $wiz_profile, 'seo_core' ); ?> />
						<span class="wsmcp-choice-title">مدیریت سئوی اصلی</span>
						<span class="wsmcp-choice-desc">متا، لینک‌سازی، ریدایرکت، اسکیما و Search Console (بدون ویرایش صفحه‌سازها).</span>
					</label>
					<label class="wsmcp-choice-card">
						<input type="radio" name="tool_profile" value="content_editor" <?php checked( $wiz_profile, 'content_editor' ); ?> />
						<span class="wsmcp-choice-title">تولید و بهینه‌سازی محتوا</span>
						<span class="wsmcp-choice-desc">متا، تصاویر، لینک داخلی و ویرایش ایمن متن المنتور/گوتنبرگ بدون ابزارهای فنی پرریسک.</span>
					</label>
					<label class="wsmcp-choice-card">
						<input type="radio" name="tool_profile" value="audit_only" <?php checked( $wiz_profile, 'audit_only' ); ?> />
						<span class="wsmcp-choice-title">فقط بررسی و عیب‌یابی</span>
						<span class="wsmcp-choice-desc">سبک‌ترین حالت؛ فقط ابزارهای تحلیل و گزارش‌گیری بدون هیچ ابزار نوشتن.</span>
					</label>
				</div>
			</div>

			<!-- مرحله ۴: بررسی آمادگی و فعال‌سازی -->
			<div class="wsmcp-wizard-panel" data-wsmcp-step-panel="4" style="margin-top: 16px;">
				<h3>مرحله ۴ از ۴ — بررسی آمادگی اتصال و فعال‌سازی</h3>
				<table class="form-table" style="margin-top: 0;">
					<tr>
						<th scope="row"><label for="wiz_bound_user_id">حساب مجری تغییرات</label></th>
						<td>
							<select name="bound_user_id" id="wiz_bound_user_id">
								<?php foreach ( $users as $user ) : ?>
									<option value="<?php echo esc_attr( (string) $user->ID ); ?>" <?php selected( $wiz_bound_id, (int) $user->ID ); ?>>
										<?php echo esc_html( $user->display_name . ' (' . $user->user_login . ')' ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">برای رعایت اصل حداقل دسترسی، در کارهای محتوایی یک حساب با نقش <strong>ویرایشگر (Editor)</strong> کافی است.</p>
						</td>
					</tr>
				</table>

				<?php if ( ! empty( $health_checks ) ) : ?>
					<table class="widefat fixed striped" style="margin: 10px 0 14px;">
						<thead>
							<tr>
								<th style="width: 240px;">بررسی آمادگی</th>
								<th style="width: 110px;">وضعیت</th>
								<th>توضیح</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $health_checks as $hc ) : ?>
								<tr>
									<td><strong><?php echo esc_html( (string) ( $hc['label'] ?? '' ) ); ?></strong></td>
									<td>
										<strong style="color: <?php echo ! empty( $hc['ok'] ) ? '#008a20' : '#b45309'; ?>;">
											<?php echo ! empty( $hc['ok'] ) ? 'آماده' : 'نیاز به فعال‌سازی'; ?>
										</strong>
									</td>
									<td><small><?php echo esc_html( (string) ( $hc['detail'] ?? '' ) ); ?></small></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>

				<label style="display: block; margin-bottom: 14px; font-weight: 600;">
					<input type="checkbox" name="enable_server" value="1" checked />
					فعال‌سازی سرور MCP و آماده کردن سایت برای اتصال هوش مصنوعی
				</label>
			</div>

			<div style="display: flex; justify-content: space-between; align-items: center; margin-top: 16px; padding-top: 12px; border-top: 1px solid #ece7dc;">
				<button type="button" class="button button-secondary" id="wsmcp-wiz-prev" style="display: none;">مرحله قبل</button>
				<div style="display: flex; gap: 8px; margin-right: auto;">
					<button type="button" class="button button-secondary" id="wsmcp-wiz-next" style="display: none;">مرحله بعد</button>
					<button type="submit" class="button button-primary" id="wsmcp-wiz-submit">ذخیره و فعال‌سازی سایت</button>
				</div>
			</div>
		</form>
	</div>
</div>
<script>
(function(){
	var root = document.getElementById('wsmcp-setup-wizard');
	if (!root) return;
	var panels = root.querySelectorAll('[data-wsmcp-step-panel]');
	var pills  = root.querySelectorAll('[data-wsmcp-step-btn]');
	var btnPrev = document.getElementById('wsmcp-wiz-prev');
	var btnNext = document.getElementById('wsmcp-wiz-next');
	var step = 1;
	function render(n){
		step = Math.max(1, Math.min(4, n));
		panels.forEach(function(p){ p.style.display = (parseInt(p.getAttribute('data-wsmcp-step-panel'), 10) === step) ? 'block' : 'none'; });
		pills.forEach(function(b){ b.classList.toggle('is-active', parseInt(b.getAttribute('data-wsmcp-step-btn'), 10) === step); });
		if (btnPrev) btnPrev.style.display = step > 1 ? 'inline-block' : 'none';
		if (btnNext) btnNext.style.display = step < 4 ? 'inline-block' : 'none';
	}
	pills.forEach(function(b){ b.addEventListener('click', function(){ render(parseInt(b.getAttribute('data-wsmcp-step-btn'), 10)); }); });
	if (btnPrev) btnPrev.addEventListener('click', function(){ render(step - 1); });
	if (btnNext) btnNext.addEventListener('click', function(){ render(step + 1); });
	render(1);
})();
</script>
