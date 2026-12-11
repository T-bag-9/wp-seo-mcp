<?php
declare(strict_types=1);
/**
 * تب ۲: اتصال هوش مصنوعی (Connect AI & Google Search Console) + OAuth/Tokens در حالت توسعه‌دهنده.
 */

use WP_SEO_MCP\Security\Auth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$gsc_conn = is_array( $gsc_sync_status['connection'] ?? null ) ? $gsc_sync_status['connection'] : [];
$gsc_src  = (string) ( $gsc_conn['source'] ?? 'none' );
?>
<div class="card" style="margin-top: 16px;">
	<h2>نشانی اتصال هوش مصنوعی به سایت شما</h2>
	<p class="description">این آدرس را در Gemini Developer Mode یا Claude وارد کنید تا بدون نیاز به ساخت دستی کلید، از طریق ورود امن وردپرس متصل شوید:</p>
	<div style="display: flex; gap: 8px; align-items: center; margin-top: 10px; flex-wrap: wrap;">
		<input type="text" id="wsmcp-endpoint-copy" readonly value="<?php echo esc_attr( $endpoint_url ); ?>" class="large-text code" dir="ltr" style="max-width: 640px;" onclick="this.select();" />
		<button type="button" class="button button-primary"
			onclick="var el=document.getElementById('wsmcp-endpoint-copy'); if(navigator.clipboard){navigator.clipboard.writeText(el.value);} else {el.select();document.execCommand('copy');}">
			کپی نشانی اتصال
		</button>
	</div>
</div>

<?php if ( ! empty( $client_configs ) ) : ?>
	<div class="card" style="margin-top: 16px;">
		<h2>اتصال تک‌کلیکی کلاینت‌ها (JSON Config Snippets)</h2>
		<div class="wsmcp-grid-3">
			<?php foreach ( $client_configs as $cfg_key => $cfg ) : ?>
				<div class="wsmcp-subbox" style="margin: 0;">
					<strong><?php echo esc_html( (string) ( $cfg['title'] ?? $cfg_key ) ); ?></strong>
					<p class="description" style="margin: 4px 0 8px;"><?php echo esc_html( (string) ( $cfg['hint'] ?? '' ) ); ?></p>
					<textarea id="wsmcp-cfg-<?php echo esc_attr( (string) $cfg_key ); ?>" rows="7" readonly class="large-text code" dir="ltr" onclick="this.select();"><?php echo esc_textarea( (string) ( $cfg['json'] ?? '' ) ); ?></textarea>
					<button type="button" class="button button-secondary button-small" style="margin-top: 6px;"
						onclick="var el=document.getElementById('wsmcp-cfg-<?php echo esc_attr( (string) $cfg_key ); ?>'); if(navigator.clipboard){navigator.clipboard.writeText(el.value);} else {el.select();document.execCommand('copy');}">
						کپی تنظیمات
					</button>
				</div>
			<?php endforeach; ?>
		</div>
	</div>
<?php endif; ?>

