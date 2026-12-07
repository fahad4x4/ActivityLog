<?php
/**
 * Activity Log - admin page.
 *
 * One read-only log table plus a small retention/cleanup tab. No charts.
 */

if (!defined('IN_GS')) { die('You cannot load this page directly.'); }

function al_h($value) {
	return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Return a request value only when it is a scalar; arrays become the default.
 */
function al_get_scalar($key, $default = '') {
	return (isset($_GET[$key]) && is_scalar($_GET[$key])) ? (string)$_GET[$key] : $default;
}

function al_post_scalar($key, $default = '') {
	return (isset($_POST[$key]) && is_scalar($_POST[$key])) ? (string)$_POST[$key] : $default;
}

/**
 * Translate a plugin key suffix, falling back to the suffix itself when the
 * language file has no entry (i18n_r would otherwise print {ActivityLog/...}).
 */
function al_t($suffix) {
	$key = 'ActivityLog/al_lang_' . $suffix;
	$val = i18n_r($key);
	if ($val === '{' . $key . '}') return $suffix;
	return $val;
}

function al_event_label($event) {
	$known = array('login_success', 'login_failed', 'logout', 'page_save', 'page_delete', 'file_upload', 'backup_request');
	if (in_array($event, $known, true)) return al_t('ev_' . $event);
	return (string)$event;
}

/**
 * Handle retention / delete POSTs. Called from the plugin bootstrap, before
 * the admin header is rendered, so a redirect is still possible.
 */
function al_handle_post() {
	global $USR;

	if (!$USR || !cookie_check()) return;

	$nonce = al_post_scalar('nonce');
	if (!check_nonce($nonce, 'al_manage')) {
		header('Location: load.php?id=ActivityLog&tab=settings&al_msg=csrf');
		exit;
	}

	$action = al_post_scalar('al_action');
	$msg = '';
	$n = 0;

	switch ($action) {
		case 'save_settings':
			$days = (int)al_post_scalar('retention_days', '90');
			if (!in_array($days, array(0, 7, 30, 90, 180, 365), true)) $days = 90;
			al_config_set($days);
			# apply the new retention immediately
			$n = al_log_prune($days);
			$msg = 'settings_saved';
			break;

		case 'prune':
			$days = (int)al_post_scalar('prune_days', '0');
			if ($days < 1) $days = 1;
			if ($days > 3650) $days = 3650;
			$n = al_log_prune($days);
			$msg = 'pruned';
			break;

		case 'clear':
			$n = al_log_clear();
			$msg = 'cleared';
			break;
	}

	header('Location: load.php?id=ActivityLog&tab=settings&al_msg=' . urlencode($msg) . '&n=' . (int)$n);
	exit;
}

/**
 * Render the page: two internal tabs (Log / Settings).
 */
function al_render_page() {
	global $LANG, $USR;

	$tab = (al_get_scalar('tab') === 'settings') ? 'settings' : 'log';
	$rtl = (substr((string)$LANG, 0, 2) === 'ar');

	$config    = al_config_get();
	$retention = isset($config['retention_days']) ? (int)$config['retention_days'] : 90;

	$msg = al_get_scalar('al_msg');
	$n   = (int)al_get_scalar('n', '0');
	$msgText = '';
	switch ($msg) {
		case 'settings_saved': $msgText = al_t('msg_settings_saved'); break;
		case 'pruned':         $msgText = sprintf(al_t('msg_pruned'), $n); break;
		case 'cleared':        $msgText = sprintf(al_t('msg_cleared'), $n); break;
		case 'csrf':           $msgText = al_t('msg_csrf'); break;
	}

	# ----- filters -----
	$fromRaw = al_get_scalar('from');
	$toRaw   = al_get_scalar('to');
	$filters = array(
		'event' => trim(al_get_scalar('ev')),
		'user'  => trim(al_get_scalar('u')),
		'from'  => $fromRaw !== '' ? (int)strtotime($fromRaw . ' 00:00:00') : 0,
		'to'    => $toRaw !== '' ? (int)strtotime($toRaw . ' 23:59:59') : 0,
	);
	$pageNum = max(1, (int)al_get_scalar('p', '1'));

	# One bounded pass feeds both the table and the stats; nothing loads the
	# whole log into memory, however many generations exist.
	$result = al_log_snapshot($filters, $pageNum, 50);
	$rows   = $result['rows'];
	$stats  = $result['stats'];

	# base query string used by pagination links
	$linkParams = array(
		'id'  => 'ActivityLog',
		'tab' => 'log',
		'ev'  => $filters['event'],
		'u'   => $filters['user'],
		'from' => $fromRaw,
		'to'   => $toRaw,
	);
	$linkParams = array_filter($linkParams, function($v) { return $v !== ''; });
	?>
	<style>
		#maincontent { width: 100% !important; }
		#sidebar { display: none; }
		.al-wrap { font-size: 13px; color: #444; }
		.al-head { padding: 10px 0 14px; border-bottom: 1px solid #eee; margin-bottom: 16px; }
		.al-head h3 { margin: 0 0 4px 0; color: #607D8B; font-weight: 600; }
		.al-head p { margin: 0; color: #888; }
		.al-tabs { display: flex; gap: 4px; border-bottom: 2px solid #e0e0e0; margin-bottom: 18px; }
		.al-tab { padding: 8px 18px; font-size: 13px; font-weight: 600; color: #888;
			cursor: pointer; border: 1px solid transparent; border-bottom: none;
			border-radius: 4px 4px 0 0; background: none; margin-bottom: -2px; text-decoration: none; }
		.al-tab:hover { color: #4a90d9; }
		.al-tab.active { color: #333; background: #fff; border-color: #e0e0e0; border-bottom-color: #fff; }
		.al-notice { padding: 9px 12px; border-radius: 4px; margin-bottom: 14px; font-size: 13px;
			background: #d4edda; border: 1px solid #28a745; color: #1e6b32; }
		.al-notice.error { background: #f8d7da; border-color: #dc3545; color: #8a1c26; }
		.al-filter { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; margin-bottom: 14px; }
		.al-field { display: flex; flex-direction: column; gap: 3px; }
		.al-field label { font-size: 11px; color: #888; font-weight: 600; }
		.al-field input[type=text], .al-field input[type=date], .al-field select {
			padding: 6px 9px; border: 1px solid #ccc; border-radius: 4px; font-size: 13px; background: #fff; }
		.al-btn { padding: 7px 16px; border: none; border-radius: 4px; background: #4a90d9;
			color: #fff; font-size: 13px; font-weight: 600; cursor: pointer; }
		.al-btn:hover { background: #357abd; }
		.al-btn.danger { background: #d9534f; }
		.al-btn.danger:hover { background: #b52b27; }
		.al-table { width: 100%; border-collapse: collapse; font-size: 12px; }
		.al-table th { text-align: left; padding: 7px 9px; border-bottom: 2px solid #eee;
			color: #888; font-weight: 600; white-space: nowrap; }
		.al-table td { padding: 7px 9px; border-bottom: 1px solid #f3f3f3; vertical-align: top; }
		.al-table tr:hover td { background: #fafafa; }
		.al-when { white-space: nowrap; color: #666; }
		.al-badge { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 11px;
			font-weight: 600; white-space: nowrap; background: #eef2f7; color: #4a6478; }
		.al-badge.ok { background: #e3f6e8; color: #1e6b32; }
		.al-badge.bad { background: #fbe4e6; color: #8a1c26; }
		.al-badge.warn { background: #fff4e0; color: #8a5a00; }
		.al-badge.muted { background: #f0f0f0; color: #777; }
		.al-detail code { background: #f5f5f5; padding: 1px 5px; border-radius: 3px; font-size: 11px; }
		.al-detail .al-note { color: #888; }
		.al-detail .al-fail { color: #8a1c26; font-weight: 600; }
		.al-empty { color: #999; font-style: italic; padding: 24px 0; }
		.al-pager { margin-top: 14px; display: flex; gap: 10px; align-items: center; color: #777; }
		.al-pager a { color: #4a90d9; text-decoration: none; }
		.al-pager a:hover { text-decoration: underline; }
		.al-stats { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
		.al-stat { background: #fff; border: 1px solid #e3e3e3; border-radius: 5px; padding: 10px 16px; min-width: 150px; }
		.al-stat b { display: block; font-size: 18px; color: #444; }
		.al-stat span { font-size: 11px; color: #999; }
		.al-card { background: #fff; border: 1px solid #e3e3e3; border-radius: 6px; padding: 16px; margin-bottom: 16px; }
		.al-card h4 { margin: 0 0 6px 0; font-size: 14px; color: #444; }
		.al-card p.al-hint { margin: 0 0 12px 0; color: #888; font-size: 12px; }
		.al-card .al-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; }
		.al-rtl { direction: rtl; }
		.al-rtl .al-table th, .al-rtl .al-table td { text-align: right; }
		.al-rtl .al-field { text-align: right; }
	</style>

	<div class="al-wrap<?php echo $rtl ? ' al-rtl' : ''; ?>"<?php echo $rtl ? ' dir="rtl"' : ''; ?>>
		<div class="al-head">
			<h3><?php echo al_h(al_t('Title')); ?></h3>
			<p><?php echo al_h(al_t('Description')); ?></p>
		</div>

		<?php if ($msgText !== ''): ?>
			<div class="al-notice<?php echo $msg === 'csrf' ? ' error' : ''; ?>"><?php echo al_h($msgText); ?></div>
		<?php endif; ?>

		<div class="al-tabs">
			<a class="al-tab<?php echo $tab === 'log' ? ' active' : ''; ?>" href="load.php?id=ActivityLog&amp;tab=log"><?php echo al_h(al_t('tab_log')); ?></a>
			<a class="al-tab<?php echo $tab === 'settings' ? ' active' : ''; ?>" href="load.php?id=ActivityLog&amp;tab=settings"><?php echo al_h(al_t('tab_settings')); ?></a>
		</div>

		<?php if ($tab === 'log'): ?>
			<p class="al-hint" style="color:#888;font-size:12px;margin:0 0 12px;"><?php echo al_h(al_t('readonly_note')); ?></p>

			<form class="al-filter" method="get" action="load.php">
				<input type="hidden" name="id" value="ActivityLog" />
				<input type="hidden" name="tab" value="log" />
				<div class="al-field">
					<label><?php echo al_h(al_t('event')); ?></label>
					<select name="ev">
						<option value=""><?php echo al_h(al_t('all_events')); ?></option>
						<?php foreach (array('login_success','login_failed','logout','page_save','page_delete','file_upload','backup_request') as $ev): ?>
							<option value="<?php echo al_h($ev); ?>"<?php echo $filters['event'] === $ev ? ' selected' : ''; ?>><?php echo al_h(al_event_label($ev)); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="al-field">
					<label><?php echo al_h(al_t('user')); ?></label>
					<input type="text" name="u" value="<?php echo al_h($filters['user']); ?>" />
				</div>
				<div class="al-field">
					<label><?php echo al_h(al_t('from')); ?></label>
					<input type="date" name="from" value="<?php echo al_h($fromRaw); ?>" />
				</div>
				<div class="al-field">
					<label><?php echo al_h(al_t('to')); ?></label>
					<input type="date" name="to" value="<?php echo al_h($toRaw); ?>" />
				</div>
				<button class="al-btn" type="submit"><?php echo al_h(al_t('filter')); ?></button>
				<a class="al-btn" style="background:#eee;color:#555;text-decoration:none;" href="load.php?id=ActivityLog&amp;tab=log"><?php echo al_h(al_t('reset')); ?></a>
			</form>

			<?php if (empty($rows)): ?>
				<p class="al-empty"><?php echo al_h(al_t('no_records')); ?></p>
			<?php else: ?>
				<table class="al-table">
					<thead>
						<tr>
							<th><?php echo al_h(al_t('time')); ?></th>
							<th><?php echo al_h(al_t('event')); ?></th>
							<th><?php echo al_h(al_t('user')); ?></th>
							<th><?php echo al_h(al_t('ip')); ?></th>
							<th><?php echo al_h(al_t('details')); ?></th>
							<th><?php echo al_h(al_t('source')); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ($rows as $row):
						$ev = (string)$row['event'];
						$badge = 'muted';
						if ($ev === 'login_success') $badge = 'ok';
						elseif ($ev === 'login_failed') $badge = 'bad';
						elseif ($ev === 'page_delete') $badge = 'warn';
						elseif ($ev === 'page_save' || $ev === 'file_upload') $badge = '';
					?>
						<tr>
							<td class="al-when"><?php echo al_h(date('Y-m-d H:i:s', (int)$row['t'])); ?></td>
							<td><span class="al-badge <?php echo $badge; ?>"><?php echo al_h(al_event_label($ev)); ?></span></td>
							<td><?php echo al_h($row['user']); ?></td>
							<td><?php echo al_h($row['ip']); ?></td>
							<td class="al-detail"><?php echo al_details($row); ?></td>
							<td><?php echo al_h($row['src'] === 'core' ? al_t('core') : al_t('plugin')); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>

				<div class="al-pager">
					<span><?php echo al_h(sprintf(al_t('pager'), $result['page'], $result['pages'], $result['total'])); ?></span>
					<?php if ($result['page'] > 1): ?>
						<a href="<?php echo al_h(al_page_url($linkParams, $result['page'] - 1)); ?>">&laquo; <?php echo al_h(al_t('prev')); ?></a>
					<?php endif; ?>
					<?php if ($result['page'] < $result['pages']): ?>
						<a href="<?php echo al_h(al_page_url($linkParams, $result['page'] + 1)); ?>"><?php echo al_h(al_t('next')); ?> &raquo;</a>
					<?php endif; ?>
				</div>
			<?php endif; ?>

		<?php else: ?>
			<div class="al-stats">
				<div class="al-stat"><b><?php echo (int)$stats['count']; ?></b><span><?php echo al_h(al_t('stat_total')); ?></span></div>
				<div class="al-stat"><b><?php echo $stats['oldest'] ? al_h(date('Y-m-d', (int)$stats['oldest'])) : '&mdash;'; ?></b><span><?php echo al_h(al_t('stat_oldest')); ?></span></div>
				<div class="al-stat"><b><?php echo al_h(number_format($stats['size'] / 1024, 1)); ?> KB</b><span><?php echo al_h(al_t('stat_size')); ?></span></div>
				<div class="al-stat"><b><?php echo (int)$stats['core_failed']; ?></b><span><?php echo al_h(al_t('stat_core_failed')); ?></span></div>
			</div>

			<div class="al-card">
				<h4><?php echo al_h(al_t('retention')); ?></h4>
				<p class="al-hint"><?php echo al_h(al_t('retention_hint')); ?></p>
				<p class="al-hint"><?php echo al_h(al_t('size_note')); ?></p>
				<form method="post" action="load.php?id=ActivityLog&amp;tab=settings">
					<input type="hidden" name="al_action" value="save_settings" />
					<input type="hidden" name="nonce" value="<?php echo al_h(get_nonce('al_manage')); ?>" />
					<div class="al-actions">
						<div class="al-field">
							<label><?php echo al_h(al_t('keep_for')); ?></label>
							<select name="retention_days">
								<?php foreach (array(7, 30, 90, 180, 365, 0) as $d): ?>
									<option value="<?php echo (int)$d; ?>"<?php echo $retention === $d ? ' selected' : ''; ?>>
										<?php echo $d === 0 ? al_h(al_t('forever')) : al_h($d . ' ' . al_t('days')); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</div>
						<button class="al-btn" type="submit"><?php echo al_h(al_t('save')); ?></button>
					</div>
				</form>
			</div>

			<div class="al-card">
				<h4><?php echo al_h(al_t('delete_older')); ?></h4>
				<p class="al-hint"><?php echo al_h(al_t('delete_older_hint')); ?></p>
				<form method="post" action="load.php?id=ActivityLog&amp;tab=settings" onsubmit="return confirm(<?php echo al_h(json_encode(al_t('confirm_delete'))); ?>);">
					<input type="hidden" name="al_action" value="prune" />
					<input type="hidden" name="nonce" value="<?php echo al_h(get_nonce('al_manage')); ?>" />
					<div class="al-actions">
						<div class="al-field">
							<label><?php echo al_h(al_t('older_than')); ?></label>
							<input type="text" name="prune_days" value="<?php echo (int)($retention > 0 ? $retention : 90); ?>" style="width:80px;" />
						</div>
						<button class="al-btn danger" type="submit"><?php echo al_h(al_t('delete_now')); ?></button>
					</div>
				</form>
			</div>

			<div class="al-card">
				<h4><?php echo al_h(al_t('delete_all')); ?></h4>
				<p class="al-hint"><?php echo al_h(al_t('delete_all_hint')); ?></p>
				<form method="post" action="load.php?id=ActivityLog&amp;tab=settings" onsubmit="return confirm(<?php echo al_h(json_encode(al_t('confirm_delete'))); ?>);">
					<input type="hidden" name="al_action" value="clear" />
					<input type="hidden" name="nonce" value="<?php echo al_h(get_nonce('al_manage')); ?>" />
					<button class="al-btn danger" type="submit"><?php echo al_h(al_t('delete_now')); ?></button>
				</form>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Format the details cell for one row.
 */
function al_details($row) {
	$parts = array();
	$target = isset($row['target']) ? (string)$row['target'] : '';

	if ($target !== '') {
		$parts[] = '<code>' . al_h($target) . '</code>';
	}

	if (isset($row['meta']['title']) && is_string($row['meta']['title']) && $row['meta']['title'] !== '') {
		$parts[] = al_h($row['meta']['title']);
	}
	if (isset($row['meta']['kind']) && is_string($row['meta']['kind']) && $row['meta']['kind'] !== '') {
		$parts[] = '<span class="al-note">' . al_h(al_t('kind_' . $row['meta']['kind'])) . '</span>';
	}
	if (isset($row['meta']['original']) && is_string($row['meta']['original']) && $row['meta']['original'] !== '' && $row['meta']['original'] !== $target) {
		$parts[] = '<span class="al-note">' . al_h(al_t('original') . ': ' . $row['meta']['original']) . '</span>';
	}
	if (isset($row['result']) && is_string($row['result']) && $row['result'] !== '' && $row['result'] !== 'ok') {
		$parts[] = '<span class="al-fail">' . al_h(al_t('failed') . ': ' . $row['result']) . '</span>';
	}

	return implode(' &mdash; ', $parts);
}

/**
 * Build a pagination URL while preserving the active filters.
 */
function al_page_url($params, $page) {
	$params['p'] = (int)$page;
	return 'load.php?' . http_build_query($params);
}
