<?php
declare(strict_types=1);
/**
 * تب ۵: تنظیمات (Settings) — کارت‌های انتخابی زبان انسانی، سیاست خزنده‌های AI،
 * و بخش توسعه‌دهندگان (فیلتر ابزارهای سفارشی، امنیت/پروکسی و مدیریت وب‌هوک‌های فدراسیون).
 */

use WP_SEO_MCP\Integrations\Webhook_Dispatcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$cur_crawler_profile = ! empty( $crawler_policy['enabled'] )
	? (string) ( $crawler_policy['profile'] ?? 'allow_search_block_training' )
	: 'none';
$cur_disallow_paths  = isset( $crawler_policy['disallow_paths'] ) && is_array( $crawler_policy['disallow_paths'] )
	? $crawler_policy['disallow_paths']
	: [];
$cur_allowed_tools   = isset( $settings['allowed_tools'] ) && is_array( $settings['allowed_tools'] ) ? $settings['allowed_tools'] : [];
$cur_disabled_tools  = isset( $settings['disabled_tools'] ) && is_array( $settings['disabled_tools'] ) ? $settings['disabled_tools'] : [];

$autonomy_cards = [
	'read_only' => [
		'title' => 'فقط بررسی و گزارش',
		'badge' => '',
		'desc'  => 'هوش مصنوعی فقط سایت را تحلیل و ممیزی می‌کند و اجازه اعمال هیچ تغییری ندارد.',
	],
	'staging'   => [
		'title' => 'پیشنهاد با تایید شما',
		'badge' => 'توصیه‌شده',
		'desc'  => 'تمام تغییرات با پیش‌نمایش کارت گوگل و Diff در «مرکز فعالیت» می‌مانند تا خودتان تایید کنید.',
	],
	'live_safe' => [
		'title' => 'اجرای خودکار کارهای کم‌ریسک',
		'badge' => '',
		'desc'  => 'تغییرات کم‌ریسک (همراه با دکمه بازگشت فوری) اعمال می‌شوند؛ موارد حساس همچنان در صف تایید می‌مانند.',
	],
];

$goal_cards = [
	'full'             => [
		'title' => 'مدیریت کامل سئو و محتوا',
		'desc'  => 'همه ابزارهای سئو، صفحه‌سازها، لینک‌سازی داخلی، اسکیما، ریدایرکت و سرچ کنسول.',
	],
	'seo_core'         => [
		'title' => 'مدیریت سئوی اصلی',
		'desc'  => 'متا، لینک داخلی، ریدایرکت، اسکیما و Search Console (بدون ویرایش صفحه‌سازها).',
	],
	'content_editor'   => [
		'title' => 'تولید و ویرایش محتوا',
		'desc'  => 'متا، رسانه، لینک داخلی و ویرایش امن المنتور/گوتنبرگ بدون ابزارهای فنی پرریسک.',
	],
	'aeo_intelligence' => [
		'title' => 'تمرکز بر جست‌وجوی AI (AEO)',
		'desc'  => 'آمادگی استناد AI، مدیریت خزنده‌ها، یکپارچگی برند (NAP)، اسکیما و سرچ کنسول.',
	],
	'ecommerce'        => [
		'title' => 'مدیریت فروشگاه (ووکامرس)',
		'desc'  => 'ابزارهای هسته سئو به‌همراه ممیزی و مدیریت محصولات ووکامرس.',
	],
	'audit_only'       => [
		'title' => 'فقط بررسی و عیب‌یابی',
		'desc'  => 'سبک‌ترین حالت ممکن؛ فقط ابزارهای تحلیل و گزارش‌گیری بدون ابزارهای نوشتن.',
	],
	'performance'      => [
		'title' => 'هوش عملکرد و سرعت (Performance)',
		'desc'  => 'ممیزی سرور/PHP/دیتابیس، کش، LCP/CLS، المنتور/وودمارت و مدیریت امن بهینه‌سازی‌ها.',
	],
];