<div class="card" style="margin-top: 16px;">
	<h2>اتصال Google Search Console (راهنمای ۳ مرحله‌ای امن)</h2>
	<ol class="wsmcp-step-list">
		<li>
			<strong>۱. ساخت کلید سرویس در Google Cloud</strong>
			در پروژه Google Cloud خود، API سرچ کنسول را فعال کرده و یک فایل کلید <code>Service Account JSON</code> دانلود کنید.
		</li>
		<li>
			<strong>۲. افزودن ایمیل سرویس به Search Console</strong>
			ایمیل داخل فایل JSON (مثل <code>seo@project.iam.gserviceaccount.com</code>) را در تنظیمات Search Console با دسترسی <strong>Full</strong> یا <strong>Restricted</strong> اضافه کنید.
		</li>
		<li>
			<strong>۳. ثبت رمزنگاری‌شده در سایت</strong>
			نشانی Property را وارد کرده و فایل JSON را اینجا بارگذاری کنید. کلید خصوصی به‌صورت رمزنگاری‌شده ذخیره می‌شود و هرگز نمایش داده نمی‌شود.
		</li>
	</ol>
	<?php if ( 'wp_config' === $gsc_src ) : ?>
		<p style="color: #008a20; font-weight: 600;">متصل از طریق ثابت‌های <code>wp-config.php</code></p>
		<p>
			Property: <code><?php echo esc_html( (string) ( $gsc_conn['site_url'] ?? '' ) ); ?></code>
			<?php if ( ! empty( $gsc_conn['client_email'] ) ) : ?>
				| ایمیل سرویس: <code><?php echo esc_html( (string) $gsc_conn['client_email'] ); ?></code>
			<?php endif; ?>
		</p>
	<?php else : ?>
		<?php if ( ! empty( $gsc_conn['decryption_error'] ) ) : ?>
			<div class="notice notice-error inline" style="margin: 10px 0; padding: 8px 12px;">
				<p>
					<strong>خطای رمزگشایی اعتبارنامه GSC:</strong>
					<?php echo esc_html( (string) ( $gsc_conn['error_message'] ?? 'کلید رمزنگاری وردپرس (Salts) تغییر کرده یا داده قابل رمزگشایی نیست.' ) ); ?>
					<?php if ( ! empty( $gsc_conn['error_code'] ) ) : ?>
						(<code><?php echo esc_html( (string) $gsc_conn['error_code'] ); ?></code>)
					<?php endif; ?>
					— لطفاً فایل Service Account JSON را دوباره ذخیره کنید.
				</p>
			</div>
			<?php if ( 'encrypted_option' === $gsc_src ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom: 12px;">
					<?php wp_nonce_field( 'wp_seo_mcp_delete_gsc' ); ?>
					<input type="hidden" name="action" value="wp_seo_mcp_delete_gsc" />
					<button type="submit" class="button button-link-delete" onclick="return confirm('اعتبارنامه خراب GSC حذف شود؟');">حذف اعتبارنامه خراب</button>
				</form>
			<?php endif; ?>
		<?php elseif ( ! empty( $gsc_conn['configured'] ) ) : ?>
			<p style="color: #008a20; font-weight: 600;">متصل (رمزنگاری‌شده با <code><?php echo esc_html( (string) ( $gsc_conn['cipher'] ?? '' ) ); ?></code>)</p>
			<p>
				Property: <code><?php echo esc_html( (string) ( $gsc_conn['site_url'] ?? '' ) ); ?></code>
				| ایمیل سرویس: <code><?php echo esc_html( (string) ( $gsc_conn['client_email'] ?? '' ) ); ?></code>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom: 12px;">
				<?php wp_nonce_field( 'wp_seo_mcp_delete_gsc' ); ?>
				<input type="hidden" name="action" value="wp_seo_mcp_delete_gsc" />
				<button type="submit" class="button button-link-delete" onclick="return confirm('اعتبارنامه GSC حذف و اتصال قطع شود؟');">قطع اتصال و حذف اعتبارنامه</button>
			</form>
		<?php endif; ?>

		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wp_seo_mcp_save_gsc' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_save_gsc" />
			<table class="form-table">
				<tr>
					<th scope="row"><label for="gsc_site_url">نشانی Property در GSC</label></th>
					<td>
						<input type="text" name="gsc_site_url" id="gsc_site_url" class="regular-text" dir="ltr"
							placeholder="https://example.com/ یا sc-domain:example.com"
							value="<?php echo esc_attr( (string) ( $gsc_conn['site_url'] ?? '' ) ); ?>" required />
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="gsc_json_file">فایل Service Account JSON</label></th>
					<td>
						<input type="file" name="gsc_json_file" id="gsc_json_file" accept=".json,application/json" />
						<p class="description">یا متن JSON را در کادر زیر بچسبانید (کلید خصوصی هرگز به‌صورت خام ذخیره یا نمایش داده نمی‌شود):</p>
						<textarea name="gsc_json_text" rows="4" class="large-text code" dir="ltr" placeholder='{"type":"service_account",...}'></textarea>
					</td>
				</tr>
			</table>
			<?php submit_button( 'ذخیره رمزنگاری‌شده اتصال GSC', 'secondary', 'submit', false ); ?>
		</form>
	<?php endif; ?>

	<hr style="margin: 16px 0;" />
	<p>
		<strong>آمار جدول تاریخچه محلی GSC:</strong>
		تعداد ردیف‌ها: <code><?php echo esc_html( (string) ( $gsc_sync_status['total_rows'] ?? 0 ) ); ?></code>
		<?php if ( ! empty( $gsc_sync_status['earliest_date'] ) && ! empty( $gsc_sync_status['latest_date'] ) ) : ?>
			| بازه: <span dir="ltr"><?php echo esc_html( (string) $gsc_sync_status['earliest_date'] ); ?> .. <?php echo esc_html( (string) $gsc_sync_status['latest_date'] ); ?></span>
		<?php endif; ?>
		<?php if ( ! empty( $gsc_sync_status['last_synced_at'] ) ) : ?>
			| آخرین همگام‌سازی: <span dir="ltr"><?php echo esc_html( (string) $gsc_sync_status['last_synced_at'] ); ?></span>
		<?php endif; ?>
	</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'wp_seo_mcp_prune_gsc' ); ?>
		<input type="hidden" name="action" value="wp_seo_mcp_prune_gsc" />
		<button type="submit" class="button button-secondary" onclick="return confirm('داده‌های تاریخچه GSC قدیمی‌تر از ۱۸۰ روز حذف شوند؟');">
			پاکسازی داده‌های قدیمی GSC (بالای ۱۸۰ روز)
		</button>
	</form>
