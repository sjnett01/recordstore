<?php
$limits = [(int)($config['app']['master_upload_max_bytes'] ?? 536870912)];
$phpFileLimit = ini_parse_quantity((string)ini_get('upload_max_filesize'));
$phpRequestLimit = ini_parse_quantity((string)ini_get('post_max_size'));
if ($phpFileLimit > 0) $limits[] = $phpFileLimit;
if ($phpRequestLimit > 0) $limits[] = $phpRequestLimit;
$formatLimit = static function (int $bytes): string {
    $mb = floor($bytes / 1048576 * 100) / 100;
    return $mb >= 1 ? $mb.' MB' : number_format($bytes).' bytes';
};
?>
<small>Maximum master file size: <?=e($formatLimit(min($limits)))?>.</small>
<small><?php if ($phpRequestLimit > 0): ?>Total upload limit (master, preview and artwork combined): <?=e($formatLimit($phpRequestLimit))?>, including form overhead.<?php else: ?>PHP has no total upload limit set for the master, preview and artwork combined.<?php endif; ?></small>