$crawler_cards = [
	'none'                        => [
		'title' => 'تنظیمات پیش‌فرض سایت (بدون قانون اضافه)',
		'desc'  => 'افزونه هیچ قاعده اضافه‌ای برای ربات‌های هوش مصنوعی به robots.txt اضافه نمی‌کند.',
	],
	'allow_search_block_training' => [
		'title' => 'اجازه به جست‌وجوی AI، مسدودسازی آموزش مدل‌ها',
		'badge' => 'پیشنهادی',
		'desc'  => 'سایت شما در پاسخ‌های جست‌وجوی ChatGPT/Perplexity/Claude دیده می‌شود، اما ربات‌های جمع‌آوری داده برای آموزش مدل‌ها مسدود می‌شوند.',
	],
	'block_training_only'         => [
		'title' => 'فقط مسدودسازی ربات‌های آموزش مدل',
		'desc'  => 'ربات‌های آموزش (مثل GPTBot و ClaudeBot) مسدود می‌شوند و بقیه ربات‌ها تابع قانون عادی سایت می‌مانند.',
	],
	'allow_all'                   => [
		'title' => 'اجازه صریح به تمام ربات‌های هوش مصنوعی',
		'desc'  => 'اجازه کامل برای خزش جهت جست‌وجوی AI، واکشی لحظه‌ای کاربر و آموزش مدل‌ها.',
	],
	'block_all'                   => [
		'title' => 'مسدودسازی تمام ربات‌های هوش مصنوعی',
		'desc'  => 'مسدود کردن کامل ربات‌های شناخته‌شده AI در robots.txt مجازی سایت.',
	],
];
?>
<?php if ( '' !== $generated_webhook_secret ) : ?>
	<div class="notice notice-warning" style="max-width: 1020px; padding: 12px 16px; margin-top: 14px;">
		<p><strong>کلید امضای وب‌هوک (<code>HMAC-SHA256</code> — فقط همین یک‌بار نمایش داده می‌شود):</strong></p>
		<p>
			<input type="text" readonly value="<?php echo esc_attr( $generated_webhook_secret ); ?>" class="large-text code" onclick="this.select();" dir="ltr" />
		</p>
		<p class="description">این کلید را در سرویس گیرنده وب‌هوک برای راستی‌آزمایی هدر <code>X-WP-SEO-MCP-Signature</code> ذخیره کنید.</p>
	</div>
<?php endif; ?>

