<?php
/**
 * Activity Log - storage layer
 *
 * Records are appended as one JSON object per line (JSONL) under
 * data/other/logs/, which ships with a deny-all .htaccess. Core failed-login
 * records are read from failedlogins.log at display time and never copied.
 */

if (!defined('IN_GS')) { die('You cannot load this page directly.'); }

define('AL_MAX_BYTES', 5242880); // 5 MB per file before rotation
define('AL_CORE_READ_LIMIT', 2000);
define('AL_PRUNE_PROBABILITY', 20); // 1 in 20 appends
define('AL_PRUNE_INTERVAL', 86400); // at most one lazy prune per day

function al_log_dir() {
	return GSDATAOTHERPATH . 'logs/';
}

function al_log_file() {
	return al_log_dir() . 'activitylog.jsonl';
}

function al_config_file() {
	return al_log_dir() . 'activitylog-config.json';
}

function al_state_file() {
	return al_log_dir() . 'activitylog-state.json';
}

function al_lock_file() {
	return al_log_dir() . 'activitylog.lock';
}

/**
 * Dedicated lock file for rotation, append, prune and clear. Returns a handle,
 * or null when the lock cannot be opened (writes then proceed unlocked).
 */
function al_lock_acquire() {
	$dir = al_log_dir();
	if (!is_dir($dir)) @mkdir($dir, 0755, true);

	$fh = @fopen(al_lock_file(), 'c');
	if (!$fh) return null;
	if (!@flock($fh, LOCK_EX)) { fclose($fh); return null; }

	return $fh;
}

function al_lock_release($fh) {
	if (!$fh) return;
	@flock($fh, LOCK_UN);
	fclose($fh);
}

/**
 * Rotate the active file once it grows past AL_MAX_BYTES.
 * Keeps a single previous file (activitylog.1.jsonl).
 * The caller must hold the plugin lock.
 */
function al_log_rotate_if_needed($file) {
	if (!is_file($file)) return;
	$size = @filesize($file);
	if ($size === false || $size < AL_MAX_BYTES) return;
	$old = al_log_dir() . 'activitylog.1.jsonl';
	# rename() replaces the destination on POSIX; unlinking first would open a
	# race where a second request deletes the file the first one just rotated.
	@rename($file, $old);
}

/**
 * Append one event.
 *
 * @param string $event   Event id (login_success, page_save, ...)
 * @param string $target  Subject of the event (page url, filename, ...)
 * @param array  $meta    Small associative array of extra details
 * @param string $user    Override for the acting user (defaults to $USR)
 * @param string $result  Outcome: 'ok' or a failure label such as 'error'
 * @return bool
 */
function al_log_append($event, $target = '', $meta = array(), $user = null, $result = 'ok') {
	global $USR;

	$dir = al_log_dir();
	if (!is_dir($dir)) @mkdir($dir, 0755, true);

	$file = al_log_file();

	$row = array(
		't'      => time(),
		'ts'     => date('c'),
		'event'  => (string)$event,
		'user'   => $user !== null ? (string)$user : (string)$USR,
		'ip'     => isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '',
		'target' => (string)$target,
		'result' => (string)$result,
		'src'    => 'plugin',
	);
	if (is_array($meta) && !empty($meta)) $row['meta'] = $meta;

	$line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
	if ($line === false) return false;

	# One dedicated lock covers rotation + append so two requests cannot rotate
	# simultaneously and lose the rotated file.
	$lock = al_lock_acquire();
	al_log_rotate_if_needed($file);
	$ok = @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
	al_lock_release($lock);

	if ($ok !== false) {
		@chmod($file, 0640);
		al_lazy_prune();
	}

	return $ok !== false;
}

/**
 * Every log file that belongs to the plugin, oldest first. The rotated file is
 * read and pruned too, otherwise its records would escape retention.
 */
function al_log_files() {
	$dir = al_log_dir();
	$files = array();
	$old = $dir . 'activitylog.1.jsonl';
	$cur = $dir . 'activitylog.jsonl';
	if (is_file($old)) $files[] = $old;
	if (is_file($cur)) $files[] = $cur;
	return $files;
}

/**
 * Normalise one decoded JSONL row. Returns null for unusable rows and coerces
 * non-string fields to '' so a hand-edited file cannot cause type errors.
 */
