<?php
/**
 * Plugin Name: Activity Log
 * Plugin ID: ActivityLog
 * Description: Read-only audit trail of logins, logouts and admin activity, with retention management.
 * Version: 0.2.0
 * Author: Fahad4x4
 * Author URI: https://github.com/fahad4x4
 */

if (!defined('IN_GS')) { die('You cannot load this page directly.'); }

$al_id = basename(__FILE__, '.php');

# language file for this plugin (en_US is merged automatically as fallback)
i18n_merge($al_id) || i18n_merge($al_id, 'en_US');

require_once(GSPLUGINPATH . 'ActivityLog/inc/store.php');

register_plugin(
	$al_id,
	i18n_r($al_id . '/al_lang_Title'),
	'0.2.0',
	'Fahad4x4',
	'https://github.com/fahad4x4',
	i18n_r($al_id . '/al_lang_Description'),
	'activitylog',
	'al_router'
);

# top-level tab. tabname must match the registered page_type.
add_action('nav-tab', 'createNavTab', array('activitylog', $al_id,
	'<span title="' . i18n_r($al_id . '/al_lang_Title') . '"><svg xmlns="http://www.w3.org/2000/svg" style="vertical-align:middle;" width="22" height="22" viewBox="0 0 24 24"><rect width="24" height="24" fill="none"/><path fill="currentColor" d="M5 3.75A2.75 2.75 0 0 1 7.75 1h8.5A2.75 2.75 0 0 1 19 3.75v16.5A2.75 2.75 0 0 1 16.25 23h-8.5A2.75 2.75 0 0 1 5 20.25zm2.75-1.25c-.69 0-1.25.56-1.25 1.25v16.5c0 .69.56 1.25 1.25 1.25h8.5c.69 0 1.25-.56 1.25-1.25V3.75c0-.69-.56-1.25-1.25-1.25zM8 6h8v1.5H8zm0 3.5h8V11H8zm0 3.5h5v1.5H8z"/></svg> ' . i18n_r($al_id . '/al_lang_Title') . '</span>'
));

# activity hooks (all verified against the core sources)
add_action('successful-login-end', 'al_hook_login_success');
add_action('logout', 'al_hook_logout');
add_action('changedata-aftersave', 'al_hook_page_save');
add_action('page-delete', 'al_hook_page_delete');
add_action('file-uploaded', 'al_hook_file_upload');
add_action('archive-backup', 'al_hook_backup');

# Retention / delete actions must run before any page output, because load.php
# renders the admin header before calling our page function. They are gated by
# a valid session cookie plus a CSRF nonce.
if (isset($_GET['id'], $_POST['al_action']) && $_GET['id'] === $al_id && cookie_check()) {
	require_once(GSPLUGINPATH . 'ActivityLog/inc/page.php');
	al_handle_post();
}

# -------------------------------------------------------
# Page router (called by load.php through load_data)
# -------------------------------------------------------
function al_router() {
	require_once(GSPLUGINPATH . 'ActivityLog/inc/page.php');
	al_render_page();
}

# -------------------------------------------------------
# Hook handlers
# -------------------------------------------------------
function al_hook_login_success() {
	global $USR;
	# The core lowercases the canonical name into $USR before this hook fires
	# (login_functions.php:43,72); the raw POST value only differs in case, which
	# used to split one user into two identities in the log.
	$user = (isset($USR) && $USR !== '') ? (string)$USR : '';
	if ($user === '' && isset($_POST['userid'])) $user = trim((string)$_POST['userid']);
	al_log_append('login_success', '', array(), $user);
}

function al_hook_logout() {
	global $USR;
	al_log_append('logout', '', array(), $USR);
}

function al_hook_page_save() {
	global $url, $title, $existingurl, $status;

	# changedata.php only writes to GSAUTOSAVEPATH when $autoSaveDraft is true,
	# and that flag is hard-coded to false in this core version (changedata.php:18).
	# Autosave requests therefore save the real page and must be recorded.
	$meta = array(
		'title' => isset($title) ? (string)$title : '',
		'kind'  => (isset($existingurl) && $existingurl !== null && $existingurl !== '') ? 'update' : 'create',
	);
	if (isset($_POST['autosave']) && $_POST['autosave'] === 'true') {
		$meta['autosave'] = true;
	}

	# XMLsave() sets $status (bool/int) before changedata-aftersave fires.
	$result = (isset($status) && $status) ? 'ok' : 'error';
	al_log_append('page_save', isset($url) ? (string)$url : '', $meta, null, $result);
}

function al_hook_page_delete() {
	global $status;
	# delete_file() returns the string 'success' or 'error'.
	$result = (isset($status) && $status === 'success') ? 'ok' : 'error';
	al_log_append('page_delete', isset($_GET['id']) ? (string)$_GET['id'] : '', array(), null, $result);
}

function al_hook_file_upload() {
	global $file_loc, $file;
	$final = isset($file_loc) && $file_loc ? basename($file_loc) : '';
	# upload.php does not check move_uploaded_file(); verify the file exists.
	$result = ($final !== '' && is_file($file_loc)) ? 'ok' : 'error';
	al_log_append('file_upload', $final, array(
		'original' => isset($file) ? (string)$file : '',
	), null, $result);
}

function al_hook_backup() {
	# archive-backup fires when the backup is requested, before zip.php creates
	# the archive (zip.php has no hook), so this is recorded as a request only.
	al_log_append('backup_request', '', array('note' => 'requested'));
}