</div>

<?php if ( $is_dev ) : ?>
	<div class="card" style="margin-top: 16px;">
		<h2>مدیریت کلاینت‌ها و توکن‌های OAuth 2.1 (DCR) <span class="wsmcp-dev-badge">توسعه‌دهنده</span></h2>
		<p>
			<strong>آمار توکن‌های OAuth:</strong>
			Access فعال: <code><?php echo esc_html( (string) ( $oauth_stats['active_access'] ?? 0 ) ); ?></code> |
			Refresh فعال: <code><?php echo esc_html( (string) ( $oauth_stats['active_refresh'] ?? 0 ) ); ?></code> |
			منقضی‌شده: <code><?php echo esc_html( (string) ( (int) ( $oauth_stats['expired_access'] ?? 0 ) + (int) ( $oauth_stats['expired_refresh'] ?? 0 ) ) ); ?></code>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom: 12px;">
			<?php wp_nonce_field( 'wp_seo_mcp_prune_oauth' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_prune_oauth" />
			<button type="submit" class="button button-secondary">پاکسازی توکن‌های منقضی OAuth</button>
		</form>
		<?php if ( ! empty( $oauth_clients ) ) : ?>
			<table class="widefat fixed striped">
				<thead>
					<tr>
						<th>نام کلاینت</th>
						<th>Client ID</th>
						<th>Redirect URIs</th>
						<th>روش احراز هویت</th>
						<th>Access فعال</th>
						<th style="width: 110px;">عملیات</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $oauth_clients as $oc ) : ?>
						<?php $oc_id = (string) ( $oc['client_id'] ?? '' ); ?>
						<tr>
							<td><strong><?php echo esc_html( (string) ( $oc['client_name'] ?? '' ) ); ?></strong></td>
							<td><code><?php echo esc_html( $oc_id ); ?></code></td>
							<td><small dir="ltr"><?php echo esc_html( implode( ', ', (array) ( $oc['redirect_uris'] ?? [] ) ) ); ?></small></td>
							<td><code><?php echo esc_html( (string) ( $oc['token_endpoint_auth_method'] ?? 'none' ) ); ?></code></td>
							<td><code><?php echo esc_html( (string) ( $oc['active_access_tokens'] ?? 0 ) ); ?></code></td>
							<td>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<?php wp_nonce_field( 'wp_seo_mcp_revoke_oauth_client_' . $oc_id ); ?>
									<input type="hidden" name="action" value="wp_seo_mcp_revoke_oauth_client" />
									<input type="hidden" name="oauth_client_id" value="<?php echo esc_attr( $oc_id ); ?>" />
									<button type="submit" class="button button-small button-link-delete" onclick="return confirm('دسترسی این کلاینت OAuth و همه توکن‌هایش لغو شود؟');">لغو کلاینت</button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p class="description">هنوز هیچ کلاینت OAuth 2.1 (DCR) ثبت نشده است.</p>
		<?php endif; ?>
	</div>

	<div class="card" style="margin-top: 16px;">
		<h2>مدیریت توکن‌های چندکلاینتی با اسکوپ (Scoped API Tokens) <span class="wsmcp-dev-badge">توسعه‌دهنده</span></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wsmcp-subbox">
			<?php wp_nonce_field( 'wp_seo_mcp_create_token' ); ?>
			<input type="hidden" name="action" value="wp_seo_mcp_create_token" />
			<table class="form-table" style="margin-top: 0;">
				<tr>
					<th scope="row"><label for="token_label">نام کلاینت</label></th>
					<td><input type="text" name="token_label" id="token_label" class="regular-text" placeholder="مثلاً: Antigravity یا Cursor" required /></td>
				</tr>
				<tr>
					<th scope="row">اسکوپ‌های مجاز</th>
					<td>
						<?php foreach ( Auth::ALLOWED_SCOPES as $sc ) : ?>
							<label style="display: block; margin-bottom: 4px;">
								<input type="checkbox" name="token_scopes[]" value="<?php echo esc_attr( $sc ); ?>" <?php checked( 'read_only' === $sc ); ?> />
								<?php echo esc_html( $scope_labels[ $sc ] ?? $sc ); ?>
							</label>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="token_ttl_days">مدت اعتبار</label></th>
					<td>
						<select name="token_ttl_days" id="token_ttl_days">
							<option value="0">بدون انقضا</option>
							<option value="30">۳۰ روز</option>
							<option value="90" selected>۹۰ روز</option>
							<option value="365">۳۶۵ روز</option>
						</select>
					</td>
				</tr>
			</table>
			<p class="description" style="margin-bottom: 10px;">توکن خام فقط یک‌بار پس از ساخت نمایش داده می‌شود؛ آن را در مکانی امن ذخیره کنید.</p>
			<?php submit_button( 'ساخت توکن جدید با اسکوپ', 'secondary', 'submit', false ); ?>
		</form>

		<?php if ( ! empty( $api_tokens ) ) : ?>
			<table class="widefat fixed striped">
				<thead>
					<tr>
						<th>نام کلاینت</th>
						<th>شناسه</th>
						<th>اسکوپ‌ها</th>
						<th>انقضا (UTC)</th>
						<th>آخرین استفاده (UTC)</th>
						<th>وضعیت</th>
						<th style="width: 100px;">عملیات</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $api_tokens as $tok ) : ?>
						<?php
						if ( ! is_array( $tok ) ) {
							continue;
						}
						$tid          = (string) ( $tok['id'] ?? '' );
						$revoked      = ! empty( $tok['revoked'] );
						$exp_str      = (string) ( $tok['expires_at'] ?? '' );
						$expired      = '' !== $exp_str && strtotime( $exp_str . ' UTC' ) <= time();
						$status_label = $revoked ? 'باطل‌شده' : ( $expired ? 'منقضی' : 'فعال' );
						$status_color = ( $revoked || $expired ) ? '#b32d2e' : '#008a20';
						$last_used    = Auth::get_token_last_used( $tid, (string) ( $tok['last_used_at'] ?? '' ) );
						?>
						<tr>
							<td><strong><?php echo esc_html( (string) ( $tok['label'] ?? '' ) ); ?></strong></td>
							<td><code><?php echo esc_html( $tid ); ?></code></td>
							<td>
								<?php foreach ( (array) ( $tok['scopes'] ?? [] ) as $sc ) : ?>
									<span class="mcp-scope-pill"><?php echo esc_html( (string) $sc ); ?></span>
								<?php endforeach; ?>
							</td>
							<td><small dir="ltr"><?php echo '' !== $exp_str ? esc_html( $exp_str ) : 'نامحدود'; ?></small></td>
							<td><small dir="ltr"><?php echo '' !== $last_used ? esc_html( $last_used ) : '—'; ?></small></td>
							<td><strong style="color: <?php echo esc_attr( $status_color ); ?>;"><?php echo esc_html( $status_label ); ?></strong></td>
							<td>
								<?php if ( ! $revoked ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<?php wp_nonce_field( 'wp_seo_mcp_revoke_token_' . $tid ); ?>
										<input type="hidden" name="action" value="wp_seo_mcp_revoke_token" />
										<input type="hidden" name="token_id" value="<?php echo esc_attr( $tid ); ?>" />
										<button type="submit" class="button button-small button-link-delete" onclick="return confirm('این توکن فوراً باطل شود؟');">ابطال</button>
									</form>
								<?php else : ?>
									—
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p class="description">هنوز هیچ توکن چندکلاینتی ساخته نشده است.</p>
		<?php endif; ?>
	</div>

	<div class="card" style="margin-top: 16px;">
		<h2>توکن قدیمی (Legacy — نسخه ۱.۳ و قبل) <span class="wsmcp-dev-badge">توسعه‌دهنده</span></h2>
		<p class="description" style="margin-bottom: 10px;">توصیه می‌شود برای امنیت بیشتر از OAuth 2.1 یا توکن‌های با اسکوپ بالا استفاده کنید.</p>
		<?php if ( ! empty( $settings['token_hash'] ) ) : ?>
			<p style="color: #008a20; font-weight: 600;">فعال (client_id: legacy_default با دسترسی کامل)</p>
		<?php else : ?>
			<p style="color: #646970;">تنظیم نشده / باطل‌شده</p>
		<?php endif; ?>
		<div style="margin-top: 8px; display: flex; gap: 8px;">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wp_seo_mcp_generate_token' ); ?>
				<input type="hidden" name="action" value="wp_seo_mcp_generate_token" />
				<button type="submit" class="button button-secondary" onclick="return confirm('تولید توکن Legacy قبلی باطل می‌شود. ادامه می‌دهید؟');">
					<?php echo ! empty( $settings['token_hash'] ) ? 'بازتولید توکن Legacy' : 'ساخت توکن Legacy'; ?>
				</button>
			</form>
			<?php if ( ! empty( $settings['token_hash'] ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'wp_seo_mcp_revoke_token_legacy_default' ); ?>
					<input type="hidden" name="action" value="wp_seo_mcp_revoke_token" />
					<input type="hidden" name="token_id" value="legacy_default" />
					<button type="submit" class="button button-link-delete" onclick="return confirm('توکن Legacy برای همیشه حذف شود؟');">
						ابطال توکن Legacy
					</button>
				</form>
			<?php endif; ?>
		</div>
	</div>
<?php else : ?>
	<div class="wsmcp-subbox" style="max-width: 1020px; margin-top: 16px;">
		نیاز به مدیریت کلاینت‌های OAuth 2.1 یا ساخت توکن‌های کلیددار (Bearer Token) دارید؟ از نوار بالای صفحه روی <strong>«توسعه‌دهنده»</strong> کلیک کنید.
	</div>
<?php endif; ?>
