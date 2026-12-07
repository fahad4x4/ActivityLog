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
define('AL_MAX_GENERATIONS', 5);  // rotated files kept: activitylog.1 … .N (config: max_generations)
define('AL_SCAN_CANDIDATES', 20000); // rows kept in memory for pagination (bounded read)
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
 * Path of one rotated generation. 1 = newest rotated file.
 */
function al_log_gen_file($generation) {
	return al_log_dir() . 'activitylog.' . (int)$generation . '.jsonl';
}

/**
 * How many rotated generations to keep: the config value when it is sane,
 * otherwise the built-in default.
 */
function al_max_generations() {
	$config = al_config_get();
	$n = isset($config['max_generations']) ? (int)$config['max_generations'] : AL_MAX_GENERATIONS;
	if ($n < 1) $n = 1;
	if ($n > 20) $n = 20;
	return $n;
}

/**
 * Rotate the active file once it grows past AL_MAX_BYTES, keeping N generations:
 * activitylog.1.jsonl is the newest rotated file and .N the oldest, which is
 * dropped on the next rotation. The caller must hold the plugin lock.
 *
 * rename() replaces the destination on POSIX, and we shift from the oldest end
 * so no generation is lost by overwriting it.
 */
function al_log_rotate_if_needed($file) {
	if (!is_file($file)) return;
	$size = @filesize($file);
	if ($size === false || $size < AL_MAX_BYTES) return;

	$max = al_max_generations();
	# drop the oldest generation, then shift .N-1 -> .N … .1 -> .2
	@unlink(al_log_gen_file($max));
	for ($i = $max - 1; $i >= 1; $i--) {
		$from = al_log_gen_file($i);
		if (is_file($from)) @rename($from, al_log_gen_file($i + 1));
	}
	@rename($file, al_log_gen_file(1));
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
	$files = array();
	# oldest generation first, then down to .1, then the active file
	for ($i = al_max_generations(); $i >= 1; $i--) {
		$gen = al_log_gen_file($i);
		if (is_file($gen)) $files[] = $gen;
	}
	$cur = al_log_dir() . 'activitylog.jsonl';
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

	$xml = @simplexml_load_file($file, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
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
 * Stream every file once and keep only what a single page view needs.
 *
 * Rows are decoded, counted and filtered on the fly; only the newest
 * $page*$per matches are retained (in a bounded heap), so memory stays flat as
 * the number of rotated generations grows. $AL_SCAN_CANDIDATES caps the depth
 * that can be paginated in one request.
 *
 * @return array rows, total, page, pages, per, stats
 */
function al_log_snapshot($filters = array(), $page = 1, $per = 50) {
	$ev   = isset($filters['event']) ? (string)$filters['event'] : '';
	$user = isset($filters['user']) ? trim((string)$filters['user']) : '';
	$from = isset($filters['from']) ? (int)$filters['from'] : 0;
	$to   = isset($filters['to']) ? (int)$filters['to'] : 0;

	$per = max(1, (int)$per);
	$page = max(1, (int)$page);
	$maxPage = max(1, (int)floor(AL_SCAN_CANDIDATES / $per));
	$page = min($page, $maxPage);
	$need = $page * $per;

	$total = 0;      # matching rows (plugin + core)
	$count = 0;      # plugin rows only, used by the stats
	$oldest = 0;
	$newest = 0;
	$seq = 0;
	$heap = new SplMinHeap();   # [t, seq, raw line]; smallest t falls out first

	$matches = function ($row) use ($ev, $user, $from, $to) {
		if ($ev !== '' && $row['event'] !== $ev) return false;
		if ($user !== '' && stripos((string)$row['user'], $user) === false) return false;
		if ($from > 0 && (int)$row['t'] < $from) return false;
		if ($to > 0 && (int)$row['t'] > $to) return false;
		return true;
	};
	$keep = function ($t, $seqNo, $line) use ($heap, $need) {
		$heap->insert(array($t, $seqNo, $line));
		if ($heap->count() > $need) $heap->extract();
	};

	foreach (al_log_files() as $path) {
		$fh = @fopen($path, 'rb');
		if (!$fh) continue;
		@flock($fh, LOCK_SH);
		while (($line = fgets($fh)) !== false) {
			$line = trim($line);
			if ($line === '') continue;
			$row = al_normalize_row(json_decode($line, true));
			if ($row === null) continue;
			$seq++;
			$count++;
			$t = (int)$row['t'];
			if ($oldest === 0 || $t < $oldest) $oldest = $t;
			if ($t > $newest) $newest = $t;
			if (!$matches($row)) continue;
			$total++;
			$keep($t, $seq, $line);
		}
		@flock($fh, LOCK_UN);
		fclose($fh);
	}

	# Core failed logins are read (bounded) and counted with the same rules.
	$coreRows = al_core_failed_rows();
	foreach ($coreRows as $row) {
		$seq++;
		if (!$matches($row)) continue;
		$total++;
		$keep((int)$row['t'], $seq, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	}

	$candidates = array();
	while (!$heap->isEmpty()) $candidates[] = $heap->extract();
	# newest first; equal timestamps keep their original file order
	usort($candidates, function ($a, $b) {
		if ($a[0] === $b[0]) return $a[1] <=> $b[1];
		return ($a[0] > $b[0]) ? -1 : 1;
	});

	$pages = max(1, (int)ceil($total / $per));
	$page = min($page, $pages);
	$offset = ($page - 1) * $per;
	$slice = array_slice($candidates, $offset, $per);

	$rows = array();
	foreach ($slice as $item) {
		$row = al_normalize_row(json_decode($item[2], true));
		if ($row !== null) $rows[] = $row;
	}

	$size = 0;
	foreach (al_log_files() as $path) $size += (int)@filesize($path);

	return array(
		'rows'  => $rows,
		'total' => $total,
		'page'  => $page,
		'pages' => $pages,
		'per'   => $per,
		'stats' => array(
			'count'       => $count,
			'oldest'      => $oldest,
			'newest'      => $newest,
			'size'        => $size,
			'core_failed' => count($coreRows),
		),
	);
}

/**
 * Count rows without keeping them: used when only the totals are needed.
 */
function al_log_totals() {
	$count = 0; $oldest = 0; $newest = 0; $size = 0;
	foreach (al_log_files() as $path) {
		$size += (int)@filesize($path);
		$fh = @fopen($path, 'rb');
		if (!$fh) continue;
		@flock($fh, LOCK_SH);
		while (($line = fgets($fh)) !== false) {
			$line = trim($line);
			if ($line === '') continue;
			$row = al_normalize_row(json_decode($line, true));
			if ($row === null) continue;
			$count++;
			$t = (int)$row['t'];
			if ($oldest === 0 || $t < $oldest) $oldest = $t;
			if ($t > $newest) $newest = $t;
		}
		@flock($fh, LOCK_UN);
		fclose($fh);
	}
	return array('count' => $count, 'oldest' => $oldest, 'newest' => $newest, 'size' => $size);
}

/**
 * Filter, sort (newest first) and paginate plugin + core records.
 *
 * @param array $filters event, user, from (ts), to (ts)
 * @return array rows, total, page, pages, per
 */
function al_log_query($filters = array(), $page = 1, $per = 50, $rows = null) {
	if ($rows === null) {
		# bounded, single pass: never loads the whole log into memory
		$snap = al_log_snapshot($filters, $page, $per);
		return array(
			'rows'  => $snap['rows'],
			'total' => $snap['total'],
			'page'  => $snap['page'],
			'pages' => $snap['pages'],
			'per'   => $snap['per'],
		);
	}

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
	# count by streaming, so clearing a large multi-generation log stays bounded
	$count = al_log_totals()['count'];
	foreach (al_log_files() as $file) @unlink($file);
	al_lock_release($lock);
	return $count;
}

/**
 * Summary used by the settings tab.
 */
function al_log_stats($rows = null, $coreFailed = null) {
	if ($rows === null) {
		$totals = al_log_totals();
		$totals['core_failed'] = $coreFailed !== null ? (int)$coreFailed : count(al_core_failed_rows());
		return $totals;
	}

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
		'core_failed' => $coreFailed !== null ? (int)$coreFailed : count(al_core_failed_rows()),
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
	$defaults = array('retention_days' => 90, 'max_generations' => AL_MAX_GENERATIONS);
	$file = al_config_file();
	if (!is_file($file)) return $defaults;

	$data = json_decode((string)@file_get_contents($file), true);
	if (!is_array($data)) return $defaults;

	return array_merge($defaults, $data);
}

function al_config_set($days, $maxGenerations = null) {
	$days = (int)$days;
	if ($days < 0) $days = 0;
	if ($days > 3650) $days = 3650;

	# keep the other settings when only the retention period is written
	$current = al_config_get();
	$gens = $maxGenerations === null ? (int)$current['max_generations'] : (int)$maxGenerations;
	if ($gens < 1) $gens = 1;
	if ($gens > 20) $gens = 20;

	$file = al_config_file();
	$dir  = dirname($file);
	if (!is_dir($dir)) @mkdir($dir, 0755, true);

	$payload = json_encode(array('retention_days' => $days, 'max_generations' => $gens));
	$ok = @file_put_contents($file, $payload, LOCK_EX);
	if ($ok !== false) @chmod($file, 0640);

	return $ok !== false;
}