function al_normalize_row($row) {
	if (!is_array($row) || !isset($row['t']) || !is_numeric($row['t'])) return null;

	$out = array(
		't'      => (int)$row['t'],
		'ts'     => (isset($row['ts']) && is_string($row['ts'])) ? $row['ts'] : date('c', (int)$row['t']),
		'event'  => (isset($row['event']) && is_string($row['event'])) ? $row['event'] : '',
		'user'   => (isset($row['user']) && is_string($row['user'])) ? $row['user'] : '',
		'ip'     => (isset($row['ip']) && is_string($row['ip'])) ? $row['ip'] : '',
		'target' => (isset($row['target']) && is_string($row['target'])) ? $row['target'] : '',
		'result' => (isset($row['result']) && is_string($row['result'])) ? $row['result'] : 'ok',
		'src'    => (isset($row['src']) && is_string($row['src'])) ? $row['src'] : 'plugin',
		'meta'   => array(),
	);

	if (isset($row['meta']) && is_array($row['meta'])) {
		foreach ($row['meta'] as $key => $value) {
			if (is_string($key) && is_scalar($value)) $out['meta'][$key] = $value;
		}
	}

	return $out;
}

/**
 * Read all plugin records (ascending order as stored).
 * Malformed lines are ignored.
 */
function al_log_read($file = null) {
	$files = $file ? array($file) : al_log_files();
	$rows = array();

	foreach ($files as $path) {
		if (!is_file($path)) continue;

		$fh = @fopen($path, 'rb');
		if (!$fh) continue;

		@flock($fh, LOCK_SH);
		while (($line = fgets($fh)) !== false) {
			$line = trim($line);
			if ($line === '') continue;
			$row = json_decode($line, true);
			$row = al_normalize_row($row);
			if ($row === null) continue;
			$rows[] = $row;
		}
		@flock($fh, LOCK_UN);
		fclose($fh);
	}

	return $rows;
}

/**
 * Failed logins recorded by the core (login_functions.php writes
 * failedlogins.log for invalid user / invalid password). Read-only.
 */
function al_core_failed_rows($limit = AL_CORE_READ_LIMIT) {
	$file = al_log_dir() . 'failedlogins.log';
	if (!is_file($file)) return array();

	$xml = @simplexml_load_file($file, 'SimpleXMLElement', LIBXML_NOCDATA);
	if (!$xml) return array();

	$rows = array();
	foreach ($xml->entry as $entry) {
		$date = isset($entry->date) ? trim((string)$entry->date) : '';
		$t = $date !== '' ? strtotime($date) : false;
		if ($t === false) $t = 0;

		# The core may write two Username elements: one from a stale login cookie
		# via GS_Logging_Class::defaults(), then the attempted name. The attempted
		# name is appended last, so the last element wins. A single element works too.
		$user = '';
		foreach ($entry->Username as $usernameNode) {
			$user = trim((string)$usernameNode);
		}

		$rows[] = array(
			't'      => $t,
			'ts'     => date('c', $t),
			'event'  => 'login_failed',
			'user'   => $user,
			'ip'     => isset($entry->IP_Address) ? trim((string)$entry->IP_Address) : '',
			'target' => '',
			'result' => isset($entry->Reason) ? trim((string)$entry->Reason) : '',
			'src'    => 'core',
		);
	}

	if (count($rows) > $limit) $rows = array_slice($rows, -$limit);
	return $rows;
}

/**
 * Filter, sort (newest first) and paginate plugin + core records.
 *
 * @param array $filters event, user, from (ts), to (ts)
 * @return array rows, total, page, pages, per
 */
function al_log_query($filters = array(), $page = 1, $per = 50) {
	$rows = array_merge(al_log_read(), al_core_failed_rows());

	$ev   = isset($filters['event']) ? (string)$filters['event'] : '';
	$user = isset($filters['user']) ? trim((string)$filters['user']) : '';
	$from = isset($filters['from']) ? (int)$filters['from'] : 0;
	$to   = isset($filters['to']) ? (int)$filters['to'] : 0;

	$out = array();
	foreach ($rows as $row) {
		if ($ev !== '' && $row['event'] !== $ev) continue;
		if ($user !== '' && stripos((string)$row['user'], $user) === false) continue;
		if ($from > 0 && (int)$row['t'] < $from) continue;
		if ($to > 0 && (int)$row['t'] > $to) continue;
		$out[] = $row;
	}

	usort($out, function($a, $b) {
		if ((int)$a['t'] === (int)$b['t']) return 0;
		return ((int)$a['t'] > (int)$b['t']) ? -1 : 1;
	});

	$total = count($out);
	$per   = max(1, (int)$per);
	$pages = max(1, (int)ceil($total / $per));
	$page  = max(1, min((int)$page, $pages));
	$offset = ($page - 1) * $per;

	return array(
		'rows'  => array_slice($out, $offset, $per),
		'total' => $total,
		'page'  => $page,
		'pages' => $pages,
		'per'   => $per,
	);
}