<?php
$lic_state  = \WP_SEO_MCP\Security\License_Manager::get_state();
$lic_status = \WP_SEO_MCP\Security\License_Manager::get_effective_status();
$lic_badges = [
	'active'            => [ 'label' => 'Active (Offline Ed25519)', 'color' => '#00a32a' ],
	'local_dev'         => [ 'label' => 'Local Dev', 'color' => '#2271b1' ],
	'domain_mismatch'   => [ 'label' => 'Domain Mismatch', 'color' => '#d63638' ],
	'expired'           => [ 'label' => 'Expired', 'color' => '#d63638' ],
	'invalid_signature' => [ 'label' => 'Invalid Signature', 'color' => '#d63638' ],
	'inactive'          => [ 'label' => 'Inactive', 'color' => '#646970' ],
];
$lic_badge   = $lic_badges[ $lic_status ] ?? [ 'label' => ucfirst( $lic_status ), 'color' => '#646970' ];
$lic_domains = isset( $lic_state['domains'] ) && is_array( $lic_state['domains'] ) ? $lic_state['domains'] : [];
?>
<div class="card" style="max-width: 1020px; margin-top: 16px;">
	<h2>لایسنس آفلاین (Offline Signed License)</h2>
	<p>
		وضعیت فعلی:
		<span style="display:inline-block;padding:2px 8px;border-radius:4px;color:#fff;font-weight:600;background:<?php echo esc_attr( $lic_badge['color'] ); ?>;">
			<?php echo esc_html( $lic_badge['label'] ); ?>
		</span>
		<?php if ( ! empty( $lic_state['plan'] ) ) : ?>
			&nbsp;|&nbsp; پلن: <code dir="ltr"><?php echo esc_html( strtoupper( (string) $lic_state['plan'] ) ); ?></code>
		<?php endif; ?>
		<?php if ( ! empty( $lic_state['key_masked'] ) ) : ?>
			&nbsp;|&nbsp; کلید: <code dir="ltr"><?php echo esc_html( (string) $lic_state['key_masked'] ); ?></code>
		<?php endif; ?>
		<?php if ( ! empty( $lic_domains ) ) : ?>
			&nbsp;|&nbsp; دامنه‌های مجاز: <code dir="ltr"><?php echo esc_html( implode( ', ', $lic_domains ) ); ?></code>
		<?php endif; ?>
		<?php if ( ! empty( $lic_state['license_id'] ) ) : ?>
			&nbsp;|&nbsp; انقضا: <code dir="ltr"><?php echo esc_html( '' !== (string) ( $lic_state['expires_at'] ?? '' ) ? (string) $lic_state['expires_at'] : 'Lifetime' ); ?></code>
		<?php endif; ?>
	</p>

	<?php if ( in_array( $lic_status, [ 'inactive', 'domain_mismatch', 'expired', 'invalid_signature' ], true ) ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:8px;">
			<?php wp_nonce_field( 'wp_seo_mcp_license_nonce' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_activate_license" />
			<input type="text" name="license_key" value="" class="large-text code" dir="ltr" placeholder="کلید لایسنس امضاشده (WSM1.…) را وارد کنید" required style="max-width:560px;" />
			<button type="submit" class="button button-primary">Activate</button>
		</form>
	<?php endif; ?>

	<?php if ( ! empty( $lic_state['key_envelope'] ) ) : ?>
		<div style="display:flex;gap:8px;align-items:center;margin-top:10px;">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wp_seo_mcp_license_nonce' ); ?>
				<input type="hidden" name="action" value="wp_seo_mcp_recheck_license" />
				<button type="submit" class="button">Re-verify Signature</button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wp_seo_mcp_license_nonce' ); ?>
				<input type="hidden" name="action" value="wp_seo_mcp_deactivate_license" />
				<button type="submit" class="button button-link-delete">Deactivate This Site</button>
			</form>
		</div>
	<?php endif; ?>
</div>

<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width: 1020px; margin-top: 16px;">
	<?php wp_nonce_field( 'wp_seo_mcp_save_settings' ); ?>
	<input type="hidden" name="action" value="wp_seo_mcp_save_settings" />
	<input type="hidden" name="form_scope" value="<?php echo $is_dev ? 'developer' : 'simple'; ?>" />

	<div class="card">
		<h2>تنظیمات اصلی و سطح استقلال هوش مصنوعی</h2>
		<table class="form-table">
			<tr>
				<th scope="row">
					فعال‌سازی ارتباط هوش مصنوعی
					<span class="wsmcp-tip" title="در صورت خاموش بودن این گزینه، هیچ ابزار هوش مصنوعی‌ای به سایت متصل نخواهد شد (کلید قطع اضطراری).">؟</span>
				</th>
				<td>
					<label>
						<input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?> />
						اجازه اتصال هوش مصنوعی به این سایت
					</label>
				</td>
			</tr>

			<tr>
				<th scope="row">
					دوست دارید هوش مصنوعی چقدر مستقل عمل کند؟
					<span class="wsmcp-tip" title="کنترل میزان اختیار هوش مصنوعی هنگام پیشنهاد یا اعمال تغییرات سئو.">؟</span>
				</th>
				<td>
					<div class="wsmcp-choice-grid">
						<?php foreach ( $autonomy_cards as $m_key => $m_info ) : ?>
							<label class="wsmcp-choice-card">
								<input type="radio" name="execution_mode" value="<?php echo esc_attr( $m_key ); ?>" <?php checked( (string) $settings['execution_mode'], $m_key ); ?> />
								<span class="wsmcp-choice-title">
									<?php echo esc_html( $m_info['title'] ); ?>
									<?php if ( '' !== $m_info['badge'] ) : ?>
										<span class="wsmcp-rec-tag"><?php echo esc_html( $m_info['badge'] ); ?></span>
									<?php endif; ?>
								</span>
								<span class="wsmcp-choice-desc"><?php echo esc_html( $m_info['desc'] ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
				</td>
			</tr>

			<tr>
				<th scope="row">
					محدوده محتوای مجاز
					<span class="wsmcp-tip" title="فقط انواع محتوای انتخاب‌شده برای هوش مصنوعی قابل مشاهده و بهینه‌سازی هستند.">؟</span>
				</th>
				<td>
					<?php foreach ( $public_types as $type_obj ) : ?>
						<label style="display: inline-block; margin-left: 16px;">
							<input type="checkbox" name="allowed_post_types[]" value="<?php echo esc_attr( $type_obj->name ); ?>"
								<?php checked( in_array( $type_obj->name, (array) $settings['allowed_post_types'], true ) ); ?> />
							<?php echo esc_html( $type_obj->labels->name ); ?>
							<?php if ( $is_dev ) : ?>
								<small>(<code><?php echo esc_html( $type_obj->name ); ?></code>)</small>
							<?php endif; ?>
						</label>
					<?php endforeach; ?>
					<?php if ( ! empty( $structural_types ) && is_array( $structural_types ) ) : ?>
						<div class="wsmcp-subbox" style="margin-top: 10px; border-right: 3px solid #dba617;">
							<strong>بلوک‌های ساختاری قالب (اختیاری / Opt-in — مانند فوتر و هدر):</strong>
							<span class="description" style="display: block; margin: 4px 0 8px;">
								فعال‌سازی این موارد به هوش مصنوعی اجازه بررسی و ویرایش بلوک‌های سراسری سایت (مثلاً <code>cms_block</code> وودمارت) را می‌دهد. در حالت پیش‌فرض غیرفعال است.
							</span>
							<?php foreach ( $structural_types as $stype_obj ) : ?>
								<?php
								$stype_label = ( isset( $stype_obj->labels ) && isset( $stype_obj->labels->name ) && '' !== (string) $stype_obj->labels->name )
									? (string) $stype_obj->labels->name
									: (string) $stype_obj->name;
								?>
								<label style="display: inline-block; margin-left: 16px;">
									<input type="checkbox" name="allowed_post_types[]" value="<?php echo esc_attr( (string) $stype_obj->name ); ?>"
										<?php checked( in_array( (string) $stype_obj->name, (array) $settings['allowed_post_types'], true ) ); ?> />
									<?php echo esc_html( $stype_label ); ?>
									<small>(<code><?php echo esc_html( (string) $stype_obj->name ); ?></code> — Opt-in)</small>
								</label>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				</td>
			</tr>

			<tr>
				<th scope="row">
					هدف اصلی شما از افزونه چیست؟
					<span class="wsmcp-tip" title="فقط ابزارهای مرتبط با این هدف به هوش مصنوعی معرفی می‌شوند تا سرعت پاسخ بیشتر و مصرف توکن کمتر شود.">؟</span>
				</th>
				<td>
					<div class="wsmcp-choice-grid">
						<?php foreach ( $goal_cards as $p_key => $p_info ) : ?>
							<label class="wsmcp-choice-card">
								<input type="radio" name="tool_profile" value="<?php echo esc_attr( $p_key ); ?>" <?php checked( $tool_profile, $p_key ); ?> />
								<span class="wsmcp-choice-title">
									<?php echo esc_html( $p_info['title'] ); ?>
									<?php if ( $is_dev ) : ?>
										<small><code><?php echo esc_html( $p_key ); ?></code></small>
									<?php endif; ?>
								</span>
								<span class="wsmcp-choice-desc"><?php echo esc_html( $p_info['desc'] ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="description" style="margin-top: 6px;">ابزارهای ووکامرس تنها زمانی فعال می‌شوند که افزونه WooCommerce روی سایت فعال باشد.</p>
				</td>
			</tr>

			<tr>
				<th scope="row">
					<label for="bound_user_id">حساب کاربری مجری تغییرات</label>
					<span class="wsmcp-tip" title="تمامی تغییرات و ویرایش‌ها با مجوز و نام این حساب وردپرس در سیستم ثبت می‌شوند.">؟</span>
				</th>
				<td>
					<select name="bound_user_id" id="bound_user_id">
						<option value="0">— انتخاب کنید —</option>
						<?php foreach ( $users as $user ) : ?>
							<option value="<?php echo esc_attr( (string) $user->ID ); ?>" <?php selected( (int) $settings['bound_user_id'], (int) $user->ID ); ?>>
								<?php echo esc_html( $user->display_name . ' (' . $user->user_login . ')' ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="description">طبق اصل <strong>حداقل دسترسی</strong>، برای کارهای محتوایی یک حساب با نقش <strong>ویرایشگر (Editor)</strong> کافی است؛ فقط ابزارهای فنی مثل ریدایرکت و Robots نیاز به مدیرکل دارند.</p>
				</td>
			</tr>
		</table>
	</div>

	<?php if ( $is_dev ) : ?>
		<div class="card" style="margin-top: 16px;">
			<h2>ماژول هوش عملکرد و پایش (Opt-In Performance &amp; Telemetry) <span class="wsmcp-dev-badge">توسعه‌دهنده</span></h2>
			<p class="description" style="margin-bottom: 10px;">تمام قابلیت‌های عملکردی به‌صورت پیش‌فرض خاموش هستند و هنگام غیرفعال بودن، سربار فرانت‌اند صفر است.</p>
			<table class="form-table">
				<tr>
					<th scope="row">قابلیت‌های اختیاری (Opt-In)</th>
					<td>
						<label style="display: block; margin-bottom: 8px;">
							<input type="checkbox" name="enable_performance_module" value="1" <?php checked( ! empty( $settings['enable_performance_module'] ) ); ?> />
							فعال‌سازی ماژول هوش عملکرد (<code>enable_performance_module</code> — هوک‌های بهینه‌سازی امن و کش‌بـریج)
						</label>
						<label style="display: block; margin-bottom: 8px;">
							<input type="checkbox" name="enable_zero_result_search_telemetry" value="1" <?php checked( ! empty( $settings['enable_zero_result_search_telemetry'] ) ); ?> />
							ثبت جست‌وجوهای بدون نتیجه داخلی (<code>enable_zero_result_search_telemetry</code> — بدون PII و با محدودیت نرخ)
						</label>
						<label style="display: block;">
							<input type="checkbox" name="enable_scheduled_dual_watchdog" value="1" <?php checked( ! empty( $settings['enable_scheduled_dual_watchdog'] ) ); ?> />
							اجرای روزانه خودکار پایش دوگانه (<code>enable_scheduled_dual_watchdog</code> — ثبت اسنپ‌شات و هشدار وب‌هوک)
						</label>
					</td>
				</tr>
			</table>
		</div>

		<div class="card" style="margin-top: 16px;">
			<h2>تنظیمات پیشرفته، امنیت، فیلتر ابزارها و AEO <span class="wsmcp-dev-badge">توسعه‌دهنده</span></h2>
			<table class="form-table">
				<tr>
					<th scope="row">حفاظت امنیتی و پروکسی</th>
					<td>
						<label style="display: block; margin-bottom: 8px;">
							<input type="checkbox" name="protect_page_builders" value="1" <?php checked( ! empty( $settings['protect_page_builders'] ) ); ?> />
							قفل کردن ویرایش مستقیم محتوای صفحات ساخته‌شده با صفحه‌سازها
						</label>
						<label style="display: block; margin-bottom: 8px;">
							<input type="checkbox" name="allow_private_posts" value="1" <?php checked( ! empty( $settings['allow_private_posts'] ) ); ?> />
							اجازه دسترسی به نوشته‌های خصوصی (Private)
						</label>
						<label style="display: block;">
							<input type="checkbox" name="trust_proxy_headers" value="1" <?php checked( ! empty( $settings['trust_proxy_headers'] ) ); ?> />
							اعتماد به هدرهای پروکسی معکوس (<code>X-Forwarded-Proto</code> / <code>CF-Visitor</code>) — <em>فقط اگر پشت Cloudflare یا Load Balancer معتبر هستید فعال کنید</em>
						</label>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="allowed_tools">فیلتر دستی ابزارها (Allow / Deny)</label></th>
					<td>
						<label for="allowed_tools" style="display: block; font-weight: 600; margin-bottom: 4px;">لیست سفید ابزارهای مجاز (<code>allowed_tools</code> — اختیاری):</label>
						<textarea name="allowed_tools" id="allowed_tools" rows="2" class="large-text code" dir="ltr" placeholder="خالی = تابع پروفایل بالا؛ یا نام ابزارها با کاما یا خط جدید"><?php echo esc_textarea( implode( ', ', $cur_allowed_tools ) ); ?></textarea>

						<label for="disabled_tools" style="display: block; font-weight: 600; margin: 10px 0 4px;">لیست سیاه ابزارهای غیرفعال (<code>disabled_tools</code> — اختیاری):</label>
						<textarea name="disabled_tools" id="disabled_tools" rows="2" class="large-text code" dir="ltr" placeholder="مثلاً: manage_404_and_redirects, edit_elementor_text"><?php echo esc_textarea( implode( ', ', $cur_disabled_tools ) ); ?></textarea>

						<?php if ( ! empty( $registered_tool_names ) ) : ?>
							<p class="description">ابزارهای فعال فعلی: <code dir="ltr"><?php echo esc_html( implode( ', ', $registered_tool_names ) ); ?></code></p>
						<?php endif; ?>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="allowed_cors_origins">Originهای مجاز CORS</label></th>
					<td>
						<textarea name="allowed_cors_origins" id="allowed_cors_origins" rows="3" class="large-text code" dir="ltr" placeholder="https://claude.ai&#10;https://gemini.google.com"><?php echo esc_textarea( implode( "\n", $cors_origins ) ); ?></textarea>
						<p class="description">هر Origin در یک خط (مثال: <code>https://claude.ai</code>). خالی گذاشتن به معنای اجازه مرورگری به همه دامنه‌ها (<code>*</code>) است. <em>توجه: CORS صرفاً یک سیاست مرورگری است و جایگزین احراز هویت با توکن یا OAuth نیست.</em></p>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="allowed_custom_meta_keys">کلیدهای مجاز متای سفارشی / ACF (<code>allowed_custom_meta_keys</code>)</label></th>
					<td>
						<?php $custom_meta_keys = \WP_SEO_MCP\Tools\Tool_Site_Meta_Text::sanitize_meta_key_allowlist( $settings['allowed_custom_meta_keys'] ?? [] ); ?>
						<textarea name="allowed_custom_meta_keys" id="allowed_custom_meta_keys" rows="3" class="large-text code" dir="ltr" placeholder="hero_subtitle&#10;cta_button_label"><?php echo esc_textarea( implode( "\n", $custom_meta_keys ) ); ?></textarea>
						<p class="description">هر کلید متای سفارشی یا ACF در یک خط (یا با کاما). کلیدهای شروع‌شده با <code>_</code> و پیشوندهای افزونه‌های سئو/المنتور به صورت خودکار مسدود می‌شوند.</p>
					</td>
				</tr>

				<tr>
					<th scope="row">بسته AEO/GEO و IndexNow (اختیاری / Opt-in)</th>
					<td>
						<label style="display:block;margin-bottom:6px;">
							<input type="checkbox" name="enable_ai_markdown_delivery" value="1" <?php checked( ! empty( $settings['enable_ai_markdown_delivery'] ) ); ?> />
							فعال‌سازی تحویل محتوای بهینه برای AI (<code>Accept: text/markdown</code>، <code>?format=md</code>، <code>/llms-full.txt</code> و <code>/schemamap.xml</code>)
						</label>
						<label style="display:block;margin-bottom:6px;">
							<input type="checkbox" name="enable_ai_bot_telemetry" value="1" <?php checked( ! empty( $settings['enable_ai_bot_telemetry'] ) ); ?> />
							فعال‌سازی تله‌متری سبک ربات‌ها و ارجاعات AI (جدول روزانه <code>seo_mcp_bot_hits</code>؛ صفر کوئری روی بازدید عادی)
						</label>
						<label style="display:block;margin-bottom:6px;">
							<input type="checkbox" name="enable_indexnow" value="1" <?php checked( ! empty( $settings['enable_indexnow'] ) ); ?> />
							فعال‌سازی پینگ کنترل‌شده IndexNow پس از اعمال تغییرات سئو
						</label>
						<input type="text" name="indexnow_key" id="indexnow_key" value="<?php echo esc_attr( (string) ( $settings['indexnow_key'] ?? '' ) ); ?>" class="regular-text code" dir="ltr" placeholder="کلید IndexNow (در صورت خالی بودن خودکار ساخته می‌شود)" />
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="rate_limit_per_min">محدودیت نرخ درخواست (در دقیقه)</label></th>
					<td>
						<input type="number" name="rate_limit_per_min" id="rate_limit_per_min" min="5" max="300"
							value="<?php echo esc_attr( (string) $settings['rate_limit_per_min'] ); ?>" class="small-text" />
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="log_retention_days">مدت نگهداری لاگ‌های تاریخچه (روز)</label></th>
					<td>
						<input type="number" name="log_retention_days" id="log_retention_days" min="1" max="365"
							value="<?php echo esc_attr( (string) $retention_days ); ?>" class="small-text" />
						<p class="description">پیش‌فرض ۹۰ روز (فقط روی لاگ‌های نهایی‌شده هنگام پاکسازی اعمال می‌شود؛ صف انتظار هرگز حذف نمی‌شود).</p>
					</td>
				</tr>
			</table>
		</div>
	<?php else : ?>
		<div class="wsmcp-subbox" style="margin-top: 16px;">
			تنظیمات زیرساختی (CORS، پروکسی کلودفلر، Rate Limit، فیلتر دستی ابزارها، وب‌هوک‌ها و بسته IndexNow/AEO) با مقادیر ایمن حفظ می‌شوند. برای ویرایش آن‌ها از نوار بالای صفحه روی <strong>«توسعه‌دهنده»</strong> کلیک کنید.
		</div>
	<?php endif; ?>

	<p style="margin-top: 14px;">
		<?php submit_button( 'ذخیره تنظیمات اصلی', 'primary', 'submit', false ); ?>
	</p>
</form>

<!-- کارت مدیریت سیاست خزنده‌های هوش مصنوعی (به زبان ساده + مسیرهای مسدود در حالت توسعه‌دهنده) -->
<div class="card" style="margin-top: 18px;">
	<h2>کنترل دسترسی ربات‌های هوش مصنوعی (AI Crawlers)</h2>
	<p class="description" style="margin-bottom: 12px;">تعیین کنید موتورهای جست‌وجوی AI و ربات‌های آموزش مدل‌ها چه دسترسی‌ای به محتوای سایت شما در <code>robots.txt</code> داشته باشند (بدون دست‌کاری فایل فیزیکی سرور).</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'wp_seo_mcp_save_crawler_policy' ); ?>
		<input type="hidden" name="action" value="wp_seo_mcp_save_crawler_policy" />

		<div class="wsmcp-choice-grid">
			<?php foreach ( $crawler_cards as $ck => $c_info ) : ?>
				<label class="wsmcp-choice-card">
					<input type="radio" name="crawler_policy_profile" value="<?php echo esc_attr( $ck ); ?>" <?php checked( $cur_crawler_profile, $ck ); ?> />
					<span class="wsmcp-choice-title">
						<?php echo esc_html( $c_info['title'] ); ?>
						<?php if ( ! empty( $c_info['badge'] ) ) : ?>
							<span class="wsmcp-rec-tag"><?php echo esc_html( $c_info['badge'] ); ?></span>
						<?php endif; ?>
					</span>
					<span class="wsmcp-choice-desc"><?php echo esc_html( $c_info['desc'] ); ?></span>
				</label>
			<?php endforeach; ?>
		</div>

		<?php if ( $is_dev ) : ?>
			<div style="margin-top: 12px;">
				<label for="crawler_disallow_paths" style="display: block; font-weight: 600; margin-bottom: 4px;">مسیرهای مستثنا برای ربات‌های مجاز (هر مسیر در یک خط، شروع با <code>/</code>):</label>
				<textarea name="crawler_disallow_paths" id="crawler_disallow_paths" rows="2" class="large-text code" dir="ltr" placeholder="/members/&#10;/private/"><?php echo esc_textarea( implode( "\n", $cur_disallow_paths ) ); ?></textarea>
			</div>
		<?php else : ?>
			<input type="hidden" name="crawler_disallow_paths" value="<?php echo esc_attr( implode( "\n", $cur_disallow_paths ) ); ?>" />
		<?php endif; ?>

		<p style="margin-top: 12px;">
			<?php submit_button( 'ذخیره سیاست خزنده‌های AI', 'secondary', 'submit', false ); ?>
		</p>
	</form>
</div>

<?php
$wsmcp_perf_tweaks = class_exists( \WP_SEO_MCP\Performance\Perf_Runtime_Tweaks::class )
	? \WP_SEO_MCP\Performance\Perf_Runtime_Tweaks::get_tweaks()
	: [];
$wsmcp_kill_active  = ! empty( $wsmcp_perf_tweaks['kill_switch'] );
$wsmcp_const_safe   = defined( 'WP_SEO_MCP_SAFE_MODE' ) && WP_SEO_MCP_SAFE_MODE;
$wsmcp_psi_status   = class_exists( \WP_SEO_MCP\Tools\Tool_CWV::class )
	? \WP_SEO_MCP\Tools\Tool_CWV::get_api_key_status()
	: [ 'configured' => false ];
$wsmcp_cf_status    = class_exists( \WP_SEO_MCP\Performance\Cloudflare_BYOK_Client::class )
	? \WP_SEO_MCP\Performance\Cloudflare_BYOK_Client::get_status()
	: [ 'configured' => false, 'enabled' => false, 'zone_id_masked' => '' ];
?>
<div class="card" style="margin-top: 18px;">
	<h2>کلید اضطراری عملکرد (Emergency Performance Kill-Switch)</h2>
	<p>
		وضعیت فعلی:
		<?php if ( $wsmcp_const_safe || $wsmcp_kill_active ) : ?>
			<strong style="color: #b32d2e;">حالت امن فعال (تغییرات زمان اجرا متوقف است)</strong>
		<?php else : ?>
			<strong style="color: #008a20;">عادی (غیرفعال)</strong>
		<?php endif; ?>
	</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'wp_seo_mcp_toggle_perf_kill_switch' ); ?>
		<input type="hidden" name="action" value="wp_seo_mcp_toggle_perf_kill_switch" />
		<?php if ( $wsmcp_kill_active ) : ?>
			<input type="hidden" name="kill_switch_action" value="deactivate" />
			<button type="submit" class="button button-secondary">غیرفعال‌سازی Kill-Switch و بازگشت به حالت عادی</button>
		<?php else : ?>
			<input type="hidden" name="kill_switch_action" value="activate" />
			<button type="submit" class="button button-secondary">فعال‌سازی فوری Kill-Switch (توقف همه هوک‌های عملکرد)</button>
		<?php endif; ?>
	</form>
</div>

<div class="card" style="margin-top: 18px;">
	<h2>کلیدهای BYOK عملکرد و کش (PSI / CrUX و Cloudflare)</h2>
	<p class="description">تمام کلیدها با <code>Secret_Vault</code> رمزنگاری می‌شوند و هرگز در خروجی صفحه نمایش داده نمی‌شوند.</p>

	<div class="wsmcp-subbox" style="margin-top: 12px;">
		<h3 style="margin-top: 0;">Google PageSpeed Insights / CrUX API Key</h3>
		<p>
			وضعیت:
			<?php if ( ! empty( $wsmcp_psi_status['configured'] ) ) : ?>
				<strong style="color: #008a20;">پیکربندی‌شده</strong>
			<?php else : ?>
				<span style="color: #646970;">پیکربندی‌نشده</span>
			<?php endif; ?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
			<?php wp_nonce_field( 'wp_seo_mcp_save_psi_key' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_save_psi_key" />
			<input type="password" name="psi_api_key" value="" class="regular-text code" dir="ltr" placeholder="AIza..." autocomplete="off" required />
			<button type="submit" class="button button-primary">ذخیره کلید PSI/CrUX</button>
		</form>
		<?php if ( ! empty( $wsmcp_psi_status['configured'] ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top: 8px;">
				<?php wp_nonce_field( 'wp_seo_mcp_delete_psi_key' ); ?>
				<input type="hidden" name="action" value="wp_seo_mcp_delete_psi_key" />
				<button type="submit" class="button button-small button-link-delete" onclick="return confirm('کلید PSI/CrUX حذف شود؟');">حذف کلید PSI/CrUX</button>
			</form>
		<?php endif; ?>
	</div>

	<div class="wsmcp-subbox" style="margin-top: 12px;">
		<h3 style="margin-top: 0;">Cloudflare Edge Cache BYOK</h3>
		<p>
			وضعیت:
			<?php if ( ! empty( $wsmcp_cf_status['configured'] ) ) : ?>
				<strong style="color: #008a20;">متصل</strong>
				<?php if ( ! empty( $wsmcp_cf_status['zone_id_masked'] ) ) : ?>
					(Zone: <code dir="ltr"><?php echo esc_html( (string) $wsmcp_cf_status['zone_id_masked'] ); ?></code>)
				<?php endif; ?>
			<?php else : ?>
				<span style="color: #646970;">پیکربندی‌نشده</span>
			<?php endif; ?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
			<?php wp_nonce_field( 'wp_seo_mcp_save_cloudflare' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_save_cloudflare" />
			<input type="password" name="cf_api_token" value="" class="regular-text code" dir="ltr" placeholder="Cloudflare API Token" autocomplete="off" required />
			<input type="text" name="cf_zone_id" value="" class="regular-text code" dir="ltr" placeholder="Zone ID (32-char hex)" autocomplete="off" required />
			<button type="submit" class="button button-primary">ذخیره اعتبارنامه Cloudflare</button>
		</form>
		<?php if ( ! empty( $wsmcp_cf_status['configured'] ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top: 8px;">
				<?php wp_nonce_field( 'wp_seo_mcp_delete_cloudflare' ); ?>
				<input type="hidden" name="action" value="wp_seo_mcp_delete_cloudflare" />
				<button type="submit" class="button button-small button-link-delete" onclick="return confirm('اعتبارنامه Cloudflare حذف شود؟');">حذف اعتبارنامه Cloudflare</button>
			</form>
		<?php endif; ?>
	</div>
</div>

<?php if ( $is_dev ) : ?>
	<div class="card" style="margin-top: 18px;">
		<h2>مدیریت وب‌هوک‌های فدراسیون آژانسی (HMAC-SHA256 Webhooks) <span class="wsmcp-dev-badge">توسعه‌دهنده</span></h2>
		<p class="description" style="margin-bottom: 12px;">ارسال آنی و امضاشده رویدادهای سئو (تغییرات، ناهنجاری‌های GSC و خطای راستی‌آزمایی) به سرور آژانس یا Agency Hub با گارد کامل SSRF.</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wsmcp-subbox">
			<?php wp_nonce_field( 'wp_seo_mcp_register_webhook' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_register_webhook" />
			<table class="form-table" style="margin-top: 0;">
				<tr>
					<th scope="row"><label for="webhook_label">نام نمایشی</label></th>
					<td><input type="text" name="webhook_label" id="webhook_label" class="regular-text" placeholder="مثلاً: Agency Hub Production" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="webhook_url">نشانی HTTPS مقصد</label></th>
					<td><input type="url" name="webhook_url" id="webhook_url" class="large-text code" dir="ltr" placeholder="https://hub.agency.com/webhooks/wp-seo-mcp" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="webhook_agency_id">شناسه آژانس (اختیاری)</label></th>
					<td><input type="text" name="webhook_agency_id" id="webhook_agency_id" class="regular-text code" dir="ltr" placeholder="agency_main" /></td>
				</tr>
				<tr>
					<th scope="row">رویدادهای مشترک</th>
					<td>
						<?php foreach ( Webhook_Dispatcher::ALLOWED_EVENTS as $wev ) : ?>
							<?php if ( 'webhook.test' === $wev ) { continue; } ?>
							<label style="display: inline-block; margin-left: 14px; margin-bottom: 4px;">
								<input type="checkbox" name="webhook_events[]" value="<?php echo esc_attr( $wev ); ?>"
									<?php checked( in_array( $wev, [ 'mutation.applied', 'mutation.verification_mismatch', 'anomaly.detected' ], true ) ); ?> />
								<code><?php echo esc_html( $wev ); ?></code>
							</label>
						<?php endforeach; ?>
					</td>
				</tr>
			</table>
			<?php submit_button( 'ثبت وب‌هوک جدید', 'secondary', 'submit', false ); ?>
		</form>

		<?php if ( ! empty( $webhooks_list ) ) : ?>
			<table class="widefat fixed striped">
				<thead>
					<tr>
						<th>نام / شناسه</th>
						<th>نشانی مقصد</th>
						<th>رویدادها</th>
						<th style="width: 110px;">وضعیت</th>
						<th style="width: 170px;">عملیات</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $webhooks_list as $wh ) : ?>
						<?php $wh_id = (string) ( $wh['id'] ?? '' ); ?>
						<tr>
							<td>
								<strong><?php echo esc_html( (string) ( $wh['label'] ?? '' ) ); ?></strong>
								<br><small><code><?php echo esc_html( $wh_id ); ?></code></small>
							</td>
							<td><small dir="ltr"><?php echo esc_html( (string) ( $wh['url'] ?? '' ) ); ?></small></td>
							<td>
								<?php foreach ( (array) ( $wh['events'] ?? [] ) as $ev ) : ?>
									<span class="mcp-scope-pill"><?php echo esc_html( (string) $ev ); ?></span>
								<?php endforeach; ?>
							</td>
							<td>
								<?php if ( ! empty( $wh['auto_paused'] ) ) : ?>
									<strong style="color: #b32d2e;">متوقف‌شده</strong>
								<?php else : ?>
									<strong style="color: #008a20;">فعال</strong>
								<?php endif; ?>
							</td>
							<td>
								<div style="display: flex; gap: 6px; flex-wrap: wrap;">
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<?php wp_nonce_field( 'wp_seo_mcp_ping_webhook_' . $wh_id ); ?>
										<input type="hidden" name="action" value="wp_seo_mcp_ping_webhook" />
										<input type="hidden" name="webhook_id" value="<?php echo esc_attr( $wh_id ); ?>" />
										<button type="submit" class="button button-small button-secondary">تست پینگ</button>
									</form>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<?php wp_nonce_field( 'wp_seo_mcp_delete_webhook_' . $wh_id ); ?>
										<input type="hidden" name="action" value="wp_seo_mcp_delete_webhook" />
										<input type="hidden" name="webhook_id" value="<?php echo esc_attr( $wh_id ); ?>" />
										<button type="submit" class="button button-small button-link-delete" onclick="return confirm('این وب‌هوک برای همیشه حذف شود؟');">حذف</button>
									</form>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p class="description">هنوز هیچ وب‌هوکی ثبت نشده است.</p>
		<?php endif; ?>
	</div>
<?php endif; ?>
