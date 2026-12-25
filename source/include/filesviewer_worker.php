<?php
/* ============================================================================
   FILES VIEWER - background worker
   Copyright (C) 2026-27 Lazaros Chalkidis
   License: GPLv3
   ========================================================================= */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__ . '/filesviewer_api.php';
require_once __DIR__ . '/filesviewer_zip.php';
require_once __DIR__ . '/filesviewer_i18n.php';

$id  = (string)($argv[1] ?? '');
$dir = FilesViewerEndpoint::jobDir($id);
if ($dir === null) exit(1);

$raw  = @file_get_contents($dir . '/spec.json');
$spec = ($raw !== false) ? json_decode($raw, true) : null;
if (!is_array($spec)) {
    FilesViewerEndpoint::jobPatch($id, ['state' => 'error', 'message' => 'bad job spec']);
    exit(1);
}

FilesViewerWorker::run($id, $dir, $spec);

final class FilesViewerWorker
{
    private const CHUNK = 1048576;

    private static string $id;
    private static string $dir;
    private static int    $bytesTotal = 0;
    private static int    $bytesDone  = 0;
    private static int    $itemsTotal = 0;
    private static int    $itemsDone  = 0;
    private static string $current    = '';
    private static array  $failed     = [];
    private static float  $lastFlush  = 0.0;
    private static float  $t0         = 0.0;
    private static string $op         = '';
    private static bool   $wipe       = false;
    private static array  $perms      = [];
    private static int    $counted    = 0;
    private static bool   $halt       = false;