/**
 * Prune one JSONL file in place while holding an exclusive lock.
 */
function al_prune_file($file, $cut) {
	if (!is_file($file)) return 0;

	$fh = @fopen($file, 'c+');
	if (!$fh) return 0;
	if (!@flock($fh, LOCK_EX)) { fclose($fh); return 0; }

	$raw = stream_get_contents($fh);
	$kept = array();
	$removed = 0;

	foreach (preg_split('/\R/', (string)$raw) as $line) {
		$line = trim($line);
		if ($line === '') continue;
		$row = json_decode($line, true);
		if (!is_array($row) || !isset($row['t'])) { $removed++; continue; }
		if ((int)$row['t'] < $cut) { $removed++; continue; }
		$kept[] = $line;
	}

	ftruncate($fh, 0);
	rewind($fh);
	if (!empty($kept)) fwrite($fh, implode("\n", $kept) . "\n");
	fflush($fh);
	@flock($fh, LOCK_UN);
	fclose($fh);

	return $removed;
}

/**
 * Remove plugin records older than $days days. $days = 0 keeps everything.
 * Applies to both the active and the rotated file.
 *
 * @return int number of removed records (including malformed lines)
 */
function al_log_prune($days) {
	$days = (int)$days;
	if ($days <= 0) return 0;

	$cut = time() - ($days * 86400);
	$removed = 0;

	$lock = al_lock_acquire();
	foreach (al_log_files() as $file) {
		$removed += al_prune_file($file, $cut);
	}
	al_lock_release($lock);

	return $removed;
}

/**
 * Delete all plugin records. Core failedlogins.log is left untouched.
 *
 * @return int number of removed records
 */
function al_log_clear() {
	$lock = al_lock_acquire();
	$count = count(al_log_read());
	foreach (al_log_files() as $file) @unlink($file);
	al_lock_release($lock);
	return $count;
}

/**
 * Summary used by the settings tab.
 */
function al_log_stats() {
	$rows = al_log_read();

	$oldest = 0;
	$newest = 0;
	foreach ($rows as $row) {
		$t = (int)$row['t'];
		if ($oldest === 0 || $t < $oldest) $oldest = $t;
		if ($t > $newest) $newest = $t;
	}

	$size = 0;
	foreach (al_log_files() as $path) $size += (int)@filesize($path);

	return array(
		'count'       => count($rows),
		'oldest'      => $oldest,
		'newest'      => $newest,
		'size'        => $size,
		'core_failed' => count(al_core_failed_rows()),
	);
}

/**
 * Lazy retention: runs at most once a day and only on a fraction of appends.
 * Reads only the small state file; the log itself is read only when the prune
 * actually runs. $force skips the probability gate (used by tests).
 *
 * @return bool true when a prune was executed
 */
function al_lazy_prune($force = false) {
	$config = al_config_get();
	$days = isset($config['retention_days']) ? (int)$config['retention_days'] : 0;
	if ($days <= 0) return false;

	if (!$force && mt_rand(1, AL_PRUNE_PROBABILITY) !== 1) return false;

	$last = 0;
	$stateFile = al_state_file();
	if (is_file($stateFile)) {
		$data = json_decode((string)@file_get_contents($stateFile), true);
		if (is_array($data) && isset($data['last_prune'])) $last = (int)$data['last_prune'];
	}
	if (time() - $last < AL_PRUNE_INTERVAL) return false;

	al_log_prune($days);
	@file_put_contents($stateFile, json_encode(array('last_prune' => time())), LOCK_EX);
	@chmod($stateFile, 0640);

	return true;
}

/**
 * Retention configuration (days). 0 means keep forever.
 */
function al_config_get() {
	$defaults = array('retention_days' => 90);
	$file = al_config_file();
	if (!is_file($file)) return $defaults;

	$data = json_decode((string)@file_get_contents($file), true);
	if (!is_array($data)) return $defaults;

	return array_merge($defaults, $data);
}

function al_config_set($days) {
	$days = (int)$days;
	if ($days < 0) $days = 0;
	if ($days > 3650) $days = 3650;

	$file = al_config_file();
	$dir  = dirname($file);
	if (!is_dir($dir)) @mkdir($dir, 0755, true);

	$ok = @file_put_contents($file, json_encode(array('retention_days' => $days)), LOCK_EX);
	if ($ok !== false) @chmod($file, 0640);

	return $ok !== false;
}