    public static function run(string $id, string $dir, array $spec): void
    {
        self::$id  = $id;
        self::$dir = $dir;
        self::$t0  = microtime(true);
        self::$op  = (string)($spec['op'] ?? '');

        register_shutdown_function(function () use ($id) {
            $st = FilesViewerEndpoint::jobRead($id);
            if (is_array($st) && !in_array($st['state'] ?? '', ['done', 'cancelled', 'error'], true)) {
                self::putAttrs();
                if (self::$xDest !== '') FilesViewerEndpoint::removeTree(self::$xDest);
                FilesViewerEndpoint::jobPatch($id, ['state' => 'error', 'message' => 'the job stopped unexpectedly', 'current' => '']);
                self::notify('error', 'the job stopped unexpectedly');
            }
            self::log();
        });
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT, SIGHUP] as $sig) pcntl_signal($sig, function () { exit(1); });
        }

        $op       = (string)($spec['op'] ?? '');
        if ($op === 'space')   { self::spaceScan($spec); return; }
        if ($op === 'search')  { self::search($spec);    return; }
        if ($op === 'checksum') { self::checksum($spec); return; }
        if ($op === 'extract') { self::extract($spec);   return; }
        if ($op === 'compress') { self::compress($spec); return; }
        if ($op === 'delete' || $op === 'recycle_purge') { self::wipe($spec); return; }
        if (in_array($op, ['chmod', 'chown', 'newperms'], true)) { self::perms($spec); return; }

        $sources  = is_array($spec['sources'] ?? null) ? $spec['sources'] : [];
        $dest     = (string)($spec['dest'] ?? '');
        $conflict = (string)($spec['conflict'] ?? 'rename');

        if (($op !== 'copy' && $op !== 'move') || !$sources || !is_dir($dest)) {
            self::patch(['state' => 'error', 'message' => 'bad job spec']);
            return;
        }

        if (FilesViewerEndpoint::safePath($dest, 'dir') === null) {
            self::patch(['state' => 'error', 'message' => 'bad job spec']);
            return;
        }
        foreach ($sources as $s) {
            if (FilesViewerEndpoint::safeEntry((string)$s) === null) {
                self::patch(['state' => 'error', 'message' => 'bad job spec']);
                return;
            }
        }

        $sizes = self::measureAll($sources);
        if ($sizes === null) return;

        FilesViewerEndpoint::tidy($dest, $id);
        foreach (array_chunk($sources, self::XA_BATCH) as $set) {
            self::$xaTop = $set;
            foreach ($set as $s) {
                if (self::cancelled()) break 2;
                self::processTop((string)$s, $dest, $op, $conflict, $sizes[$s]);
            }
        }
        self::putAttrs();
        self::finish();
    }

    private static function finish(): void
    {
        if (self::cancelled()) {
            self::patch(['state' => 'cancelled', 'current' => '']);
            return;
        }
        self::flush(true);
        self::patch(['state' => 'done', 'current' => ''] + self::failedState());
        self::notify('done');
    }

    private static function wipe(array $spec): void
    {
        $bin  = self::$op === 'recycle_purge';
        $list = [];
        foreach ((array)($spec['sources'] ?? []) as $s) {
            $real = $bin ? FilesViewerEndpoint::eventPath((string)$s) : FilesViewerEndpoint::safeEntry((string)$s);
            if ($real === null || (!$bin && FilesViewerEndpoint::isProtectedPath($real))) self::fail((string)$s, 'not there any more, or not allowed');
            else $list[] = $real;
        }

        self::$wipe = true;
        if (self::measureAll($list) === null) return;
        foreach ($list as $path) self::remove($path);
        if ($bin) {
            $bins = array_values(array_unique(array_map('dirname', $list)));
            FilesViewerEndpoint::sweepBins($bins, $bins);
        }
        self::finish();
    }

    private static function remove(string $path): bool
    {
        if (self::cancelled()) return false;
        if (is_link($path) || !is_dir($path)) {
            $ok = @unlink($path);
        } else {
            $ok = true;
            foreach (@scandir($path) ?: [] as $e) {
                if ($e !== '.' && $e !== '..') $ok = self::remove($path . '/' . $e) && $ok;
            }
            if (!$ok) return false;
            $ok = @rmdir($path);
        }
        if (!$ok) return self::fail($path, 'could not be deleted');
        self::$itemsDone++;
        self::flush(false, basename($path));
        return true;
    }

    private static function perms(array $spec): void
    {
        $list = [];
        foreach ((array)($spec['sources'] ?? []) as $s) {
            $real = FilesViewerEndpoint::safeEntry((string)$s);
            if ($real === null) self::fail((string)$s, 'not there any more, or not allowed');
            elseif (is_link($real) && self::$op !== 'newperms') self::fail($real, 'links are left as they are');
            else $list[] = $real;
        }

        self::$perms = $spec;
        if (self::measureAll($list) === null) return;
        foreach ($list as $path) self::setPerms($path);
        self::finish();
    }

    private static function setPerms(string $path): void
    {
        $link = is_link($path);
        $dir  = !$link && is_dir($path);
        if ($link && isset(self::$perms['file'])) return;
        if ($dir && self::$perms['deep']) {
            $names = @scandir($path);
            if ($names === false) self::fail($path, 'cannot be read');
            foreach ($names ?: [] as $e) {
                if ($e === '.' || $e === '..' || self::skipsBin($path, $e)) continue;
                self::setPerms($path . '/' . $e);
                if (self::cancelled()) return;
            }
        }
        if (self::cancelled()) return;

        $ok   = FilesViewerEndpoint::chownOne($path, self::$perms['uid'], self::$perms['gid']);
        $mode = self::$perms[$dir ? 'dir' : 'file'] ?? null;
        if ($mode !== null) $ok = @chmod($path, $mode) && $ok;
        if (!$ok) { self::fail($path, 'could not be changed'); return; }
        self::$itemsDone++;
        self::flush(false, basename($path));
    }

    private static function log(): void
    {
        if (!in_array(self::$op, FilesViewerEndpoint::LOGGED_JOBS, true)) return;
        $st = FilesViewerEndpoint::jobRead(self::$id) ?? [];
        FilesViewerEndpoint::audit(self::$op, ['job' => self::$id, 'state' => $st['state'] ?? 'error', 'items' => self::$itemsDone]
            + (($st['message'] ?? '') !== '' ? ['message' => $st['message']] : []) + (self::$failed ? ['failed' => count(self::$failed)] : []));
        $list = self::failedState();
        foreach ($list['failed'] as $f) FilesViewerEndpoint::audit(self::$op, ['job' => self::$id, 'failed' => $f]);
        if ($list['failed_more']) FilesViewerEndpoint::audit(self::$op, ['job' => self::$id, 'failed' => 'and ' . $list['failed_more'] . ' more']);
    }

    private const NOTIFY_AFTER = 60;

    private static function notify(string $state, string $detail = ''): void
    {
        if (microtime(true) - self::$t0 < self::NOTIFY_AFTER) return;
        if (!FilesViewerEndpoint::config()['notify']) return;
        $bin = '/usr/local/emhttp/webGui/scripts/notify';
        if (!is_executable($bin)) return;

        $dynamix = @parse_ini_file('/boot/config/plugins/dynamix/dynamix.cfg', true) ?: [];
        fv_i18n_init($dynamix['display']['locale'] ?? '');

        $ok    = $state === 'done';
        $title = ['copy'     => $ok ? fv_t('Copy finished')     : fv_t('Copy failed'),
                  'move'     => $ok ? fv_t('Move finished')     : fv_t('Move failed'),
                  'extract'  => $ok ? fv_t('Extract finished')  : fv_t('Extract failed'),
                  'compress' => $ok ? fv_t('Compress finished') : fv_t('Compress failed'),
                  'checksum' => $ok ? fv_t('Checksum finished') : fv_t('Checksum failed'),
                  'chmod'    => $ok ? fv_t('Permission change finished') : fv_t('Permission change failed'),
                  'newperms' => $ok ? fv_t('Permission change finished') : fv_t('Permission change failed'),
                  'chown'    => $ok ? fv_t('Owner change finished') : fv_t('Owner change failed'),
                  'delete'   => $ok ? fv_t('Delete finished')   : fv_t('Delete failed')][self::$wipe ? 'delete' : self::$op] ?? '';
        if ($title === '') return;
        $took = self::fmtDur((int)round(microtime(true) - self::$t0));
        if ($ok) {
            $what = self::$itemsDone === 1 ? fv_t('1 item') : fv_t('{count} items', ['count' => self::$itemsDone]);
            if (!self::$wipe && !self::$perms) $what .= ', ' . self::fmtBytes(self::$bytesDone);
            $desc = fv_t('{what} in {time}', ['what' => $what, 'time' => $took]);
            $skipped = count(self::$failed) + self::$xSkipped + self::$cSkipped;
            if ($skipped > 0) $desc .= ', ' . fv_t('{count} skipped', ['count' => $skipped]);
            if ($detail !== '') $desc .= ' - ' . $detail;
            if (self::$xCut) $desc .= ', ' . fv_t('the archive may have been cut short');
        } else {
            $desc = fv_t('{error} after {time}', ['error' => fv_t($detail), 'time' => $took]);
        }
        @exec(escapeshellarg($bin) . ' -e "Files Viewer" -s ' . escapeshellarg($title)
            . ' -d ' . escapeshellarg($desc) . ' -i ' . ($ok ? 'normal' : 'warning')
            . ' -l /Tools/FilesViewerTool > /dev/null 2>&1');
    }

    private static function fmtDur(int $s): string
    {
        if ($s < 60) return $s . ' s';
        if ($s < 3600) return intdiv($s, 60) . ' min ' . ($s % 60) . ' s';
        return intdiv($s, 3600) . ' h ' . intdiv($s % 3600, 60) . ' min';
    }

    private static function fmtBytes(int $b): string
    {
        $u = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $v = (float)$b;
        while ($v >= 1000 && $i < 4) { $v /= 1000; $i++; }
        return ($i >= 3 ? rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') : (string)round($v)) . ' ' . $u[$i];
    }

    private static function measureAll(array $sources): ?array
    {
        @set_time_limit(0);
        self::patch(['state' => 'running', 'op' => self::$op, 'bytes_total' => 0, 'bytes_done' => 0,
                     'items_total' => 0, 'items_done' => 0, 'current' => '']);
        $sizes = [];
        foreach ($sources as $s) {
            $sizes[$s] = self::measure((string)$s);
            self::$bytesTotal += $sizes[$s][0];
            self::$itemsTotal += $sizes[$s][1];
        }
        if (self::cancelled()) {
            self::patch(['state' => 'cancelled']);
            return null;
        }
        self::patch(['counted' => 0, 'bytes_total' => self::$bytesTotal, 'items_total' => self::$itemsTotal]);
        return $sizes;
    }

    private static function measure(string $path): array
    {
        self::$counted++;
        if (microtime(true) - self::$lastFlush > 0.4) {
            self::$lastFlush = microtime(true);
            self::$halt = self::cancelled();
            self::patch(['counted' => self::$counted]);
        }
        if (is_link($path)) return [0, isset(self::$perms['file']) ? 0 : 1];
        if (is_file($path)) return [(int)@filesize($path), 1];
        $whole = self::$wipe || self::$perms;
        if (!is_dir($path) || (self::$perms && !self::$perms['deep'])) return [0, $whole ? 1 : 0];
        $b = 0; $n = $whole ? 1 : 0;
        foreach (@scandir($path) ?: [] as $e) {
            if (self::$halt) break;
            if ($e === '.' || $e === '..' || self::skipsBin($path, $e)) continue;
            [$cb, $cn] = self::measure($path . '/' . $e);
            $b += $cb; $n += $cn;
        }
        return [$b, $n];
    }

    private static function skipsBin(string $dir, string $e): bool
    {
        return $e === FilesViewerEndpoint::BIN_DIR && !self::$wipe && (self::$op !== 'move' || FilesViewerEndpoint::isShareRoot($dir));
    }

    private static function processTop(string $src, string $dest, string $op, string $conflict, array $size): void
    {
        $base   = basename($src);
        $target = $dest . '/' . $base;
        $move   = $op === 'move';

        if (FilesViewerEndpoint::ontoItself($src, $target, $op, $conflict)) {
            self::fail($src, 'already in that folder');
            return;
        }

        if (file_exists($target) || is_link($target)) {
            if ($conflict === 'skip')   return;
            if ($conflict === 'rename') $target = self::freeName($dest, $base);
        }

        $bin = !is_link($src) && FilesViewerEndpoint::isShareRoot($src) && is_dir($src . '/' . FilesViewerEndpoint::BIN_DIR);
        if ($move && !$bin && !file_exists($target) && !is_link($target) && self::sameDevice($src, $dest) && @rename($src, $target)) {
            self::$bytesDone += $size[0];
            self::$itemsDone += $size[1];
            self::flush(true);
            return;
        }

        if (self::$xaTop) {
            self::$xaOn  = self::hasAttrs(self::$xaTop);
            self::$xaGot = self::attrs(self::$xaTop);
            self::$xaTop = [];
        }
        $attrs = self::$xaGot[$src] ?? '';
        if (is_dir($src) && !is_link($src)) {
            self::copyDir($src, $target, $move, $conflict === 'overwrite', $attrs);
        } else {
            self::copyOne($src, $target, $move, $attrs);
        }
    }

    private static function fail(string $src, string $why): bool
    {
        self::$failed[] = basename($src) . ' - ' . $why;
        return false;
    }

    private static function failedState(): array
    {
        return ['failed' => array_slice(self::$failed, 0, 40), 'failed_more' => max(0, count(self::$failed) - 40)];
    }

    private static function copyDir(string $src, string $target, bool $move, bool $overwrite, string $attrs): bool
    {
        $st    = @stat($src);
        $names = @scandir($src);
        if ($st === false || $names === false) return self::fail($src, 'cannot be read');
        if (is_link($target) || (file_exists($target) && !is_dir($target))) return self::fail($src, 'something else has that name there');
        $new = !is_dir($target);
        if ($new) {
            if (!@mkdir($target, 0755)) return self::fail($src, 'cannot create the folder');
            self::copyMeta($st, $target);
            if ($attrs !== '') self::$xaSet[$target] = $attrs;
        } else {
            FilesViewerEndpoint::tidy($target, self::$id);
        }

        $ok = true;
        foreach (array_chunk(array_diff($names, ['.', '..']), self::XA_BATCH) as $set) {
            $xa = self::attrs(array_map(static function ($e) use ($src) { return $src . '/' . $e; }, $set));
            foreach ($set as $e) {
                if (self::cancelled()) { $ok = false; break 2; }
                $cs = $src . '/' . $e;
                $ct = $target . '/' . $e;
                if (self::skipsBin($src, $e)) {
                    $ok = self::fail($src, $move ? 'its Recycle Bin stays, so the folder stays too' : 'its Recycle Bin was left out');
                } elseif (is_dir($cs) && !is_link($cs)) {
                    $ok = self::copyDir($cs, $ct, $move, $overwrite, $xa[$cs] ?? '') && $ok;
                } elseif (!$overwrite && (file_exists($ct) || is_link($ct))) {
                    $ok = self::fail($cs, 'the name is taken there');
                } else {
                    $ok = self::copyOne($cs, $ct, $move, $xa[$cs] ?? '') && $ok;
                }
            }
        }
        if ($new && is_dir($target)) @touch($target, $st['mtime']);
        if (!$ok || !$move) return $ok;
        return @rmdir($src) || self::fail($src, 'copied, but the original folder could not be removed');
    }

    private static function copyOne(string $src, string $target, bool $move, string $attrs): bool
    {
        if (self::cancelled()) return false;

        $st = @lstat($src);
        if ($st === false) return self::fail($src, 'cannot be read');
        if (is_dir($target) && !is_link($target)) return self::fail($src, 'a folder has that name there');
        self::flush(true, basename($src));

        if ($move && self::sameDevice($src, dirname($target)) && @rename($src, $target)) {
            if (self::sameInode($src, $target)) @unlink($src);
            self::$bytesDone += is_link($target) ? 0 : (int)$st['size'];
            self::$itemsDone++;
            self::flush();
            return true;
        }

        $tmp = dirname($target) . '/.fvcopy-' . self::$id . '.part';
        self::$xDest = $tmp;
        $why = is_link($src) ? self::copyLink($src, $tmp) : self::copyBytes($src, $tmp, $st);
        if ($why === '' && $move && basename($src) === basename($target) && @lstat(dirname($src) . '/' . basename($tmp)) !== false) {
            $why = 'already in that folder';
        }
        if ($why === '' && !@rename($tmp, $target)) $why = 'cannot replace what is there';
        if ($why !== '') @unlink($tmp);
        self::$xDest = '';
        if ($why === 'cancelled') return false;
        if ($why !== '') return self::fail($src, $why);

        if ($attrs !== '') {
            self::$xaSet[$target] = $attrs;
            if (count(self::$xaSet) >= self::XA_BATCH || microtime(true) - self::$xaAt > 5) self::putAttrs();
        }
        self::$itemsDone++;
        self::flush();
        if (!$move) return true;

        $now = @lstat($src);
        if ($now === false || $now['size'] !== $st['size'] || $now['mtime'] !== $st['mtime']) {
            return self::fail($src, 'changed while it was being moved, the original was kept');
        }
        return @unlink($src) || self::fail($src, 'copied, but the original could not be removed');
    }

    private static function copyLink(string $src, string $tmp): string
    {
        $to = @readlink($src);
        return ($to !== false && @symlink($to, $tmp)) ? '' : 'the disk there cannot hold links';
    }

    private static function copyBytes(string $src, string $tmp, array $st): string
    {
        if (!is_file($src)) return 'not a regular file';
        $in = @fopen($src, 'rb');
        if ($in === false) return 'cannot be read';
        $out = @fopen($tmp, 'xb');
        if ($out === false) { fclose($in); return 'cannot write in that folder'; }

        $why = ''; $got = 0;
        while (!feof($in)) {
            if (self::cancelled()) { $why = 'cancelled'; break; }
            $buf = @fread($in, self::CHUNK);
            if ($buf === false) { $why = 'read failed'; break; }
            if ($buf === '') continue;
            if (@fwrite($out, $buf) !== strlen($buf)) { $why = 'write failed, the disk may be full'; break; }
            $got += strlen($buf);
            self::$bytesDone += strlen($buf);
            self::flush();
        }
        fclose($in); fclose($out);
        if ($why === '') self::copyMeta($st, $tmp);
        clearstatcache(true, $tmp);
        if ($why === '' && $got < $st['size']) $why = 'read failed';
        if ($why === '' && @filesize($tmp) !== $got) $why = 'write failed, the disk may be full';
        return $why;
    }

    private static function copyMeta(array $st, string $target): void
    {
        @chmod($target, $st['mode'] & 07777);
        @chown($target, $st['uid']);
        @chgrp($target, $st['gid']);
        @touch($target, $st['mtime']);
    }

    private const XA_BATCH = 200;

    private static bool  $xaOn  = false;
    private static array $xaTop = [];
    private static array $xaGot = [];
    private static array $xaSet = [];
    private static float $xaAt  = 0.0;

    private static function hasAttrs(array $paths): bool
    {
        $p = @proc_open(array_merge(['getfattr', '-R', '-P', '-h', '-m', FilesViewerEndpoint::XA_KEEP, '--absolute-names', '--'], $paths),
                        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $io);
        if (!is_resource($p)) return false;
        $any = false;
        while (!$any && !feof($io[1]) && !self::cancelled()) {
            $r = [$io[1]]; $w = $e = null;
            if (@stream_select($r, $w, $e, 0, 400000)) $any = fgets($io[1]) !== false;
        }
        fclose($io[1]);
        proc_terminate($p);
        proc_close($p);
        return $any;
    }

    private static function attrs(array $paths): array
    {
        return self::$xaOn ? FilesViewerEndpoint::readAttrs($paths) : [];
    }

    private static function putAttrs(): void
    {
        self::$xaAt = microtime(true);
        if (self::$xaSet) FilesViewerEndpoint::writeAttrs(self::$xaSet);
        self::$xaSet = [];
    }

    private static function sameDevice(string $a, string $dir): bool
    {
        $sa = @lstat($a); $sd = @stat($dir);
        return $sa !== false && $sd !== false && $sa['dev'] === $sd['dev'];
    }

    private static function sameInode(string $a, string $b): bool
    {
        $sa = @lstat($a); $sb = @lstat($b);
        return $sa !== false && $sb !== false && $sa['dev'] === $sb['dev'] && $sa['ino'] === $sb['ino'];
    }

    private static function freeName(string $dir, string $base): string
    {
        $dot  = strrpos($base, '.');
        $name = ($dot !== false && $dot > 0) ? substr($base, 0, $dot) : $base;
        $ext  = ($dot !== false && $dot > 0) ? substr($base, $dot)    : '';
        for ($i = 1; $i < 10000; $i++) {
            $cand = $dir . '/' . $name . ' (' . $i . ')' . $ext;
            if (!file_exists($cand) && !is_link($cand)) return $cand;
        }
        return $dir . '/' . $name . ' (' . uniqid() . ')' . $ext;
    }

    private static function cancelled(): bool
    {
        return file_exists(self::$dir . '/cancel');
    }

    private static function flush(bool $force = false, ?string $current = null): void
    {
        if ($current !== null) self::$current = $current;
        $now = microtime(true);
        if (!$force && ($now - self::$lastFlush) < 0.4) return;
        self::$lastFlush = $now;
        self::patch(['bytes_done' => self::$bytesDone, 'items_done' => self::$itemsDone, 'current' => self::$current]);
    }

    private static function patch(array $p): void
    {
        FilesViewerEndpoint::jobPatch(self::$id, $p);
    }

    private const EXTRACT_RESERVE = 268435456;
    private const X_SHORT         = 'the archive ended early';

    private static string $xDest   = '';
    private static string $xRoot   = '';
    private static array  $xBasis  = [];
    private static int    $xSkipped = 0;
    private static string $xError  = '';
    private static bool   $xCut    = false;

    private static function extract(array $spec): void
    {
        $archive = (string)($spec['archive'] ?? '');
        $dest    = (string)($spec['dest'] ?? '');
        $name    = (string)($spec['name'] ?? '');
        $single  = (string)($spec['single'] ?? '');
        $fmt     = (string)($spec['format'] ?? '');

        if (FilesViewerEndpoint::safePath($archive, 'file') === null
            || FilesViewerEndpoint::safePath(dirname($dest), 'dir') === null
            || basename($dest) !== '.fvextract-' . self::$id
            || FilesViewerEndpoint::safeName($name) === null
            || ($single !== '' && FilesViewerEndpoint::safeName($single) === null)
            || file_exists($dest) || is_link($dest)
            || !in_array($fmt, ['zip', 'tar', 'tgz', 'tbz2', 'txz'], true)) {
            self::patch(['state' => 'error', 'message' => 'bad job spec']);
            return;
        }

        $basis = @stat(dirname($dest));
        if ($basis === false || !@mkdir($dest, 0755)) {
            self::patch(['state' => 'error', 'message' => 'cannot create the folder']);
            return;
        }
        @chown($dest, $basis['uid']); @chgrp($dest, $basis['gid']); @chmod($dest, $basis['mode'] & 0777);
        $root = realpath($dest);
        if ($root === false) { @rmdir($dest); self::patch(['state' => 'error', 'message' => 'cannot create the folder']); return; }

        self::$xDest = $dest; self::$xRoot = $root; self::$xBasis = $basis;
        @set_time_limit(0);
        self::patch(['state' => 'running', 'op' => 'extract', 'bytes_total' => 0, 'bytes_done' => 0,
                     'items_total' => 0, 'items_done' => 0, 'current' => '']);

        $ok = ($fmt === 'zip') ? self::extractZip($archive) : self::extractTar($archive, $fmt);

        if (self::cancelled()) {
            FilesViewerEndpoint::removeTree($dest);
            self::patch(['state' => 'cancelled', 'current' => '']);
            return;
        }
        if (!$ok) {
            FilesViewerEndpoint::removeTree($dest);
            $msg = self::$xError !== '' ? self::$xError : 'extract failed';
            self::patch(['state' => 'error', 'message' => $msg, 'current' => '']);
            self::notify('error', $msg);
            return;
        }
        $final = self::settleExtract($dest, $name, $single);
        if ($final === null) {
            FilesViewerEndpoint::removeTree($dest);
            self::patch(['state' => 'error', 'message' => 'cannot place what was extracted next to the archive', 'current' => '']);
            self::notify('error', 'cannot place what was extracted next to the archive');
            return;
        }
        self::$xDest = '';
        self::flush(true);
        self::patch(['state' => 'done', 'current' => '', 'skipped' => self::$xSkipped,
                     'items_total' => max(self::$itemsTotal, self::$itemsDone), 'bytes_total' => max(self::$bytesTotal, self::$bytesDone),
                     'name' => basename($final), 'is_dir' => is_dir($final), 'cut' => self::$xCut] + self::failedState());
        self::notify('done', basename($final));
    }

    private static $cOut   = null;
    private static ?FilesViewerZip $cZip = null;
    private static $cGz    = null;
    private static string $cPart  = '';
    private static array  $cBasis = [];
    private static int    $cSkipped = 0;

    private static function compress(array $spec): void
    {
        $sources = is_array($spec['sources'] ?? null) ? $spec['sources'] : [];
        $dest    = (string)($spec['dest'] ?? '');
        $fmt     = (string)($spec['format'] ?? '');
        $parent  = dirname($dest);

        if (!$sources || !in_array($fmt, ['zip', 'tgz'], true)
            || FilesViewerEndpoint::safePath($parent, 'dir') === null
            || FilesViewerEndpoint::safeName(basename($dest)) === null
            || file_exists($dest) || is_link($dest)) {
            self::patch(['state' => 'error', 'message' => 'bad job spec']);
            return;
        }
        foreach ($sources as $src) {
            if (FilesViewerEndpoint::safeEntry((string)$src) === null || dirname((string)$src) !== $parent) {
                self::patch(['state' => 'error', 'message' => 'bad job spec']);
                return;
            }
        }

        if (self::measureAll($sources) === null) return;

        if (!self::roomFor(self::$bytesTotal, $parent)) {
            self::patch(['state' => 'error', 'message' => self::$xError, 'current' => '']);
            return;
        }

        self::$cPart  = $parent . '/.fvcompress-' . self::$id . '.part';
        self::$cBasis = @stat($parent) ?: [];
        self::$cOut   = @fopen(self::$cPart, 'wb');
        if (self::$cOut === false) {
            self::patch(['state' => 'error', 'message' => 'cannot write in this folder', 'current' => '']);
            return;
        }
        self::$xDest = self::$cPart;
        if ($fmt === 'zip') self::$cZip = new FilesViewerZip(static function (string $buf): bool { return self::cWrite($buf, 'zip'); });
        else self::$cGz = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);

        $ok = true;
        foreach ($sources as $src) {
            if (!self::packTree((string)$src, basename((string)$src), $fmt)) { $ok = false; break; }
        }
        if ($ok) $ok = ($fmt === 'zip') ? self::$cZip->finish() : self::tarFinish();
        fclose(self::$cOut);
        if ($fmt === 'zip' && self::$cZip->error !== '') self::$xError = self::$cZip->error;

        if (self::cancelled() || !$ok) {
            @unlink(self::$cPart);
            self::$xDest = '';
            if (self::cancelled()) { self::patch(['state' => 'cancelled', 'current' => '']); return; }
            $msg = self::$xError !== '' ? self::$xError : 'compress failed';
            self::patch(['state' => 'error', 'message' => $msg, 'current' => '']);
            self::notify('error', $msg);
            return;
        }
        if (!@rename(self::$cPart, $dest)) {
            @unlink(self::$cPart);
            self::$xDest = '';
            self::patch(['state' => 'error', 'message' => 'cannot write in this folder', 'current' => '']);
            self::notify('error', 'cannot write in this folder');
            return;
        }
        if (self::$cBasis) { @chown($dest, self::$cBasis['uid']); @chgrp($dest, self::$cBasis['gid']); @chmod($dest, self::$cBasis['mode'] & 0666); }
        self::$xDest = '';
        self::flush(true);
        self::patch(['state' => 'done', 'current' => '', 'skipped' => self::$cSkipped, 'name' => basename($dest)] + self::failedState());
        self::notify('done', basename($dest));
    }

    private static function packTree(string $path, string $rel, string $fmt): bool
    {
        if (self::cancelled()) return false;
        if (is_link($path)) { self::$cSkipped++; return true; }
        $st = @stat($path);
        if ($st === false) { self::$failed[] = $rel . ' - cannot read'; return true; }
        if (is_dir($path)) {
            if (!self::packEntry($rel . '/', $st, null, $fmt)) return false;
            $names = @scandir($path);
            if ($names === false) { self::$failed[] = $rel . ' - cannot read'; return true; }
            foreach ($names as $e) {
                if ($e === '.' || $e === '..') continue;
                if (self::skipsBin($path, $e)) { self::$failed[] = $rel . ' - its Recycle Bin was left out'; continue; }
                if (!self::packTree($path . '/' . $e, $rel . '/' . $e, $fmt)) return false;
            }
            return true;
        }
        $in = @fopen($path, 'rb');
        if ($in === false) { self::$failed[] = $rel . ' - cannot read'; return true; }
        self::flush(true, basename($path));
        $ok = self::packEntry($rel, $st, $in, $fmt);
        fclose($in);
        if ($ok) self::$itemsDone++;
        return $ok;
    }

    private static function packEntry(string $name, array $st, $in, string $fmt): bool
    {
        if ($fmt !== 'zip') return self::tarEntry($name, $st, $in);
        if ($in === null) return self::$cZip->dir($name, (int)$st['mtime'], (int)$st['mode']);
        return self::$cZip->file($name, $in, (int)$st['size'], (int)$st['mtime'], (int)$st['mode'], static function (int $n): bool {
            self::$bytesDone += $n;
            self::flush();
            return !self::cancelled();
        });
    }

    private static function cWrite(string $buf, string $fmt, int $flush = ZLIB_NO_FLUSH): bool
    {
        if ($fmt !== 'zip') $buf = deflate_add(self::$cGz, $buf, $flush);
        if (@fwrite(self::$cOut, $buf) !== strlen($buf)) { self::$xError = 'write failed, the disk may be full'; return false; }
        return true;
    }

    private static function tarField(int $v, int $len): string
    {
        $oct = decoct($v);
        if (strlen($oct) < $len) return str_pad($oct, $len - 1, '0', STR_PAD_LEFT) . "\0";
        $b = '';
        for ($i = 0; $i < $len - 1; $i++) { $b = chr($v & 0xFF) . $b; $v >>= 8; }
        return chr(0x80) . $b;
    }

    private static function tarHeader(string $name, string $type, int $size, int $mode, int $uid, int $gid, int $mtime): string
    {
        $h  = str_pad(substr($name, 0, 100), 100, "\0");
        $h .= self::tarField($mode & 07777, 8) . self::tarField($uid, 8) . self::tarField($gid, 8);
        $h .= self::tarField($size, 12) . self::tarField($mtime, 12);
        $un = function_exists('posix_getpwuid') ? (string)(posix_getpwuid($uid)['name'] ?? '') : '';
        $gn = function_exists('posix_getgrgid') ? (string)(posix_getgrgid($gid)['name'] ?? '') : '';
        $h .= '        ' . $type . str_repeat("\0", 100) . "ustar\0" . '00' . str_pad(substr($un, 0, 31), 32, "\0") . str_pad(substr($gn, 0, 31), 32, "\0");
        $h .= self::tarField(0, 8) . self::tarField(0, 8) . str_repeat("\0", 155);
        $h  = str_pad($h, 512, "\0");
        $sum = 0;
        for ($i = 0; $i < 512; $i++) $sum += ord($h[$i]);
        return substr_replace($h, str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ", 148, 8);
    }

    private static function tarEntry(string $name, array $st, $in): bool
    {
        $isDir = ($in === null);
        $size  = $isDir ? 0 : (int)$st['size'];
        if (strlen($name) > 100) {
            $long = $name . "\0";
            $lh = self::tarHeader('././@LongLink', 'L', strlen($long), 0644, 0, 0, 0);
            if (!self::cWrite($lh . $long . str_repeat("\0", (512 - strlen($long) % 512) % 512), 'tgz')) return false;
        }
        $hdr = self::tarHeader($name, $isDir ? '5' : '0', $size, (int)$st['mode'], (int)$st['uid'], (int)$st['gid'], (int)$st['mtime']);
        if (!self::cWrite($hdr, 'tgz')) return false;
        if ($isDir) return true;
        $left = $size;
        while ($left > 0) {
            if (self::cancelled()) return false;
            $buf = fread($in, min(self::CHUNK, $left));
            if ($buf === false || $buf === '') { self::$xError = 'read failed, a file changed while it was being packed'; return false; }
            $left -= strlen($buf);
            self::$bytesDone += strlen($buf);
            if (!self::cWrite($buf, 'tgz')) return false;
            self::flush();
        }
        $pad = (512 - $size % 512) % 512;
        return $pad === 0 || self::cWrite(str_repeat("\0", $pad), 'tgz');
    }

    private static function tarFinish(): bool
    {
        return self::cWrite(str_repeat("\0", 1024), 'tgz', ZLIB_FINISH);
    }

    private static function settleExtract(string $tmp, string $name, string $single): ?string
    {
        $parent = dirname($tmp);
        $names  = array_values(array_diff(scandir($tmp) ?: [], ['.', '..']));
        if (count($names) === 1 && !is_link($tmp . '/' . $names[0])) {
            $final = self::freeSpot($parent, $single !== '' ? $single : $names[0]);
            if (!@rename($tmp . '/' . $names[0], $final)) return null;
            @rmdir($tmp);
            return $final;
        }
        $final = self::freeSpot($parent, $name);
        return @rename($tmp, $final) ? $final : null;
    }

    private static function freeSpot(string $parent, string $base): string
    {
        $cand = $parent . '/' . $base;
        if (!file_exists($cand) && !is_link($cand)) return $cand;
        return FilesViewerEndpoint::freeNamePath($parent, $base);
    }

    private static function entryTarget(string $name, bool $isDir): ?string
    {
        $segs = FilesViewerEndpoint::safeSubSegments($name);
        if ($segs === null) { self::$failed[] = $name . ' - unsafe name'; return null; }
        if (!$segs) return null;
        $dirSegs = $isDir ? $segs : array_slice($segs, 0, -1);
        $cur = self::$xDest;
        foreach ($dirSegs as $sg) {
            $cur .= '/' . $sg;
            if (is_link($cur) || (file_exists($cur) && !is_dir($cur))) { self::$failed[] = $name . ' - path blocked'; return null; }
            if (!is_dir($cur)) {
                if (!@mkdir($cur)) { self::$failed[] = $name . ' - cannot create folder'; return null; }
                @chown($cur, self::$xBasis['uid']); @chgrp($cur, self::$xBasis['gid']); @chmod($cur, self::$xBasis['mode'] & 0777);
            }
        }
        $rp = realpath($cur);
        if ($rp === false || ($rp !== self::$xRoot && strpos($rp, self::$xRoot . '/') !== 0)) {
            self::$failed[] = $name . ' - outside the folder'; return null;
        }
        if ($isDir) return $cur;
        $path = $cur . '/' . end($segs);
        if (is_link($path) || is_dir($path)) { self::$failed[] = $name . ' - path blocked'; return null; }
        return $path;
    }

    private static function roomFor(int $size, string $at = ''): bool
    {
        $free = @disk_free_space($at !== '' ? $at : self::$xDest);
        if ($free !== false && $free - $size < self::EXTRACT_RESERVE) {
            self::$xError = 'not enough free space on this disk';
            return false;
        }
        return true;
    }

    private static function writeEntry(string $path, $in, int $size, int $mtime, ?int $crc = null): bool
    {
        if (!self::roomFor($size)) return false;
        $out = @fopen($path, 'wb');
        if ($out === false) { self::$failed[] = basename($path) . ' - cannot write'; return self::drain($in, $size); }
        $left = $size; $ok = true; $sum = hash_init('crc32b');
        while ($left > 0) {
            if (self::cancelled()) { $ok = false; break; }
            $buf = @fread($in, min(self::CHUNK, $left));
            if ($buf === false || $buf === '') { self::$xError = self::X_SHORT; $ok = false; break; }
            if (@fwrite($out, $buf) !== strlen($buf)) { self::$xError = 'write failed, the disk may be full'; $ok = false; break; }
            if ($crc !== null) hash_update($sum, $buf);
            $left -= strlen($buf);
            self::$bytesDone += strlen($buf);
            self::flush();
        }
        fclose($out);
        clearstatcache(true, $path);
        if ($ok && @filesize($path) !== $size) { self::$xError = 'write failed, the disk may be full'; $ok = false; }
        if ($ok && $crc !== null && hexdec(hash_final($sum)) !== $crc) { self::$xError = self::X_SHORT; $ok = false; }
        if (!$ok) { @unlink($path); return false; }
        @chown($path, self::$xBasis['uid']); @chgrp($path, self::$xBasis['gid']); @chmod($path, self::$xBasis['mode'] & 0666);
        if ($mtime > 0) @touch($path, $mtime);
        self::$itemsDone++;
        return true;
    }

    private static function drain($in, int $size): bool
    {
        while ($size > 0) {
            $buf = fread($in, min(self::CHUNK, $size));
            if ($buf === false || $buf === '') { self::$xError = self::X_SHORT; return false; }
            $size -= strlen($buf);
        }
        return true;
    }

    private static function extractZip(string $archive): bool
    {
        $z = new \ZipArchive();
        if ($z->open($archive, \ZipArchive::RDONLY) !== true) { self::$xError = 'not a zip archive, or damaged'; return false; }

        $n = $z->numFiles; $total = 0;
        for ($i = 0; $i < $n; $i++) { $st = $z->statIndex($i); if ($st !== false) $total += (int)$st['size']; }
        self::$bytesTotal = $total; self::$itemsTotal = $n;
        self::patch(['bytes_total' => $total, 'items_total' => $n]);
        if (!self::roomFor($total)) { $z->close(); return false; }

        for ($i = 0; $i < $n; $i++) {
            if (self::cancelled()) { $z->close(); return false; }
            $st = $z->statIndex($i);
            if ($st === false) { self::$xSkipped++; continue; }
            $name = str_replace('\\', '/', (string)$st['name']);
            $mode = 0;
            if ($z->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX) $mode = ($attr >> 16) & 0170000;
            if ($mode === 0120000) { self::$xSkipped++; continue; }
            $isDir = (substr($name, -1) === '/') || $mode === 0040000;
            self::flush(true, basename(rtrim($name, '/')));

            $target = self::entryTarget($name, $isDir);
            if ($target === null) continue;
            if ($isDir) { self::$itemsDone++; continue; }

            $in = $z->getStreamIndex($i);
            if ($in === false) { self::$failed[] = $name . ' - cannot read, encrypted or damaged'; continue; }
            $ok = self::writeEntry($target, $in, (int)$st['size'], (int)$st['mtime'], (int)$st['crc']);
            fclose($in);
            if (!$ok && self::$xError === self::X_SHORT) { self::$xError = ''; self::$failed[] = $name . ' - cannot read, encrypted or damaged'; continue; }
            if (!$ok) { $z->close(); return false; }
        }
        $z->close();
        return true;
    }

    private static function tarOpen(string $archive, string $fmt)
    {
        if ($fmt === 'tar') return @fopen($archive, 'rb');
        $tool = ['tgz' => 'gzip', 'tbz2' => 'bzip2', 'txz' => 'xz'][$fmt] ?? '';
        if ($tool === '') return false;
        return @popen($tool . ' -dc -- ' . escapeshellarg($archive), 'r');
    }

    private static function readUpTo($in, int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $c = fread($in, $n - strlen($buf));
            if ($c === false || $c === '') break;
            $buf .= $c;
        }
        return $buf;
    }

    private static function tarNum(string $f): int
    {
        if ($f !== '' && (ord($f[0]) & 0x80)) {
            $v = 0;
            for ($i = 0, $n = strlen($f); $i < $n; $i++) $v = ($v << 8) | (ord($f[$i]) & ($i === 0 ? 0x7f : 0xff));
            return $v;
        }
        return (int)octdec(trim($f, " \0"));
    }

    private static function extractTar(string $archive, string $fmt): bool
    {
        $in = self::tarOpen($archive, $fmt);
        if ($in === false) { self::$xError = 'cannot open the archive'; return false; }
        self::$bytesTotal = 0;
        self::patch(['bytes_total' => 0]);

        $ok = true; $longName = null; $pax = []; $zeros = 0; $any = false;
        while (true) {
            if (self::cancelled()) { $ok = false; break; }
            $hdr = self::readUpTo($in, 512);
            if ($hdr === '' && ($any || $zeros)) { self::$xCut = $zeros === 0; break; }
            if (strlen($hdr) < 512) { self::$xError = $any ? self::X_SHORT : 'not a tar archive, or damaged'; $ok = false; break; }
            if (trim($hdr, "\0") === '') { if (++$zeros >= 2) break; continue; }
            $zeros = 0;

            $sum = 0;
            for ($i = 0; $i < 512; $i++) $sum += ($i >= 148 && $i < 156) ? 32 : ord($hdr[$i]);
            if ($sum !== self::tarNum(substr($hdr, 148, 8))) { self::$xError = 'not a tar archive, or damaged'; $ok = false; break; }
            $any = true;

            $name   = rtrim(substr($hdr, 0, 100), "\0");
            $size   = self::tarNum(substr($hdr, 124, 12));
            $mtime  = self::tarNum(substr($hdr, 136, 12));
            $type   = $hdr[156];
            $prefix = rtrim(substr($hdr, 345, 155), "\0");
            if (substr($hdr, 257, 6) === "ustar\0" && $prefix !== '') $name = $prefix . '/' . $name;
            if ($longName !== null) { $name = $longName; $longName = null; }
            if (isset($pax['path'])) $name = $pax['path'];
            if (isset($pax['size'])) $size = (int)$pax['size'];
            if (isset($pax['mtime'])) $mtime = (int)$pax['mtime'];
            $pax = [];
            $pad = (512 - ($size % 512)) % 512;

            if ($type === 'L' || $type === 'x') {
                if ($size > 1048576) { self::$xError = 'not a tar archive, or damaged'; $ok = false; break; }
                $data = self::readUpTo($in, $size + $pad);
                if (strlen($data) < $size + $pad) { self::$xError = self::X_SHORT; $ok = false; break; }
                $data = substr($data, 0, $size);
                if ($type === 'L') { $longName = rtrim($data, "\0"); continue; }
                foreach (explode("\n", $data) as $rec) {
                    $sp = strpos($rec, ' '); $eq = strpos($rec, '=');
                    if ($sp !== false && $eq !== false && $eq > $sp) $pax[substr($rec, $sp + 1, $eq - $sp - 1)] = substr($rec, $eq + 1);
                }
                continue;
            }
            if ($type === 'K' || $type === 'g') { if (!self::drain($in, $size + $pad)) { $ok = false; break; } continue; }

            $isFile = ($type === '0' || $type === "\0" || $type === '7');
            $isDir  = ($type === '5') || ($isFile && substr($name, -1) === '/');
            if (!$isFile && !$isDir) {
                self::$xSkipped++;
                if (!self::drain($in, $size + $pad)) { $ok = false; break; }
                continue;
            }
            self::$itemsTotal++;
            self::flush(true, basename(rtrim($name, '/')));

            $target = self::entryTarget($name, $isDir);
            if ($target === null || $isDir) {
                if ($isDir && $target !== null) self::$itemsDone++;
                if (!self::drain($in, $size + $pad)) { $ok = false; break; }
                continue;
            }
            if (!self::writeEntry($target, $in, $size, $mtime)) { $ok = false; break; }
            if ($pad > 0 && !self::drain($in, $pad)) { $ok = false; break; }
        }

        if ($fmt === 'tar') { fclose($in); return $ok; }
        while ($ok && !feof($in) && !self::cancelled()) fread($in, self::CHUNK);
        $rc = pclose($in);
        if ($ok && $rc !== 0 && !($fmt === 'tgz' && $rc === 2)) { self::$xError = 'the archive is damaged or was cut short'; $ok = false; }
        return $ok;
    }

    private static function checksum(array $spec): void
    {
        $path = (string)($spec['path'] ?? '');
        $algo = (string)($spec['algo'] ?? '');
        if ($path === '' || FilesViewerEndpoint::safePath($path, 'file') === null || !in_array($algo, hash_algos(), true)) {
            self::patch(['state' => 'error', 'message' => 'bad job spec']);
            return;
        }
        $in = @fopen($path, 'rb');
        if ($in === false) { self::patch(['state' => 'error', 'message' => 'cannot read file']); return; }

        @set_time_limit(0);
        self::$bytesTotal = (int)@filesize($path);
        self::$itemsTotal = 1;
        self::patch(['state' => 'running', 'op' => 'checksum', 'algo' => $algo, 'bytes_total' => self::$bytesTotal,
                     'bytes_done' => 0, 'items_total' => 1, 'items_done' => 0, 'current' => basename($path)]);

        $h = hash_init($algo);
        while (!feof($in)) {
            if (self::cancelled()) { fclose($in); self::patch(['state' => 'cancelled', 'current' => '']); return; }
            $buf = fread($in, self::CHUNK);
            if ($buf === false) { fclose($in); self::patch(['state' => 'error', 'message' => 'read failed', 'current' => '']); return; }
            if ($buf === '') continue;
            hash_update($h, $buf);
            self::$bytesDone += strlen($buf);
            self::flush();
        }
        fclose($in);
        self::$itemsDone = 1;
        $hash = hash_final($h);
        self::patch(['state' => 'done', 'hash' => $hash, 'bytes_done' => self::$bytesDone, 'bytes_total' => max(self::$bytesTotal, self::$bytesDone),
                     'items_done' => 1, 'elapsed' => round(microtime(true) - self::$t0, 2), 'current' => '']);
        self::notify('done', $algo . ' ' . basename($path) . ' = ' . $hash);
    }

    private const SEARCH_MAX = 2000;

    private static function search(array $spec): void
    {
        $root = (string)($spec['path'] ?? '');
        $q    = (string)($spec['q'] ?? '');
        if ($root === '' || $q === '' || FilesViewerEndpoint::safePath($root, 'dir') === null) {
            self::patch(['state' => 'error', 'message' => 'bad job spec']);
            return;
        }

        @set_time_limit(0);
        $t0     = microtime(true);
        $glob   = strpbrk($q, '*?') !== false;
        $lower  = function_exists('mb_strtolower') ? 'mb_strtolower' : 'strtolower';
        $ql     = $lower($q);
        $hidden = FilesViewerEndpoint::config()['show_hidden'];
        $matches = []; $scanned = 0; $skipped = 0; $capped = false; $lastPatch = 0.0;

        self::patch(['state' => 'running', 'op' => 'search', 'path' => $root, 'q' => $q,
                     'scanned' => 0, 'found' => 0, 'current' => '', 'matches' => []]);

        $stack = [$root];
        while ($stack && !$capped) {
            $d  = array_pop($stack);
            $es = @scandir($d);
            if ($es === false) { $skipped++; continue; }
            $dirs = [];
            foreach ($es as $e) {
                if ($e === '.' || $e === '..') continue;
                if (!$hidden && $e[0] === '.') continue;
                $p = $d . '/' . $e;
                if (FilesViewerEndpoint::inBin($p)) continue;
                if ((++$scanned & 255) === 0) {
                    if (self::cancelled()) { self::patch(['state' => 'cancelled', 'current' => '']); return; }
                    $now = microtime(true);
                    if ($now - $lastPatch > 0.4) {
                        $lastPatch = $now;
                        self::patch(['scanned' => $scanned, 'found' => count($matches), 'current' => substr($d, strlen($root) + 1), 'matches' => $matches]);
                    }
                }
                $isDir = !is_link($p) && is_dir($p);
                $el = $lower($e);
                if ($glob ? fnmatch($ql, $el) : (strpos($el, $ql) !== false)) {
                    $st = @lstat($p);
                    $matches[] = ['path' => $p, 'name' => $e, 'is_dir' => $isDir,
                                  'size' => ($isDir || $st === false) ? 0 : (int)$st['size'],
                                  'mtime' => $st !== false ? (int)$st['mtime'] : 0];
                    if (count($matches) >= self::SEARCH_MAX) { $capped = true; break; }
                }
                if ($isDir) $dirs[] = $p;
            }
            for ($i = count($dirs) - 1; $i >= 0; $i--) $stack[] = $dirs[$i];
        }

        usort($matches, static function ($a, $b) { return strcasecmp($a['path'], $b['path']); });
        self::patch(['state' => 'done', 'matches' => $matches, 'found' => count($matches), 'scanned' => $scanned,
                     'skipped' => $skipped, 'capped' => $capped, 'elapsed' => round(microtime(true) - $t0, 2), 'current' => '']);
    }

    private static function allocBytes(array $st): int
    {
        $b = (int)($st['blocks'] ?? -1);
        return $b >= 0 ? $b * 512 : (int)($st['size'] ?? 0);
    }

    private static function spaceScan(array $spec): void
    {
        $root = (string)($spec['path'] ?? '');
        if ($root === '' || FilesViewerEndpoint::safePath($root, 'dir') === null) {
            self::patch(['state' => 'error', 'message' => 'folder not found']);
            return;
        }

        @set_time_limit(0);
        $t0    = microtime(true);
        $names = array_values(array_diff(scandir($root) ?: [], ['.', '..']));

        $rows = []; $seen = [];
        $totalBytes = 0; $totalFiles = 0; $skipped = 0; $done = 0;
        $tick = 0; $lastPatch = 0.0;

        self::patch(['state' => 'running', 'op' => 'space', 'path' => $root,
                     'children_total' => count($names), 'children_done' => 0,
                     'bytes' => 0, 'files' => 0, 'skipped' => 0, 'current' => '']);

        foreach ($names as $name) {
            if (self::cancelled()) { self::patch(['state' => 'cancelled', 'current' => '']); return; }
            $full = $root . '/' . $name;
            $st   = @lstat($full);
            if ($st === false) { $skipped++; continue; }

            $isDir = !is_link($full) && is_dir($full);
            $bytes = 0; $files = 0;

            if ($isDir) {
                $bytes += self::allocBytes($st);
                $stack = [$full];
                while ($stack) {
                    $d  = array_pop($stack);
                    $es = @scandir($d);
                    if ($es === false) { $skipped++; continue; }
                    foreach ($es as $e) {
                        if ($e === '.' || $e === '..') continue;
                        if ((++$tick & 511) === 0) {
                            if (self::cancelled()) { self::patch(['state' => 'cancelled', 'current' => '']); return; }
                            $now = microtime(true);
                            if ($now - $lastPatch > 0.4) {
                                $lastPatch = $now;
                                self::patch(['children_done' => $done, 'bytes' => $totalBytes + $bytes,
                                             'files' => $totalFiles + $files, 'skipped' => $skipped, 'current' => $name]);
                            }
                        }
                        $p = $d . '/' . $e;
                        $s = @lstat($p);
                        if ($s === false) { $skipped++; continue; }
                        if (!is_link($p) && is_dir($p)) { $bytes += self::allocBytes($s); $stack[] = $p; continue; }
                        if ((int)($s['nlink'] ?? 1) > 1) {
                            $k = $s['dev'] . ':' . $s['ino'];
                            if (isset($seen[$k])) continue;
                            $seen[$k] = true;
                        }
                        $bytes += self::allocBytes($s);
                        $files++;
                    }
                }
            } else {
                $files = 1;
                if ((int)($st['nlink'] ?? 1) > 1) {
                    $k = $st['dev'] . ':' . $st['ino'];
                    if (isset($seen[$k])) { $bytes = 0; } else { $seen[$k] = true; $bytes = self::allocBytes($st); }
                } else {
                    $bytes = self::allocBytes($st);
                }
            }

            $rows[] = ['name' => $name, 'is_dir' => $isDir, 'bytes' => $bytes, 'files' => $files];
            $totalBytes += $bytes; $totalFiles += $files; $done++;
        }

        usort($rows, function ($a, $b) { return $b['bytes'] <=> $a['bytes']; });
        $shown = array_slice($rows, 0, 400);
        if (count($rows) > 400) {
            $rb = 0; $rf = 0;
            foreach (array_slice($rows, 400) as $r) { $rb += $r['bytes']; $rf += $r['files']; }
            $shown[] = ['name' => null, 'others' => count($rows) - 400, 'is_dir' => false, 'bytes' => $rb, 'files' => $rf];
        }

        self::patch(['state' => 'done', 'children' => $shown, 'children_done' => $done,
                     'bytes' => $totalBytes, 'files' => $totalFiles, 'skipped' => $skipped,
                     'elapsed' => round(microtime(true) - $t0, 2), 'current' => '']);
    }
}

